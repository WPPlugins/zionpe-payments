<?php
/**
 * Pay with ZionPe on WooCommerce product and cart pages (1.26.0).
 *
 * The button sits under Add to cart (product page) and under Proceed to
 * checkout (cart page). It opens a panel on the store's own page for email,
 * delivery address, delivery method and order note. WooCommerce prices it
 * (shipping, tax, coupons), the order is created by WooCommerce's own
 * WC_Checkout::create_order(), and the shopper goes to ZionPe's sheet exactly
 * like the checkout button. Back from the sheet, the gateway's return path
 * verifies the payment and writes the billing address the bank checked.
 *
 * ZionPe vault: 02-Payments/PAY_WITH_ZIONPE_PRODUCT_PAGE_SCOPE.md.
 *
 * @package ZionPe_Payments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Zionpe_Pwz_Product {

	/** Order meta: which page the order was made on (product | cart | checkout). */
	const SOURCE_META = '_zionpe_page_source';

	/** Option: the one-time merchant prompt (shown | on | off) + record. */
	const PROMPT_OPTION = 'zionpe_pwz_product_prompt';

	/** Most order attempts from one browser session per hour. */
	const PLACE_LIMIT = 10;

	/** @var Zionpe_Pwz_Product|null */
	private static $instance = null;

	/** @return Zionpe_Pwz_Product */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Priority 4: above the express (Apple Pay / Google Pay) anchor at 5.
		add_action( 'woocommerce_after_add_to_cart_form', array( $this, 'render_product' ), 4 );
		// WooCommerce prints Proceed to checkout at 20.
		add_action( 'woocommerce_proceed_to_checkout', array( $this, 'render_cart' ), 25 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );

		foreach ( array( 'zionpe_pwz_quote', 'zionpe_pwz_place' ) as $action ) {
			add_action( 'wp_ajax_' . $action, array( $this, 'ajax_' . substr( $action, strlen( 'zionpe_pwz_' ) ) ) );
			add_action( 'wp_ajax_nopriv_' . $action, array( $this, 'ajax_' . substr( $action, strlen( 'zionpe_pwz_' ) ) ) );
		}

		// A product-page order must not empty the shopper's real cart on the
		// order-received page (WooCommerce 9.3+ has this filter).
		add_filter( 'woocommerce_should_clear_cart_after_payment', array( $this, 'keep_cart_for_page_orders' ) );
		// The classic checkout shortcode empties the cart on Order received with no
		// filter (WooCommerce 11.3.1 WC_Shortcode_Checkout::order_received): put the
		// shopper's own cart back right after, for a product-page order only.
		add_action( 'woocommerce_before_cart_emptied', array( $this, 'capture_cart_before_empty' ) );
		add_action( 'woocommerce_cart_emptied', array( $this, 'restore_cart_after_page_order' ), 99 );

		// The one-time merchant prompt (design §26.26 "Woo admin" row).
		add_action( 'admin_footer', array( $this, 'render_admin_prompt' ) );
		add_action( 'wp_ajax_zionpe_pwz_product_prompt', array( $this, 'ajax_prompt' ) );
	}

	// ─────────────────────────────────────────────────────────────────────
	// Who sees the button
	// ─────────────────────────────────────────────────────────────────────

	/** @return Zionpe_WC_Gateway|null */
	private function gateway() {
		if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways() ) {
			return null;
		}
		$gateways = WC()->payment_gateways()->payment_gateways();
		$gateway  = isset( $gateways['zionpe'] ) ? $gateways['zionpe'] : null;
		return ( $gateway instanceof Zionpe_WC_Gateway ) ? $gateway : null;
	}

	/** The merchant's product-page switch (on by default). */
	public static function setting_on() {
		return 'no' !== get_option( 'zionpe_pwz_product', 'yes' );
	}

	/**
	 * Store-wide rules: both switches, the gateway on, https,
	 * ZionPe says Pay with ZionPe is on, guests may check out (or the shopper
	 * is signed in), and ZionPe did not refuse an intent in this session.
	 *
	 * @return bool
	 */
	private function store_allows() {
		if ( ! self::setting_on() || ! Zionpe_WC_Gateway::pwz_setting_on() ) {
			return false;
		}
		$gateway = $this->gateway();
		// Sandbox stores too since 1.26.3 (ZionPe keeps sandbox cards apart).
		if ( ! $gateway || 'yes' !== $gateway->enabled ) {
			return false;
		}
		// Pay with ZionPe intents are signed with the Site Secret (1.26.2).
		if ( '' === trim( (string) $gateway->get_site_secret() ) ) {
			return false;
		}
		if ( 0 !== strpos( wc_get_checkout_url(), 'https://' ) ) {
			return false;
		}
		// We never create accounts here: a store that requires an account
		// shows the button to signed-in customers only.
		if ( ! is_user_logged_in() && WC()->checkout() && WC()->checkout()->is_registration_required() ) {
			return false;
		}
		if ( WC()->session ) {
			$refused_at = (int) WC()->session->get( 'zionpe_pwz_unavailable' );
			if ( $refused_at && ( time() - $refused_at ) < 30 * MINUTE_IN_SECONDS ) {
				return false;
			}
		}
		$status = Zionpe_WC_Gateway::pwz_remote_status( $gateway->get_site_key(), $gateway->get_api_url() );
		return 'on' === $status['status'];
	}

	/**
	 * Can this product be bought here? Simple and variable products that can
	 * be bought now, never subscriptions, grouped, external, bundles,
	 * composites or a zero price.
	 *
	 * @param WC_Product $product Product.
	 * @return bool
	 */
	private function product_allows( $product ) {
		if ( ! $product instanceof WC_Product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
			return false;
		}
		if ( ! $product->is_type( array( 'simple', 'variable' ) ) ) {
			return false;
		}
		if ( class_exists( 'WC_Subscriptions_Product' ) && WC_Subscriptions_Product::is_subscription( $product ) ) {
			return false;
		}
		if ( $product->is_type( 'simple' ) && (float) $product->get_price() <= 0 ) {
			return false;
		}
		return true;
	}

	/** Cart page: a cart WooCommerce would let through checkout, above zero, no subscription. */
	private function cart_allows() {
		if ( ! WC()->cart || WC()->cart->is_empty() || (float) WC()->cart->get_total( 'edit' ) <= 0 ) {
			return false;
		}
		if ( function_exists( 'wcs_cart_contains_subscription' ) && wcs_cart_contains_subscription() ) {
			return false;
		}
		if ( function_exists( 'wcs_cart_contains_renewal' ) && wcs_cart_contains_renewal() ) {
			return false;
		}
		return true;
	}

	// ─────────────────────────────────────────────────────────────────────
	// Button + assets
	// ─────────────────────────────────────────────────────────────────────

	public function render_product() {
		global $product;
		if ( ! is_product() || ! $this->product_allows( $product ) || ! $this->store_allows() ) {
			return;
		}
		$this->print_button( 'product', $product->get_id(), $product->is_type( 'variable' ) );
	}

	public function render_cart() {
		if ( ! is_cart() || ! $this->cart_allows() || ! $this->store_allows() ) {
			return;
		}
		$this->print_button( 'cart', 0, false );
	}

	/**
	 * @param string $context    product|cart.
	 * @param int    $product_id Product id (0 on the cart).
	 * @param bool   $variable   Variable product: hidden until a variation is chosen.
	 */
	private function print_button( $context, $product_id, $variable ) {
		echo '<div class="zionpe-pwzp" data-context="' . esc_attr( $context ) . '" data-product-id="' . esc_attr( (string) $product_id ) . '"'
			. ( $variable ? ' data-variable="1" hidden' : '' ) . '>'
			. '<button type="button" class="zionpe-pwzp-button" aria-label="' . esc_attr__( 'Pay with ZionPe', 'zionpe-payments' ) . '">'
			. Zionpe_WC_Gateway::pwz_mark_svg( 22 ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG
			. '<span>' . esc_html__( 'Pay with ZionPe', 'zionpe-payments' ) . '</span>'
			. '</button></div>';
	}

	/**
	 * The Cart block has no PHP hook under Proceed to checkout: there the
	 * button is an express payment method (registerExpressPaymentMethod, the
	 * Blocks way), shown in the cart's express area. Returned to the Blocks
	 * payment integration, which loads it before the Cart block renders.
	 *
	 * @return string|null Script handle, or null when not shown.
	 */
	public function cart_block_handle() {
		if ( ! function_exists( 'is_cart' ) || ! is_cart() || ! $this->cart_allows() || ! $this->store_allows() ) {
			return null;
		}
		$this->enqueue();
		$ver = defined( 'ZIONPE_PAYMENTS_VERSION' ) ? ZIONPE_PAYMENTS_VERSION : '1.26.0';
		wp_register_script( 'zionpe-pwz-cart-block', ZIONPE_PAYMENTS_PLUGIN_URL . 'assets/js/zionpe-pwz-cart-block.js', array( 'wc-blocks-registry', 'wp-element', 'zionpe-pwz-product' ), $ver, true );
		return 'zionpe-pwz-cart-block';
	}

	public function enqueue() {
		static $done = false;
		if ( $done || ! ( is_product() || is_cart() ) || ! $this->store_allows() ) {
			return;
		}
		$done = true;
		$ver = defined( 'ZIONPE_PAYMENTS_VERSION' ) ? ZIONPE_PAYMENTS_VERSION : '1.26.0';
		wp_enqueue_style( 'zionpe-pwz-product', ZIONPE_PAYMENTS_PLUGIN_URL . 'assets/css/zionpe-pwz-product.css', array(), $ver );
		wp_enqueue_script( 'zionpe-pwz-product', ZIONPE_PAYMENTS_PLUGIN_URL . 'assets/js/zionpe-pwz-product.js', array( 'jquery' ), $ver, true );
		wp_localize_script(
			'zionpe-pwz-product',
			'zionpePwzProduct',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( 'zionpe-pwz-product' ),
				'storeName' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				'mark'      => Zionpe_WC_Gateway::pwz_mark_svg( 22 ),
				'i18n'      => array(
					'title'        => __( 'Pay with ZionPe', 'zionpe-payments' ),
					'to'           => __( 'to', 'zionpe-payments' ),
					'email'        => __( 'Email', 'zionpe-payments' ),
					'address'      => __( 'Delivery address', 'zionpe-payments' ),
					'delivery'     => __( 'Delivery', 'zionpe-payments' ),
					'note'         => __( 'Order note', 'zionpe-payments' ),
					'notePh'       => __( 'Notes about your order, for example special notes for delivery.', 'zionpe-payments' ),
					'subtotal'     => __( 'Subtotal', 'zionpe-payments' ),
					'discount'     => __( 'Discount', 'zionpe-payments' ),
					'fees'         => __( 'Fees', 'zionpe-payments' ),
					'tax'          => __( 'Tax', 'zionpe-payments' ),
					'total'        => __( 'Total', 'zionpe-payments' ),
					'continue'     => __( 'Continue to Pay with ZionPe', 'zionpe-payments' ),
					'working'      => __( 'One moment…', 'zionpe-payments' ),
					'bank'         => __( 'Your bank approves every payment.', 'zionpe-payments' ),
					'close'        => __( 'Close', 'zionpe-payments' ),
					'noRates'      => __( 'There are no delivery options for this address. Please check the address.', 'zionpe-payments' ),
					'chooseOpts'   => __( 'Please choose product options first.', 'zionpe-payments' ),
					'failed'       => __( 'Something went wrong. Nothing was taken. Please try again or use Add to cart.', 'zionpe-payments' ),
					'select'       => __( 'Select an option…', 'zionpe-payments' ),
					'optional'     => __( '(optional)', 'zionpe-payments' ),
					'included'     => __( '(included)', 'zionpe-payments' ),
				),
			)
		);
	}

	// ─────────────────────────────────────────────────────────────────────
	// The one-product cart, with the shopper's real cart put back exactly
	// ─────────────────────────────────────────────────────────────────────

	/**
	 * Session keys WooCommerce's cart writes or clears
	 * (WC_Cart_Session::set_session / destroy_cart_session).
	 *
	 * @return string[]
	 */
	private static function cart_session_keys() {
		$keys = array(
			'cart', 'cart_totals', 'applied_coupons', 'coupon_discount_totals', 'coupon_discount_tax_totals',
			'removed_cart_contents', 'order_awaiting_payment', 'store_api_draft_order', 'shipping_method_counts',
			'previous_shipping_methods', 'chosen_shipping_methods', 'chosen_payment_method', 'refresh_totals',
		);
		for ( $i = 0; $i < 10; $i++ ) {
			$keys[] = 'shipping_for_package_' . $i;
		}
		$recovery = 'Automattic\\WooCommerce\\Internal\\Checkout\\PaymentRecovery';
		foreach ( array( 'ORDER_SENT_TO_GATEWAY', 'CART_SENT_TO_GATEWAY' ) as $const ) {
			if ( class_exists( $recovery ) && defined( $recovery . '::' . $const ) ) {
				$keys[] = constant( $recovery . '::' . $const );
			}
		}
		return $keys;
	}

	/**
	 * Run $callback against a cart holding ONLY this product, then put the
	 * shopper's cart, coupons, chosen delivery, pending order and (signed in)
	 * saved cart back exactly as they were, also on an exception.
	 *
	 * The product is added like WooCommerce's own Add to cart: the
	 * woocommerce_add_to_cart_validation filter first (add-on, min / max
	 * plugins), then add_to_cart() with the posted variation attributes, so
	 * add-on fields in the posted product form reach their plugins.
	 *
	 * @param int      $product_id   Product id.
	 * @param int      $variation_id Variation id (0 when none).
	 * @param int      $quantity     Quantity.
	 * @param array    $attributes   attribute_* => value from the product form.
	 * @param callable $callback     Runs while the one-product cart is in place.
	 * @return mixed
	 * @throws Exception When the product cannot be added.
	 */
	public static function with_product_cart( $product_id, $variation_id, $quantity, $attributes, $callback ) {
		$session  = WC()->session;
		$snapshot = array();
		foreach ( self::cart_session_keys() as $key ) {
			$snapshot[ $key ] = $session ? $session->get( $key ) : null;
		}
		$contents = WC()->cart->get_cart_contents();
		$removed  = WC()->cart->get_removed_cart_contents();
		$coupons  = WC()->cart->get_applied_coupons();

		$user_id   = get_current_user_id();
		$meta_key  = '_woocommerce_persistent_cart_' . get_current_blog_id();
		$had_meta  = $user_id && metadata_exists( 'user', $user_id, $meta_key );
		$saved_meta = $had_meta ? get_user_meta( $user_id, $meta_key, true ) : null;

		try {
			WC()->cart->empty_cart( false );
			// A product-page order never resumes the shopper's other pending order.
			if ( $session ) {
				$session->set( 'order_awaiting_payment', null );
			}
			wc_clear_notices();

			$product_id   = absint( $product_id );
			$variation_id = absint( $variation_id );
			$quantity     = max( 1, absint( $quantity ) );
			$attributes   = is_array( $attributes ) ? $attributes : array();

			/** This filter is documented in WooCommerce includes/class-wc-form-handler.php */
			$valid = apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, $quantity, $variation_id, $attributes );
			$added = $valid ? WC()->cart->add_to_cart( $product_id, $quantity, $variation_id, $attributes ) : false;
			if ( ! $added ) {
				$errors = wc_get_notices( 'error' );
				wc_clear_notices();
				$first = ! empty( $errors[0] ) ? ( is_array( $errors[0] ) ? $errors[0]['notice'] : $errors[0] ) : '';
				throw new Exception( '' !== $first ? wp_strip_all_tags( $first ) : __( 'This product cannot be bought right now.', 'zionpe-payments' ) );
			}
			WC()->cart->calculate_shipping();
			WC()->cart->calculate_totals();

			return call_user_func( $callback );
		} finally {
			WC()->cart->set_cart_contents( $contents );
			WC()->cart->set_removed_cart_contents( $removed );
			WC()->cart->set_applied_coupons( $coupons );
			WC()->cart->calculate_totals();
			if ( $session ) {
				foreach ( $snapshot as $key => $value ) {
					$session->set( $key, $value );
				}
			}
			if ( $user_id ) {
				if ( $had_meta ) {
					update_user_meta( $user_id, $meta_key, $saved_meta );
				} else {
					delete_user_meta( $user_id, $meta_key );
				}
			}
		}
	}

	/**
	 * Posted variation attributes (attribute_*) from the product form.
	 *
	 * @return array
	 */
	private static function posted_attributes() {
		$out = array();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked by the caller
		foreach ( $_POST as $key => $value ) {
			if ( 0 === strpos( (string) $key, 'attribute_' ) && is_scalar( $value ) ) {
				// add_to_cart() sanitises each value against the product's own attributes.
				$out[ sanitize_title( (string) $key ) ] = wp_unslash( (string) $value );
			}
		}
		// phpcs:enable
		return $out;
	}

	/**
	 * Run $callback on the right cart: the one-product cart for a product
	 * page, the shopper's own cart for the cart page.
	 *
	 * @param string   $context  product|cart.
	 * @param callable $callback Callback.
	 * @return mixed
	 * @throws Exception When the product cannot be added or the cart is empty.
	 */
	private function on_cart( $context, $callback ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked by the caller
		if ( 'product' === $context ) {
			$product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
			$product    = $product_id ? wc_get_product( $product_id ) : null;
			if ( ! $this->product_allows( $product ) ) {
				throw new Exception( __( 'This product cannot be bought with Pay with ZionPe.', 'zionpe-payments' ) );
			}
			return self::with_product_cart(
				$product_id,
				isset( $_POST['variation_id'] ) ? absint( $_POST['variation_id'] ) : 0,
				isset( $_POST['quantity'] ) ? absint( $_POST['quantity'] ) : 1,
				self::posted_attributes(),
				$callback
			);
		}
		// phpcs:enable
		if ( ! $this->cart_allows() ) {
			throw new Exception( __( 'Your cart is empty.', 'zionpe-payments' ) );
		}
		WC()->cart->calculate_shipping();
		WC()->cart->calculate_totals();
		return call_user_func( $callback );
	}

	// ─────────────────────────────────────────────────────────────────────
	// Address, fields, quote
	// ─────────────────────────────────────────────────────────────────────

	/**
	 * The panel's posted values, by WooCommerce checkout field name.
	 *
	 * @return array
	 */
	private static function posted_fields() {
		$names = array(
			'billing_email', 'billing_phone', 'shipping_first_name', 'shipping_last_name', 'shipping_company',
			'shipping_country', 'shipping_address_1', 'shipping_address_2', 'shipping_city', 'shipping_state',
			'shipping_postcode', 'order_comments',
		);
		$out = array();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked by the caller
		foreach ( $names as $name ) {
			$raw = isset( $_POST[ $name ] ) ? wp_unslash( $_POST[ $name ] ) : '';
			$out[ $name ] = 'order_comments' === $name ? sanitize_textarea_field( (string) $raw ) : wc_clean( (string) $raw );
		}
		// Extra shipping fields a store added through woocommerce_checkout_fields.
		foreach ( $_POST as $key => $value ) {
			if ( 0 === strpos( (string) $key, 'shipping_' ) && ! isset( $out[ $key ] ) && is_scalar( $value ) ) {
				$out[ sanitize_key( (string) $key ) ] = wc_clean( wp_unslash( (string) $value ) );
			}
		}
		// phpcs:enable
		$out['shipping_country'] = wc_strtoupper( $out['shipping_country'] );
		return $out;
	}

	/** The country to start with: the shopper's, else the store's default customer location. */
	private static function default_country() {
		$c = WC()->customer ? WC()->customer->get_shipping_country() : '';
		if ( ! $c ) {
			$location = wc_get_customer_default_location();
			$c        = isset( $location['country'] ) ? $location['country'] : '';
		}
		if ( ! $c ) {
			$c = WC()->countries->get_base_country();
		}
		return $c;
	}

	/**
	 * Put the panel's address on the WooCommerce customer (shipping, and
	 * billing the same until the payment gives the bank's billing address), so
	 * the cart's delivery rates and taxes are for it.
	 *
	 * @param array $f posted_fields().
	 */
	private static function apply_location( $f ) {
		if ( ! WC()->customer || '' === $f['shipping_country'] ) {
			return;
		}
		$c = WC()->customer;
		$c->set_shipping_location( $f['shipping_country'], $f['shipping_state'], $f['shipping_postcode'], $f['shipping_city'] );
		$c->set_billing_location( $f['shipping_country'], $f['shipping_state'], $f['shipping_postcode'], $f['shipping_city'] );
		if ( '' !== $f['shipping_address_1'] ) {
			$c->set_shipping_address_1( $f['shipping_address_1'] );
			$c->set_billing_address_1( $f['shipping_address_1'] );
		}
		if ( '' !== $f['shipping_address_2'] ) {
			$c->set_shipping_address_2( $f['shipping_address_2'] );
			$c->set_billing_address_2( $f['shipping_address_2'] );
		}
		$c->save();
	}

	/**
	 * The store's own shipping fields for the customer's current country, as
	 * checkout shows them (woocommerce_checkout_fields included).
	 *
	 * @return array
	 */
	private static function shipping_fields() {
		$checkout = WC()->checkout();
		$fields   = $checkout ? $checkout->get_checkout_fields( 'shipping' ) : array();
		return is_array( $fields ) ? $fields : array();
	}

	/** billing_email + billing_phone as checkout defines them. */
	private static function contact_fields() {
		$checkout = WC()->checkout();
		$billing  = $checkout ? $checkout->get_checkout_fields( 'billing' ) : array();
		$out      = array();
		foreach ( array( 'billing_email', 'billing_phone' ) as $k ) {
			if ( isset( $billing[ $k ] ) ) {
				$out[ $k ] = $billing[ $k ];
			}
		}
		return $out;
	}

	/**
	 * Shipping rates for the cart's packages, keyed by rate id, with the
	 * chosen one (the shopper's pick, else the first) stored like checkout.
	 *
	 * @param string $rate_id Rate the shopper picked.
	 * @return array
	 */
	private static function rates_and_choose( $rate_id ) {
		$rates = array();
		foreach ( WC()->shipping()->get_packages() as $package ) {
			foreach ( (array) $package['rates'] as $id => $rate ) {
				$rates[ $id ] = $rate;
			}
		}
		if ( WC()->cart->needs_shipping() ) {
			if ( $rate_id && isset( $rates[ $rate_id ] ) ) {
				WC()->session->set( 'chosen_shipping_methods', array( $rate_id ) );
			} elseif ( ! empty( $rates ) ) {
				$chosen = WC()->session->get( 'chosen_shipping_methods' );
				$first  = is_array( $chosen ) && ! empty( $chosen[0] ) && isset( $rates[ $chosen[0] ] ) ? $chosen[0] : key( $rates );
				WC()->session->set( 'chosen_shipping_methods', array( $first ) );
			}
			WC()->cart->calculate_totals();
		}
		return $rates;
	}

	/** A money amount as plain text in the store's format. */
	private static function money( $amount ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * What the panel shows: fields, states, rates, totals.
	 *
	 * @param array $f posted_fields().
	 * @return array
	 */
	private static function snapshot( $f ) {
		$rates  = self::rates_and_choose( isset( $_POST['rate_id'] ) ? wc_clean( wp_unslash( $_POST['rate_id'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$chosen = WC()->session->get( 'chosen_shipping_methods' );
		$chosen = is_array( $chosen ) && ! empty( $chosen[0] ) ? $chosen[0] : '';
		$cart   = WC()->cart;

		$rate_rows = array();
		foreach ( $rates as $id => $rate ) {
			$cost = (float) $rate->get_cost();
			if ( wc_prices_include_tax() || 'incl' === get_option( 'woocommerce_tax_display_cart' ) ) {
				$cost += (float) array_sum( (array) $rate->get_taxes() );
			}
			$rate_rows[] = array(
				'id'     => (string) $id,
				'label'  => wp_strip_all_tags( $rate->get_label() ),
				'amount' => self::money( $cost ),
				'chosen' => $id === $chosen,
			);
		}

		$fields = array();
		foreach ( array_merge( self::contact_fields(), self::shipping_fields() ) as $key => $field ) {
			$type = isset( $field['type'] ) ? $field['type'] : 'text';
			// One phone (billing_phone, under the email); shipping_phone gets the same.
			if ( 'hidden' === $type || ! empty( $field['hidden'] ) || 'shipping_phone' === $key ) {
				continue;
			}
			$fields[] = array(
				'key'          => $key,
				'label'        => isset( $field['label'] ) ? wp_strip_all_tags( $field['label'] ) : '',
				'required'     => ! empty( $field['required'] ),
				'type'         => $type,
				'placeholder'  => isset( $field['placeholder'] ) ? (string) $field['placeholder'] : '',
				'autocomplete' => isset( $field['autocomplete'] ) ? (string) $field['autocomplete'] : '',
				'priority'     => isset( $field['priority'] ) ? (int) $field['priority'] : 100,
				'options'      => isset( $field['options'] ) && is_array( $field['options'] ) ? $field['options'] : null,
			);
		}

		$country   = $f['shipping_country'] ? $f['shipping_country'] : self::default_country();
		$countries = WC()->countries->get_shipping_countries();
		$states    = WC()->countries->get_states( $country );

		$tax_lines = array();
		if ( wc_tax_enabled() ) {
			foreach ( $cart->get_tax_totals() as $tax ) {
				$tax_lines[] = array( 'label' => wp_strip_all_tags( $tax->label ), 'amount' => self::money( $tax->amount ) );
			}
		}

		return array(
			'needsShipping' => $cart->needs_shipping(),
			'shipsToCountry'=> isset( $countries[ $country ] ),
			'country'       => $country,
			'countries'     => $countries,
			'states'        => is_array( $states ) ? $states : array(),
			'fields'        => $fields,
			'rates'         => $rate_rows,
			'notesEnabled'  => (bool) apply_filters( 'woocommerce_enable_order_notes_field', 'yes' === get_option( 'woocommerce_enable_order_comments', 'yes' ) ),
			'terms'         => wc_terms_and_conditions_checkbox_enabled() ? wp_strip_all_tags( wc_replace_policy_page_link_placeholders( wc_get_terms_and_conditions_checkbox_text() ) ) : '',
			'totals'        => array(
				'subtotal' => self::money( $cart->get_subtotal() + ( 'incl' === get_option( 'woocommerce_tax_display_cart' ) ? $cart->get_subtotal_tax() : 0 ) ),
				'discount' => $cart->get_discount_total() > 0 ? '-' . self::money( $cart->get_discount_total() ) : '',
				'shipping' => $cart->needs_shipping() ? self::money( (float) $cart->get_shipping_total() + ( 'incl' === get_option( 'woocommerce_tax_display_cart' ) ? (float) $cart->get_shipping_tax() : 0 ) ) : '',
				'fees'     => (float) $cart->get_fee_total() > 0 ? self::money( $cart->get_fee_total() ) : '',
				'taxes'    => $tax_lines,
				'taxIncl'  => 'incl' === get_option( 'woocommerce_tax_display_cart' ),
				'total'    => self::money( $cart->get_total( 'edit' ) ),
				'totalRaw' => (float) $cart->get_total( 'edit' ),
			),
			'prefill'       => self::prefill(),
		);
	}

	/** A signed-in customer's own details, like checkout's prefill. */
	private static function prefill() {
		if ( ! is_user_logged_in() || ! WC()->customer ) {
			return array();
		}
		$c = WC()->customer;
		return array(
			'billing_email'       => $c->get_billing_email(),
			'billing_phone'       => $c->get_billing_phone(),
			'shipping_first_name' => $c->get_shipping_first_name() ? $c->get_shipping_first_name() : $c->get_billing_first_name(),
			'shipping_last_name'  => $c->get_shipping_last_name() ? $c->get_shipping_last_name() : $c->get_billing_last_name(),
			'shipping_company'    => $c->get_shipping_company(),
			'shipping_address_1'  => $c->get_shipping_address_1(),
			'shipping_address_2'  => $c->get_shipping_address_2(),
			'shipping_city'       => $c->get_shipping_city(),
			'shipping_state'      => $c->get_shipping_state(),
			'shipping_postcode'   => $c->get_shipping_postcode(),
		);
	}

	/** @return string product|cart */
	private static function context() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by the caller
		return isset( $_POST['context'] ) && 'cart' === $_POST['context'] ? 'cart' : 'product';
	}

	public function ajax_quote() {
		check_ajax_referer( 'zionpe-pwz-product', 'nonce' );
		if ( ! WC()->cart || ! $this->store_allows() ) {
			wp_send_json_error( array( 'message' => __( 'Pay with ZionPe is not available here.', 'zionpe-payments' ) ) );
		}
		$f = self::posted_fields();
		if ( '' === $f['shipping_country'] ) {
			$f['shipping_country'] = self::default_country();
		}
		self::apply_location( $f );
		try {
			$data = $this->on_cart(
				self::context(),
				function () use ( $f ) {
					return self::snapshot( $f );
				}
			);
			wp_send_json_success( $data );
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	// ─────────────────────────────────────────────────────────────────────
	// Validate + place the order
	// ─────────────────────────────────────────────────────────────────────

	/**
	 * Checkout's own rules for the fields the panel shows: required, email,
	 * phone, postcode (formatted), state (a name becomes its code), the
	 * country the store ships to (or sells to, with nothing to ship).
	 *
	 * @param array $f Posted fields, normalised in place.
	 * @return array field key => message
	 */
	private static function validate( &$f ) {
		$errors  = array();
		$fields  = array_merge( self::contact_fields(), self::shipping_fields() );
		$country = $f['shipping_country'];
		unset( $fields['shipping_phone'] );
		// Nothing to ship: only the country is asked (WooCommerce taxes by it).
		if ( ! WC()->cart->needs_shipping() ) {
			foreach ( array_keys( $fields ) as $k ) {
				if ( 0 === strpos( $k, 'shipping_' ) && 'shipping_country' !== $k ) {
					unset( $fields[ $k ] );
				}
			}
		}

		foreach ( $fields as $key => $field ) {
			if ( ! array_key_exists( $key, $f ) || ! empty( $field['hidden'] ) || ( isset( $field['type'] ) && 'hidden' === $field['type'] ) ) {
				continue;
			}
			$label  = isset( $field['label'] ) ? wp_strip_all_tags( $field['label'] ) : $key;
			$format = array_filter( isset( $field['validate'] ) ? (array) $field['validate'] : array() );
			$value  = $f[ $key ];

			if ( in_array( 'postcode', $format, true ) ) {
				$value = wc_format_postcode( $value, $country );
				if ( '' !== $value && ! WC_Validation::is_postcode( $value, $country ) ) {
					/* translators: %s: field name */
					$errors[ $key ] = sprintf( __( '%s is not a valid postcode / ZIP.', 'zionpe-payments' ), $label );
				}
			}
			if ( in_array( 'phone', $format, true ) && '' !== $value ) {
				$value = function_exists( 'wc_remove_non_displayable_chars' ) ? wc_remove_non_displayable_chars( $value ) : $value;
				if ( ! WC_Validation::is_phone( $value ) ) {
					/* translators: %s: field name */
					$errors[ $key ] = sprintf( __( '%s is not a valid phone number.', 'zionpe-payments' ), $label );
				}
			}
			if ( in_array( 'email', $format, true ) && '' !== $value ) {
				if ( ! is_email( $value ) ) {
					/* translators: %s: field name */
					$errors[ $key ] = sprintf( __( '%s is not a valid email address.', 'zionpe-payments' ), $label );
				}
				$value = sanitize_email( $value );
			}
			if ( in_array( 'state', $format, true ) && '' !== $value ) {
				$states = WC()->countries->get_states( $country );
				if ( is_array( $states ) && ! empty( $states ) ) {
					$by_name = array_change_key_case( array_flip( array_map( 'wc_strtoupper', $states ) ), CASE_UPPER );
					$upper   = wc_strtoupper( $value );
					if ( isset( $by_name[ $upper ] ) ) {
						$value = $by_name[ $upper ];
					} elseif ( isset( $states[ $upper ] ) ) {
						$value = $upper;
					} else {
						/* translators: %s: field name */
						$errors[ $key ] = sprintf( __( '%s is not valid.', 'zionpe-payments' ), $label );
					}
				}
			}
			if ( ! empty( $field['required'] ) && '' === $value && ! isset( $errors[ $key ] ) ) {
				/* translators: %s: field name */
				$errors[ $key ] = sprintf( __( '%s is a required field.', 'zionpe-payments' ), $label );
			}
			$f[ $key ] = $value;
		}

		// The email is always needed: ZionPe sends the code to it and only it can pay.
		if ( '' === $f['billing_email'] && ! isset( $errors['billing_email'] ) ) {
			$errors['billing_email'] = __( 'Email address is a required field.', 'zionpe-payments' );
		}

		$all_countries = WC()->countries->get_countries();
		if ( '' === $country || ! isset( $all_countries[ $country ] ) ) {
			$errors['shipping_country'] = __( 'Please choose a country.', 'zionpe-payments' );
		} elseif ( WC()->cart->needs_shipping() && ! array_key_exists( $country, WC()->countries->get_shipping_countries() ) ) {
			$errors['shipping_country'] = __( 'This store does not deliver to that country.', 'zionpe-payments' );
		} elseif ( ! array_key_exists( $country, WC()->countries->get_allowed_countries() ) ) {
			$errors['shipping_country'] = __( 'This store does not take orders from that country.', 'zionpe-payments' );
		}
		return $errors;
	}

	/**
	 * Create the order through WooCommerce checkout from the cart in place.
	 *
	 * @param array  $f       Validated fields.
	 * @param string $context product|cart.
	 * @return WC_Order
	 * @throws Exception On a checkout error.
	 */
	public static function create_checkout_order( $f, $context ) {
		$data = array(
			'payment_method' => 'zionpe',
			'billing_email'  => $f['billing_email'],
			'billing_phone'  => $f['billing_phone'],
			'order_comments' => isset( $f['order_comments'] ) ? $f['order_comments'] : '',
		);
		if ( '' !== $f['billing_phone'] && empty( $f['shipping_phone'] ) ) {
			$f['shipping_phone'] = $f['billing_phone'];
		}
		foreach ( $f as $key => $value ) {
			if ( 0 === strpos( $key, 'shipping_' ) ) {
				$data[ $key ] = $value;
				// Billing = delivery until the payment gives the bank's billing address.
				$billing_key = 'billing_' . substr( $key, strlen( 'shipping_' ) );
				if ( ! isset( $data[ $billing_key ] ) ) {
					$data[ $billing_key ] = $value;
				}
			}
		}
		if ( ! WC()->cart->needs_shipping() ) {
			foreach ( array_keys( $data ) as $key ) {
				if ( 0 === strpos( $key, 'shipping_' ) ) {
					unset( $data[ $key ] );
				}
			}
			// Billing name: the panel does not ask it without delivery; the
			// bank's billing address fills it after the payment.
			foreach ( array( 'billing_address_1', 'billing_address_2', 'billing_city', 'billing_state', 'billing_postcode', 'billing_company' ) as $key ) {
				if ( isset( $data[ $key ] ) && '' === $data[ $key ] ) {
					unset( $data[ $key ] );
				}
			}
		}

		$order_id = WC()->checkout()->create_order( $data );
		if ( is_wp_error( $order_id ) ) {
			throw new Exception( $order_id->get_error_message() );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			throw new Exception( __( 'The order could not be created. Please try again.', 'zionpe-payments' ) );
		}
		$gateway_title = __( 'Pay with ZionPe', 'zionpe-payments' );
		$order->set_payment_method_title( $gateway_title );
		$order->update_meta_data( self::SOURCE_META, $context );
		$order->add_order_note(
			'product' === $context
				? __( 'Order placed from the product page with Pay with ZionPe.', 'zionpe-payments' )
				: __( 'Order placed from the cart page with Pay with ZionPe.', 'zionpe-payments' )
		);
		$order->save();
		return $order;
	}

	public function ajax_place() {
		check_ajax_referer( 'zionpe-pwz-product', 'nonce' );
		if ( ! WC()->cart || ! $this->store_allows() ) {
			wp_send_json_error( array( 'message' => __( 'Pay with ZionPe is not available here.', 'zionpe-payments' ) ) );
		}
		// Same session, at most PLACE_LIMIT orders made an hour.
		$tries = WC()->session ? (array) WC()->session->get( 'zionpe_pwz_place_tries', array() ) : array();
		$tries = array_filter( $tries, function ( $t ) {
			return ( time() - (int) $t ) < HOUR_IN_SECONDS;
		} );
		if ( count( $tries ) >= self::PLACE_LIMIT ) {
			wp_send_json_error( array( 'message' => __( 'Too many tries. Please use Add to cart and checkout.', 'zionpe-payments' ) ) );
		}

		$context = self::context();
		$f       = self::posted_fields();
		self::apply_location( $f );
		// The shopper's own cart as WooCommerce keeps it in the session, so it can be
		// put back if their Order received page empties it (product page only).
		$own_cart = 'product' === $context && WC()->session ? array(
			'cart'                    => WC()->session->get( 'cart' ),
			'applied_coupons'         => WC()->session->get( 'applied_coupons' ),
			'chosen_shipping_methods' => WC()->session->get( 'chosen_shipping_methods' ),
		) : null;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above
		$terms_ok = ! empty( $_POST['terms'] );
		$gateway  = $this->gateway();

		try {
			$result = $this->on_cart(
				$context,
				function () use ( $f, $context, $terms_ok, $gateway, $own_cart ) {
					$snap   = self::snapshot( $f );
					$errors = self::validate( $f );
					if ( wc_terms_and_conditions_checkbox_enabled() && ! $terms_ok ) {
						$errors['terms'] = __( 'Please read and accept the terms and conditions to proceed with your order.', 'zionpe-payments' );
					}
					if ( WC()->cart->needs_shipping() && empty( $snap['rates'] ) && ! isset( $errors['shipping_country'] ) ) {
						$errors['rates'] = __( 'There are no delivery options for this address. Please check the address.', 'zionpe-payments' );
					}
					if ( ! WC()->cart->check_cart_items() ) {
						$notices = wc_get_notices( 'error' );
						wc_clear_notices();
						$first = ! empty( $notices[0] ) ? ( is_array( $notices[0] ) ? $notices[0]['notice'] : $notices[0] ) : __( 'Please check your cart.', 'zionpe-payments' );
						$errors['cart'] = wp_strip_all_tags( $first );
					}
					if ( ! empty( $errors ) ) {
						return array( 'errors' => $errors, 'quote' => $snap );
					}
					$order = self::create_checkout_order( $f, $context );
					// Only orders made count towards the limit, never a corrected typo.
					if ( WC()->session ) {
						$made   = (array) WC()->session->get( 'zionpe_pwz_place_tries', array() );
						$made[] = time();
						WC()->session->set( 'zionpe_pwz_place_tries', array_values( array_slice( $made, -self::PLACE_LIMIT ) ) );
					}
					// Never the session's order awaiting payment: if the shopper then pays at
					// checkout instead, WooCommerce must make a fresh order, not resume this
					// one while its ZionPe payment can still be completed (two payments on one
					// order). The cart still empties on this order's Order received page
					// (wc_clear_cart_after_payment matches its key); an unpaid one is
					// cancelled by WooCommerce's own cleanup.
					$back     = 'product' === $context ? get_permalink( $order->get_items() ? current( $order->get_items() )->get_product_id() : 0 ) : wc_get_cart_url();
					$redirect = $gateway->pwz_sheet_redirect( $order, $back ? $back : wc_get_cart_url() );
					if ( is_wp_error( $redirect ) ) {
						$order->update_status( 'cancelled', __( 'Pay with ZionPe could not start for this order. Nothing was taken.', 'zionpe-payments' ) );
						return array( 'message' => $redirect->get_error_message(), 'unavailable' => 'zionpe_pwz_unavailable' === $redirect->get_error_code() );
					}
					if ( $own_cart && ! empty( $own_cart['cart'] ) ) {
						$own_cart['order_id'] = $order->get_id();
						WC()->session->set( 'zionpe_pwz_keep_cart', $own_cart );
					}
					return array( 'redirect' => $redirect, 'orderId' => $order->get_id() );
				}
			);
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => wp_strip_all_tags( $e->getMessage() ) ) );
		}

		if ( ! empty( $result['redirect'] ) ) {
			wp_send_json_success( $result );
		}
		wp_send_json_error( $result );
	}

	/**
	 * Keep the shopper's cart on the order-received page of an order made on
	 * a product page: that order never held their cart.
	 *
	 * @param bool $clear Whether WooCommerce wants to clear the cart.
	 * @return bool
	 */
	public function keep_cart_for_page_orders( $clear ) {
		if ( ! $clear ) {
			return $clear;
		}
		global $wp;
		$order_id = ! empty( $wp->query_vars['order-received'] ) ? absint( $wp->query_vars['order-received'] ) : 0;
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		if ( $order && 'product' === $order->get_meta( self::SOURCE_META ) ) {
			return false;
		}
		return $clear;
	}

	/** The cart as it was just before WooCommerce emptied it on this request. */
	private $cart_before_empty = null;

	/** Is this request the Order received page of a product-page order? */
	private function on_page_order_received() {
		global $wp;
		$received = isset( $wp->query_vars['order-received'] ) ? absint( $wp->query_vars['order-received'] ) : 0;
		if ( ! $received ) {
			return 0;
		}
		$order = wc_get_order( $received );
		return ( $order && 'product' === $order->get_meta( self::SOURCE_META ) ) ? $received : 0;
	}

	/**
	 * WooCommerce 9.7+ says when it is about to empty the cart: keep what the
	 * shopper has right now, so a reload of the page never loses it and never
	 * brings back an older cart.
	 */
	public function capture_cart_before_empty() {
		if ( ! WC()->session || ! $this->on_page_order_received() ) {
			return;
		}
		$this->cart_before_empty = array(
			'cart'                    => WC()->session->get( 'cart' ),
			'applied_coupons'         => WC()->session->get( 'applied_coupons' ),
			'chosen_shipping_methods' => WC()->session->get( 'chosen_shipping_methods' ),
		);
	}

	/**
	 * After WooCommerce emptied the cart on the Order received page of a
	 * product-page order (the classic checkout shortcode does, with no filter),
	 * put back the shopper's own cart: the one just captured, or, on WooCommerce
	 * before 9.7, the one kept in the session when the order was placed.
	 */
	public function restore_cart_after_page_order() {
		static $busy = false;
		if ( $busy || ! WC()->session || ! WC()->cart ) {
			return;
		}
		$received = $this->on_page_order_received();
		if ( ! $received ) {
			return;
		}
		$cart = $this->cart_before_empty;
		$this->cart_before_empty = null;
		if ( null === $cart ) {
			$keep = WC()->session->get( 'zionpe_pwz_keep_cart' );
			if ( is_array( $keep ) && (int) ( $keep['order_id'] ?? 0 ) === $received ) {
				$cart = $keep;
			}
		}
		WC()->session->set( 'zionpe_pwz_keep_cart', null );
		if ( ! is_array( $cart ) || empty( $cart['cart'] ) ) {
			return;
		}
		$busy = true;
		WC()->session->set( 'cart', $cart['cart'] );
		WC()->session->set( 'applied_coupons', $cart['applied_coupons'] );
		WC()->session->set( 'chosen_shipping_methods', $cart['chosen_shipping_methods'] );
		WC()->cart->get_cart_from_session();
		WC()->cart->calculate_totals();
		if ( isset( WC()->cart->session ) && is_callable( array( WC()->cart->session, 'persistent_cart_update' ) ) ) {
			WC()->cart->session->persistent_cart_update();
		}
		$busy = false;
	}

	// ─────────────────────────────────────────────────────────────────────
	// One-time merchant prompt
	// ─────────────────────────────────────────────────────────────────────

	/** @return array { state: ''|shown|on|off, views: int, by: int, at: int } */
	private static function prompt_record() {
		$r = get_option( self::PROMPT_OPTION, array() );
		return is_array( $r ) ? array_merge( array( 'state' => '', 'views' => 0, 'by' => 0, 'at' => 0 ), $r ) : array( 'state' => '', 'views' => 0, 'by' => 0, 'at' => 0 );
	}

	/** The newest published, in-stock, simple product, for the preview. */
	private static function preview_product() {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return null;
		}
		$found = wc_get_products(
			array(
				'status'       => 'publish',
				'type'         => 'simple',
				'stock_status' => 'instock',
				'limit'        => 1,
				'orderby'      => 'date',
				'order'        => 'DESC',
			)
		);
		return ! empty( $found[0] ) ? $found[0] : null;
	}

	public function render_admin_prompt() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! function_exists( 'WC' ) ) {
			return;
		}
		$r = self::prompt_record();
		// Decided, or closed three times: the setting stays as it is.
		if ( in_array( $r['state'], array( 'on', 'off' ), true ) || (int) $r['views'] >= 3 ) {
			return;
		}
		$r['state'] = 'shown';
		$r['views'] = (int) $r['views'] + 1;
		update_option( self::PROMPT_OPTION, $r, false );

		$product = self::preview_product();
		$name    = $product ? $product->get_name() : __( 'Your product', 'zionpe-payments' );
		$price   = $product ? html_entity_decode( wp_strip_all_tags( wc_price( wc_get_price_to_display( $product ) ) ), ENT_QUOTES, 'UTF-8' ) : '';
		$image   = $product ? wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_thumbnail' ) : '';
		$nonce   = wp_create_nonce( 'zionpe-pwz-product-prompt' );
		?>
		<div id="zionpe-pwzp-prompt" class="zionpe-pwzp-prompt" role="dialog" aria-modal="true" aria-labelledby="zionpe-pwzp-prompt-title">
			<style>
				.zionpe-pwzp-prompt{position:fixed;inset:0;z-index:100000;background:rgba(0,0,0,.45);display:flex;align-items:center;justify-content:center;padding:16px}
				.zionpe-pwzp-prompt .m{background:#fff;border-radius:12px;box-shadow:0 20px 60px rgba(0,0,0,.25);display:grid;grid-template-columns:1fr 1fr;width:760px;max-width:100%;overflow:hidden;color:#1d2327}
				@media (max-width:760px){.zionpe-pwzp-prompt .m{grid-template-columns:1fr}}
				.zionpe-pwzp-prompt .l{background:#F9FAFB;padding:20px;border-right:1px solid #eee}
				.zionpe-pwzp-prompt .r{padding:22px;position:relative}
				.zionpe-pwzp-prompt .img{aspect-ratio:1;border-radius:8px;background:#E5E7EB center/cover no-repeat}
				.zionpe-pwzp-prompt .nm{font-weight:600;font-size:15px;margin-top:10px}
				.zionpe-pwzp-prompt .pr{font-weight:600;color:#50575e}
				.zionpe-pwzp-prompt .atc{height:40px;border-radius:6px;background:#9CA3AF;color:#fff;display:flex;align-items:center;justify-content:center;font-weight:600;margin-top:10px}
				.zionpe-pwzp-prompt .pwz{height:40px;border-radius:6px;background:#000;color:#fff;display:flex;align-items:center;justify-content:center;gap:10px;font-weight:600;margin-top:8px}
				.zionpe-pwzp-prompt .cap{font-size:11px;color:#6b7280;margin-top:8px;text-align:center}
				.zionpe-pwzp-prompt h2{font-size:18px;line-height:1.3;margin:0 0 6px}
				.zionpe-pwzp-prompt .sub{color:#50575e;font-size:13px;margin:0}
				.zionpe-pwzp-prompt ol{list-style:none;margin:14px 0 0;padding:0}
				.zionpe-pwzp-prompt li{display:flex;gap:10px;margin:0 0 12px;font-size:14px;line-height:1.45}
				.zionpe-pwzp-prompt li i{font-style:normal;width:22px;height:22px;border-radius:50%;background:#111827;color:#fff;font-size:12px;display:flex;align-items:center;justify-content:center;flex:none}
				.zionpe-pwzp-prompt .acts{display:flex;gap:10px;margin-top:16px;flex-wrap:wrap}
				.zionpe-pwzp-prompt .ink{height:44px;border-radius:999px;background:#111827;color:#fff;border:0;padding:0 20px;font-weight:600;font-size:14px;cursor:pointer}
				.zionpe-pwzp-prompt .out{height:44px;border-radius:999px;background:#fff;color:#111827;border:1px solid #d1d5db;padding:0 18px;font-weight:600;font-size:14px;cursor:pointer}
				.zionpe-pwzp-prompt .x{position:absolute;top:10px;right:12px;background:none;border:0;font-size:20px;line-height:1;color:#6b7280;cursor:pointer}
			</style>
			<div class="m">
				<div class="l">
					<div class="img" <?php echo $image ? 'style="background-image:url(' . esc_url( $image ) . ')"' : ''; ?>></div>
					<div class="nm"><?php echo esc_html( $name ); ?></div>
					<?php if ( $price ) : ?><div class="pr"><?php echo esc_html( $price ); ?></div><?php endif; ?>
					<div class="atc"><?php esc_html_e( 'Add to cart', 'zionpe-payments' ); ?></div>
					<div class="pwz"><?php echo Zionpe_WC_Gateway::pwz_mark_svg( 20 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG ?><span><?php esc_html_e( 'Pay with ZionPe', 'zionpe-payments' ); ?></span></div>
					<div class="cap"><?php echo esc_html( $product ? __( 'Your newest product, as customers will see it', 'zionpe-payments' ) : __( 'How your product pages will look', 'zionpe-payments' ) ); ?></div>
				</div>
				<div class="r">
					<button type="button" class="x" data-choice="close" aria-label="<?php esc_attr_e( 'Close', 'zionpe-payments' ); ?>">×</button>
					<h2 id="zionpe-pwzp-prompt-title"><?php esc_html_e( 'Pay with ZionPe is on for your product pages', 'zionpe-payments' ); ?></h2>
					<p class="sub"><?php esc_html_e( 'It is on now. Keep it?', 'zionpe-payments' ); ?></p>
					<ol>
						<li><i>1</i><span><?php esc_html_e( 'The customer taps Pay with ZionPe on the product.', 'zionpe-payments' ); ?></span></li>
						<li><i>2</i><span><?php esc_html_e( 'They enter email and delivery address here on your store. You see delivery and tax as at checkout.', 'zionpe-payments' ); ?></span></li>
						<li><i>3</i><span><?php esc_html_e( 'They pay with their saved card and their bank approves. The order lands in WooCommerce with every detail.', 'zionpe-payments' ); ?></span></li>
					</ol>
					<div class="acts">
						<button type="button" class="ink" data-choice="on"><?php esc_html_e( 'Turn on for product pages', 'zionpe-payments' ); ?></button>
						<button type="button" class="out" data-choice="off"><?php esc_html_e( 'Not now', 'zionpe-payments' ); ?></button>
					</div>
				</div>
			</div>
			<script>
			(function () {
				var box = document.getElementById('zionpe-pwzp-prompt');
				if (!box) return;
				function send(choice) {
					box.remove();
					if (choice === 'close') return;
					var body = new URLSearchParams();
					body.append('action', 'zionpe_pwz_product_prompt');
					body.append('nonce', <?php echo wp_json_encode( $nonce ); ?>);
					body.append('choice', choice);
					fetch(<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, { method: 'POST', credentials: 'same-origin', body: body });
				}
				box.addEventListener('click', function (e) {
					var b = e.target.closest('[data-choice]');
					if (b) send(b.getAttribute('data-choice'));
					else if (e.target === box) send('close');
				});
				document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && document.body.contains(box)) send('close'); });
			})();
			</script>
		</div>
		<?php
	}

	public function ajax_prompt() {
		check_ajax_referer( 'zionpe-pwz-product-prompt', 'nonce' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array(), 403 );
		}
		$choice = isset( $_POST['choice'] ) && 'off' === $_POST['choice'] ? 'off' : 'on';
		update_option( 'zionpe_pwz_product', 'on' === $choice ? 'yes' : 'no' );
		$r          = self::prompt_record();
		$r['state'] = $choice;
		$r['by']    = get_current_user_id();
		$r['at']    = time();
		update_option( self::PROMPT_OPTION, $r, false );
		wp_send_json_success( array( 'state' => $choice ) );
	}
}
