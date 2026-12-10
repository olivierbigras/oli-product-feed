<?php
/**
 * Integration test for Util::object_terms() (0.6.3). Run with WP-CLI on a local WordPress + WooCommerce:
 *
 *   wp eval-file tests/test-object-terms.php
 *
 * WP-CLI is not an admin context (is_admin() is false), like a server cron running `wp cron event run`.
 * A theme-like filter on `get_terms` hides one brand outside wp-admin ("hidden from the site").
 * Checks:
 *   1. baseline: get_the_terms() loses the hidden brand in this context (the bug);
 *   2. Util::object_terms() keeps it;
 *   3. brand source, mode first, product whose only brand is hidden: the feed keeps the brand (no fallback);
 *   4. SEO primary term: the primary term stays first in object_terms(), as with the get_the_terms filter of Rank Math;
 *   5. full generation (Generator::run_now) of a feed with the brand fallback: hidden brand kept.
 *
 * phpcs:ignoreFile
 *
 * @package Oliprfe
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Oliprfe\Feeds;
use Oliprfe\Generator;
use Oliprfe\Sources;
use Oliprfe\Util;

$pass = 0;
$fail = 0;
$check = static function ( $label, $ok, $detail = '' ) use ( &$pass, &$fail ) {
	if ( $ok ) {
		++$pass;
		WP_CLI::log( "PASS  $label" . ( '' !== $detail ? "  [$detail]" : '' ) );
	} else {
		++$fail;
		WP_CLI::log( "FAIL  $label" . ( '' !== $detail ? "  [$detail]" : '' ) );
	}
};

$check( 'context is non-admin (WP-CLI)', ! is_admin() );

$tax = 'product_brand';
if ( ! taxonomy_exists( $tax ) ) {
	register_taxonomy( $tax, 'product' );
}

$hidden = wp_insert_term( 'HiddenBrandTest', $tax, array( 'slug' => 'hidden-brand-test' ) );
$other  = wp_insert_term( 'AlphaBrandTest', $tax, array( 'slug' => 'alpha-brand-test' ) );
$hid_id = is_wp_error( $hidden ) ? (int) $hidden->get_error_data() : (int) $hidden['term_id'];
$oth_id = is_wp_error( $other ) ? (int) $other->get_error_data() : (int) $other['term_id'];

// Theme-like display filter: hides one brand outside wp-admin.
add_filter(
	'get_terms',
	static function ( $terms, $taxonomies ) use ( $hid_id ) {
		if ( is_admin() || ! is_array( $taxonomies ) || ! in_array( 'product_brand', $taxonomies, true ) ) {
			return $terms;
		}
		return array_values(
			array_filter(
				$terms,
				static function ( $t ) use ( $hid_id ) {
					return ! ( is_object( $t ) && (int) $t->term_id === $hid_id );
				}
			)
		);
	},
	10,
	2
);

// SEO-like filter: primary term first (Rank Math reorder_the_terms).
add_filter(
	'get_the_terms',
	static function ( $terms, $post_id, $taxonomy ) {
		$primary = (int) get_post_meta( $post_id, 'rank_math_primary_' . $taxonomy, true );
		if ( ! $primary || ! is_array( $terms ) ) {
			return $terms;
		}
		foreach ( $terms as $i => $t ) {
			if ( (int) $t->term_id === $primary ) {
				unset( $terms[ $i ] );
				array_unshift( $terms, $t );
				break;
			}
		}
		return array_values( $terms );
	},
	10,
	3
);

$mk = static function ( $name ) {
	$p = new WC_Product_Simple();
	$p->set_name( $name );
	$p->set_regular_price( '10' );
	$p->set_status( 'publish' );
	return $p->save();
};
// Reuse two published bench products that are already in the feeds (image, price); restore their brand terms after.
$cands = get_posts( array( 'post_type' => 'product', 'post_status' => 'publish', 'numberposts' => 2, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids' ) );
$p1    = (int) $cands[0]; // only hidden brand
$p2    = (int) $cands[1]; // hidden + alpha, primary = hidden
$saved = array();
foreach ( array( $p1, $p2 ) as $pid ) {
	$t = wp_get_object_terms( $pid, $tax, array( 'fields' => 'ids' ) );
	$saved[ $pid ] = is_array( $t ) ? $t : array();
}
wp_set_object_terms( $p1, array( $hid_id ), $tax );
wp_set_object_terms( $p2, array( $hid_id, $oth_id ), $tax );
update_post_meta( $p2, 'rank_math_primary_' . $tax, $hid_id );
clean_object_term_cache( array( $p1, $p2 ), 'product' );

$names = static function ( $terms ) {
	$out = array();
	foreach ( (array) $terms as $t ) {
		if ( is_object( $t ) ) {
			$out[] = $t->name;
		}
	}
	return implode( '|', $out );
};

$g1 = get_the_terms( $p1, $tax );
$o1 = Util::object_terms( $p1, $tax );
$check( '1. baseline: get_the_terms() loses the hidden brand (bug reproduced)', '' === $names( $g1 ), 'get_the_terms=' . ( $names( $g1 ) ?: '(vide)' ) );
$check( '2. Util::object_terms() keeps the hidden brand', 'HiddenBrandTest' === $names( $o1 ), 'object_terms=' . $names( $o1 ) );

$feed = array( 'language' => '' );
$spec = array( 'type' => 'taxonomy', 'key' => $tax, 'mode' => 'first', 'translate' => false );
$prod = wc_get_product( $p1 );
$val  = Sources::taxonomy( $tax, 'first', $prod, $feed, false );
$check( '3. brand source (first), only brand hidden: brand kept', 'HiddenBrandTest' === $val, 'value=' . $val );

$g2 = get_the_terms( $p2, $tax );
$o2 = Util::object_terms( $p2, $tax );
$check( '4a. baseline: get_the_terms() loses the primary hidden brand (bug reproduced)', 'AlphaBrandTest' === $names( $g2 ), 'get_the_terms=' . $names( $g2 ) );
$check( '4b. primary term first in Util::object_terms()', 'HiddenBrandTest|AlphaBrandTest' === $names( $o2 ), 'object_terms=' . $names( $o2 ) );

// Feed with a brand fallback, generated in this WP-CLI process.
$feed_id = wp_insert_post( array( 'post_type' => Feeds::POST_TYPE, 'post_status' => 'publish', 'post_title' => 'Object terms test feed' ) );
$cfg     = Feeds::get( $feed_id );
$cfg     = is_array( $cfg ) ? $cfg : array();
$cfg['channel']   = 'google';
$cfg['format']    = 'xml';
$cfg['file_slug'] = 'object-terms-test';
$cfg['frequency'] = 'manual';
$cfg['mapping']['brand'] = array( 'type' => 'taxonomy', 'key' => $tax, 'mode' => 'first', 'parent' => true, 'fallback' => 'FallbackBrand' );
unset( $cfg['id'], $cfg['status'], $cfg['name'] );
update_post_meta( $feed_id, Feeds::META_KEY, wp_slash( wp_json_encode( $cfg ) ) );
$res  = Generator::run_now( $feed_id, true );
$file = \Oliprfe\Storage::path_for( $feed_id );

WP_CLI::log( 'generation: ' . ( is_wp_error( $res ) ? $res->get_error_message() : wp_json_encode( array( 'status' => $res['status'] ?? '', 'items' => $res['items'] ?? '', 'file' => $file ) ) ) );
$xml = ( $file && is_readable( $file ) ) ? file_get_contents( $file ) : '';
$brand_of = static function ( $xml, $id ) {
	foreach ( preg_split( '/<item>/', $xml ) as $chunk ) {
		if ( preg_match( '#<g:id>(?:<!\[CDATA\[)?' . $id . '(?:\]\]>)?</g:id>#', $chunk ) ) {
			return preg_match( '#<g:brand>(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?</g:brand>#', $chunk, $m ) ? $m[1] : '(sans marque)';
		}
	}
	return '(absent)';
};
WP_CLI::log( 'feed ids: ' . implode( ',', preg_replace( '#</?g:id>|<!\[CDATA\[|\]\]>#', '', preg_match_all( '#<g:id>.*?</g:id>#', $xml, $mm ) ? $mm[0] : array() ) ) . " ; produits test: $p1, $p2 ; xml octets=" . strlen( $xml ) );
$b1 = $brand_of( $xml, $p1 );
$b2 = $brand_of( $xml, $p2 );
$check( '5a. generated feed: product with only the hidden brand keeps it', 'HiddenBrandTest' === $b1, "brand=$b1 file=$file" );
// Two brand terms and no brand_priority: ItemBuilder::brand() writes the fallback on purpose (multi_brand),
// in every context. Unchanged by 0.6.3, but only if both terms are visible to the plugin.
$check( '5b. generated feed: two brand terms, no priority: fallback (multi_brand rule, unchanged)', 'FallbackBrand' === $b2, "brand=$b2" );

// Cleanup test objects.
foreach ( $saved as $pid => $terms ) {
	wp_set_object_terms( $pid, array_map( 'intval', $terms ), $tax );
	delete_post_meta( $pid, 'rank_math_primary_' . $tax );
}
wp_delete_post( $feed_id, true );
wp_delete_term( $hid_id, $tax );
wp_delete_term( $oth_id, $tax );

WP_CLI::log( "RESULT: $pass PASS / $fail FAIL" );
