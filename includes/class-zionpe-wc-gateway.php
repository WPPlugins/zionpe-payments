<?php
/**
 * ZionPe WooCommerce Payment Gateway
 *
 * @package ZionPe_Payments
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * ZionPe Payment Gateway for WooCommerce
 *
 * Provides a ZionPe Payment Gateway for WooCommerce.
 * Compatible with WooCommerce 3.0+ and WordPress 5.0+
 *
 * @class Zionpe_WC_Gateway
 * @extends WC_Payment_Gateway
 */
class Zionpe_WC_Gateway extends WC_Payment_Gateway {

    /**
     * API Base URL
     * @var string
     */
    private $api_base_url;

    /**
     * Site Key
     * @var string
     */
    private $site_key;

    /**
     * Debug mode
     * @var bool
     */
    private $debug_mode = false;

    /**
     * Constructor for the gateway.
     */
    public function __construct() {
        $this->id                 = 'zionpe';
        $this->icon               = plugin_dir_url( dirname( __FILE__ ) ) . 'assets/images/zionpe-icon.jpg';
        $this->has_fields         = true;
        $this->method_title       = __( 'ZionPe Payments', 'zionpe-payments' );
        $this->method_description = __( 'Accept credit/debit card payments via Stripe using your ZionPe account.', 'zionpe-payments' );
        $this->supports           = array(
            'products',
            'refunds',
        );

        // Load the settings
        $this->init_form_fields();
        $this->init_settings();

        // Define user set variables
        $this->title        = $this->get_option( 'title', __( 'Credit/Debit Card', 'zionpe-payments' ) );
        $this->description  = $this->get_option( 'description', __( 'Pay securely using your credit or debit card.', 'zionpe-payments' ) );
        $this->enabled      = $this->get_option( 'enabled', 'yes' ); // Default to 'yes' to be available
        $this->debug_mode   = 'yes' === $this->get_option( 'debug', 'no' );
        
        // Get API credentials - prioritize main plugin settings
        $this->api_base_url = $this->get_api_url();
        $this->site_key     = $this->get_site_key();

        // Actions
        add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
        add_action( 'wp_enqueue_scripts', array( $this, 'payment_scripts' ) );
        add_action( 'woocommerce_api_zionpe_webhook', array( $this, 'webhook' ) );
        
        // Add debug info to footer in debug mode
        if ( $this->debug_mode && current_user_can( 'manage_options' ) ) {
            add_action( 'wp_footer', array( $this, 'debug_output' ) );
        }
    }

    /**
     * Get API URL from various sources
     */
    private function get_api_url() {
        // First check gateway settings
        $gateway_url = $this->get_option( 'api_base_url', '' );
        if ( ! empty( $gateway_url ) ) {
            return $gateway_url;
        }
        
        // Then check main plugin settings
        $main_url = get_option( 'zionpe_api_base_url', '' );
        if ( ! empty( $main_url ) ) {
            return $main_url;
        }
        
        // Default
        return 'https://zionpe.com/api';
    }

    /**
     * Get Site Key from various sources
     */
    private function get_site_key() {
        // First check gateway settings
        $gateway_key = $this->get_option( 'site_key', '' );
        if ( ! empty( $gateway_key ) ) {
            return $gateway_key;
        }
        
        // Then check main plugin settings
        $main_key = get_option( 'zionpe_api_key', '' );
        if ( ! empty( $main_key ) ) {
            return $main_key;
        }
        
        return '';
    }

    /**
     * Initialize Gateway Settings Form Fields
     */
    public function init_form_fields() {
        $this->form_fields = array(
            'enabled' => array(
                'title'   => __( 'Enable/Disable', 'zionpe-payments' ),
                'type'    => 'checkbox',
                'label'   => __( 'Enable ZionPe Payments', 'zionpe-payments' ),
                'default' => 'yes',
            ),
            'title' => array(
                'title'       => __( 'Title', 'zionpe-payments' ),
                'type'        => 'text',
                'description' => __( 'This controls the title which the user sees during checkout.', 'zionpe-payments' ),
                'default'     => __( 'Credit/Debit Card', 'zionpe-payments' ),
                'desc_tip'    => true,
            ),
            'description' => array(
                'title'       => __( 'Description', 'zionpe-payments' ),
                'type'        => 'textarea',
                'description' => __( 'This controls the description which the user sees during checkout.', 'zionpe-payments' ),
                'default'     => __( 'Pay securely using your credit or debit card.', 'zionpe-payments' ),
                'desc_tip'    => true,
            ),
            'api_base_url' => array(
                'title'       => __( 'ZionPe API Base URL', 'zionpe-payments' ),
                'type'        => 'text',
                'description' => __( 'Leave empty to use main plugin settings. Default: https://zionpe.com/api', 'zionpe-payments' ),
                'default'     => '',
                'desc_tip'    => true,
                'placeholder' => get_option( 'zionpe_api_base_url', 'https://zionpe.com/api' ),
            ),
            'site_key' => array(
                'title'       => __( 'ZionPe Site Key', 'zionpe-payments' ),
                'type'        => 'text',
                'description' => __( 'Leave empty to use main plugin settings.', 'zionpe-payments' ),
                'default'     => '',
                'desc_tip'    => true,
                'placeholder' => $this->mask_key( get_option( 'zionpe_api_key', '' ) ),
            ),
            'debug' => array(
                'title'       => __( 'Debug Mode', 'zionpe-payments' ),
                'type'        => 'checkbox',
                'label'       => __( 'Enable debug logging', 'zionpe-payments' ),
                'default'     => 'no',
                'description' => __( 'Log debug messages to help troubleshoot issues.', 'zionpe-payments' ),
            ),
        );
    }

