<?php
/**
 * Optional Google Ads conversion and remarketing tags (gtag).
 *
 * Off by default. Reproduces the events and parameters that Google for WooCommerce
 * (Google Listings & Ads) sends: AW config, page_view, view_item, add_to_cart,
 * purchase (value, currency, transaction_id, items, tax, shipping, new_customer,
 * feed country/language, postal code) and hashed enhanced conversions. Uses the
 * existing gtag instance when Google Analytics for WooCommerce already loaded it.
 * Does not print a second consent default when a CMP already did. Stays silent
 * while Google for WooCommerce is active, so conversions are not sent twice.
 *
 * @package Oliprfe
 */

namespace Oliprfe;

defined( 'ABSPATH' ) || exit;

/**
 * Front-end Google Ads tags.
 */
final class GoogleAds {

	const GROUP              = 'OLIPRFE';
	const ORDER_META         = '_oliprfe_ads_tracked';
	const GLA_ORDER_META     = '_gla_tracked';
	const WCGA_SCRIPT_HANDLE = 'woocommerce-google-analytics-integration';
	const SCRIPT_HANDLE      = 'oliprfe-ads-events';

	/**
	 * Whether events are buffered until the Ads config has been printed.
	 *
	 * @var bool
	 */
	private static $defer = true;

	/**
	 * Buffered callables, keyed for purchases.
	 *
	 * @var callable[]
	 */
	private static $pending = array();

	/**
	 * Product data for the add-to-cart script (id => name, price).
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private static $products = array();

	/**
	 * Whether view_item / page_view were already queued.
	 *
	 * @var bool
	 */
	private static $did_view_item = false;

	/**
	 * Whether page_view was already queued.
	 *
	 * @var bool
	 */
	private static $did_page_view = false;

