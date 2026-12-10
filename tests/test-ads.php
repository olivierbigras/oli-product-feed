<?php
/**
 * Unit tests for the optional Google Ads module (0.6.2).
 *
 * Covers conversion ID / label / verification sanitizing and enhanced-conversion hashing.
 * Run: php tests/test-ads.php
 *
 * phpcs:ignoreFile
 *
 * @package Oliprfe
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/tmp/' );
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return trim( strip_tags( (string) $text ) );
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value ) {
		return $value;
	}
}

require_once dirname( __DIR__ ) . '/src/Settings.php';
require_once dirname( __DIR__ ) . '/src/GoogleAds.php';

$failures = 0;
$passed   = 0;

function oliprfe_ads_assert( $ok, $label ) {
	global $failures, $passed;
	if ( $ok ) {
		echo "PASS  $label\n";
		++$passed;
	} else {
		echo "FAIL  $label\n";
		++$failures;
	}
}

oliprfe_ads_assert( 'AW-18014080171' === \Oliprfe\Settings::sanitize_conversion_id( 'AW-18014080171' ), 'conversion id kept' );
oliprfe_ads_assert( 'AW-18014080171' === \Oliprfe\Settings::sanitize_conversion_id( '18014080171' ), 'digits get AW- prefix' );
oliprfe_ads_assert( 'AW-18014080171' === \Oliprfe\Settings::sanitize_conversion_id( ' aw-18014080171 ' ), 'lowercase and trim' );
oliprfe_ads_assert( '' === \Oliprfe\Settings::sanitize_conversion_id( 'G-RQM57KG6KQ' ), 'GA4 id rejected' );
oliprfe_ads_assert( '' === \Oliprfe\Settings::sanitize_conversion_id( 'javascript:alert(1)' ), 'junk rejected' );

oliprfe_ads_assert( 'tdjECNryjYgcEKuZ5I1D' === \Oliprfe\Settings::sanitize_conversion_label( 'tdjECNryjYgcEKuZ5I1D' ), 'label kept' );
oliprfe_ads_assert( '' === \Oliprfe\Settings::sanitize_conversion_label( 'bad label!' ), 'label with space rejected' );
oliprfe_ads_assert( '' === \Oliprfe\Settings::sanitize_conversion_label( 'ab' ), 'short label rejected' );

oliprfe_ads_assert( 'qE8qmLF-F1JRHrw4TrD7P24a4OFvUMrl_xiO8RX0FXc' === \Oliprfe\Settings::sanitize_site_verification( 'qE8qmLF-F1JRHrw4TrD7P24a4OFvUMrl_xiO8RX0FXc' ), 'verification token kept' );
oliprfe_ads_assert( 'qE8qmLF-F1JRHrw4TrD7P24a4OFvUMrl_xiO8RX0FXc' === \Oliprfe\Settings::sanitize_site_verification( '<meta name="google-site-verification" content="qE8qmLF-F1JRHrw4TrD7P24a4OFvUMrl_xiO8RX0FXc" />' ), 'token extracted from meta tag' );

$h = \Oliprfe\GoogleAds::normalize_and_hash( '  test@example.com  ' );
oliprfe_ads_assert( 64 === strlen( $h ) && ctype_xdigit( $h ), 'sha256 hex length' );
oliprfe_ads_assert( $h === hash( 'sha256', 'test@example.com' ), 'lowercase trim then sha256' );
oliprfe_ads_assert( $h === \Oliprfe\GoogleAds::normalize_and_hash( 'TEST@example.com' ), 'email case folded' );

echo "\n$passed passed, $failures failed\n";
exit( $failures ? 1 : 0 );
