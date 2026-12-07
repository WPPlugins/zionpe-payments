<?php
/**
 * Express Checkout — Apple Pay / Google Pay buttons on cart and checkout.
 *
 * The Payment Element can only offer a wallet once the shopper has already
 * filled the checkout form, which is the opposite of why wallets exist. Stripe's
 * Express Checkout Element puts the button first: the shopper taps it, the
 * wallet supplies name, email and shipping address, and the order is created
 * from that.
 *
 * Money safety: the wallet sheet is never trusted for totals. Every quote the
 * sheet displays is computed here from the real WooCommerce cart (shipping
 * rates, taxes, coupons included), and the PaymentIntent is created for the
 * order total WooCommerce calculated — not for anything the browser sent.
 *
 * Off by default. A merchant switches it on in ZionPe → Express Checkout once
 * they have tested it on their own store.
 *
 * @package ZionPe_Payments
 * @since 1.19.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Zionpe_Express_Checkout {

    /**
     * @var Zionpe_Express_Checkout|null
     */
    private static $instance = null;

    /**
     * @return Zionpe_Express_Checkout
     */
    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );

        // Buttons: product page (buy this one thing now), cart, and checkout.
           add_action( 'woocommerce_after_add_to_cart_form', array( $this, 'render_container' ), 5 );
        add_action( 'woocommerce_proceed_to_checkout', array( $this, 'render_container' ), 5 );
        add_action( 'woocommerce_before_checkout_form', array( $this, 'render_container' ), 5 );

        // wc-ajax keeps the cart session intact for logged-out shoppers.
        add_action( 'wc_ajax_zionpe_express_init', array( $this, 'ajax_init' ) );
        add_action( 'wc_ajax_nopriv_zionpe_express_init', array( $this, 'ajax_init' ) );
        add_action( 'wc_ajax_zionpe_express_shipping', array( $this, 'ajax_shipping' ) );
        add_action( 'wc_ajax_nopriv_zionpe_express_shipping', array( $this, 'ajax_shipping' ) );
        add_action( 'wc_ajax_zionpe_express_create_order', array( $this, 'ajax_create_order' ) );
        add_action( 'wc_ajax_nopriv_zionpe_express_create_order', array( $this, 'ajax_create_order' ) );
        add_action( 'wc_ajax_zionpe_express_complete', array( $this, 'ajax_complete' ) );
        add_action( 'wc_ajax_nopriv_zionpe_express_complete', array( $this, 'ajax_complete' ) );
        add_action( 'wc_ajax_zionpe_express_abandon', array( $this, 'ajax_abandon' ) );
        add_action( 'wc_ajax_nopriv_zionpe_express_abandon', array( $this, 'ajax_abandon' ) );
    }

    /**
     * The main ZionPe gateway, or null when it is not usable.
     *
     * @return Zionpe_WC_Gateway|null
     */
    private function gateway() {
        if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways ) {
            return null;
        }
        $gateways = WC()->payment_gateways->payment_gateways();
        return isset( $gateways['zionpe'] ) ? $gateways['zionpe'] : null;
    }

    /**
     * Is express checkout switched on, with at least one wallet enabled?
     *
     * @return bool
     */
    public function is_enabled( $context = '' ) {
        $gateway = $this->gateway();
        if ( ! $gateway || ! $gateway->is_available() ) {
            return false;
        }
        if ( ! $gateway->is_wallet_enabled( 'apple_pay' ) && ! $gateway->is_wallet_enabled( 'google_pay' ) ) {
            return false;
        }

        // The single "Express buttons" switch became one per surface. A store
        // that had it on keeps cart + checkout; the product page is new, so it
        // starts off and the merchant opts in.
        $legacy = 'yes' === $gateway->get_option( 'express_checkout', 'no' );
        $per_page = array(
            'product'  => 'yes' === $gateway->get_option( 'express_on_product', 'no' ),
            'cart'     => 'yes' === $gateway->get_option( 'express_on_cart', $legacy ? 'yes' : 'no' ),
            'checkout' => 'yes' === $gateway->get_option( 'express_on_checkout', $legacy ? 'yes' : 'no' ),
        );

        if ( '' === $context ) {
            $context = $this->current_context();
        }
        if ( ! $context || ! isset( $per_page[ $context ] ) ) {
            return false;
        }
        return $per_page[ $context ];
    }

    /**
     * Which surface are we on?
     *
     * @return string product|cart|checkout|''
     */
    private function current_context() {
        if ( ! function_exists( 'is_cart' ) || is_order_received_page() ) {
            return '';
        }
        if ( is_cart() ) {
            return 'cart';
        }
        if ( is_checkout() ) {
            return 'checkout';
        }
        if ( is_product() ) {
            return 'product';
        }
        return '';
    }

    /**
     * Where the buttons may appear.
     *
     * @return bool
     */
    private function on_supported_page() {
        return '' !== $this->current_context();
    }

    /**
     * Run a callback against a cart that contains ONLY this product, then put
     * the shopper's real cart back exactly as it was.
     *
     * Buying one item from a product page must not disturb whatever they were
     * already shopping for — and the totals still have to come from
     * WooCommerce (shipping, tax, coupons), never from the browser.
     *
     * @param int      $product_id   Product id.
     * @param int      $variation_id Variation id (0 when none).
     * @param int      $quantity     Quantity.
     * @param callable $callback     Runs while the sandbox cart is in place.
     * @return mixed
     */
    private function with_product_cart( $product_id, $variation_id, $quantity, $callback ) {
        $original         = WC()->cart->get_cart_contents();
        $original_coupons = WC()->cart->get_applied_coupons();
        $original_totals  = WC()->session ? WC()->session->get( 'cart_totals' ) : null;

        try {
            WC()->cart->empty_cart( false );
            $added = WC()->cart->add_to_cart(
                $product_id,
                max( 1, (int) $quantity ),
                $variation_id ? (int) $variation_id : 0
            );
            if ( ! $added ) {
                throw new Exception( __( 'This product cannot be bought right now.', 'zionpe-payments' ) );
            }
            WC()->cart->calculate_shipping();
            WC()->cart->calculate_totals();

            return call_user_func( $callback );
        } finally {
            // Always restore, including on an exception — a shopper losing
            // their cart (or their coupons) because a wallet sheet failed is
            // unacceptable. empty_cart() drops coupons as well as items, so
            // both go back.
            WC()->cart->set_cart_contents( $original );
            WC()->cart->set_applied_coupons( $original_coupons );
            if ( null !== $original_totals && WC()->session ) {
                WC()->session->set( 'cart_totals', $original_totals );
            }
            WC()->cart->calculate_totals();
        }
    }

    /**
     * Product context from the request, or null for a normal cart checkout.
     *
     * @return array|null
     */
    private function product_context() {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked by the caller
        $product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
        if ( ! $product_id ) {
            return null;
        }
        return array(
            'product_id'   => $product_id,
            'variation_id' => isset( $_POST['variation_id'] ) ? absint( $_POST['variation_id'] ) : 0,
            'quantity'     => isset( $_POST['quantity'] ) ? max( 1, absint( $_POST['quantity'] ) ) : 1,
        );
        // phpcs:enable
    }

    public function render_container() {
        if ( ! $this->is_enabled() || ! $this->on_supported_page() ) {
            return;
        }

        // On a product page the button belongs right under Add to cart, inside
        // the product form — so we drop an anchor the script mounts into.
        if ( is_product() && ! is_cart() && ! is_checkout() ) {
            echo '<div class="zionpe-express-anchor" style="flex-basis:100%;width:100%;margin-top:12px;"></div>';
            return;
        }

        echo '<div class="zionpe-express-wrap">'
            . '<p class="zionpe-express-label">' . esc_html__( 'Express checkout', 'zionpe-payments' ) . '</p>'
            . '<div id="zionpe-express-checkout"></div>'
            . '<div id="zionpe-express-error" role="alert"></div>'
            . '<div class="zionpe-express-or"><span>' . esc_html__( 'OR', 'zionpe-payments' ) . '</span></div>'
            . '</div>';
    }

    public function enqueue() {
        if ( ! $this->is_enabled() || ! $this->on_supported_page() ) {
            return;
        }
        $gateway = $this->gateway();

        wp_register_style( 'zionpe-express-style', false, array(), ZIONPE_PAYMENTS_VERSION );
        wp_enqueue_style( 'zionpe-express-style' );
        wp_enqueue_script( 'zionpe-stripe-js', 'https://js.stripe.com/v3/', array(), '3.0', true );
        wp_enqueue_script(
            'zionpe-express-checkout',
            ZIONPE_PAYMENTS_PLUGIN_URL . 'assets/js/zionpe-express-checkout.js',
            array( 'jquery', 'zionpe-stripe-js' ),
            ZIONPE_PAYMENTS_VERSION,
            true
        );

        wp_add_inline_style(
            'zionpe-express-style',
            '.zionpe-express-wrap{max-width:560px;margin:0 auto 22px}'
            . '.zionpe-express-label{margin:0 0 8px;font-size:13px;font-weight:600;text-align:center;opacity:.75}'
            . '#zionpe-express-checkout{min-height:48px}'
            . '#zionpe-express-error{color:#dc3545;font-size:14px;margin-top:8px;text-align:center}'
            . '.zionpe-express-or{display:flex;align-items:center;gap:12px;margin:18px 0 0;opacity:.6;font-size:12px}'
            . '.zionpe-express-or:before,.zionpe-express-or:after{content:"";flex:1;height:1px;background:currentColor;opacity:.25}'
            // Width is the merchant's choice, so the button can match their
            // theme instead of stretching across whatever container it lands in.
            . '.zionpe-express-w-full{max-width:none}'
            . '.zionpe-express-w-auto{max-width:320px;margin-left:0;margin-right:auto}'
            . '.zionpe-express-w-center{max-width:320px;margin-left:auto;margin-right:auto}'
            // On a product page the button is its own row under Add to cart.
            . '.zionpe-express-wrap.is-product{clear:both;margin:14px 0 0}'
            . '.zionpe-express-wrap.is-product.zionpe-express-w-full{max-width:420px}'
        );

        wp_localize_script(
            'zionpe-express-checkout',
            'zionpe_express_params',
            array(
                'ajax_url'     => WC_AJAX::get_endpoint( '%%endpoint%%' ),
                'nonce'        => wp_create_nonce( 'zionpe-express' ),
                'api_base_url' => rtrim( $gateway->get_option( 'api_base_url', get_option( 'zionpe_api_base_url', 'https://zionpe.com/api' ) ), '/' ),
                'site_key'     => $gateway->get_option( 'site_key', get_option( 'zionpe_api_key', '' ) ),
                'currency'     => get_woocommerce_currency(),
                'country'      => WC()->countries ? WC()->countries->get_base_country() : 'GB',
                'wallets'      => array(
                    'applePay'  => $gateway->is_wallet_enabled( 'apple_pay' ) ? 'auto' : 'never',
                    'googlePay' => $gateway->is_wallet_enabled( 'google_pay' ) ? 'auto' : 'never',
                ),
                'button'       => array(
                    'theme'  => $gateway->get_option( 'express_button_theme', 'black' ),
                    'height' => (int) $gateway->get_option( 'express_button_height', '48' ),
                    'width'  => $gateway->get_option( 'express_button_width', 'full' ),
                ),
                'is_checkout'  => is_checkout() ? 'yes' : 'no',
                'is_product'   => is_product() ? 'yes' : 'no',
                'product_id'   => is_product() ? get_the_ID() : 0,
                'i18n'         => array(
                    'express' => __( 'Express checkout', 'zionpe-payments' ),
                    'or'      => __( 'OR', 'zionpe-payments' ),
                ),
            )
        );
    }

    /**
     * Cart snapshot for the wallet sheet: line items, whether shipping is
     * needed, and the total as WooCommerce currently calculates it.
     */
    public function ajax_init() {
        check_ajax_referer( 'zionpe-express', 'nonce' );
        if ( ! WC()->cart ) {
            wp_send_json_error( array( 'message' => __( 'Cart unavailable.', 'zionpe-payments' ) ) );
        }

        $product = $this->product_context();
        if ( $product ) {
            $self = $this;
            try {
                $snapshot = $this->with_product_cart(
                    $product['product_id'],
                    $product['variation_id'],
                    $product['quantity'],
                    function () use ( $self ) {
                        return $self->cart_snapshot();
                    }
                );
                wp_send_json_success( $snapshot );
            } catch ( Exception $e ) {
                wp_send_json_error( array( 'message' => $e->getMessage() ) );
            }
        }

        if ( WC()->cart->is_empty() ) {
            wp_send_json_error( array( 'message' => __( 'Your cart is empty.', 'zionpe-payments' ) ) );
        }
        WC()->cart->calculate_totals();
        wp_send_json_success( $this->cart_snapshot() );
    }

    /**
     * The shopper picked an address in the wallet sheet: quote real shipping
     * rates for it and re-total the cart.
     */
    public function ajax_shipping() {
        check_ajax_referer( 'zionpe-express', 'nonce' );
        if ( ! WC()->cart ) {
            wp_send_json_error( array( 'message' => __( 'Cart unavailable.', 'zionpe-payments' ) ) );
        }

        $country  = isset( $_POST['country'] ) ? wc_strtoupper( sanitize_text_field( wp_unslash( $_POST['country'] ) ) ) : '';
        $state    = isset( $_POST['state'] ) ? sanitize_text_field( wp_unslash( $_POST['state'] ) ) : '';
        $postcode = isset( $_POST['postcode'] ) ? sanitize_text_field( wp_unslash( $_POST['postcode'] ) ) : '';
        $city     = isset( $_POST['city'] ) ? sanitize_text_field( wp_unslash( $_POST['city'] ) ) : '';
        $rate_id  = isset( $_POST['rate_id'] ) ? sanitize_text_field( wp_unslash( $_POST['rate_id'] ) ) : '';

        // The wallet's address first, for the product page too (1.25.1): the
        // product page used to quote before this ran, so its rates were for
        // the shopper's previous address.
        if ( $country ) {
            $this->set_customer_location( $country, $state, $postcode, $city );
        }

        $product = $this->product_context();
        if ( $product ) {
            $self = $this;
            try {
                $snapshot = $this->with_product_cart(
                    $product['product_id'],
                    $product['variation_id'],
                    $product['quantity'],
                    function () use ( $self, $rate_id ) {
                        return $self->quote_shipping_for_current_cart( $rate_id );
                    }
                );
                wp_send_json_success( $snapshot );
            } catch ( Exception $e ) {
                wp_send_json_error( array( 'message' => $e->getMessage() ) );
            }
        }

        if ( WC()->cart->is_empty() ) {
            wp_send_json_error( array( 'message' => __( 'Your cart is empty.', 'zionpe-payments' ) ) );
        }

        wp_send_json_success( $this->quote_shipping_for_current_cart( $rate_id ) );
    }

    /**
     * Put the wallet's place on the WooCommerce customer, so the cart's
     * shipping rates and taxes are for that address.
     */
    private function set_customer_location( $country, $state, $postcode, $city ) {
        if ( ! WC()->customer ) {
            return;
        }
        WC()->customer->set_shipping_location( $country, $state, $postcode, $city );
        WC()->customer->set_billing_location( $country, $state, $postcode, $city );
        WC()->customer->save();
    }

    /**
     * Write an address on the order through its own setters (HPOS-safe; the
     * legacy set_address() writes post meta directly).
     *
     * @param WC_Order $order   Order.
     * @param array    $address Keys like first_name, address_1, email, phone.
     * @param string   $type    billing|shipping.
     */
    private function set_order_address( $order, $address, $type ) {
        if ( ! is_array( $address ) ) {
            return;
        }
        foreach ( $address as $key => $value ) {
            $setter = 'set_' . $type . '_' . $key;
            if ( '' !== (string) $value && is_callable( array( $order, $setter ) ) ) {
                $order->{$setter}( $value );
            }
        }
    }

    /**
     * Re-quote the cart as it stands and return the wallet-sheet snapshot.
     *
     * @param string $rate_id Shipping rate the shopper picked, if any.
     * @return array
     */
    public function quote_shipping_for_current_cart( $rate_id = '' ) {
        WC()->cart->calculate_shipping();
        WC()->cart->calculate_totals();

        $rates = $this->available_shipping_rates();

        // Honour the rate the shopper chose in the sheet; otherwise keep the
        // first so the displayed total is never lower than what we charge.
        if ( $rate_id && isset( $rates[ $rate_id ] ) ) {
            WC()->session->set( 'chosen_shipping_methods', array( $rate_id ) );
        } elseif ( ! empty( $rates ) ) {
            $ids = array_keys( $rates );
            WC()->session->set( 'chosen_shipping_methods', array( $ids[0] ) );
        }

        WC()->cart->calculate_totals();

        $snapshot                  = $this->cart_snapshot();
        $snapshot['shippingRates'] = array_values( $rates );
        $snapshot['needsShipping'] = WC()->cart->needs_shipping();
        return $snapshot;
    }

    /**
     * Create the WooCommerce order from the cart plus the wallet's details.
     * Returns the order id/key and the authoritative total to charge.
     */
    public function ajax_create_order() {
        check_ajax_referer( 'zionpe-express', 'nonce' );
        if ( ! WC()->cart ) {
            wp_send_json_error( array( 'message' => __( 'Cart unavailable.', 'zionpe-payments' ) ) );
        }
        // Buying from a product page legitimately starts with an EMPTY cart —
        // the empty-cart guard here is what made "Your cart is empty" the
        // answer to every product-page wallet payment.
        if ( ! $this->product_context() && WC()->cart->is_empty() ) {
            wp_send_json_error( array( 'message' => __( 'Your cart is empty.', 'zionpe-payments' ) ) );
        }

        $payer = isset( $_POST['payer'] ) ? wp_unslash( $_POST['payer'] ) : array();
        if ( is_string( $payer ) ) {
            $payer = json_decode( $payer, true );
        }
        if ( ! is_array( $payer ) ) {
            $payer = array();
        }

        $get = function ( $key, $default = '' ) use ( $payer ) {
            return isset( $payer[ $key ] ) ? sanitize_text_field( (string) $payer[ $key ] ) : $default;
        };

        $email = sanitize_email( $get( 'email' ) );
        if ( ! $email ) {
            wp_send_json_error( array( 'message' => __( 'Your wallet did not share an email address.', 'zionpe-payments' ) ) );
        }

        $rate_id = isset( $_POST['rate_id'] ) ? sanitize_text_field( wp_unslash( $_POST['rate_id'] ) ) : '';
        if ( $rate_id ) {
            WC()->session->set( 'chosen_shipping_methods', array( $rate_id ) );
        }

        // The wallet's details, built BEFORE the product branch (1.25.1): the
        // product page used to read $address before it existed, so its orders
        // had no address and no email, and tax was worked out for no place.
        $address = array(
            'first_name' => $get( 'first_name' ),
            'last_name'  => $get( 'last_name' ),
            'email'      => $email,
            'phone'      => $get( 'phone' ),
            'address_1'  => $get( 'address_1' ),
            'address_2'  => $get( 'address_2' ),
            'city'       => $get( 'city' ),
            'state'      => $get( 'state' ),
            'postcode'   => $get( 'postcode' ),
            'country'    => wc_strtoupper( $get( 'country' ) ),
        );
        if ( $address['country'] ) {
            // Shipping and tax for the cart are worked out from the customer's location.
            $this->set_customer_location( $address['country'], $address['state'], $address['postcode'], $address['city'] );
        }

        // Buying straight from a product page: price and build the order from a
        // cart holding only that product, then hand the shopper's real cart back.
        $product = $this->product_context();
        if ( $product ) {
            $self = $this;
            try {
                $result = $this->with_product_cart(
                    $product['product_id'],
                    $product['variation_id'],
                    $product['quantity'],
                    function () use ( $self, $address, $rate_id ) {
                        return $self->build_order_from_current_cart( $address, $rate_id );
                    }
                );
                wp_send_json_success( $result );
            } catch ( Exception $e ) {
                wp_send_json_error( array( 'message' => $e->getMessage() ) );
            }
        }

        if ( WC()->cart->is_empty() ) {
            wp_send_json_error( array( 'message' => __( 'Your cart is empty.', 'zionpe-payments' ) ) );
        }

        WC()->cart->calculate_shipping();
        WC()->cart->calculate_totals();

        try {
            wp_send_json_success( $this->build_order_from_current_cart( $address, $rate_id ) );
        } catch ( Exception $e ) {
            wp_send_json_error( array( 'message' => $e->getMessage() ) );
        }
    }

    /**
     * Create the WooCommerce order from whatever the cart holds right now.
     * WooCommerce prices it; the returned total is the only amount the browser
     * is allowed to charge.
     *
     * @param array  $address Billing/shipping address from the wallet.
     * @param string $rate_id Chosen shipping rate id.
     * @return array
     */
    public function build_order_from_current_cart( $address, $rate_id = '' ) {
        if ( $rate_id ) {
            WC()->session->set( 'chosen_shipping_methods', array( $rate_id ) );
        }
        WC()->cart->calculate_shipping();
        WC()->cart->calculate_totals();

        $order = wc_create_order( array( 'customer_id' => get_current_user_id() ) );

        foreach ( WC()->cart->get_cart() as $cart_item ) {
            $order->add_product(
                $cart_item['data'],
                $cart_item['quantity'],
                array(
                    'subtotal' => $cart_item['line_subtotal'],
                    'total'    => $cart_item['line_total'],
                )
            );
        }

        $this->set_order_address( $order, $address, 'billing' );
        $this->set_order_address( $order, $address, 'shipping' );
        $order->set_payment_method( 'zionpe' );
        $order->set_payment_method_title( __( 'ZionPe (Apple Pay / Google Pay)', 'zionpe-payments' ) );

        if ( WC()->cart->needs_shipping() ) {
            $packages = WC()->shipping()->get_packages();
            $chosen   = WC()->session->get( 'chosen_shipping_methods', array() );
            foreach ( $packages as $index => $package ) {
                $chosen_id = isset( $chosen[ $index ] ) ? $chosen[ $index ] : '';
                if ( $chosen_id && isset( $package['rates'][ $chosen_id ] ) ) {
                    $item = new WC_Order_Item_Shipping();
                    $item->set_shipping_rate( $package['rates'][ $chosen_id ] );
                    $order->add_item( $item );
                }
            }
        }
        foreach ( WC()->cart->get_coupons() as $code => $coupon ) {
            $order->apply_coupon( $code );
        }
        foreach ( WC()->cart->get_fees() as $fee ) {
            $item = new WC_Order_Item_Fee();
            $item->set_name( $fee->name );
            $item->set_amount( $fee->amount );
            $item->set_total( $fee->total );
            $item->set_tax_class( $fee->tax_class );
            $order->add_item( $item );
        }

        $order->calculate_taxes();
        $order->calculate_totals( false );
        $order->update_meta_data( '_zionpe_express_checkout', 'yes' );
        $this->apply_order_attribution( $order );
        $order->set_created_via( 'zionpe_express' );
        $order->save();

        // WooCommerce clears the cart on the order-received page only for the
        // order it knows is awaiting payment.
        if ( WC()->session ) {
            WC()->session->set( 'order_awaiting_payment', $order->get_id() );
        }

        return array(
            'orderId'   => $order->get_id(),
            'orderKey'  => $order->get_order_key(),
            'total'     => (float) $order->get_total(),
            'currency'  => $order->get_currency(),
            'returnUrl' => $order->get_checkout_order_received_url(),
        );
    }

    /**
     * The wallet has paid: verify it with ZionPe and mark the order paid, now,
     * rather than hoping the shopper reaches the order-received page.
     */
    public function ajax_complete() {
        check_ajax_referer( 'zionpe-express', 'nonce' );

        $order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
        $key      = isset( $_POST['order_key'] ) ? sanitize_text_field( wp_unslash( $_POST['order_key'] ) ) : '';
        $intent   = isset( $_POST['payment_intent'] ) ? sanitize_text_field( wp_unslash( $_POST['payment_intent'] ) ) : '';

        $order = $order_id ? wc_get_order( $order_id ) : null;
        // The order key proves the caller owns this order — express orders are
        // created for guests, so there is no session to trust.
        if ( ! $order || ! $key || ! hash_equals( $order->get_order_key(), $key ) ) {
            wp_send_json_error( array( 'message' => __( 'Order not found.', 'zionpe-payments' ) ) );
        }

        $gateway = $this->gateway();
        if ( ! $gateway || ! method_exists( $gateway, 'complete_express_order' ) ) {
            wp_send_json_error( array( 'message' => __( 'Gateway unavailable.', 'zionpe-payments' ) ) );
        }

        $result = $gateway->complete_express_order( $order, $intent );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array( 'message' => $result->get_error_message() ) );
        }

        if ( WC()->cart ) {
            WC()->cart->empty_cart();
        }

        wp_send_json_success( array( 'redirect' => $order->get_checkout_order_received_url() ) );
    }

    /**
     * The wallet did not pay after all: release the order we created for it.
     *
     * Express creates the order BEFORE charging (that is how WooCommerce prices
     * it), so an abandoned or declined wallet used to leave a pending order
     * behind — inflating "pending payments" and looking like lost money.
     */
    public function ajax_abandon() {
        check_ajax_referer( 'zionpe-express', 'nonce' );

        $order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
        $key      = isset( $_POST['order_key'] ) ? sanitize_text_field( wp_unslash( $_POST['order_key'] ) ) : '';
        $order    = $order_id ? wc_get_order( $order_id ) : null;

        if ( ! $order || ! $key || ! hash_equals( $order->get_order_key(), $key ) ) {
            wp_send_json_error( array( 'message' => __( 'Order not found.', 'zionpe-payments' ) ) );
        }
        // Never touch an order that actually got paid.
        if ( $order->is_paid() || 'yes' !== $order->get_meta( '_zionpe_express_checkout' ) ) {
            wp_send_json_success( array( 'skipped' => true ) );
        }

        $order->update_status(
            'failed',
            __( 'ZionPe express payment was not completed (wallet cancelled or declined).', 'zionpe-payments' )
        );
        wp_send_json_success( array( 'released' => true ) );
    }

    /**
     * Carry WooCommerce's order-attribution fields onto an order we created
     * ourselves, so it does not land in the Orders list as "Unknown".
     *
     * WooCommerce fills those fields with its own script on the storefront and
     * reads them from the checkout POST. Express never posts that form, so the
     * browser hands them to us instead and we write the same meta keys.
     *
     * @param WC_Order $order Order being created.
     */
    private function apply_order_attribution( $order ) {
        $found = false;
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked by the caller
        foreach ( $_POST as $key => $value ) {
            if ( 0 !== strpos( (string) $key, 'wc_order_attribution_' ) || ! is_scalar( $value ) ) {
                continue;
            }
            $field = substr( (string) $key, strlen( 'wc_order_attribution_' ) );
            $field = preg_replace( '/[^a-z0-9_]/', '', strtolower( $field ) );
            if ( '' === $field ) {
                continue;
            }
            $order->update_meta_data( '_wc_order_attribution_' . $field, sanitize_text_field( wp_unslash( $value ) ) );
            $found = true;
        }
        // phpcs:enable

        // Nothing came through (attribution disabled, or a consent tool blocked
        // the script): say so honestly rather than leaving it blank.
        if ( ! $found ) {
            $order->update_meta_data( '_wc_order_attribution_source_type', 'typein' );
            $order->update_meta_data( '_wc_order_attribution_utm_source', 'direct' );
        }
    }

    /**
     * Shipping rates for the current package, keyed by rate id.
     *
     * @return array
     */
    private function available_shipping_rates() {
        $rates = array();
        if ( ! WC()->cart->needs_shipping() ) {
            return $rates;
        }
        $packages = WC()->shipping()->get_packages();
        foreach ( $packages as $package ) {
            foreach ( (array) $package['rates'] as $rate ) {
                $rates[ $rate->get_id() ] = array(
                    'id'          => $rate->get_id(),
                    'displayName' => $rate->get_label(),
                    'amount'      => (int) round( ( (float) $rate->get_cost() + (float) array_sum( (array) $rate->get_taxes() ) ) * 100 ),
                );
            }
        }
        return $rates;
    }

    /**
     * Totals + line items in the minor-unit shape the wallet sheet expects.
     *
     * @return array
     */
    private function cart_snapshot() {
        $cart  = WC()->cart;
        $items = array();

        $items[] = array(
            'name'   => __( 'Subtotal', 'zionpe-payments' ),
            'amount' => (int) round( ( (float) $cart->get_subtotal() + (float) $cart->get_subtotal_tax() ) * 100 ),
        );
        $shipping = (float) $cart->get_shipping_total() + (float) $cart->get_shipping_tax();
        if ( $shipping > 0 ) {
            $items[] = array(
                'name'   => __( 'Shipping', 'zionpe-payments' ),
                'amount' => (int) round( $shipping * 100 ),
            );
        }
        $discount = (float) $cart->get_discount_total() + (float) $cart->get_discount_tax();
        if ( $discount > 0 ) {
            $items[] = array(
                'name'   => __( 'Discount', 'zionpe-payments' ),
                'amount' => -1 * (int) round( $discount * 100 ),
            );
        }

        return array(
            'currency'      => wc_strtolower( get_woocommerce_currency() ),
            'country'       => WC()->countries ? WC()->countries->get_base_country() : 'GB',
            'total'         => (int) round( (float) $cart->get_total( 'edit' ) * 100 ),
            'totalMajor'    => (float) $cart->get_total( 'edit' ),
            'displayItems'  => $items,
            'needsShipping' => (bool) $cart->needs_shipping(),
            'shippingRates' => array_values( $this->available_shipping_rates() ),
        );
    }
}