    /**
     * Mask API key for display
     */
    private function mask_key( $key ) {
        if ( empty( $key ) ) {
            return '';
        }
        if ( strlen( $key ) > 15 ) {
            return substr( $key, 0, 10 ) . '...' . substr( $key, -4 );
        }
        return '***';
    }

    /**
     * Check if gateway is available
     * This is the CRITICAL method that determines if the payment option shows on checkout
     */
    public function is_available() {
        // Must be enabled
        $is_enabled = ( 'yes' === $this->enabled );
        if ( ! $is_enabled ) {
            $this->log( 'Gateway not available: not enabled' );
            return false;
        }

        // Must have site key
        $site_key = $this->get_site_key();
        if ( empty( $site_key ) ) {
            $this->log( 'Gateway not available: no site key' );
            return false;
        }

        // Must have cart (on checkout) or be in admin
        if ( WC()->cart === null && ! is_admin() ) {
            // Allow availability check even without cart for certain contexts
            if ( ! defined( 'DOING_AJAX' ) && ! defined( 'REST_REQUEST' ) ) {
                $this->log( 'Gateway not available: no cart' );
                return false;
            }
        }

        $this->log( 'Gateway is available' );
        return true;
    }
    
    /**
     * Check if needs setup
     */
    public function needs_setup() {
        return empty( $this->get_site_key() );
    }

    /**
     * Payment form on checkout page
     */
    public function payment_fields() {
        if ( $this->description ) {
            echo wp_kses_post( wpautop( wptexturize( $this->description ) ) );
        }

        echo '<div id="zionpe-card-element" style="padding: 12px; border: 1px solid #ddd; border-radius: 4px; background: #fff; min-height: 40px;">
            <p style="color: #666; margin: 0; font-size: 14px;">' . esc_html__( 'Loading secure payment form...', 'zionpe-payments' ) . '</p>
        </div>';
        echo '<div id="zionpe-card-errors" role="alert" style="color: #dc3545; margin-top: 8px; font-size: 14px;"></div>';
        echo '<input type="hidden" name="zionpe_payment_intent_id" id="zionpe_payment_intent_id" value="" />';
        echo '<input type="hidden" name="zionpe_payment_method_id" id="zionpe_payment_method_id" value="" />';
    }

