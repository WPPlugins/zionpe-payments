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
        $this->id                 = $this->get_gateway_id();
        $this->icon               = plugin_dir_url( dirname( __FILE__ ) ) . 'assets/images/zionpe-icon.jpg';
        $this->has_fields         = true;
        $this->method_title       = $this->get_gateway_method_title();
        $this->method_description = $this->get_gateway_method_description();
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
        if ( 'zionpe' === $this->id ) {
            // Registered once, by the main gateway — the per-method gateways
            // share these handlers rather than stacking duplicates on them.
            add_action( 'admin_enqueue_scripts', array( $this, 'admin_settings_scripts' ) );
            add_action( 'wp_ajax_zionpe_wallet_status', array( $this, 'ajax_wallet_status' ) );
            add_action( 'woocommerce_api_zionpe_webhook', array( $this, 'webhook' ) );
            add_action( 'wp_ajax_zionpe_get_redirect_data', array( $this, 'ajax_get_redirect_data' ) );
            add_action( 'wp_ajax_nopriv_zionpe_get_redirect_data', array( $this, 'ajax_get_redirect_data' ) );
            add_action( 'woocommerce_thankyou', array( $this, 'thankyou_handle_redirect_payment' ), 5, 1 );
        }
        
        // Add debug info to footer in debug mode
        if ( $this->debug_mode && current_user_can( 'manage_options' ) ) {
            add_action( 'wp_footer', array( $this, 'debug_output' ) );
        }
    }

    /**
     * Get API URL from various sources
     */
    /**
     * WooCommerce gateway id. Per-method gateways (Klarna, Pay by Bank, …)
     * override this so each one gets its own row, its own toggle and its own
     * position in WooCommerce's native payment-methods list.
     *
     * @return string
     */
    protected function get_gateway_id() {
        return 'zionpe';
    }

    /** @return string */
    protected function get_gateway_method_title() {
        return __( 'ZionPe Payments', 'zionpe-payments' );
    }

    /** @return string */
    protected function get_gateway_method_description() {
        return __( 'Accept credit/debit card payments via Stripe using your ZionPe account.', 'zionpe-payments' );
    }

    /**
     * DOM id of this gateway's Elements container. The main gateway keeps the
     * historical id so nothing that targets it breaks.
     *
     * @return string
     */
    public function get_element_container_id() {
        return 'zionpe' === $this->id ? 'zionpe-card-element' : 'zionpe-card-element-' . $this->id;
    }

    /**
     * Name of the hidden PaymentIntent input. Every gateway's box lives in the
     * checkout DOM at once, so a shared name would let a hidden, empty input
     * belonging to another method win the POST.
     *
     * @return string
     */
    public function get_intent_input_name() {
        return 'zionpe' === $this->id ? 'zionpe_payment_intent_id' : 'zionpe_payment_intent_id_' . $this->id;
    }

    protected function get_api_url() {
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
    protected function get_site_key() {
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
     * Site Secret — gateway setting first, then the main plugin option.
     */
    protected function get_site_secret() {
        $gateway_secret = $this->get_option( 'site_secret', '' );
        if ( ! empty( $gateway_secret ) ) {
            return $gateway_secret;
        }
        return get_option( 'zionpe_site_secret', '' );
    }

    /**
     * Headers for server-to-server ZionPe calls, HMAC-signed with the Site
     * Secret. The Site KEY is public (it is rendered into checkout markup), so
     * ZionPe refuses unsigned calls on routes that move money.
     * Signature = HMAC_SHA256( secret, "<unix timestamp>.<raw json body>" ).
     */
    protected function zionpe_signed_headers( $body ) {
        $headers = array( 'Content-Type' => 'application/json' );
        $secret  = trim( (string) $this->get_site_secret() );
        if ( '' !== $secret ) {
            $ts = (string) time();
            $headers['X-ZionPe-Timestamp'] = $ts;
            $headers['X-ZionPe-Signature'] = hash_hmac( 'sha256', $ts . '.' . $body, $secret );
        }
        return $headers;
    }

    /**
     * After the merchant saves gateway settings, test the Site Secret with a
     * signed handshake so they get an immediate "active and working" (or a
     * clear failure) instead of finding out on their first refund.
     */
    public function process_admin_options() {
        $saved = parent::process_admin_options();

        // Re-read fresh values — the parent just persisted them.
        $this->init_settings();
        $site_key = $this->get_site_key();
        $secret   = trim( (string) $this->get_site_secret() );

        if ( '' === $site_key || '' === $secret ) {
            delete_transient( 'zionpe_secret_check' );
            return $saved;
        }

        $body     = wp_json_encode( array(
            'siteKey' => $site_key,
            'siteUrl' => get_site_url(),
        ) );
        $response = wp_remote_post( rtrim( $this->get_api_url(), '/' ) . '/wp/checkout/verify-secret', array(
            'timeout' => 20,
            'headers' => $this->zionpe_signed_headers( $body ),
            'body'    => $body,
        ) );

        if ( is_wp_error( $response ) ) {
            set_transient( 'zionpe_secret_check', array(
                'status'  => 'unknown',
                'message' => __( 'Settings saved, but the Site Secret could not be checked (ZionPe unreachable). It will be verified on your next payment.', 'zionpe-payments' ),
            ), 5 * MINUTE_IN_SECONDS );
            return $saved;
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! empty( $data['success'] ) ) {
            set_transient( 'zionpe_secret_check', array(
                'status'  => 'ok',
                'message' => __( 'Site Secret verified — signed requests are active and working. Refunds and full-security payment verification are enabled.', 'zionpe-payments' ),
            ), 5 * MINUTE_IN_SECONDS );
        } else {
            $msg = isset( $data['message'] ) ? $data['message'] : __( 'The Site Secret does not match this account.', 'zionpe-payments' );
            set_transient( 'zionpe_secret_check', array(
                'status'  => 'fail',
                'message' => sprintf(
                    /* translators: %s: error message from ZionPe */
                    __( 'Site Secret check failed: %s Copy it again from your ZionPe dashboard (WordPress Plugin page).', 'zionpe-payments' ),
                    $msg
                ),
            ), 5 * MINUTE_IN_SECONDS );
        }

        return $saved;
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
            'site_secret' => array(
                'title'       => __( 'ZionPe Site Secret', 'zionpe-payments' ),
                'type'        => 'password',
                'description' => __( 'Required for refunds. Copy it from ZionPe → WooCommerce settings. The Site Key alone is public, so ZionPe rejects unsigned refund requests.', 'zionpe-payments' ),
                'default'     => '',
                'desc_tip'    => true,
            ),
            'payment_methods_heading' => array(
                'title'       => __( 'Payment methods', 'zionpe-payments' ),
                'type'        => 'title',
                'description' => __( 'Switch on the methods you want to offer and drag them into the order your shoppers should see at checkout. The top one appears first.', 'zionpe-payments' ),
            ),
            'payment_methods' => array(
                'type'    => 'zionpe_methods',
                'title'   => '',
                'default' => '',
            ),
            'wallet_status' => array(
                'type'  => 'zionpe_wallet_status',
                'title' => __( 'Apple Pay status', 'zionpe-payments' ),
            ),
            'express_heading' => array(
                'title'       => __( 'Express Checkout', 'zionpe-payments' ),
                'type'        => 'title',
                'description' => __( 'Apple Pay / Google Pay buttons on the cart and checkout pages. The shopper taps once and their wallet supplies the email and delivery address — the order is priced by WooCommerce, never by the wallet. Test it on your store before switching it on.', 'zionpe-payments' ),
            ),
            'express_checkout' => array(
                'title'   => __( 'Express buttons', 'zionpe-payments' ),
                'type'    => 'checkbox',
                'label'   => __( 'Show Apple Pay / Google Pay buttons on cart and checkout', 'zionpe-payments' ),
                'default' => 'no',
                'description' => __( 'Requires Apple Pay or Google Pay to be switched on above.', 'zionpe-payments' ),
            ),
            'express_button_theme' => array(
                'title'   => __( 'Button style', 'zionpe-payments' ),
                'type'    => 'select',
                'default' => 'black',
                'options' => array(
                    'black' => __( 'Black', 'zionpe-payments' ),
                    'white' => __( 'White', 'zionpe-payments' ),
                ),
            ),
            'debug' => array(
                'title'       => __( 'Debug Mode', 'zionpe-payments' ),
                'type'        => 'checkbox',
                'label'       => __( 'Enable debug logging', 'zionpe-payments' ),
                'default'     => 'no',
                'description' => __( 'Log debug messages to help troubleshoot issues.', 'zionpe-payments' ),
            ),
            'review_request' => array(
                'type'        => 'title',
                'title'       => '',
                'description' => '<p style="margin: 12px 0 0 0; padding: 12px; background: #f0f9ff; border-left: 4px solid #0ea5e9; border-radius: 0 6px 6px 0;">' .
                    esc_html__( 'If you like ZionPe please leave us a ★★★★★ rating. A huge thanks in advance!', 'zionpe-payments' ) .
                    ' <a href="https://wordpress.org/support/plugin/zionpe-payments/reviews/#new-post" target="_blank" rel="noopener noreferrer" style="font-weight: 600;">' .
                    esc_html__( 'Rate now', 'zionpe-payments' ) . '</a></p>',
            ),
        );
    }

    /**
     * jQuery UI sortable is what makes the methods list draggable. Core
     * registers it without `in_footer`, so it has to be enqueued on the
     * settings screen itself — enqueuing it from inside the field markup would
     * be too late to print.
     *
     * @param string $hook Current admin page.
     */
    public function admin_settings_scripts( $hook ) {
        if ( 'woocommerce_page_wc-settings' !== $hook ) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check
        $section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
        if ( $this->id !== $section ) {
            return;
        }
        wp_enqueue_script( 'jquery-ui-sortable' );
    }

    /**
     * The merchant's methods, in their chosen order, with their on/off state.
     *
     * @return array<int,array{id:string,enabled:bool}>
     */
    public function get_payment_methods() {
        if ( ! class_exists( 'Zionpe_Payment_Methods' ) ) {
            return array();
        }
        return Zionpe_Payment_Methods::normalize(
            $this->get_option( 'payment_methods', '' ),
            array(
                // One-time migration from the old checkbox settings so an
                // upgrading merchant keeps exactly what they had switched on.
                'pm_card'   => $this->get_option( 'pm_card', 'yes' ),
                'pm_bank'   => $this->get_option( 'pm_bank', 'yes' ),
                'pm_link'   => $this->get_option( 'pm_link', 'yes' ),
                'pm_klarna' => $this->get_option( 'pm_klarna', 'no' ),
            )
        );
    }

    /**
     * Ordered Stripe PaymentIntent types for checkout. Wallets (Apple Pay /
     * Google Pay) are NOT types — they ride on `card` and are controlled
     * through the Elements `wallets` option instead.
     *
     * @return array
     */
    public function get_enabled_payment_method_types() {
        if ( ! class_exists( 'Zionpe_Payment_Methods' ) ) {
            return array( 'card' );
        }
        $catalogue = Zionpe_Payment_Methods::catalogue();
        $types     = array();
        foreach ( $this->get_own_checkout_method_ids() as $id ) {
            $type = isset( $catalogue[ $id ]['stripe_type'] ) ? $catalogue[ $id ]['stripe_type'] : null;
            if ( $type ) {
                $types[] = $type;
            }
        }
        $types = array_values( array_unique( $types ) );
        return ! empty( $types ) ? $types : array( 'card' );
    }

    /**
     * Ordered ids the merchant switched on — the full list, regardless of which
     * ones have been split out into their own WooCommerce gateway.
     *
     * @return array
     */
    public function get_enabled_method_ids() {
        if ( ! class_exists( 'Zionpe_Payment_Methods' ) ) {
            return array( 'card' );
        }
        return Zionpe_Payment_Methods::enabled_ids( $this->get_payment_methods() );
    }

    /**
     * What this gateway offers at checkout — every method the merchant switched
     * on, in the order they arranged. ZionPe stays a SINGLE row in
     * WooCommerce → Settings → Payments on purpose: a row per method turned that
     * screen into a wall of ZionPe entries and made it ambiguous which one the
     * shopper had actually picked. The methods live inside this one row and are
     * managed in one place.
     *
     * @return array
     */
    public function get_own_checkout_method_ids() {
        return $this->get_enabled_method_ids();
    }

    /**
     * The one ZionPe row on this checkout: which Stripe types it may use, the
     * merchant's order, their wallet switches, and where its Element and hidden
     * intent field live.
     *
     * @return array
     */
    public function build_gateway_map() {
        return array(
            $this->id => array(
                'types'       => $this->get_enabled_payment_method_types(),
                'order'       => $this->get_own_checkout_method_ids(),
                'wallets'     => array(
                    'applePay'  => $this->is_wallet_enabled( 'apple_pay' ) ? 'auto' : 'never',
                    'googlePay' => $this->is_wallet_enabled( 'google_pay' ) ? 'auto' : 'never',
                ),
                'container'   => $this->get_element_container_id(),
                'intentField' => $this->get_intent_input_name(),
            ),
        );
    }

    /**
     * Has the merchant switched this wallet on?
     *
     * @param string $wallet apple_pay|google_pay
     * @return bool
     */
    public function is_wallet_enabled( $wallet ) {
        if ( ! class_exists( 'Zionpe_Payment_Methods' ) ) {
            return true;
        }
        return Zionpe_Payment_Methods::wallet_enabled( $this->get_payment_methods(), $wallet );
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

        $container_id = $this->get_element_container_id();
        $intent_name  = $this->get_intent_input_name();

        echo '<div id="' . esc_attr( $container_id ) . '" style="padding: 12px; border: 1px solid #ddd; border-radius: 4px; background: #fff; min-height: 40px;">
            <p style="color: #666; margin: 0; font-size: 14px;">' . esc_html__( 'Loading secure payment form...', 'zionpe-payments' ) . '</p>
        </div>';
        echo '<div id="zionpe-card-errors" role="alert" style="color: #dc3545; margin-top: 8px; font-size: 14px;"></div>';
        echo '<input type="hidden" name="' . esc_attr( $intent_name ) . '" id="' . esc_attr( $intent_name ) . '" value="" />';
        echo '<input type="hidden" name="zionpe_payment_method_id" id="zionpe_payment_method_id" value="" />';
        echo '<input type="hidden" name="zionpe_redirect_flow" id="zionpe_redirect_flow" value="" />';
    }

    /**
     * Enqueue payment scripts
     */
    public function payment_scripts() {
        $is_checkout = is_checkout();
        $is_order_pay = is_wc_endpoint_url( 'order-pay' );
        $is_add_payment = is_add_payment_method_page();
        if ( ! $is_checkout && ! $is_add_payment && ! $is_order_pay ) {
            return;
        }
        if ( $is_order_pay && ! isset( $_GET['zionpe_redirect'] ) ) {
            return;
        }

        // The main gateway carries the one checkout script for every ZionPe row,
        // so it must still load when the merchant has switched the combined
        // gateway off and kept only per-method rows on.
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

        // Pass variables to JS (including enabled payment method types for faster, cleaner checkout)
        wp_localize_script(
            'zionpe-wc-checkout',
            'zionpe_wc_params',
            array(
                'api_base_url'                 => $api_url,
                'site_key'                     => $site_key,
                'ajax_url'                     => admin_url( 'admin-ajax.php' ),
                'nonce'                        => wp_create_nonce( 'zionpe_checkout_nonce' ),
                'currency'                     => get_woocommerce_currency(),
                'is_checkout'                  => is_checkout() ? 'yes' : 'no',
                'gateway_id'                   => $this->id,
                'stripe_already_loaded'         => $stripe_already_loaded ? 'yes' : 'no',
                'enabled_payment_method_types' => $this->get_enabled_payment_method_types(),
                // The merchant's own order and wallet switches — checkout must
                // render exactly what they configured, in their order.
                'payment_method_order'         => $this->get_own_checkout_method_ids(),
                'wallets'                      => array(
                    'applePay'  => $this->is_wallet_enabled( 'apple_pay' ) ? 'auto' : 'never',
                    'googlePay' => $this->is_wallet_enabled( 'google_pay' ) ? 'auto' : 'never',
                ),
                // Every ZionPe row on this checkout, so the script can build the
                // right Element for whichever one the shopper selects.
                'gateways'                     => $this->build_gateway_map(),
            )
        );
        
        $this->log( 'Payment scripts enqueued' );
    }

    /**
     * Validate payment fields
     * For Pay by Bank redirect flow we allow empty payment_intent_id (set by server after redirect).
     */
    public function validate_fields() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by WooCommerce
        $redirect_flow = isset( $_POST['zionpe_redirect_flow'] ) ? sanitize_text_field( wp_unslash( $_POST['zionpe_redirect_flow'] ) ) : '';
        if ( '1' === $redirect_flow ) {
            return true;
        }
        $intent_field      = $this->get_intent_input_name();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by WooCommerce
        $payment_intent_id = isset( $_POST[ $intent_field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $intent_field ] ) ) : '';
        if ( empty( $payment_intent_id ) && isset( $_POST['zionpe_payment_intent_id'] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by WooCommerce
            $payment_intent_id = sanitize_text_field( wp_unslash( $_POST['zionpe_payment_intent_id'] ) );
        }
        if ( empty( $payment_intent_id ) ) {
            wc_add_notice( __( 'Payment error: Please complete the payment form.', 'zionpe-payments' ), 'error' );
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
        $redirect_flow = isset( $_POST['zionpe_redirect_flow'] ) ? sanitize_text_field( wp_unslash( $_POST['zionpe_redirect_flow'] ) ) : '';
        $intent_field  = $this->get_intent_input_name();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by WooCommerce
        $payment_intent_id = isset( $_POST[ $intent_field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $intent_field ] ) ) : '';
        if ( empty( $payment_intent_id ) && isset( $_POST['zionpe_payment_intent_id'] ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by WooCommerce
            $payment_intent_id = sanitize_text_field( wp_unslash( $_POST['zionpe_payment_intent_id'] ) );
        }

        // Pay by Bank (and other redirect) flow: create PaymentIntent with order_id and redirect to bank
        if ( '1' === $redirect_flow ) {
            return $this->process_payment_redirect_flow( $order );
        }

        if ( empty( $payment_intent_id ) ) {
            wc_add_notice( __( 'Payment failed: No payment intent received.', 'zionpe-payments' ), 'error' );
            return array( 'result' => 'failure' );
        }

        // Verify payment with ZionPe API
        $verify_result = $this->verify_payment( $payment_intent_id, $order );

        if ( is_wp_error( $verify_result ) ) {
            // Always leave a trace on the order — the card was already
            // confirmed in the browser, so a silent Pending order hides a
            // charged customer from the merchant.
            $order->add_order_note(
                sprintf(
                    /* translators: 1: Error message, 2: Stripe Payment Intent ID */
                    __( 'ZionPe payment verification failed: %1$s (Payment Intent: %2$s)', 'zionpe-payments' ),
                    $verify_result->get_error_message(),
                    $payment_intent_id
                )
            );

            // Communication errors (API unreachable / malformed response) are
            // NOT a payment failure verdict: the charge almost certainly went
            // through. Hold the order instead of letting WooCommerce cancel it
            // and re-sell the stock, and let the customer through to the
            // Thank-You page.
            $error_code = $verify_result->get_error_code();
            if ( in_array( $error_code, array( 'zionpe_api_error', 'zionpe_invalid_response' ), true ) ) {
                $order->update_meta_data( '_zionpe_payment_intent_id', $payment_intent_id );
                $order->update_status(
                    'on-hold',
                    __( 'ZionPe: payment was confirmed by the customer\'s bank but could not be verified with ZionPe. Check the payment in your ZionPe dashboard, then mark the order as Processing.', 'zionpe-payments' )
                );
                $order->save();
                WC()->cart->empty_cart();
                return array(
                    'result'   => 'success',
                    'redirect' => $this->get_return_url( $order ),
                );
            }

            wc_add_notice( $verify_result->get_error_message(), 'error' );
            $order->save();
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
     * Process Pay by Bank (redirect) flow: create PaymentIntent with order_id, store client_secret, redirect to checkout page to run confirmPayment.
     *
     * @param WC_Order $order
     * @return array
     */
    private function process_payment_redirect_flow( $order ) {
        $amount = (float) $order->get_total();
        $currency = $order->get_currency();
        $site_url = get_site_url();
        $customer_email = $order->get_billing_email();

        $url = rtrim( $this->api_base_url, '/' ) . '/wp/checkout/create-intent';

        // Redirect rails (Pay by Bank and friends) hand the shopper to their
        // bank, and the bank returns little or nothing about them. Stamp who
        // the order belongs to onto the intent here, server-side, so the
        // merchant's ZionPe dashboard can always show the buyer — the browser
        // is never the only place this exists.
        $customer_name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
        $body = wp_json_encode( array(
            'siteKey'             => $this->site_key,
            'amount'              => $amount,
            'currency'            => $currency,
            'description'         => 'WooCommerce Order #' . $order->get_id(),
            'siteUrl'             => $site_url,
            'customerEmail'       => $customer_email,
            'customerName'        => $customer_name,
            'orderId'             => $order->get_id(),
            'orderKey'            => $order->get_order_key(),
            'paymentMethodTypes'   => $this->get_enabled_payment_method_types(),
            'metadata'            => array(
                'customer_name'    => $customer_name,
                'customer_phone'   => (string) $order->get_billing_phone(),
                'billing_city'     => (string) $order->get_billing_city(),
                'billing_postcode' => (string) $order->get_billing_postcode(),
                'billing_country'  => (string) $order->get_billing_country(),
            ),
        ) );

        $response = wp_remote_post( $url, array(
            'timeout' => 30,
            'headers' => array( 'Content-Type' => 'application/json' ),
            'body'    => $body,
        ) );

        if ( is_wp_error( $response ) ) {
            wc_add_notice( __( 'Unable to start bank payment. Please try again.', 'zionpe-payments' ), 'error' );
            return array( 'result' => 'failure' );
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( empty( $data['success'] ) || empty( $data['clientSecret'] ) ) {
            $msg = isset( $data['message'] ) ? $data['message'] : __( 'Unable to start bank payment.', 'zionpe-payments' );
            wc_add_notice( $msg, 'error' );
            return array( 'result' => 'failure' );
        }

        $return_url = $this->get_return_url( $order );
        $transient_key = 'zionpe_redirect_' . $order->get_id() . '_' . $order->get_order_key();
        set_transient( $transient_key, array(
            'clientSecret'       => $data['clientSecret'],
            'returnUrl'          => $return_url,
            'publishableKey'     => isset( $data['publishableKey'] ) ? $data['publishableKey'] : '',
            'connectedAccountId' => isset( $data['connectedAccountId'] ) ? $data['connectedAccountId'] : '',
        ), 600 );

        $redirect_to = $order->get_checkout_payment_url( true );
        $redirect_to = add_query_arg( array(
            'zionpe_redirect' => '1',
            'order_id'        => $order->get_id(),
            'order_key'       => $order->get_order_key(),
        ), $redirect_to );

        return array(
            'result'   => 'success',
            'redirect' => $redirect_to,
        );
    }

    /**
     * AJAX: Return redirect data (client_secret, returnUrl, etc.) for Pay by Bank flow.
     * Verifies order_key before returning.
     */
    public function ajax_get_redirect_data() {
        $order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
        $order_key = isset( $_GET['order_key'] ) ? sanitize_text_field( wp_unslash( $_GET['order_key'] ) ) : '';
        if ( ! $order_id || ! $order_key ) {
            wp_send_json_error( array( 'message' => __( 'Invalid request.', 'zionpe-payments' ) ) );
        }
        $order = wc_get_order( $order_id );
        if ( ! $order || $order->get_order_key() !== $order_key ) {
            wp_send_json_error( array( 'message' => __( 'Order not found.', 'zionpe-payments' ) ) );
        }
        $transient_key = 'zionpe_redirect_' . $order_id . '_' . $order_key;
        $data = get_transient( $transient_key );
        if ( ! $data || empty( $data['clientSecret'] ) ) {
            wp_send_json_error( array( 'message' => __( 'Redirect session expired. Please place the order again.', 'zionpe-payments' ) ) );
        }
        delete_transient( $transient_key );
        wp_send_json_success( $data );
    }

    /**
     * On thank you page: if URL has payment_intent and redirect_status (return from Pay by Bank), verify and complete order.
     *
     * @param int $order_id
     */
    public function thankyou_handle_redirect_payment( $order_id ) {
        if ( ! $order_id ) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check
        $payment_intent = isset( $_GET['payment_intent'] ) ? sanitize_text_field( wp_unslash( $_GET['payment_intent'] ) ) : '';
        $redirect_status = isset( $_GET['redirect_status'] ) ? sanitize_text_field( wp_unslash( $_GET['redirect_status'] ) ) : '';
        if ( empty( $payment_intent ) || $redirect_status !== 'succeeded' ) {
            return;
        }
        $order = wc_get_order( $order_id );
        if ( ! $order || $order->get_payment_method() !== $this->id ) {
            return;
        }
        if ( $order->is_paid() ) {
            return;
        }
        $verify_result = $this->verify_payment( $payment_intent, $order );
        if ( is_wp_error( $verify_result ) ) {
            $order->add_order_note(
                sprintf(
                    /* translators: 1: Error message, 2: Stripe Payment Intent ID */
                    __( 'ZionPe payment verification failed on return from bank: %1$s (Payment Intent: %2$s)', 'zionpe-payments' ),
                    $verify_result->get_error_message(),
                    $payment_intent
                )
            );
            $order->save();
            return;
        }
        $order->payment_complete( $payment_intent );
        $order->add_order_note(
            sprintf(
                /* translators: %s: Stripe Payment Intent ID */
                __( 'ZionPe Pay by Bank payment completed. Payment Intent ID: %s', 'zionpe-payments' ),
                $payment_intent
            )
        );
        $order->update_meta_data( '_zionpe_payment_intent_id', $payment_intent );
        $order->save();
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

        $verify_body = wp_json_encode( array(
            'siteKey'         => $this->site_key,
            'paymentIntentId' => $payment_intent_id,
            'orderId'         => $order->get_id(),
            'orderTotal'      => $order->get_total(),
            'currency'        => $order->get_currency(),
        ) );

        $response = wp_remote_post( $url, array(
            'timeout' => 30,
            'headers' => $this->zionpe_signed_headers( $verify_body ),
            'body'    => $verify_body,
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

        $refund_body = wp_json_encode( array(
            'siteKey'         => $this->site_key,
            'paymentIntentId' => $payment_intent_id,
            'amount'          => $amount,
            'reason'          => $reason,
        ) );

        $response = wp_remote_post( $url, array(
            'timeout' => 30,
            'headers' => $this->zionpe_signed_headers( $refund_body ),
            'body'    => $refund_body,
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
    protected function log( $message ) {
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