	/**
	 * Hooks. No output when the module is off, misconfigured, or GLA is active.
	 */
	public static function init() {
		if ( ! self::is_enabled() ) {
			if ( is_admin() ) {
				add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
			}
			return;
		}

		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_script' ), 20 );
		add_action( 'wp_head', array( __CLASS__, 'on_wp_head' ), 999999 );
		add_action( 'wp_body_open', array( __CLASS__, 'queue_page_view' ) );
		add_action( 'woocommerce_after_single_product', array( __CLASS__, 'queue_view_item' ) );
		add_action( 'wp_footer', array( __CLASS__, 'on_wp_footer' ), 5 );
		add_action( 'woocommerce_before_thankyou', array( __CLASS__, 'queue_purchase' ), 10, 1 );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'queue_purchase' ), 5, 1 );
		add_filter( 'woocommerce_loop_add_to_cart_link', array( __CLASS__, 'remember_loop_product' ), 10, 2 );
		add_filter( 'woocommerce_available_variation', array( __CLASS__, 'variation_display_name' ), 10, 3 );
		if ( self::verification_content() ) {
			add_action( 'wp_head', array( __CLASS__, 'print_site_verification' ), 1 );
		}
	}

	/**
	 * Module is on, a conversion ID is set, and Google for WooCommerce is not sending the same tags.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		if ( ! Settings::get( 'ads_enabled' ) ) {
			return false;
		}
		if ( '' === self::conversion_id() ) {
			return false;
		}
		if ( self::gla_is_active() ) {
			return false;
		}
		return true;
	}

	/**
	 * Google for WooCommerce (Listings & Ads) is active.
	 *
	 * @return bool
	 */
	public static function gla_is_active() {
		if ( apply_filters( 'oliprfe_ads_ignore_gla', false ) ) {
			return false;
		}
		return defined( 'WC_GLA_VERSION' ) || class_exists( '\Automattic\WooCommerce\GoogleListingsAndAds\PluginFactory', false ) || self::plugin_active( 'google-listings-and-ads/google-listings-and-ads.php' );
	}

	/**
	 * @param string $file Plugin basename.
	 * @return bool
	 */
	private static function plugin_active( $file ) {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			$path = ABSPATH . 'wp-admin/includes/plugin.php';
			if ( is_readable( $path ) ) {
				require_once $path;
			}
		}
		return function_exists( 'is_plugin_active' ) && is_plugin_active( $file );
	}

	/**
	 * Sanitized conversion ID (AW-…).
	 *
	 * @return string
	 */
	public static function conversion_id() {
		return Settings::sanitize_conversion_id( (string) Settings::get( 'ads_conversion_id' ) );
	}

	/**
	 * Sanitized purchase conversion label.
	 *
	 * @return string
	 */
	public static function conversion_label() {
		return Settings::sanitize_conversion_label( (string) Settings::get( 'ads_conversion_label' ) );
	}

	/**
	 * Item ID sent in remarketing and purchase events.
	 *
	 * Default (empty prefix) matches Oli Product Feed g:id. "gla_" matches Google for WooCommerce.
	 *
	 * @param int $product_id Product or variation ID.
	 * @return string
	 */
	public static function item_id( $product_id ) {
		$prefix = (string) Settings::get( 'ads_item_id_prefix' );
		if ( 'gla_' !== $prefix ) {
			$prefix = '';
		}
		$id = $prefix . (string) (int) $product_id;
		return (string) apply_filters( 'oliprfe_ads_item_id', $id, (int) $product_id, $prefix );
	}

	/**
	 * Settings screen notice when the module cannot run.
	 */
	public static function admin_notice() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'woocommerce_page_oli-product-feed' !== $screen->id ) {
			return;
		}
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'settings' !== $tab ) {
			return;
		}
		if ( Settings::get( 'ads_enabled' ) && self::gla_is_active() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'The Google Ads tags stay off while Google for WooCommerce is active, so conversions are not sent twice. Deactivate Google for WooCommerce (on a staging site first) to let Oli Product Feed send the tags.', 'oli-product-feed' ) . '</p></div>';
			return;
		}
		if ( Settings::get( 'ads_enabled' ) && '' === self::conversion_id() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Google Ads is enabled but the conversion ID is missing. Enter an ID such as AW-123456789.', 'oli-product-feed' ) . '</p></div>';
		}
	}

	/**
	 * Google site verification meta, when a token is saved and GLA is not printing the same tag.
	 */
	public static function print_site_verification() {
		$content = self::verification_content();
		if ( '' === $content ) {
			return;
		}
		echo "<!-- Google site verification - Oli Product Feed -->\n";
		echo '<meta name="google-site-verification" content="' . esc_attr( $content ) . '" />' . "\n";
	}

	/**
	 * @return string
	 */
	public static function verification_content() {
		return Settings::sanitize_site_verification( (string) Settings::get( 'ads_site_verification' ) );
	}

	/**
	 * Attach the AW config (and enhanced conversions) to the existing gtag, or print our own loader.
	 */
	public static function on_wp_head() {
		self::print_config();
		self::flush_pending();
	}

	/**
	 * Late fallbacks for themes that skip standard WooCommerce hooks, then enqueue the remarketing script.
	 */
	public static function on_wp_footer() {
		if ( self::$defer && self::$pending ) {
			self::print_config();
			self::flush_pending();
		}
		if ( function_exists( 'is_product' ) && is_product() ) {
			self::queue_view_item();
		}
		if ( ! self::$did_page_view ) {
			self::queue_page_view();
		}
		if ( Settings::get( 'ads_remarketing' ) ) {
			self::localize_and_enqueue();
		}
	}

	/**
	 * Register the remarketing script (enqueued later, after product data is known).
	 */
	public static function register_script() {
		if ( ! Settings::get( 'ads_remarketing' ) ) {
			return;
		}
		$deps = array();
		if ( wp_script_is( 'wp-hooks', 'registered' ) ) {
			$deps[] = 'wp-hooks';
		}
		wp_register_script(
			self::SCRIPT_HANDLE,
			\OLIPRFE_URL . 'assets/js/ads-events.js',
			$deps,
			\OLIPRFE_VERSION,
			true
		);
	}

	/**
	 * Prints or attaches gtag("config") for the conversion ID.
	 */
	private static function print_config() {
		$id     = self::conversion_id();
		$config = sprintf(
			'gtag("config", "%1$s", { "groups": "%2$s", "send_page_view": false });',
			esc_js( $id ),
			esc_js( self::GROUP )
		);
		$enhanced = self::enhanced_conversion_js();
		if ( '' !== $enhanced ) {
			$config .= "\n" . $enhanced;
		}

		if ( self::ga4w_is_adding_gtag() && wp_script_is( self::WCGA_SCRIPT_HANDLE, 'enqueued' ) && ! wp_script_is( self::WCGA_SCRIPT_HANDLE, 'done' ) && wp_add_inline_script( self::WCGA_SCRIPT_HANDLE, $config ) ) {
			return;
		}

		if ( self::ga4w_is_adding_gtag() ) {
			wp_print_inline_script_tag( $config );
			return;
		}

		// No gtag yet: load the library for this conversion ID, without a second consent default.
		$src = 'https://www.googletagmanager.com/gtag/js?id=' . rawurlencode( $id );
		echo '<script async src="' . esc_url( $src ) . '"></script>' . "\n"; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Same loader Google Ads documents; skipped when GA4 already enqueued gtag.
		$boot  = "window.dataLayer = window.dataLayer || [];\n";
		$boot .= "function gtag(){dataLayer.push(arguments);}\n";
		$boot .= "gtag('js', new Date());\n";
		$boot .= $config;
		wp_print_inline_script_tag( $boot );
	}

	/**
	 * Google Analytics for WooCommerce is already loading gtag.js.
	 *
	 * @return bool
	 */
	private static function ga4w_is_adding_gtag() {
		if ( class_exists( '\WC_Google_Gtag_JS', false ) ) {
			return true;
		}
		return wp_script_is( self::WCGA_SCRIPT_HANDLE, 'registered' ) || wp_script_is( 'google-tag-manager', 'registered' ) || wp_script_is( 'google-tag-manager', 'enqueued' );
	}

	/**
	 * gtag("set", "user_data", …) with SHA-256 hashes, when enhanced conversions are on and data is present.
	 *
	 * @return string
	 */
	public static function enhanced_conversion_js() {
		if ( ! Settings::get( 'ads_enhanced_conversions' ) ) {
			return '';
		}
		$customer = self::customer_details();
		$data     = array();
		if ( ! empty( $customer['email'] ) ) {
			$data['sha256_email_address'] = self::normalize_and_hash( $customer['email'] );
		}
		if ( ! empty( $customer['first_name'] ) && ! empty( $customer['last_name'] ) && ! empty( $customer['postcode'] ) && ! empty( $customer['country'] ) ) {
			$data['address'] = array(
				'sha256_first_name' => self::normalize_and_hash( $customer['first_name'] ),
				'sha256_last_name'  => self::normalize_and_hash( $customer['last_name'] ),
				'postal_code'       => $customer['postcode'],
				'country'           => $customer['country'],
			);
			if ( ! empty( $customer['address'] ) ) {
				$data['address']['street'] = $customer['address'];
			}
			if ( ! empty( $customer['city'] ) ) {
				$data['address']['city'] = $customer['city'];
			}
			if ( ! empty( $customer['state'] ) ) {
				$data['address']['region'] = $customer['state'];
			}
		}
		if ( ! $data ) {
			return '';
		}
		if ( ! empty( $customer['phone'] ) && ! empty( $customer['country'] ) ) {
			$phone = self::format_phone_to_international( $customer['phone'], $customer['country'] );
			if ( '' !== $phone ) {
				$data['sha256_phone_number'] = self::normalize_and_hash( $phone );
			}
		}
		return sprintf( 'gtag("set", "user_data", %s);', wp_json_encode( $data ) );
	}


	/**
	 * Order on the order-received page, only when the request key matches (no PII otherwise).
	 *
	 * @return \WC_Order|null
	 */
	private static function received_order() {
		if ( ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return null;
		}
		$order_id = absint( get_query_var( 'order-received' ) );
		if ( $order_id < 1 || ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return null;
		}
		$key = isset( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public order-received URL, compared with hash_equals to the order key.
		if ( '' === $key || ! hash_equals( (string) $order->get_order_key(), $key ) ) {
			return null;
		}
		return $order;
	}

	/**
	 * Billing details from the current WooCommerce customer (session or account).
	 *
	 * @return array<string,string>
	 */
	public static function customer_details() {
		$out = array(
			'email'      => '',
			'first_name' => '',
			'last_name'  => '',
			'postcode'   => '',
			'country'    => '',
			'address'    => '',
			'city'       => '',
			'state'      => '',
			'phone'      => '',
		);
		$from_order = self::received_order();
		if ( $from_order ) {
			$out['email']      = (string) $from_order->get_billing_email();
			$out['first_name'] = (string) $from_order->get_billing_first_name();
			$out['last_name']  = (string) $from_order->get_billing_last_name();
			$out['postcode']   = (string) $from_order->get_billing_postcode();
			$out['country']    = (string) $from_order->get_billing_country();
			$out['address']    = trim( $from_order->get_billing_address_1() . ' ' . $from_order->get_billing_address_2() );
			$out['city']       = (string) $from_order->get_billing_city();
			$out['state']      = (string) $from_order->get_billing_state();
			$out['phone']      = (string) $from_order->get_billing_phone();
			return $out;
		}
		if ( ! function_exists( 'WC' ) || ! WC()->customer ) {
			return $out;
		}
		$c                 = WC()->customer;
		$out['email']      = (string) $c->get_billing_email();
		$out['first_name'] = (string) $c->get_billing_first_name();
		$out['last_name']  = (string) $c->get_billing_last_name();
		$out['postcode']   = (string) $c->get_billing_postcode();
		$out['country']    = (string) $c->get_billing_country();
		$out['address']    = trim( $c->get_billing_address_1() . ' ' . $c->get_billing_address_2() );
		$out['city']       = (string) $c->get_billing_city();
		$out['state']      = (string) $c->get_billing_state();
		$out['phone']      = (string) $c->get_billing_phone();
		return $out;
	}

	/**
	 * E.164 phone number, or empty when it cannot be formed.
	 *
	 * @param string $phone   Raw phone.
	 * @param string $country ISO country code.
	 * @return string
	 */
	public static function format_phone_to_international( $phone, $country ) {
		if ( ! class_exists( 'WC_Countries', false ) ) {
			return '';
		}
		$countries    = new \WC_Countries();
		$calling_code = $countries->get_country_calling_code( $country );
		if ( empty( $calling_code ) ) {
			return '';
		}
		$digits = ltrim( preg_replace( '/[^0-9]/', '', (string) $phone ), '0' );
		$full   = $calling_code . $digits;
		$len    = strlen( $full );
		if ( $len < 11 || $len > 15 ) {
			return '';
		}
		return $full;
	}

	/**
	 * Lowercase, trim, then SHA-256 (enhanced conversions).
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function normalize_and_hash( $value ) {
		return hash( 'sha256', strtolower( trim( (string) $value ) ) );
	}

	/**
	 * page_view for every front page; on the cart, include items and value.
	 */
	public static function queue_page_view() {
		if ( self::$did_page_view || ! Settings::get( 'ads_remarketing' ) ) {
			return;
		}
		self::$did_page_view = true;
		if ( function_exists( 'is_cart' ) && is_cart() && function_exists( 'WC' ) && WC()->cart ) {
			$items = array();
			foreach ( WC()->cart->get_cart() as $cart_item ) {
				$id      = ! empty( $cart_item['variation_id'] ) ? $cart_item['variation_id'] : $cart_item['product_id'];
				$product = $cart_item['data'];
				if ( ! $product ) {
					continue;
				}
				$price   = WC()->cart->display_prices_including_tax() ? wc_get_price_including_tax( $product ) : wc_get_price_excluding_tax( $product );
				$items[] = self::item_js(
					$id,
					$price,
					$product->get_name(),
					(int) $cart_item['quantity']
				);
			}
			$js = sprintf(
				'gtag("event", "page_view", { send_to: "%1$s", ecomm_pagetype: "cart", value: %2$f, items: [%3$s] });',
				esc_js( self::GROUP ),
				(float) WC()->cart->total,
				join( ',', $items )
			);
			self::add_event_script( $js );
			return;
		}
		self::add_event_script(
			sprintf( 'gtag("event", "page_view", { send_to: "%s" });', esc_js( self::GROUP ) )
		);
	}

	/**
	 * view_item on a single product (standard hook or footer fallback).
	 */
	public static function queue_view_item() {
		if ( self::$did_view_item || ! Settings::get( 'ads_remarketing' ) ) {
			return;
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( get_the_ID() ) : null;
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		self::$did_view_item = true;
		self::remember_product( $product );
		$price = (float) wc_get_price_to_display( $product );
		$js    = sprintf(
			'gtag("event", "view_item", { send_to: "%1$s", ecomm_pagetype: "product", value: %2$f, items:[{ id: "%3$s", price: %2$f, google_business_vertical: "retail", name: "%4$s", category: "%5$s" }] });',
			esc_js( self::GROUP ),
			$price,
			esc_js( self::item_id( $product->get_id() ) ),
			esc_js( $product->get_name() ),
			esc_js( self::product_categories( $product ) )
		);
		self::add_event_script( $js );
	}

	/**
	 * purchase on the order received page, once per order.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function queue_purchase( $order_id ) {
		$order_id = (int) $order_id;
		if ( $order_id < 1 || ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return;
		}
		$label = self::conversion_label();
		if ( '' === $label ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || 1 === (int) $order->get_meta( self::ORDER_META, true ) || 1 === (int) $order->get_meta( self::GLA_ORDER_META, true ) ) {
			return;
		}
		if ( self::$defer ) {
			self::$pending[ 'purchase_' . $order_id ] = function () use ( $order_id ) {
				self::queue_purchase( $order_id );
			};
			return;
		}
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$product_id = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
			$items[]    = self::item_js(
				$product_id,
				(float) $order->get_item_total( $item ),
				$item->get_name(),
				(int) $item->get_quantity()
			);
		}
		$language = get_locale();
		if ( 'en_US' === $language ) {
			$language = 'English';
		}
		$country = function_exists( 'WC' ) && WC()->countries ? WC()->countries->get_base_country() : '';
		$send_to = self::conversion_id() . '/' . $label;
		$js      = sprintf(
			'gtag("event", "purchase", { ecomm_pagetype: "purchase", send_to: "%1$s", transaction_id: "%2$s", currency: "%3$s", country: "%4$s", value: %5$f, new_customer: %6$s, tax: %7$f, shipping: %8$f, delivery_postal_code: "%9$s", aw_feed_country: "%4$s", aw_feed_language: "%10$s", items: [%11$s] });',
			esc_js( $send_to ),
			esc_js( (string) $order->get_id() ),
			esc_js( $order->get_currency() ),
			esc_js( $country ),
			(float) $order->get_total(),
			self::is_first_time_customer( $order->get_billing_email() ) ? 'true' : 'false',
			(float) $order->get_cart_tax(),
			(float) $order->get_shipping_total(),
			esc_js( $order->get_billing_postcode() ),
			esc_js( $language ),
			join( ',', $items )
		);
		self::add_event_script( $js );
		$order->update_meta_data( self::ORDER_META, 1 );
		$order->save_meta_data();
	}

	/**
	 * Whether this billing email has only one order (the one just placed).
	 *
	 * @param string $email Email.
	 * @return bool
	 */
	public static function is_first_time_customer( $email ) {
		if ( '' === $email || ! class_exists( 'WC_Order_Query', false ) ) {
			return false;
		}
		$query = new \WC_Order_Query(
			array(
				'limit'  => 2,
				'return' => 'ids',
			)
		);
		$query->set( 'customer', $email );
		$orders = $query->get_orders();
		return 1 === count( $orders );
	}

	/**
	 * Collect loop product data for add_to_cart.
	 *
	 * @param string      $link    Button HTML.
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public static function remember_loop_product( $link, $product ) {
		if ( $product instanceof \WC_Product ) {
			self::remember_product( $product );
		}
		return $link;
	}

	/**
	 * Expose the variation title to the front-end variation form data.
	 *
	 * @param array       $data      Variation data.
	 * @param \WC_Product $product   Parent.
	 * @param \WC_Product $variation Variation.
	 * @return array
	 */
	public static function variation_display_name( $data, $product, $variation ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( $variation instanceof \WC_Product ) {
			$data['display_name'] = $variation->get_name();
		}
		return $data;
	}

	/**
	 * @param \WC_Product $product Product.
	 */
	private static function remember_product( $product ) {
		self::$products[ $product->get_id() ] = array(
			'name'  => $product->get_name(),
			'price' => wc_get_price_to_display( $product ),
		);
	}

	/**
	 * JS object literal for one retail item (optional quantity).
	 *
	 * @param int         $product_id Product ID.
	 * @param float       $price      Unit price.
	 * @param string      $name       Name.
	 * @param int|null    $quantity   Quantity, or null to omit.
	 * @return string
	 */
	private static function item_js( $product_id, $price, $name, $quantity = null ) {
		$js = sprintf(
			'{ id: "%1$s", price: %2$f, google_business_vertical: "retail", name: "%3$s"',
			esc_js( self::item_id( $product_id ) ),
			(float) $price,
			esc_js( $name )
		);
		if ( null !== $quantity ) {
			$js .= sprintf( ', quantity: %d', (int) $quantity );
		}
		return $js . ' }';
	}

	/**
	 * Category names joined with " & ", like Google for WooCommerce.
	 *
	 * @param \WC_Product $product Product.
	 * @return string
	 */
	public static function product_categories( $product ) {
		$term_id = $product->get_id();
		$terms   = get_the_terms( $term_id, 'product_cat' );
		if ( ( ! $terms || is_wp_error( $terms ) ) && $product->get_parent_id() ) {
			$terms = get_the_terms( $product->get_parent_id(), 'product_cat' );
		}
		if ( ! $terms || is_wp_error( $terms ) ) {
			return '';
		}
		return join( ' & ', wp_list_pluck( $terms, 'name' ) );
	}

	/**
	 * Attach or print an event snippet; buffer until the Ads config is out.
	 *
	 * @param string $js JavaScript.
	 */
	private static function add_event_script( $js ) {
		if ( self::$defer ) {
			self::$pending[] = function () use ( $js ) {
				self::add_event_script( $js );
			};
			return;
		}
		if ( wp_script_is( self::WCGA_SCRIPT_HANDLE, 'enqueued' ) && ! wp_script_is( self::WCGA_SCRIPT_HANDLE, 'done' ) && wp_add_inline_script( self::WCGA_SCRIPT_HANDLE, $js ) ) {
			return;
		}
		wp_print_inline_script_tag( $js );
	}

	/**
	 * Run buffered events after the config is printed.
	 */
	private static function flush_pending() {
		self::$defer = false;
		foreach ( self::$pending as $key => $event ) {
			$event();
			unset( self::$pending[ $key ] );
		}
	}

	/**
	 * Localize product data and enqueue the add_to_cart script.
	 */
	private static function localize_and_enqueue() {
		if ( ! wp_script_is( self::SCRIPT_HANDLE, 'registered' ) ) {
			self::register_script();
		}
		$should = is_page() || ( function_exists( 'is_woocommerce' ) && is_woocommerce() ) || ( function_exists( 'is_cart' ) && is_cart() ) || ( function_exists( 'is_checkout' ) && is_checkout() );
		if ( ! $should ) {
			return;
		}
		wp_localize_script(
			self::SCRIPT_HANDLE,
			'oliprfeAdsData',
			array(
				'currency_minor_unit' => function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2,
				'products'            => (object) self::$products,
				'item_id_prefix'      => 'gla_' === (string) Settings::get( 'ads_item_id_prefix' ) ? 'gla_' : '',
				'group'               => self::GROUP,
			)
		);
		wp_enqueue_script( self::SCRIPT_HANDLE );
	}
}