    /**
     * Enqueue payment scripts
     */
    public function payment_scripts() {
        // Only load on checkout page or add payment method page
        if ( ! is_checkout() && ! is_add_payment_method_page() ) {
            return;
        }

        // Check if this gateway is enabled
        if ( 'yes' !== $this->enabled ) {
            return;
        }
        
        // Get credentials
        $site_key = $this->get_site_key();
        $api_url = $this->get_api_url();
        
        if ( empty( $site_key ) ) {
            $this->log( 'Scripts not loaded: no site key' );
            return;
        }

        // Check if Stripe.js is already registered by another plugin (e.g., WooPayments, Stripe Gateway)
        $stripe_already_loaded = wp_script_is( 'stripe', 'registered' ) || 
                                  wp_script_is( 'stripe', 'enqueued' ) ||
                                  wp_script_is( 'stripe-js', 'registered' ) || 
                                  wp_script_is( 'stripe-js', 'enqueued' ) ||
                                  wp_script_is( 'wc-stripe-js', 'registered' ) ||
                                  wp_script_is( 'wc-stripe-js', 'enqueued' ) ||
                                  wp_script_is( 'wcpay-checkout', 'registered' ) ||
                                  wp_script_is( 'wcpay-checkout', 'enqueued' );

        // Only load Stripe.js if it's not already loaded
        if ( ! $stripe_already_loaded ) {
            wp_enqueue_script( 'zionpe-stripe-js', 'https://js.stripe.com/v3/', array(), '3.0', true );
            $stripe_dep = 'zionpe-stripe-js';
            $this->log( 'Stripe.js loaded by ZionPe' );
        } else {
            // Use whatever Stripe script is already registered
            $stripe_dep = wp_script_is( 'stripe', 'registered' ) ? 'stripe' : 
                         ( wp_script_is( 'stripe-js', 'registered' ) ? 'stripe-js' : 
                         ( wp_script_is( 'wc-stripe-js', 'registered' ) ? 'wc-stripe-js' : 'jquery' ) );
            $this->log( 'Stripe.js already loaded by another plugin, using: ' . $stripe_dep );
        }

        // Our custom script - depends on jQuery and Stripe (if available)
        $deps = array( 'jquery' );
        if ( $stripe_dep !== 'jquery' ) {
            $deps[] = $stripe_dep;
        }

        wp_enqueue_script(
            'zionpe-wc-checkout',
            plugin_dir_url( dirname( __FILE__ ) ) . 'assets/js/zionpe-wc-checkout.js',
            $deps,
            ZIONPE_PAYMENTS_VERSION,
            true
        );

        // Pass variables to JS
        wp_localize_script(
            'zionpe-wc-checkout',
            'zionpe_wc_params',
            array(
                'api_base_url'           => $api_url,
                'site_key'               => $site_key,
                'ajax_url'               => admin_url( 'admin-ajax.php' ),
                'nonce'                  => wp_create_nonce( 'zionpe_checkout_nonce' ),
                'currency'               => get_woocommerce_currency(),
                'is_checkout'            => is_checkout() ? 'yes' : 'no',
                'gateway_id'             => $this->id,
                'stripe_already_loaded'  => $stripe_already_loaded ? 'yes' : 'no',
            )
        );
        
        $this->log( 'Payment scripts enqueued' );
    }

