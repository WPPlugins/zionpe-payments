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

        // Buttons: top of the cart totals and above the checkout form.
        add_action( 'woocommerce_proceed_to_checkout', array( $this, 'render_container' ), 5 );
        add_action( 'woocommerce_before_checkout_form', array( $this, 'render_container' ), 5 );

        // wc-ajax keeps the cart session intact for logged-out shoppers.
        add_action( 'wc_ajax_zionpe_express_init', array( $this, 'ajax_init' ) );
        add_action( 'wc_ajax_nopriv_zionpe_express_init', array( $this, 'ajax_init' ) );
        add_action( 'wc_ajax_zionpe_express_shipping', array( $this, 'ajax_shipping' ) );
        add_action( 'wc_ajax_nopriv_zionpe_express_shipping', array( $this, 'ajax_shipping' ) );
        add_action( 'wc_ajax_zionpe_express_create_order', array( $this, 'ajax_create_order' ) );
        add_action( 'wc_ajax_nopriv_zionpe_express_create_order', array( $this, 'ajax_create_order' ) );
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
    public function is_enabled() {
        $gateway = $this->gateway();
        if ( ! $gateway || ! $gateway->is_available() ) {
            return false;
        }
        if ( 'yes' !== $gateway->get_option( 'express_checkout', 'no' ) ) {
            return false;
        }
        return $gateway->is_wallet_enabled( 'apple_pay' ) || $gateway->is_wallet_enabled( 'google_pay' );
    }

    /**
     * Where the buttons may appear.
     *
     * @return bool
     */
    private function on_supported_page() {
        return function_exists( 'is_cart' ) && ( is_cart() || is_checkout() ) && ! is_order_received_page();
    }

    public function render_container() {
        if ( ! $this->is_enabled() || ! $this->on_supported_page() ) {
            return;
        }
        echo '<div class="zionpe-express-wrap" style="margin:0 0 18px;">'
            . '<div id="zionpe-express-checkout"></div>'
            . '<div id="zionpe-express-error" role="alert" style="color:#dc3545;font-size:14px;margin-top:8px;"></div>'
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
                    'height' => 48,
                ),
                'is_checkout'  => is_checkout() ? 'yes' : 'no',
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
        if ( ! WC()->cart || WC()->cart->is_empty() ) {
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
        if ( ! WC()->cart || WC()->cart->is_empty() ) {
            wp_send_json_error( array( 'message' => __( 'Your cart is empty.', 'zionpe-payments' ) ) );
        }

        $country  = isset( $_POST['country'] ) ? wc_strtoupper( sanitize_text_field( wp_unslash( $_POST['country'] ) ) ) : '';
        $state    = isset( $_POST['state'] ) ? sanitize_text_field( wp_unslash( $_POST['state'] ) ) : '';
        $postcode = isset( $_POST['postcode'] ) ? sanitize_text_field( wp_unslash( $_POST['postcode'] ) ) : '';
        $city     = isset( $_POST['city'] ) ? sanitize_text_field( wp_unslash( $_POST['city'] ) ) : '';
        $rate_id  = isset( $_POST['rate_id'] ) ? sanitize_text_field( wp_unslash( $_POST['rate_id'] ) ) : '';

        if ( $country ) {
            WC()->customer->set_shipping_country( $country );
            WC()->customer->set_shipping_state( $state );
            WC()->customer->set_shipping_postcode( $postcode );
            WC()->customer->set_shipping_city( $city );
            WC()->customer->set_billing_country( $country );
            WC()->customer->set_billing_state( $state );
            WC()->customer->set_billing_postcode( $postcode );
            WC()->customer->set_billing_city( $city );
            WC()->customer->save();
        }

        WC()->cart->calculate_shipping();
        WC()->cart->calculate_totals();

        $rates = $this->available_shipping_rates();

        // Honour the rate the shopper chose in the sheet; otherwise keep the
        // cheapest so the displayed total is never lower than what we charge.
        if ( $rate_id && isset( $rates[ $rate_id ] ) ) {
            WC()->session->set( 'chosen_shipping_methods', array( $rate_id ) );
        } elseif ( ! empty( $rates ) ) {
            $ids = array_keys( $rates );
            WC()->session->set( 'chosen_shipping_methods', array( $ids[0] ) );
        }

        WC()->cart->calculate_totals();

        $snapshot                   = $this->cart_snapshot();
        $snapshot['shippingRates']  = array_values( $rates );
        $snapshot['needsShipping']  = WC()->cart->needs_shipping();
        wp_send_json_success( $snapshot );
    }

    /**
     * Create the WooCommerce order from the cart plus the wallet's details.
     * Returns the order id/key and the authoritative total to charge.
     */
    public function ajax_create_order() {
        check_ajax_referer( 'zionpe-express', 'nonce' );
        if ( ! WC()->cart || WC()->cart->is_empty() ) {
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
        WC()->cart->calculate_shipping();
        WC()->cart->calculate_totals();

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

        try {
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

            $order->set_address( $address, 'billing' );
            $order->set_address( $address, 'shipping' );
            $order->set_payment_method( 'zionpe' );
            $order->set_payment_method_title( __( 'ZionPe (Apple Pay / Google Pay)', 'zionpe-payments' ) );

            // Shipping, fees, coupons and taxes exactly as the cart has them.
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
            $order->set_created_via( 'zionpe_express' );
            $order->save();

            // WooCommerce clears the cart on the order-received page only for
            // the order it knows is awaiting payment.
            if ( WC()->session ) {
                WC()->session->set( 'order_awaiting_payment', $order->get_id() );
            }

            wp_send_json_success(
                array(
                    'orderId'  => $order->get_id(),
                    'orderKey' => $order->get_order_key(),
                    // The only amount the browser may charge.
                    'total'    => (float) $order->get_total(),
                    'currency' => $order->get_currency(),
                    'returnUrl' => $order->get_checkout_order_received_url(),
                )
            );
        } catch ( Exception $e ) {
            wp_send_json_error( array( 'message' => $e->getMessage() ) );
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