    /**
     * Validate payment fields
     */
    public function validate_fields() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by WooCommerce
        $payment_intent_id = isset( $_POST['zionpe_payment_intent_id'] ) ? sanitize_text_field( wp_unslash( $_POST['zionpe_payment_intent_id'] ) ) : '';
        if ( empty( $payment_intent_id ) ) {
            wc_add_notice( __( 'Payment error: Please complete the card payment form.', 'zionpe-payments' ), 'error' );
            return false;
        }
        return true;
    }

    /**
     * Process the payment
     *
     * @param int $order_id
     * @return array
     */
    public function process_payment( $order_id ) {
        $order = wc_get_order( $order_id );

        if ( ! $order ) {
            wc_add_notice( __( 'Order not found.', 'zionpe-payments' ), 'error' );
            return array( 'result' => 'failure' );
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by WooCommerce
        $payment_intent_id = isset( $_POST['zionpe_payment_intent_id'] ) ? sanitize_text_field( wp_unslash( $_POST['zionpe_payment_intent_id'] ) ) : '';

        if ( empty( $payment_intent_id ) ) {
            wc_add_notice( __( 'Payment failed: No payment intent received.', 'zionpe-payments' ), 'error' );
            return array( 'result' => 'failure' );
        }

        // Verify payment with ZionPe API
        $verify_result = $this->verify_payment( $payment_intent_id, $order );

        if ( is_wp_error( $verify_result ) ) {
            wc_add_notice( $verify_result->get_error_message(), 'error' );
            return array( 'result' => 'failure' );
        }

        // Payment successful
        $order->payment_complete( $payment_intent_id );

        // Add order note
        $order->add_order_note(
            sprintf(
                /* translators: %s: Stripe Payment Intent ID */
                __( 'ZionPe payment completed. Payment Intent ID: %s', 'zionpe-payments' ),
                $payment_intent_id
            )
        );

        // Store payment intent ID
        $order->update_meta_data( '_zionpe_payment_intent_id', $payment_intent_id );
        $order->save();

        // Empty cart
        WC()->cart->empty_cart();

        // Get redirect URL - use custom return URL if set, otherwise WooCommerce default
        $custom_return_url = get_option( 'zionpe_return_url', '' );
        if ( ! empty( $custom_return_url ) ) {
            // Append order info to custom URL
            $redirect_url = add_query_arg( array(
                'order_id' => $order->get_id(),
                'key' => $order->get_order_key(),
            ), $custom_return_url );
        } else {
            $redirect_url = $this->get_return_url( $order );
        }

        // Return success
        return array(
            'result'   => 'success',
            'redirect' => $redirect_url,
        );
    }

    /**
     * Verify payment with ZionPe API
     *
     * @param string $payment_intent_id
     * @param WC_Order $order
     * @return bool|WP_Error
     */
    private function verify_payment( $payment_intent_id, $order ) {
        $url = rtrim( $this->api_base_url, '/' ) . '/wp/checkout/verify-payment';

        $response = wp_remote_post( $url, array(
            'timeout'     => 30,
            'headers'     => array(
                'Content-Type' => 'application/json',
            ),
            'body'        => wp_json_encode( array(
                'siteKey'         => $this->site_key,
                'paymentIntentId' => $payment_intent_id,
                'orderId'         => $order->get_id(),
                'orderTotal'      => $order->get_total(),
                'currency'        => $order->get_currency(),
            ) ),
        ) );

        if ( is_wp_error( $response ) ) {
            return new WP_Error( 'zionpe_api_error', __( 'Unable to verify payment. Please contact support.', 'zionpe-payments' ) );
        }

        $body = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( empty( $body ) || ! isset( $body['success'] ) ) {
            return new WP_Error( 'zionpe_invalid_response', __( 'Invalid response from payment server.', 'zionpe-payments' ) );
        }

        if ( ! $body['success'] ) {
            $message = isset( $body['message'] ) ? $body['message'] : __( 'Payment verification failed.', 'zionpe-payments' );
            return new WP_Error( 'zionpe_verification_failed', $message );
        }

        return true;
    }

    /**
     * Process refund
     *
     * @param int $order_id
     * @param float $amount
     * @param string $reason
     * @return bool|WP_Error
     */
    public function process_refund( $order_id, $amount = null, $reason = '' ) {
        $order = wc_get_order( $order_id );

        if ( ! $order ) {
            return new WP_Error( 'invalid_order', __( 'Order not found.', 'zionpe-payments' ) );
        }

        $payment_intent_id = $order->get_meta( '_zionpe_payment_intent_id' );

        if ( empty( $payment_intent_id ) ) {
            return new WP_Error( 'no_payment_intent', __( 'No payment intent found for this order.', 'zionpe-payments' ) );
        }

        $url = rtrim( $this->api_base_url, '/' ) . '/wp/checkout/refund';

        $response = wp_remote_post( $url, array(
            'timeout'     => 30,
            'headers'     => array(
                'Content-Type' => 'application/json',
            ),
            'body'        => wp_json_encode( array(
                'siteKey'         => $this->site_key,
                'paymentIntentId' => $payment_intent_id,
                'amount'          => $amount,
                'reason'          => $reason,
            ) ),
        ) );

        if ( is_wp_error( $response ) ) {
            return new WP_Error( 'zionpe_api_error', __( 'Unable to process refund. Please contact support.', 'zionpe-payments' ) );
        }

        $body = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( empty( $body ) || ! $body['success'] ) {
            $message = isset( $body['message'] ) ? $body['message'] : __( 'Refund failed.', 'zionpe-payments' );
            return new WP_Error( 'refund_failed', $message );
        }

        $order->add_order_note(
            sprintf(
                /* translators: 1: Refund amount, 2: Refund reason */
                __( 'ZionPe refund processed. Amount: %1$s. Reason: %2$s', 'zionpe-payments' ),
                wc_price( $amount ),
                $reason
            )
        );

        return true;
    }

    /**
     * Webhook handler
     */
    public function webhook() {
        $payload = file_get_contents( 'php://input' );
        $data    = json_decode( $payload, true );

        if ( empty( $data ) ) {
            wp_die( 'Invalid webhook payload', 'ZionPe Webhook', array( 'response' => 400 ) );
        }

        wp_die( 'Webhook processed', 'ZionPe Webhook', array( 'response' => 200 ) );
    }

    /**
     * Log messages for debugging
     */
    private function log( $message ) {
        if ( $this->debug_mode ) {
            if ( function_exists( 'wc_get_logger' ) ) {
                $logger = wc_get_logger();
                $logger->debug( $message, array( 'source' => 'zionpe-payments' ) );
            }
        }
    }

    /**
     * Debug output in footer
     */
    public function debug_output() {
        if ( ! is_checkout() ) {
            return;
        }
        
        $debug_info = array(
            'enabled' => $this->enabled,
            'site_key_set' => ! empty( $this->site_key ),
            'api_url' => $this->api_base_url,
            'is_available' => $this->is_available(),
            'wc_enabled_option' => get_option( 'zionpe_wc_enabled', 'not_set' ),
            'main_plugin_key_set' => ! empty( get_option( 'zionpe_api_key', '' ) ),
        );
        
        echo '<!-- ZionPe Debug: ' . esc_html( wp_json_encode( $debug_info ) ) . ' -->';
    }
}
