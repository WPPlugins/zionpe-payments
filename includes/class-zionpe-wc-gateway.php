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
        $this->title        = $this->resolve_checkout_title();
        $this->description  = $this->get_option( 'description', __( 'Pay securely using your credit or debit card.', 'zionpe-payments' ) );
        $this->enabled      = $this->get_option( 'enabled', 'yes' ); // Default to 'yes' to be available
        $this->debug_mode   = 'yes' === $this->get_option( 'debug', 'no' );
        
        // Get API credentials - prioritize main plugin settings
        $this->api_base_url = $this->get_api_url();
        $this->site_key     = $this->get_site_key();

        // Sandbox has to be readable from the payment providers list itself.
        // WooCommerce's own "Active" pill only says the gateway is switched on,
        // never which world it is switched on in, so a store quietly left in
        // sandbox would look completely normal there. This is the one place a
        // merchant scanning their gateways can see it. It is set after
        // init_settings() because the Site Key that carries the mode is a
        // setting, and it is not available any earlier.
        if ( $this->is_sandbox() ) {
            $this->method_title      .= ' ' . __( '(Sandbox)', 'zionpe-payments' );
            $this->method_description = __( 'SANDBOX: this store is not taking real payments. No card is charged and nothing reaches your payouts.', 'zionpe-payments' )
                . ' ' . $this->method_description;
        }

        // Actions
        add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
        add_action( 'wp_enqueue_scripts', array( $this, 'payment_scripts' ) );
        if ( 'zionpe' === $this->id ) {
            // Registered once, by the main gateway — the per-method gateways
            // share these handlers rather than stacking duplicates on them.
            add_action( 'admin_enqueue_scripts', array( $this, 'admin_settings_scripts' ) );
            // Guarded: a hook pointing at a method that is not there is a fatal
            // the moment it fires, and WordPress deactivates the plugin. Cheap
            // insurance against a bad edit taking a merchant's checkout offline.
            if ( method_exists( $this, 'ajax_wallet_status' ) ) {
                add_action( 'wp_ajax_zionpe_wallet_status', array( $this, 'ajax_wallet_status' ) );
            }
            if ( method_exists( $this, 'ajax_method_availability' ) ) {
                add_action( 'wp_ajax_zionpe_method_availability', array( $this, 'ajax_method_availability' ) );
            }
            add_action( 'woocommerce_api_zionpe_webhook', array( $this, 'webhook' ) );
            add_action( 'wp_ajax_zionpe_get_redirect_data', array( $this, 'ajax_get_redirect_data' ) );
            add_action( 'wp_ajax_nopriv_zionpe_get_redirect_data', array( $this, 'ajax_get_redirect_data' ) );
            add_action( 'woocommerce_thankyou', array( $this, 'thankyou_handle_redirect_payment' ), 5, 1 );
            add_filter( 'woocommerce_thankyou_order_received_text', array( $this, 'thankyou_text' ), 10, 2 );
            add_action( 'woocommerce_order_details_after_order_table', array( $this, 'render_bank_transfer_details' ), 10, 1 );
            add_action( 'woocommerce_email_after_order_table', array( $this, 'render_bank_transfer_details' ), 10, 1 );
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

    public function get_api_url() {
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
     * Is this store running against ZionPe's sandbox?
     *
     * The Site Key carries its own mode, so there is no separate switch for a
     * merchant to forget: paste the sandbox key and the whole store is in
     * sandbox, paste the live one and it is live. Anything that is not
     * explicitly a sandbox key is treated as live, which is the safe direction
     * to be wrong in.
     */
    public function is_sandbox() {
        return self::key_is_sandbox( $this->get_site_key() );
    }

    /** Static form, so the admin screens can ask without building a gateway. */
    public static function key_is_sandbox( $site_key ) {
        $site_key = (string) $site_key;
        return 0 === strpos( $site_key, 'zionpe_sandbox_' ) || 0 === strpos( $site_key, 'zionpe_test_' );
    }

    /**
     * Get Site Key from various sources
     */
    public function get_site_key() {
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
    public function get_site_secret() {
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

        // Credentials typed here also fill in the ZionPe settings page. A
        // merchant should never have to enter the same key twice, and support
        // should never have to ask "which screen did you put it on?".
        $mirror = array(
            'zionpe_api_key'      => $this->get_option( 'site_key', '' ),
            'zionpe_site_secret'  => $this->get_option( 'site_secret', '' ),
            'zionpe_api_base_url' => $this->get_option( 'api_base_url', '' ),
        );
        foreach ( $mirror as $option_name => $value ) {
            if ( '' !== trim( (string) $value ) && get_option( $option_name, '' ) !== $value ) {
                update_option( $option_name, $value );
            }
        }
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
                'message' => __( 'Site Secret verified. Signed requests are active and working. Refunds and full-security payment verification are enabled.', 'zionpe-payments' ),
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
                'description' => __( 'Apple Pay / Google Pay buttons on your product, cart and checkout pages. The shopper taps once and their wallet supplies the email and delivery address. WooCommerce prices the order: shipping, tax, fees and coupons are all calculated by your store, never by the wallet. Choose where the buttons appear:', 'zionpe-payments' ),
            ),
            'express_on_product' => array(
                'title'   => __( 'Product page', 'zionpe-payments' ),
                'type'    => 'checkbox',
                'label'   => __( 'Show the express button on product pages (buy one item without the cart)', 'zionpe-payments' ),
                'default' => 'no',
            ),
            'express_on_cart' => array(
                'title'   => __( 'Cart page', 'zionpe-payments' ),
                'type'    => 'checkbox',
                'label'   => __( 'Show the express button on the cart page', 'zionpe-payments' ),
                'default' => 'no',
            ),
            'express_on_checkout' => array(
                'title'       => __( 'Checkout page', 'zionpe-payments' ),
                'type'        => 'checkbox',
                'label'       => __( 'Show the express button on the checkout page', 'zionpe-payments' ),
                'default'     => 'no',
                'description' => __( 'All three require Apple Pay or Google Pay to be switched on above.', 'zionpe-payments' ),
            ),
            'express_button_theme' => array(
                'title'   => __( 'Button colour', 'zionpe-payments' ),
                'type'    => 'select',
                'default' => 'black',
                'options' => array(
                    'black' => __( 'Black', 'zionpe-payments' ),
                    'white' => __( 'White', 'zionpe-payments' ),
                ),
            ),
            'express_button_height' => array(
                'title'       => __( 'Button height', 'zionpe-payments' ),
                'type'        => 'select',
                'default'     => '48',
                'options'     => array(
                    '40' => __( 'Small (40px)', 'zionpe-payments' ),
                    '48' => __( 'Medium (48px)', 'zionpe-payments' ),
                    '55' => __( 'Large (55px)', 'zionpe-payments' ),
                ),
                'description' => __( 'Match the button to your theme\'s buttons.', 'zionpe-payments' ),
            ),
            'express_button_width' => array(
                'title'   => __( 'Button width', 'zionpe-payments' ),
                'type'    => 'select',
                'default' => 'full',
                'options' => array(
                    'full'   => __( 'Full width', 'zionpe-payments' ),
                    'auto'   => __( 'Fit content (left aligned)', 'zionpe-payments' ),
                    'center' => __( 'Fit content (centred)', 'zionpe-payments' ),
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
        // The same field is rendered on TWO screens — the WooCommerce gateway
        // settings and ZionPe → Payment methods. Enqueuing only for the first
        // is why dragging did nothing on the ZionPe page.
        $on_zionpe_page = ( 'toplevel_page_zionpe-payments' === $hook );

        if ( 'woocommerce_page_wc-settings' === $hook ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check
            $section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
            if ( $this->id !== $section ) {
                return;
            }
        } elseif ( ! $on_zionpe_page ) {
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
     * Method icons for the WooCommerce providers list and the checkout title —
     * the merchant sees at a glance what this gateway actually offers, the same
     * way the Woo row shows its card/wallet marks.
     *
     * @return string
     */
    public function get_icon() {
        if ( ! class_exists( 'Zionpe_Payment_Methods' ) ) {
            return parent::get_icon();
        }
        $html = '';
        if ( $this->icon ) {
            $html .= '<img src="' . esc_attr( $this->icon ) . '" alt="' . esc_attr( $this->method_title ) . '" style="max-height:26px;width:auto;vertical-align:middle;border-radius:6px;" />';
        }
        foreach ( $this->get_own_checkout_method_ids() as $id ) {
            $url = Zionpe_Payment_Methods::icon_url( $id );
            if ( ! $url ) {
                continue;
            }
            $catalogue = Zionpe_Payment_Methods::catalogue();
            $label     = isset( $catalogue[ $id ]['label'] ) ? $catalogue[ $id ]['label'] : $id;
            $html     .= '<img src="' . esc_attr( $url ) . '" alt="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '" style="max-height:24px;width:auto;margin-left:4px;vertical-align:middle;" />';
        }
        return apply_filters( 'woocommerce_gateway_icon', $html, $this->id );
    }

    /**
     * Settings field: sortable list of methods with a switch each.
     *
     * @param string $key  Field key.
     * @param array  $data Field data.
     * @return string
     */
    public function generate_zionpe_methods_html( $key, $data ) {
        if ( ! class_exists( 'Zionpe_Payment_Methods' ) ) {
            return '';
        }
        $field_key = $this->get_field_key( $key );
        $catalogue = Zionpe_Payment_Methods::catalogue();
        $methods   = $this->get_payment_methods();

        ob_start();
        ?>
        <tr valign="top">
            <td colspan="2" style="padding-left:0;">
                <style>
                    .zionpe-methods{max-width:760px;margin:0;padding:0;list-style:none;border:1px solid #dcdcde;border-radius:8px;overflow:hidden;background:#fff}
                    .zionpe-methods li{display:flex;align-items:center;gap:14px;padding:14px 16px;border-bottom:1px solid #f0f0f1;background:#fff}
                    .zionpe-methods li:last-child{border-bottom:0}
                    .zionpe-methods li.zionpe-dragging{background:#f6f7f7;box-shadow:0 2px 8px rgba(0,0,0,.12)}
                    .zionpe-drag{cursor:grab;color:#a7aaad;font-size:16px;line-height:1;user-select:none}
                    .zionpe-drag:active{cursor:grabbing}
                    .zionpe-methods img{width:40px;height:28px;flex:0 0 40px}
                    .zionpe-method-text{flex:1 1 auto;min-width:0}
                    .zionpe-method-text strong{display:block;font-size:13px;color:#1d2327}
                    .zionpe-method-text span{display:block;font-size:12px;color:#646970;margin-top:2px}
                    .zionpe-switch{position:relative;display:inline-block;width:40px;height:22px;flex:0 0 40px}
                    .zionpe-switch input{opacity:0;width:0;height:0;position:absolute}
                    .zionpe-slider{position:absolute;inset:0;background:#c3c4c7;border-radius:22px;transition:.15s;cursor:pointer}
                    .zionpe-slider:before{content:"";position:absolute;height:16px;width:16px;left:3px;top:3px;background:#fff;border-radius:50%;transition:.15s}
                    .zionpe-switch input:checked + .zionpe-slider{background:#2271b1}
                    .zionpe-switch input:checked + .zionpe-slider:before{transform:translateX(18px)}
                    .zionpe-switch input:focus + .zionpe-slider{box-shadow:0 0 0 2px #f0f6fc,0 0 0 4px #2271b1}
                    .zionpe-methods-note{max-width:760px;margin:10px 0 0;color:#646970;font-size:12px}
                    .zionpe-methods li.zionpe-unsupported{opacity:.55}
                    .zionpe-methods li.zionpe-unsupported .zionpe-drag{visibility:hidden}
                    .zionpe-pill{display:inline-block;margin-left:8px;padding:1px 7px;border-radius:999px;font-size:10px;font-style:normal;font-weight:600;vertical-align:middle}
                    .zionpe-pill.ok{background:#edfaef;color:#00450c;border:1px solid #b8e6bf}
                    .zionpe-pill.bad{background:#fcf0f1;color:#8a2424;border:1px solid #f1c1c4}
                    .zionpe-pill.wait{background:#f6f7f7;color:#646970;border:1px solid #dcdcde}
                    .zionpe-pill.soon{background:#f0f6fc;color:#0b4a75;border:1px solid #c5d9ea}
                    .zionpe-reason{display:block;font-size:11px;color:#8a2424;margin-top:3px}
                </style>
                <ul class="zionpe-methods" id="zionpe-methods-list">
                    <?php foreach ( $methods as $method ) : ?>
                        <?php
                        $id   = $method['id'];
                        $meta = isset( $catalogue[ $id ] ) ? $catalogue[ $id ] : null;
                        if ( ! $meta ) {
                            continue;
                        }
                        $icon = Zionpe_Payment_Methods::icon_url( $id );
                        ?>
                        <?php $supported = Zionpe_Payment_Methods::is_supported( $id ); ?>
                        <li data-method="<?php echo esc_attr( $id ); ?>" class="<?php echo $supported ? '' : 'zionpe-unsupported'; ?>">
                            <span class="zionpe-drag" aria-hidden="true">&#x2630;</span>
                            <?php if ( $icon ) : ?>
                                <img src="<?php echo esc_attr( $icon ); ?>" alt="" />
                            <?php endif; ?>
                            <span class="zionpe-method-text">
                                <strong>
                                    <?php echo esc_html( $meta['label'] ); ?>
                                    <?php if ( ! $supported ) : ?>
                                        <em class="zionpe-pill soon"><?php esc_html_e( 'Coming soon', 'zionpe-payments' ); ?></em>
                                    <?php else : ?>
                                        <em class="zionpe-pill wait zionpe-avail" data-for="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Checking…', 'zionpe-payments' ); ?></em>
                                    <?php endif; ?>
                                </strong>
                                <span><?php echo esc_html( $meta['description'] ); ?></span>
                                <span class="zionpe-reason" data-for="<?php echo esc_attr( $id ); ?>"></span>
                            </span>
                            <label class="zionpe-switch">
                                <input
                                    type="checkbox"
                                    class="zionpe-method-toggle"
                                    <?php checked( $supported && ! empty( $method['enabled'] ) ); ?>
                                    <?php disabled( ! $supported ); ?>
                                    aria-label="<?php echo esc_attr( $meta['label'] ); ?>"
                                />
                                <span class="zionpe-slider"></span>
                            </label>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <p class="zionpe-methods-note">
                    <?php esc_html_e( 'Apple Pay and Google Pay need card payments switched on, because they are card wallets. Both only appear on devices that support them (Apple Pay on Safari/iOS, Google Pay on Chrome/Android).', 'zionpe-payments' ); ?>
                </p>
                <input type="hidden" name="<?php echo esc_attr( $field_key ); ?>" id="<?php echo esc_attr( $field_key ); ?>" value="<?php echo esc_attr( wp_json_encode( $methods ) ); ?>" />
                <script>
                // Deliberately on DOM ready: jQuery UI Sortable is printed in
                // the footer, so an inline IIFE here runs BEFORE it exists and
                // silently skipped the drag setup.
                jQuery(function($){
                    var $list = $('#zionpe-methods-list');
                    var $input = $('#<?php echo esc_js( $field_key ); ?>');
                    if (!$list.length) { return; }
                    function sync() {
                        var out = [];
                        $list.children('li').each(function(){
                            out.push({
                                id: $(this).data('method'),
                                enabled: $(this).find('.zionpe-method-toggle').is(':checked')
                            });
                        });
                        $input.val(JSON.stringify(out));
                    }
                    if ($.fn.sortable) {
                        $list.sortable({
                            handle: '.zionpe-drag',
                            axis: 'y',
                            placeholder: 'zionpe-dragging',
                            start: function(e, ui){ ui.item.addClass('zionpe-dragging'); },
                            stop: function(e, ui){ ui.item.removeClass('zionpe-dragging'); sync(); }
                        });
                    }
                    $list.on('change', '.zionpe-method-toggle', sync);
                    sync();

                    // What the merchant switched on is a wish; what their Stripe
                    // account can actually do is the fact. Show the fact.
                    $.post(ajaxurl, {
                        action: 'zionpe_method_availability',
                        nonce: '<?php echo esc_js( wp_create_nonce( 'zionpe_wallet_status' ) ); ?>'
                    }).done(function(res){
                        var d = (res && res.data) || {};
                        var methods = d.methods || {};
                        $list.find('.zionpe-avail').each(function(){
                            var id = $(this).data('for');
                            var info = methods[id];
                            var $reason = $list.find('.zionpe-reason[data-for="' + id + '"]');
                            if (!info) {
                                $(this).remove();
                                return;
                            }
                            // "Pay by Bank" is a different rail per country —
                            // say which one this account actually uses.
                            if (info.label) {
                                $list.find('li[data-method="' + id + '"] .zionpe-method-text > span').first().text(info.label);
                            }
                            if (info.available) {
                                $(this).attr('class', 'zionpe-pill ok zionpe-avail').text('<?php echo esc_js( __( 'Active on your ZionPe account', 'zionpe-payments' ) ); ?>');
                                $reason.text('');
                            } else {
                                $(this).attr('class', 'zionpe-pill bad zionpe-avail').text('<?php echo esc_js( __( 'Not available', 'zionpe-payments' ) ); ?>');
                                $reason.text(info.reason || '');
                            }
                        });
                    }).fail(function(){
                        $list.find('.zionpe-avail').remove();
                    });
                });
                </script>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * Settings field: Apple Pay readiness panel.
     *
     * Apple Pay is the one method a merchant cannot debug alone — it needs a
     * domain registered with Stripe AND Apple able to read the association file
     * on their store. Before this panel, a merchant who switched Apple Pay on
     * simply never saw the button and had no way to find out why.
     *
     * @param string $key  Field key.
     * @param array  $data Field data.
     * @return string
     */
    public function generate_zionpe_wallet_status_html( $key, $data ) {
        $domain = wp_parse_url( home_url(), PHP_URL_HOST );
        ob_start();
        ?>
        <tr valign="top">
            <td colspan="2" style="padding-left:0;">
                <h3 style="margin:22px 0 10px;font-size:14px;"><?php echo esc_html( isset( $data['title'] ) ? $data['title'] : '' ); ?></h3>
                <style>
                    .zionpe-wallet-panel{max-width:760px;border:1px solid #dcdcde;border-radius:8px;background:#fff;padding:16px}
                    .zionpe-wallet-row{display:flex;align-items:flex-start;gap:10px;padding:8px 0;border-bottom:1px solid #f0f0f1;font-size:13px}
                    .zionpe-wallet-row:last-of-type{border-bottom:0}
                    .zionpe-wallet-row b{flex:0 0 220px;font-weight:600;color:#1d2327}
                    .zionpe-pill{display:inline-block;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:600}
                    .zionpe-pill.ok{background:#edfaef;color:#00450c;border:1px solid #b8e6bf}
                    .zionpe-pill.bad{background:#fcf0f1;color:#8a2424;border:1px solid #f1c1c4}
                    .zionpe-pill.wait{background:#fcf9e8;color:#674600;border:1px solid #f0e2a1}
                    .zionpe-wallet-actions{margin-top:14px;display:flex;align-items:center;gap:10px}
                    .zionpe-wallet-note{color:#646970;font-size:12px;margin:6px 0 0}
                </style>
                <div class="zionpe-wallet-panel" id="zionpe-wallet-panel" data-domain="<?php echo esc_attr( $domain ); ?>">
                    <div class="zionpe-wallet-row">
                        <b><?php esc_html_e( 'Store domain', 'zionpe-payments' ); ?></b>
                        <span><code><?php echo esc_html( $domain ); ?></code></span>
                    </div>
                    <div class="zionpe-wallet-row">
                        <b><?php esc_html_e( 'Verification file', 'zionpe-payments' ); ?></b>
                        <span id="zionpe-wallet-file"><span class="zionpe-pill wait"><?php esc_html_e( 'Checking…', 'zionpe-payments' ); ?></span></span>
                    </div>
                    <div class="zionpe-wallet-row">
                        <b><?php esc_html_e( 'Registered with Stripe', 'zionpe-payments' ); ?></b>
                        <span id="zionpe-wallet-registered"><span class="zionpe-pill wait"><?php esc_html_e( 'Checking…', 'zionpe-payments' ); ?></span></span>
                    </div>
                    <div class="zionpe-wallet-row">
                        <b><?php esc_html_e( 'Apple Pay', 'zionpe-payments' ); ?></b>
                        <span id="zionpe-wallet-applepay"><span class="zionpe-pill wait"><?php esc_html_e( 'Checking…', 'zionpe-payments' ); ?></span></span>
                    </div>
                    <div class="zionpe-wallet-row">
                        <b><?php esc_html_e( 'Google Pay / Link', 'zionpe-payments' ); ?></b>
                        <span id="zionpe-wallet-other"><span class="zionpe-pill wait"><?php esc_html_e( 'Checking…', 'zionpe-payments' ); ?></span></span>
                    </div>
                    <div class="zionpe-wallet-actions">
                        <button type="button" class="button button-primary" id="zionpe-wallet-activate"><?php esc_html_e( 'Activate Apple Pay', 'zionpe-payments' ); ?></button>
                        <button type="button" class="button" id="zionpe-wallet-recheck"><?php esc_html_e( 'Re-check', 'zionpe-payments' ); ?></button>
                        <span id="zionpe-wallet-busy" style="display:none;color:#646970;font-size:12px;"><?php esc_html_e( 'Talking to Stripe…', 'zionpe-payments' ); ?></span>
                    </div>
                    <p class="zionpe-wallet-note">
                        <?php esc_html_e( 'Apple Pay appears at checkout only when all three rows above are green and the shopper is on Safari or iOS with a card in Wallet. Google Pay does not need registration.', 'zionpe-payments' ); ?>
                    </p>
                </div>
                <script>
                jQuery(function($){
                    var $panel = $('#zionpe-wallet-panel');
                    if (!$panel.length) { return; }
                    function pill(state, text){
                        return '<span class="zionpe-pill ' + state + '">' + text + '</span>';
                    }
                    function run(action){
                        $('#zionpe-wallet-busy').show();
                        $.post(ajaxurl, {
                            action: 'zionpe_wallet_status',
                            mode: action,
                            nonce: '<?php echo esc_js( wp_create_nonce( 'zionpe_wallet_status' ) ); ?>'
                        }).done(function(res){
                            var d = (res && res.data) || {};
                            $('#zionpe-wallet-file').html(d.fileServed
                                ? pill('ok', '<?php echo esc_js( __( 'Served', 'zionpe-payments' ) ); ?>')
                                : pill('bad', '<?php echo esc_js( __( 'Not reachable', 'zionpe-payments' ) ); ?>'));
                            $('#zionpe-wallet-registered').html(d.registered
                                ? pill('ok', '<?php echo esc_js( __( 'Registered', 'zionpe-payments' ) ); ?>')
                                : pill('bad', '<?php echo esc_js( __( 'Not registered', 'zionpe-payments' ) ); ?>'));
                            var ap = (d.applePay && d.applePay.status) || 'unknown';
                            $('#zionpe-wallet-applepay').html(
                                (ap === 'active' ? pill('ok', '<?php echo esc_js( __( 'Ready to use', 'zionpe-payments' ) ); ?>') : pill('bad', '<?php echo esc_js( __( 'Not active', 'zionpe-payments' ) ); ?>'))
                                + (d.applePay && d.applePay.reason ? ' <span style="color:#8a2424">' + d.applePay.reason + '</span>' : '')
                            );
                            var gp = (d.googlePay && d.googlePay.status) || 'unknown';
                            var lk = (d.link && d.link.status) || 'unknown';
                            $('#zionpe-wallet-other').html(
                                (gp === 'active' ? pill('ok','Google Pay ✓') : pill('wait','Google Pay —')) + ' ' +
                                (lk === 'active' ? pill('ok','Link ✓') : pill('wait','Link —'))
                            );
                            if (d.message) { $('#zionpe-wallet-other').append(' <span style="color:#8a2424">' + d.message + '</span>'); }
                        }).fail(function(){
                            $('#zionpe-wallet-applepay').html(pill('bad', '<?php echo esc_js( __( 'Could not reach ZionPe', 'zionpe-payments' ) ); ?>'));
                        }).always(function(){
                            $('#zionpe-wallet-busy').hide();
                        });
                    }
                    $('#zionpe-wallet-activate').on('click', function(){ run('register'); });
                    $('#zionpe-wallet-recheck').on('click', function(){ run('status'); });
                    run('status');
                });
                </script>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    /**
     * AJAX: report Apple Pay readiness (and optionally register the domain).
     */
    public function ajax_wallet_status() {
        check_ajax_referer( 'zionpe_wallet_status', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => __( 'Not allowed.', 'zionpe-payments' ) ), 403 );
        }

        $mode   = isset( $_POST['mode'] ) && 'register' === $_POST['mode'] ? 'register' : 'status';
        $domain = wp_parse_url( home_url(), PHP_URL_HOST );

        // Can Apple actually read the association file on THIS store? Checking
        // it here (rather than trusting the plugin is installed) catches
        // caching plugins, security rules and CDNs that swallow /.well-known/.
        $file_served = false;
        $probe       = wp_remote_get(
            home_url( '/.well-known/apple-developer-merchantid-domain-association' ),
            array( 'timeout' => 10, 'sslverify' => false )
        );
        if ( ! is_wp_error( $probe ) && 200 === (int) wp_remote_retrieve_response_code( $probe ) ) {
            $file_served = strlen( trim( wp_remote_retrieve_body( $probe ) ) ) > 20;
        }

        $site_key = $this->get_site_key();
        if ( empty( $site_key ) ) {
            wp_send_json_success(
                array(
                    'fileServed' => $file_served,
                    'registered' => false,
                    'applePay'   => array( 'status' => 'inactive', 'reason' => __( 'Add your ZionPe Site Key first.', 'zionpe-payments' ) ),
                )
            );
        }

        $response = wp_remote_post(
            rtrim( $this->get_api_url(), '/' ) . '/wp/checkout/wallet-status',
            array(
                'timeout' => 20,
                'headers' => array( 'Content-Type' => 'application/json' ),
                'body'    => wp_json_encode(
                    array(
                        'siteKey' => $site_key,
                        'domain'  => $domain,
                        'action'  => $mode,
                    )
                ),
            )
        );

        if ( is_wp_error( $response ) ) {
            wp_send_json_success(
                array(
                    'fileServed' => $file_served,
                    'registered' => false,
                    'applePay'   => array( 'status' => 'unknown', 'reason' => $response->get_error_message() ),
                )
            );
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $data ) || empty( $data['success'] ) ) {
            wp_send_json_success(
                array(
                    'fileServed' => $file_served,
                    'registered' => false,
                    'applePay'   => array(
                        'status' => 'unknown',
                        'reason' => isset( $data['message'] ) ? $data['message'] : __( 'ZionPe could not read the status.', 'zionpe-payments' ),
                    ),
                )
            );
        }

        wp_send_json_success(
            array(
                'fileServed' => $file_served,
                'registered' => ! empty( $data['registered'] ),
                'applePay'   => isset( $data['applePay'] ) ? $data['applePay'] : array( 'status' => 'unknown' ),
                'googlePay'  => isset( $data['googlePay'] ) ? $data['googlePay'] : array( 'status' => 'unknown' ),
                'link'       => isset( $data['link'] ) ? $data['link'] : array( 'status' => 'unknown' ),
            )
        );
    }

    /**
     * AJAX: which methods the merchant's Stripe account can actually do.
     */
    public function ajax_method_availability() {
        check_ajax_referer( 'zionpe_wallet_status', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( array( 'message' => __( 'Not allowed.', 'zionpe-payments' ) ), 403 );
        }

        $site_key = $this->get_site_key();
        if ( empty( $site_key ) ) {
            wp_send_json_success( array( 'methods' => array() ) );
        }

        $response = wp_remote_post(
            rtrim( $this->get_api_url(), '/' ) . '/wp/checkout/method-availability',
            array(
                'timeout' => 20,
                'headers' => array( 'Content-Type' => 'application/json' ),
                'body'    => wp_json_encode(
                    array(
                        'siteKey'  => $site_key,
                        'currency' => get_woocommerce_currency(),
                    )
                ),
            )
        );

        if ( is_wp_error( $response ) ) {
            wp_send_json_success( array( 'methods' => array() ) );
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $data ) || empty( $data['success'] ) ) {
            wp_send_json_success( array( 'methods' => array() ) );
        }

        wp_send_json_success(
            array(
                'country'  => isset( $data['country'] ) ? $data['country'] : '',
                'currency' => isset( $data['currency'] ) ? $data['currency'] : '',
                'methods'  => isset( $data['methods'] ) ? $data['methods'] : array(),
            )
        );
    }

    /**
     * Settings field: validate the sortable list before saving.
     *
     * @param string $key   Field key.
     * @param string $value Posted value.
     * @return string JSON
     */
    public function validate_zionpe_methods_field( $key, $value ) {
        if ( ! class_exists( 'Zionpe_Payment_Methods' ) ) {
            return '';
        }
        $normalized = Zionpe_Payment_Methods::normalize( wp_unslash( $value ) );
        return wp_json_encode( $normalized );
    }

    /**
     * What the shopper sees as the heading of the ZionPe option.
     *
     * The methods live inside this one option, so the heading has to describe
     * the group, not one member of it: with the legacy default "Credit/Debit
     * Card" as the heading, a Google Pay row nested under it read as though
     * Google Pay were a type of card. A merchant's own title always wins.
     *
     * @return string
     */
    protected function resolve_checkout_title() {
        $saved  = trim( (string) $this->get_option( 'title', '' ) );
        $legacy = array( '', 'Credit/Debit Card', __( 'Credit/Debit Card', 'zionpe-payments' ) );
        if ( ! in_array( $saved, $legacy, true ) ) {
            return $saved; // merchant chose their own wording
        }

        if ( ! class_exists( 'Zionpe_Payment_Methods' ) ) {
            return __( 'Credit/Debit Card', 'zionpe-payments' );
        }

        $ids       = $this->get_own_checkout_method_ids();
        $catalogue = Zionpe_Payment_Methods::catalogue();

        // Exactly one method: name it, and the shopper sees a single honest
        // option ("Klarna", "Credit/Debit Card").
        if ( count( $ids ) === 1 && isset( $catalogue[ $ids[0] ] ) ) {
            return $catalogue[ $ids[0] ]['label'];
        }

        // More than one — including a card plus its wallets — needs a heading
        // that covers all of them. Google Pay is not a kind of credit card.
        return __( 'ZionPe Payments', 'zionpe-payments' );
    }

    /**
     * Verify an express (wallet) payment and mark the order paid.
     *
     * The redirect back to the order-received page used to be the only thing
     * that completed an express order, so a shopper who closed the tab left a
     * paid charge attached to a pending order. The browser now calls this the
     * moment the wallet confirms, and the redirect is only a fallback.
     *
     * @param WC_Order $order             Order to complete.
     * @param string   $payment_intent_id Stripe PaymentIntent id.
     * @return true|WP_Error
     */
    public function complete_express_order( $order, $payment_intent_id ) {
        if ( ! $order || empty( $payment_intent_id ) ) {
            return new WP_Error( 'zionpe_bad_request', __( 'Missing order or payment.', 'zionpe-payments' ) );
        }
        if ( $order->is_paid() ) {
            return true;
        }

        $verified = $this->verify_payment( $payment_intent_id, $order );
        if ( is_wp_error( $verified ) ) {
            $order->add_order_note(
                sprintf(
                    /* translators: 1: error, 2: payment intent id */
                    __( 'ZionPe express payment could not be verified: %1$s (Payment Intent: %2$s)', 'zionpe-payments' ),
                    $verified->get_error_message(),
                    $payment_intent_id
                )
            );
            $order->save();
            return $verified;
        }

        if ( $this->complete_if_amount_matches( $order, $payment_intent_id, $verified ) ) {
            $order->add_order_note(
                sprintf(
                    /* translators: %s: payment intent id */
                    __( 'ZionPe express (Apple Pay / Google Pay) payment completed. Payment Intent: %s', 'zionpe-payments' ),
                    $payment_intent_id
                )
            );
        }
        $order->update_meta_data( '_zionpe_payment_intent_id', $payment_intent_id );
        $order->save();
        return true;
    }

    /**
     * Bank details as a readable order note.
     *
     * @param array $bt Stripe's display_bank_transfer_instructions.
     * @return string
     */
    protected function format_bank_transfer_note( $bt ) {
        $lines = array( __( 'Awaiting bank transfer. Details given to the customer:', 'zionpe-payments' ) );

        if ( ! empty( $bt['reference'] ) ) {
            /* translators: %s: payment reference */
            $lines[] = sprintf( __( 'Reference: %s', 'zionpe-payments' ), $bt['reference'] );
        }
        $addresses = isset( $bt['financial_addresses'] ) && is_array( $bt['financial_addresses'] ) ? $bt['financial_addresses'] : array();
        foreach ( $addresses as $address ) {
            $type = isset( $address['type'] ) ? $address['type'] : '';
            $info = isset( $address[ $type ] ) && is_array( $address[ $type ] ) ? $address[ $type ] : array();
            foreach ( $info as $label => $value ) {
                if ( is_scalar( $value ) ) {
                    $lines[] = ucwords( str_replace( '_', ' ', $label ) ) . ': ' . $value;
                }
            }
        }
        return implode( "\n", $lines );
    }

    /**
     * The thank-you page must not congratulate someone who has not paid yet.
     *
     * @param string   $text  Default text.
     * @param WC_Order $order Order.
     * @return string
     */
    public function thankyou_text( $text, $order ) {
        if ( ! $order || 0 !== strpos( (string) $order->get_payment_method(), 'zionpe' ) ) {
            return $text;
        }
        if ( $order->is_paid() || ! $order->get_meta( '_zionpe_bank_transfer' ) ) {
            return $text;
        }
        return __( 'Thank you. Your order is reserved and is waiting for your bank transfer. It completes automatically once the money arrives, usually within 0 to 3 business days.', 'zionpe-payments' );
    }

    /**
     * Repeat the bank details on the order-received page and in the customer
     * email: the shopper closed Stripe's dialog long before they reach their
     * banking app.
     *
     * @param WC_Order $order Order.
     */
    public function render_bank_transfer_details( $order ) {
        if ( ! $order || 0 !== strpos( (string) $order->get_payment_method(), 'zionpe' ) ) {
            return;
        }
        $raw = $order->get_meta( '_zionpe_bank_transfer' );
        if ( ! $raw || $order->is_paid() ) {
            return;
        }
        $bt = json_decode( $raw, true );
        if ( ! is_array( $bt ) ) {
            return;
        }

        $rows = array();
        if ( ! empty( $bt['reference'] ) ) {
            $rows[ __( 'Reference', 'zionpe-payments' ) ] = $bt['reference'];
        }
        $addresses = isset( $bt['financial_addresses'] ) && is_array( $bt['financial_addresses'] ) ? $bt['financial_addresses'] : array();
        foreach ( $addresses as $address ) {
            $type = isset( $address['type'] ) ? $address['type'] : '';
            $info = isset( $address[ $type ] ) && is_array( $address[ $type ] ) ? $address[ $type ] : array();
            foreach ( $info as $label => $value ) {
                if ( is_scalar( $value ) ) {
                    $rows[ ucwords( str_replace( '_', ' ', $label ) ) ] = $value;
                }
            }
        }
        if ( empty( $rows ) ) {
            return;
        }

        echo '<section class="zionpe-bank-transfer" style="margin:24px 0;padding:16px;border:1px solid #d5d8dc;border-radius:8px;">';
        echo '<h2 style="margin-top:0;">' . esc_html__( 'Complete your bank transfer', 'zionpe-payments' ) . '</h2>';
        echo '<p>' . esc_html__( 'Send the order total using these details. Your order completes automatically once the money arrives.', 'zionpe-payments' ) . '</p>';
        echo '<table class="woocommerce-table shop_table"><tbody>';
        foreach ( $rows as $label => $value ) {
            echo '<tr><th style="text-align:left;">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
        }
        echo '</tbody></table>';
        echo '</section>';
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

    // ─────────────────────────────────────────────────────────────────────
    // Pay with ZionPe (1.25.0)
    //
    // The shopper's saved ZionPe card lives with ZionPe, not with this store,
    // so the plugin cannot show it. It sends the shopper to ZionPe's hosted
    // sheet instead, which pays THIS order's own PaymentIntent (the one
    // create-intent made) and then comes back to the order-received page with
    // payment_intent + payment_intent_client_secret + redirect_status, exactly
    // like Stripe after 3D Secure. thankyou_handle_redirect_payment() records
    // it from there, verified with ZionPe like every other redirect payment.
    // Contract: ZionPe vault, PAY_WITH_ZIONPE_SCOPE.md §13.2.
    // ─────────────────────────────────────────────────────────────────────

    /** Order meta: the Pay with ZionPe intent for this order (id, sheet, amount). */
    const PWZ_META = '_zionpe_pwz_intent';

    /**
     * Is Pay with ZionPe on for this merchant, according to ZionPe?
     *
     * get-config answers payWithZionPe: { enabled } for the merchant's own
     * switch and their live key. Cached, so a checkout page never waits on
     * ZionPe more than once every 10 minutes.
     *
     * @param string $site_key     Site Key.
     * @param string $api_base_url ZionPe API base.
     * @param bool   $force        Skip the cache (settings screen).
     * @return array { status: on|off|sandbox|missing_key|unavailable|error, message: string }
     */
    public static function pwz_remote_status( $site_key, $api_base_url, $force = false ) {
        $site_key = trim( (string) $site_key );
        if ( '' === $site_key ) {
            return array( 'status' => 'missing_key', 'message' => '' );
        }
        // 1.26.3: a sandbox key asks ZionPe too (Pay with ZionPe works in sandbox, with test cards).
        $api_base_url = rtrim( (string) ( $api_base_url ? $api_base_url : 'https://zionpe.com/api' ), '/' );
        $cache_key    = 'zionpe_pwz_status_' . md5( $site_key . '|' . $api_base_url );
        if ( ! $force ) {
            $cached = get_transient( $cache_key );
            if ( is_array( $cached ) && isset( $cached['status'] ) ) {
                return $cached;
            }
        }

        $response = wp_remote_post(
            $api_base_url . '/wp/checkout/get-config',
            array(
                'timeout' => 5,
                'headers' => array( 'Content-Type' => 'application/json' ),
                'body'    => wp_json_encode( array( 'siteKey' => $site_key ) ),
            )
        );

        $result = array( 'status' => 'error', 'message' => '' );
        if ( is_wp_error( $response ) ) {
            $result['message'] = $response->get_error_message();
        } else {
            $body = json_decode( wp_remote_retrieve_body( $response ), true );
            if ( is_array( $body ) && ! empty( $body['success'] ) ) {
                if ( isset( $body['payWithZionPe'] ) && is_array( $body['payWithZionPe'] ) ) {
                    $result['status'] = ! empty( $body['payWithZionPe']['enabled'] ) ? 'on' : 'off';
                } else {
                    // ZionPe did not say: treat as not available rather than guess.
                    $result['status'] = 'unavailable';
                }
            } elseif ( is_array( $body ) && isset( $body['message'] ) ) {
                $result['message'] = sanitize_text_field( (string) $body['message'] );
            }
        }

        $ttl = in_array( $result['status'], array( 'on', 'off' ), true ) ? 10 * MINUTE_IN_SECONDS : 5 * MINUTE_IN_SECONDS;
        set_transient( $cache_key, $result, $ttl );
        return $result;
    }

    /** Merchant's own switch in ZionPe settings (on by default). */
    public static function pwz_setting_on() {
        return 'no' !== get_option( 'zionpe_pay_with_zionpe', 'yes' );
    }

    /**
     * Does the cart or order hold a subscription, a renewal or a payment
     * method change? Pay with ZionPe never pays those (§13.2 #5: a Pay with
     * ZionPe card is never a renewal card).
     *
     * @param WC_Order|null $order Order on the order-pay page, null for the cart.
     * @return bool
     */
    protected function pwz_is_recurring( $order = null ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check
        if ( isset( $_GET['change_payment_method'] ) ) {
            return true;
        }
        if ( $order ) {
            if ( function_exists( 'wcs_order_contains_subscription' ) && wcs_order_contains_subscription( $order, 'any' ) ) {
                return true;
            }
            if ( function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order ) ) {
                return true;
            }
            if ( function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order ) ) {
                return true;
            }
            return false;
        }
        if ( function_exists( 'wcs_cart_contains_subscription' ) && wcs_cart_contains_subscription() ) {
            return true;
        }
        if ( function_exists( 'wcs_cart_contains_renewal' ) && wcs_cart_contains_renewal() ) {
            return true;
        }
        if ( function_exists( 'wcs_cart_contains_resubscribe' ) && wcs_cart_contains_resubscribe() ) {
            return true;
        }
        return false;
    }

    /**
     * The order being paid on the order-pay page, or null.
     *
     * @return WC_Order|null
     */
    protected function pwz_order_pay_order() {
        if ( ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-pay' ) ) {
            return null;
        }
        global $wp;
        $order_id = isset( $wp->query_vars['order-pay'] ) ? absint( $wp->query_vars['order-pay'] ) : 0;
        $order    = $order_id ? wc_get_order( $order_id ) : null;
        return $order ? $order : null;
    }

    /**
     * Rules the shop itself decides, without asking ZionPe: the plugin
     * switch, a live key, https (the sheet only returns to https on the
     * shop's own domain), a total above zero, no subscription or renewal.
     *
     * @param WC_Order|null $order Order (order-pay or process_payment), null = cart.
     * @return bool
     */
    protected function pwz_local_rules_pass( $order = null ) {
        if ( 'zionpe' !== $this->id || ! self::pwz_setting_on() ) {
            return false;
        }
        // 1.26.2: ZionPe trusts this shop's address for Pay with ZionPe only on a
        // request signed with the Site Secret, so without one the button never shows.
        if ( '' === trim( (string) $this->get_site_secret() ) ) {
            return false;
        }
        if ( 0 !== strpos( wc_get_checkout_url(), 'https://' ) ) {
            return false;
        }
        if ( $order ) {
            if ( (float) $order->get_total() <= 0 ) {
                return false;
            }
        } else {
            if ( ! WC()->cart || (float) WC()->cart->get_total( 'edit' ) <= 0 ) {
                return false;
            }
        }
        return ! $this->pwz_is_recurring( $order );
    }

    /**
     * Show the Pay with ZionPe button here?
     *
     * @param WC_Order|null $order Order on the order-pay page, null for checkout.
     * @return bool
     */
    public function pwz_button_allowed( $order = null ) {
        if ( is_add_payment_method_page() ) {
            return false;
        }
        if ( ! $this->pwz_local_rules_pass( $order ) ) {
            return false;
        }
        // ZionPe said "not available" for an intent in this session (for
        // example the merchant's account cannot take it right now): keep the
        // normal methods only, for half an hour.
        if ( WC()->session ) {
            $refused_at = (int) WC()->session->get( 'zionpe_pwz_unavailable' );
            if ( $refused_at && ( time() - $refused_at ) < 30 * MINUTE_IN_SECONDS ) {
                return false;
            }
        }
        $status = self::pwz_remote_status( $this->get_site_key(), $this->get_api_url() );
        return 'on' === $status['status'];
    }

    /**
     * The Z mark (design §26.26), inline, in the button's text colour.
     *
     * @param int $px Width in px.
     * @return string
     */
    public static function pwz_mark_svg( $px = 22 ) {
        $px = (int) $px;
        $h  = (int) round( $px * 0.88 );
        return '<svg aria-hidden="true" focusable="false" viewBox="225 258 575 508" width="' . $px . '" height="' . $h . '" fill="currentColor" style="flex-shrink:0;display:block">'
            . '<path d="M513.68,268.51c-.05.86-2.89,74.72-91.07,164.63h-186.56c69.85-89.6,70.92-160.31,70.92-164.32l206.71-.3h0Z"/>'
            . '<path d="M781.25,268.51c0,1.02-4.06,106.71-153.87,219.3-176.2,132.44-178.23,262.25-178.23,267.68h-206.71c.41-6.8,8.43-109.6,153.92-219,176.2-132.39,178.23-262.2,178.23-267.68l206.66-.3Z"/>'
            . '<path d="M787.95,590.86c-70.05,89.75-71.17,160.67-71.17,164.63h-206.71c.3-5.69,5.89-77.67,91.37-164.63h186.51Z"/>'
            . '</svg>';
    }

    /**
     * Button markup for the classic checkout and the order-pay page. Black,
     * full width, 48px, the Z mark + "Pay with ZionPe", ABOVE the card form
     * and its Apple Pay / Google Pay (design §26.26).
     *
     * @return string
     */
    public static function pwz_button_html() {
        static $styles_printed = false;
        $out = '';
        if ( ! $styles_printed ) {
            $styles_printed = true;
            $out .= '<style>'
                . '.zionpe-pwz{margin:0 0 14px}'
                . '.zionpe-pwz-button{display:flex!important;align-items:center;justify-content:center;gap:10px;width:100%;height:48px;margin:0;padding:0 16px;border:0!important;border-radius:6px!important;background:#000!important;color:#fff!important;font-size:17px;font-weight:600;line-height:1;letter-spacing:0;text-transform:none;cursor:pointer;box-shadow:none!important}'
                . '.zionpe-pwz-button:hover{background:#1F2937!important}'
                . '.zionpe-pwz-button:focus-visible{outline:2px solid #9CA3AF;outline-offset:2px}'
                . '.zionpe-pwz-button[disabled]{opacity:.7;cursor:wait}'
                . '.zionpe-pwz-or{display:flex;align-items:center;gap:12px;margin:14px 0 0;font-size:12px;color:#6b7280}'
                . '.zionpe-pwz-or:before,.zionpe-pwz-or:after{content:"";flex:1;height:1px;background:#e5e7eb}'
                . '</style>';
        }
        $out .= '<div class="zionpe-pwz">'
            . '<button type="button" class="zionpe-pwz-button" data-zionpe-pwz="1" aria-label="' . esc_attr__( 'Pay with ZionPe', 'zionpe-payments' ) . '">'
            . self::pwz_mark_svg( 22 )
            . '<span>' . esc_html__( 'Pay with ZionPe', 'zionpe-payments' ) . '</span>'
            . '</button>'
            . '<div class="zionpe-pwz-or"><span>' . esc_html__( 'Or pay another way', 'zionpe-payments' ) . '</span></div>'
            . '</div>';
        return $out;
    }

    /**
     * Pay with ZionPe from process_payment(): get this order's intent (reuse
     * the one already made for it, or ask create-intent for a new one), then
     * send the shopper to ZionPe's sheet in the same tab.
     *
     * Nothing is recorded here. The order stays pending until the shopper
     * comes back paid (thank-you page) or ZionPe's settlement callback says so.
     *
     * @param WC_Order $order Order.
     * @return array
     */
    protected function process_payment_pwz_flow( $order ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified by WooCommerce
        $from_order_pay = isset( $_POST['woocommerce_pay'] );
        $back_base      = $from_order_pay ? $order->get_checkout_payment_url() : wc_get_checkout_url();
        $redirect       = $this->pwz_sheet_redirect( $order, $back_base );
        if ( is_wp_error( $redirect ) ) {
            wc_add_notice( $redirect->get_error_message(), 'error' );
            $out = array( 'result' => 'failure' );
            if ( 'zionpe_pwz_unavailable' === $redirect->get_error_code() ) {
                $out['zionpe_pwz_unavailable'] = 'yes';
            }
            return $out;
        }
        return array(
            'result'   => 'success',
            'redirect' => $redirect,
        );
    }

    /**
     * The URL of ZionPe's sheet for this order, with return / back in the
     * fragment. Shared by checkout, order-pay and the product / cart page
     * (1.26.0), so there is one way an order reaches the sheet.
     *
     * @param WC_Order $order     Order.
     * @param string   $back_base Page "Back to the store" returns to.
     * @return string|WP_Error
     */
    public function pwz_sheet_redirect( $order, $back_base ) {
        $not_now = __( 'Pay with ZionPe is not available for this order. Please pay another way.', 'zionpe-payments' );

        if ( ! $this->pwz_local_rules_pass( $order ) ) {
            return new WP_Error( 'zionpe_pwz_rules', $not_now );
        }

        $return_url = $this->get_return_url( $order );
        $back_url   = add_query_arg(
            array(
                'zionpe_pwz_order' => $order->get_id(),
                'zionpe_pwz_key'   => $order->get_order_key(),
            ),
            $back_base
        );
        if ( 0 !== strpos( $return_url, 'https://' ) || 0 !== strpos( $back_url, 'https://' ) ) {
            return new WP_Error( 'zionpe_pwz_rules', $not_now );
        }

        // Reuse this order's intent when nothing about the amount changed. A
        // released intent was cancelled by ZionPe, so its meta is gone (see
        // handle_pwz_back() and the settlement callback) and a fresh one is made.
        $amount   = (float) $order->get_total();
        $currency = $order->get_currency();
        $saved    = $order->get_meta( self::PWZ_META );
        $saved    = is_array( $saved ) ? $saved : array();
        $sheet    = '';
        // The sheet lets only the intent's customer email pay, so a changed
        // email needs a fresh intent too.
        $email = strtolower( trim( (string) $order->get_billing_email() ) );
        if ( ! empty( $saved['sheet_url'] ) && isset( $saved['amount'], $saved['currency'], $saved['email'] )
            && abs( (float) $saved['amount'] - $amount ) < 0.005 && $saved['currency'] === $currency
            && $saved['email'] === $email ) {
            $sheet = (string) $saved['sheet_url'];
        }

        if ( '' === $sheet ) {
            // Card only: the sheet pays by card, and an intent that cannot
            // take a card is never offered Pay with ZionPe. Never
            // setupFutureUsage: a Pay with ZionPe card is never a renewal card.
            $data = $this->create_order_intent( $order, array( 'card' ) );
            if ( is_wp_error( $data ) ) {
                return $data;
            }
            $pwz = isset( $data['pay_with_zionpe'] ) && is_array( $data['pay_with_zionpe'] ) ? $data['pay_with_zionpe'] : array();
            $candidate = ! empty( $pwz['available'] ) && ! empty( $pwz['sheet_url'] ) ? (string) $pwz['sheet_url'] : '';
            if ( '' === $candidate || ! $this->pwz_sheet_url_ok( $candidate ) ) {
                // Hide the button for this session and let the shopper pay
                // with everything else; the order stays pending.
                if ( WC()->session ) {
                    WC()->session->set( 'zionpe_pwz_unavailable', time() );
                    WC()->session->set( 'refresh_totals', true );
                }
                $this->log( 'Pay with ZionPe not available for order ' . $order->get_id() );
                return new WP_Error( 'zionpe_pwz_unavailable', $not_now );
            }
            $sheet = $candidate;
            $order->update_meta_data(
                self::PWZ_META,
                array(
                    'id'        => isset( $data['paymentIntentId'] ) ? sanitize_text_field( (string) $data['paymentIntentId'] ) : $this->pwz_intent_from_sheet( $sheet ),
                    'sheet_url' => $sheet,
                    'amount'    => $amount,
                    'currency'  => $currency,
                    'email'     => $email,
                    'created'   => time(),
                )
            );
            $order->save();
        }

        // The fragment never reaches a server log; return/back ride in it.
        return $sheet
            . '&return=' . rawurlencode( $return_url )
            . '&back=' . rawurlencode( $back_url );
    }

    /**
     * The sheet must be ZionPe's own page on the same host as the API.
     *
     * @param string $url sheet_url from create-intent.
     * @return bool
     */
    protected function pwz_sheet_url_ok( $url ) {
        $sheet_host = wp_parse_url( $url, PHP_URL_HOST );
        $api_host   = wp_parse_url( $this->get_api_url(), PHP_URL_HOST );
        if ( 0 !== strpos( $url, 'https://' ) || ! $sheet_host || ! $api_host || false === strpos( $url, '#' ) ) {
            return false;
        }
        $sheet_host = preg_replace( '/^www\./', '', strtolower( $sheet_host ) );
        $api_host   = preg_replace( '/^www\./', '', strtolower( $api_host ) );
        return $sheet_host === $api_host;
    }

    /**
     * The PaymentIntent id inside a sheet URL (#pi=…).
     *
     * @param string $url Sheet URL.
     * @return string
     */
    protected function pwz_intent_from_sheet( $url ) {
        $fragment = (string) wp_parse_url( $url, PHP_URL_FRAGMENT );
        $params   = array();
        parse_str( $fragment, $params );
        return isset( $params['pi'] ) ? sanitize_text_field( (string) $params['pi'] ) : '';
    }

    /**
     * Pay with ZionPe (1.26.0): write the billing address the shopper's bank
     * checked for this payment on the order. verify-payment answers it as
     * billingAddress for a signed Pay with ZionPe payment (the card's
     * billing_details); the shopper's email and phone stay as they gave them.
     *
     * @param WC_Order $order    Order.
     * @param mixed    $verified verify-payment answer.
     */
    protected function pwz_write_bank_billing_address( $order, $verified ) {
        if ( ! is_array( $verified ) || empty( $verified['billingAddress'] ) || ! is_array( $verified['billingAddress'] ) ) {
            return;
        }
        $a       = $verified['billingAddress'];
        $country = isset( $a['country'] ) ? strtoupper( sanitize_text_field( (string) $a['country'] ) ) : '';
        $line1   = isset( $a['line1'] ) ? sanitize_text_field( (string) $a['line1'] ) : '';
        if ( '' === $country || '' === $line1 ) {
            return;
        }
        $name  = isset( $a['name'] ) ? trim( sanitize_text_field( (string) $a['name'] ) ) : '';
        $parts = '' !== $name ? preg_split( '/\s+/', $name, 2 ) : array();
        $state = isset( $a['state'] ) ? sanitize_text_field( (string) $a['state'] ) : '';
        // Same state rule as WooCommerce checkout: a name becomes its code.
        $states = WC()->countries ? WC()->countries->get_states( $country ) : array();
        if ( '' !== $state && is_array( $states ) && ! empty( $states ) ) {
            $by_name = array_change_key_case( array_flip( array_map( 'wc_strtoupper', $states ) ), CASE_UPPER );
            $upper   = wc_strtoupper( $state );
            if ( isset( $by_name[ $upper ] ) ) {
                $state = $by_name[ $upper ];
            } elseif ( isset( $states[ $upper ] ) ) {
                $state = $upper;
            }
        }
        $postcode = isset( $a['postal_code'] ) ? wc_format_postcode( sanitize_text_field( (string) $a['postal_code'] ), $country ) : '';

        if ( ! empty( $parts[0] ) ) {
            $order->set_billing_first_name( $parts[0] );
            $order->set_billing_last_name( isset( $parts[1] ) ? $parts[1] : '' );
        }
        $order->set_billing_address_1( $line1 );
        $order->set_billing_address_2( isset( $a['line2'] ) ? sanitize_text_field( (string) $a['line2'] ) : '' );
        $order->set_billing_city( isset( $a['city'] ) ? sanitize_text_field( (string) $a['city'] ) : '' );
        $order->set_billing_state( $state );
        $order->set_billing_postcode( $postcode );
        $order->set_billing_country( $country );
        $order->add_order_note( __( 'Billing address from the card the bank approved (Pay with ZionPe).', 'zionpe-payments' ) );
    }

    /**
     * The shopper came back from the sheet without paying ("Back to the
     * store"). back carries the order id + key; the sheet adds zionpe_pwz.
     *
     * cancelled: nothing changes, the order stays pending and the intent can
     * be reused. released: ZionPe cancelled the intent after a refused try, so
     * forget it (the next try makes a fresh one) and say so, calmly, once.
     * Hooked on template_redirect from the main plugin file.
     */
    public static function handle_pwz_back() {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- the order key is the proof, like WooCommerce's own order links
        if ( ! isset( $_GET['zionpe_pwz'], $_GET['zionpe_pwz_order'], $_GET['zionpe_pwz_key'] ) ) {
            return;
        }
        $state    = sanitize_key( wp_unslash( $_GET['zionpe_pwz'] ) );
        $order_id = absint( $_GET['zionpe_pwz_order'] );
        $key      = sanitize_text_field( wp_unslash( $_GET['zionpe_pwz_key'] ) );
        // phpcs:enable
        $order = $order_id && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;

        if ( $order && hash_equals( (string) $order->get_order_key(), $key )
            && 0 === strpos( (string) $order->get_payment_method(), 'zionpe' ) && ! $order->is_paid() ) {
            // An order made on a product or cart page (1.26.0) exists only for
            // this try: going back cancels it, so its held stock is released and
            // no pending orders pile up. A later payment of it still completes it
            // (WooCommerce takes payment on a cancelled order).
            $from_page = (string) $order->get_meta( '_zionpe_page_source' );
            if ( in_array( $from_page, array( 'product', 'cart' ), true ) && in_array( $state, array( 'cancelled', 'released' ), true ) ) {
                if ( 'released' === $state ) {
                    $order->delete_meta_data( self::PWZ_META );
                }
                $order->update_status(
                    'cancelled',
                    'released' === $state
                        ? __( 'Pay with ZionPe did not go through and the payment was released. Nothing was taken. The customer went back to the store.', 'zionpe-payments' )
                        : __( 'The customer went back to the store from Pay with ZionPe without paying. Nothing was taken.', 'zionpe-payments' )
                );
                if ( 'released' === $state && function_exists( 'wc_add_notice' ) ) {
                    wc_add_notice( __( 'Pay with ZionPe did not go through. Nothing was taken. You can pay another way.', 'zionpe-payments' ), 'notice' );
                }
            } elseif ( 'released' === $state ) {
                $order->delete_meta_data( self::PWZ_META );
                $order->add_order_note( __( 'Pay with ZionPe did not go through and the payment was released. Nothing was taken. The order is still waiting for payment.', 'zionpe-payments' ) );
                $order->save();
                if ( function_exists( 'wc_add_notice' ) ) {
                    wc_add_notice( __( 'Pay with ZionPe did not go through. Nothing was taken. You can pay another way.', 'zionpe-payments' ), 'notice' );
                }
            }
        }

        // Drop our parameters so a refresh does not repeat anything.
        $scheme  = is_ssl() ? 'https://' : 'http://';
        $host    = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
        $uri     = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
        $clean   = remove_query_arg( array( 'zionpe_pwz', 'zionpe_pwz_order', 'zionpe_pwz_key' ), $scheme . $host . $uri );
        wp_safe_redirect( $clean );
        exit;
    }

    /**
     * create-intent for an existing order, server to server. Shared by the
     * redirect flow (Pay by Bank and friends) and Pay with ZionPe, so there is
     * one way an order gets its PaymentIntent.
     *
     * @param WC_Order $order Order.
     * @param array    $types paymentMethodTypes.
     * @return array|WP_Error create-intent response.
     */
    protected function create_order_intent( $order, $types ) {
        $url = rtrim( $this->api_base_url, '/' ) . '/wp/checkout/create-intent';

        // Redirect rails (Pay by Bank and friends) hand the shopper to their
        // bank, and the bank returns little or nothing about them. Stamp who
        // the order belongs to onto the intent here, server-side, so the
        // merchant's ZionPe dashboard can always show the buyer — the browser
        // is never the only place this exists.
        $customer_name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
        $body = wp_json_encode( array(
            'siteKey'             => $this->site_key,
            'amount'              => (float) $order->get_total(),
            'currency'            => $order->get_currency(),
            'description'         => 'WooCommerce Order #' . $order->get_id(),
            'siteUrl'             => get_site_url(),
            'customerEmail'       => $order->get_billing_email(),
            'customerName'        => $customer_name,
            'orderId'             => $order->get_id(),
            'orderKey'            => $order->get_order_key(),
            // The shopper's IP as WooCommerce recorded it on the order: this
            // call comes from the store's server, whose own IP is a hosting
            // IP that ZionPe's network check reads as a datacenter / VPN.
            // ZionPe trusts it only because the body is signed (1.26.2).
            'customerIp'          => (string) $order->get_customer_ip_address(),
            'paymentMethodTypes'  => $types,
            'metadata'            => array(
                'customer_name'    => $customer_name,
                'customer_phone'   => (string) $order->get_billing_phone(),
                'billing_city'     => (string) $order->get_billing_city(),
                'billing_postcode' => (string) $order->get_billing_postcode(),
                'billing_country'  => (string) $order->get_billing_country(),
            ),
        ) );

        // Signed with the Site Secret (1.26.2): ZionPe trusts this order's shop
        // address for Pay with ZionPe only when this server signed the request.
        $response = wp_remote_post( $url, array(
            'timeout' => 30,
            'headers' => $this->zionpe_signed_headers( $body ),
            'body'    => $body,
        ) );

        if ( is_wp_error( $response ) ) {
            return new WP_Error( 'zionpe_api_error', __( 'Unable to start the payment. Please try again.', 'zionpe-payments' ) );
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( empty( $data['success'] ) || empty( $data['clientSecret'] ) ) {
            $msg = isset( $data['message'] ) ? $data['message'] : __( 'Unable to start the payment.', 'zionpe-payments' );
            return new WP_Error( 'zionpe_intent_failed', $msg );
        }
        return $data;
    }

    /**
     * Payment form on checkout page
     */
    public function payment_fields() {
        if ( $this->description ) {
            echo wp_kses_post( wpautop( wptexturize( $this->description ) ) );
        }

        // A sandbox checkout has to LOOK like one. A merchant who forgets to
        // swap the live key back in would otherwise have a shop that takes
        // orders and never takes money, and nothing on the page would say so.
        echo self::sandbox_notice_html( $this->is_sandbox() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from literals below

        // Pay with ZionPe first, above the card form and its Apple Pay /
        // Google Pay (design §26.26). Only on the main gateway: the return
        // handler records 'zionpe' orders.
        $pwz_order = $this->pwz_order_pay_order();
        if ( $this->pwz_button_allowed( $pwz_order ) ) {
            echo self::pwz_button_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from literals and esc_* above
            echo '<input type="hidden" name="zionpe_pwz_flow" id="zionpe_pwz_flow" value="" />';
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
     * The gateway settings screen.
     *
     * The merchant pastes the Site Key on this very page, so it is the natural
     * place to tell them what that key just did. Without it, the only visible
     * difference between a live store and a sandbox one is a few characters in
     * a text field.
     */
    public function admin_options() {
        if ( $this->is_sandbox() ) {
            echo '<div style="display:flex;align-items:center;gap:10px;margin:0 0 18px;padding:12px 16px;border:1px solid #f0c36d;background:#fff8e6;border-radius:10px;color:#7a5b12;font-size:13px;line-height:1.5;max-width:900px;">'
                . '<strong style="letter-spacing:.02em;">' . esc_html__( 'SANDBOX', 'zionpe-payments' ) . '</strong>'
                . '<span>' . esc_html__( 'This Site Key is a sandbox key, so this store takes no real payments. Paste your live Site Key and Site Secret when you are ready to sell.', 'zionpe-payments' ) . '</span>'
                . '</div>';
        }
        parent::admin_options();
    }

    /**
     * The one sandbox banner, so every surface says the same thing.
     *
     * Returns an empty string in live mode, which is what makes it safe to call
     * unconditionally wherever a checkout is rendered.
     */
    public static function sandbox_notice_html( $is_sandbox ) {
        if ( ! $is_sandbox ) {
            return '';
        }

        return '<div style="display:flex;align-items:center;gap:8px;margin:0 0 12px;padding:10px 12px;border:1px solid #f0c36d;background:#fff8e6;border-radius:8px;color:#7a5b12;font-size:13px;line-height:1.5;">'
            . '<span style="font-weight:700;letter-spacing:.02em;">' . esc_html__( 'SANDBOX', 'zionpe-payments' ) . '</span>'
            . '<span>' . esc_html__( 'This checkout is in sandbox. No real card is charged and no money moves.', 'zionpe-payments' ) . '</span>'
            . '</div>';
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
            // The order-pay page only needs the Pay with ZionPe button script.
            $this->enqueue_pwz_script();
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

        // The theme draws a box around the selected payment option, which then
        // wrapped a second box around every method inside it. One frame is
        // enough — the methods are the blocks.
        wp_register_style( 'zionpe-checkout-style', false, array(), ZIONPE_PAYMENTS_VERSION );
        wp_enqueue_style( 'zionpe-checkout-style' );
        wp_add_inline_style(
            'zionpe-checkout-style',
            'li.payment_method_zionpe .payment_box{background:transparent!important;border:0!important;box-shadow:none!important;padding-left:0;padding-right:0}'
            . 'li.payment_method_zionpe .payment_box:before{display:none!important}'
            . '.wc-block-components-radio-control-accordion-option:has(#radio-control-wc-payment-method-options-zionpe){border:0!important;box-shadow:none!important}'
            . '.wc-block-components-radio-control-accordion-content:has(#zionpe-payment-element-zionpe){padding-left:0;padding-right:0}'
            . '#zionpe-card-element{border:0!important;padding:0!important;background:transparent!important}'
            . '.payment_method_zionpe img{border-radius:6px}'
        );

        // Shared checkout UI (dialog + the one cancellation sentence).
        wp_enqueue_script(
            'zionpe-ui',
            ZIONPE_PAYMENTS_PLUGIN_URL . 'assets/js/zionpe-ui.js',
            array(),
            ZIONPE_PAYMENTS_VERSION,
            true
        );

        // Our custom script - depends on jQuery and Stripe (if available)
        $deps = array( 'jquery', 'zionpe-ui' );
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
        
        $this->enqueue_pwz_script( array( 'jquery', 'zionpe-wc-checkout' ) );

        $this->log( 'Payment scripts enqueued' );
    }

    /**
     * The small Pay with ZionPe script (classic checkout + order-pay). It does
     * nothing on a page without the button, so the cheap checks are enough.
     *
     * @param array $deps Script dependencies.
     */
    protected function enqueue_pwz_script( $deps = array( 'jquery' ) ) {
        if ( 'zionpe' !== $this->id || 'yes' !== $this->enabled || ! self::pwz_setting_on() ) {
            return;
        }
        wp_enqueue_script(
            'zionpe-pwz',
            ZIONPE_PAYMENTS_PLUGIN_URL . 'assets/js/zionpe-pwz.js',
            $deps,
            ZIONPE_PAYMENTS_VERSION,
            true
        );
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
        // Pay with ZionPe: the intent is made after the order exists.
        if ( $this->is_pwz_request() ) {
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
     * Did the shopper press Pay with ZionPe? (classic + order-pay: hidden
     * field; Blocks: paymentMethodData, which WooCommerce puts in $_POST.)
     *
     * @return bool
     */
    protected function is_pwz_request() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by WooCommerce
        $flag = isset( $_POST['zionpe_pwz_flow'] ) ? sanitize_text_field( wp_unslash( $_POST['zionpe_pwz_flow'] ) ) : '';
        return 'zionpe' === $this->id && '1' === $flag;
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

        // Pay with ZionPe: the order exists now, so get its intent and send
        // the shopper to ZionPe's sheet. The thank-you page records it.
        if ( $this->is_pwz_request() ) {
            return $this->process_payment_pwz_flow( $order );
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

        // 1.27.0 card check: the order stays Pending while the shopper types the code on ZionPe's
        // page; the thank-you page completes it when they come back.
        if ( is_wp_error( $verify_result ) && 'zionpe_card_code' === $verify_result->get_error_code() ) {
            $data = $verify_result->get_error_data();
            $order->update_meta_data( '_zionpe_payment_intent_id', $payment_intent_id );
            $order->add_order_note( __( 'ZionPe asked the customer to confirm their card with the code from their bank. Nothing is taken until they do.', 'zionpe-payments' ) );
            $order->save();
            return array(
                'result'   => 'success',
                'redirect' => $data['verifyUrl'],
            );
        }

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

            // Still settling (Pay by Bank, bank transfer): the shopper has
            // committed and ZionPe will call back when the funds land. Holding
            // the order is the truth; failing it would throw away a payment
            // that is on its way.
            if ( 'zionpe_payment_pending' === $error_code ) {
                $order->update_meta_data( '_zionpe_payment_intent_id', $payment_intent_id );

                // Bank details, kept on the order so the shopper can still pay
                // after closing Stripe's dialog — and so the merchant can match
                // the transfer when it lands.
                $pending_data = $verify_result->get_error_data();
                if ( is_array( $pending_data ) && ! empty( $pending_data['bankTransfer'] ) ) {
                    $order->update_meta_data( '_zionpe_bank_transfer', wp_json_encode( $pending_data['bankTransfer'] ) );
                    $order->add_order_note( $this->format_bank_transfer_note( $pending_data['bankTransfer'] ) );
                }
                $order->update_status(
                    'on-hold',
                    sprintf(
                        /* translators: %s: Stripe Payment Intent ID */
                        __( 'ZionPe: payment started at the customer\'s bank and is settling. The order completes automatically when the funds arrive. Payment Intent: %s', 'zionpe-payments' ),
                        $payment_intent_id
                    )
                );
                $order->save();
                WC()->cart->empty_cart();
                return array(
                    'result'   => 'success',
                    'redirect' => $this->get_return_url( $order ),
                );
            }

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
        if ( $this->complete_if_amount_matches( $order, $payment_intent_id, $verify_result ) ) {
            $order->add_order_note(
                sprintf(
                    /* translators: %s: Stripe Payment Intent ID */
                    __( 'ZionPe payment completed. Payment Intent ID: %s', 'zionpe-payments' ),
                    $payment_intent_id
                )
            );
        }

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
        $data = $this->create_order_intent( $order, $this->get_enabled_payment_method_types() );
        if ( is_wp_error( $data ) ) {
            $msg = 'zionpe_api_error' === $data->get_error_code()
                ? __( 'Unable to start bank payment. Please try again.', 'zionpe-payments' )
                : $data->get_error_message();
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
        if ( is_wp_error( $verify_result ) && 'zionpe_card_code' === $verify_result->get_error_code() ) {
            // Headers are already sent on the thank-you page: send the shopper to the code page from the browser.
            $data = $verify_result->get_error_data();
            echo '<script>window.location.replace(' . wp_json_encode( esc_url_raw( $data['verifyUrl'] ) ) . ');</script>';
            echo '<p><a href="' . esc_url( $data['verifyUrl'] ) . '">' . esc_html__( 'Confirm your card to finish paying', 'zionpe-payments' ) . '</a></p>';
            return;
        }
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
        // Pay with ZionPe comes back here too (§13.2 #4). ZionPe says so in
        // verify-payment; its card belongs to the shopper's ZionPe account and
        // is never kept by this store (paymentMethodId is null for it).
        $is_pwz = is_array( $verify_result ) && ! empty( $verify_result['payWithZionPe'] );
        if ( $this->complete_if_amount_matches( $order, $payment_intent, $verify_result ) ) {
            $order->add_order_note(
                sprintf(
                    /* translators: %s: Stripe Payment Intent ID */
                    $is_pwz
                        ? __( 'ZionPe payment completed with Pay with ZionPe. Payment Intent ID: %s', 'zionpe-payments' )
                        : __( 'ZionPe Pay by Bank payment completed. Payment Intent ID: %s', 'zionpe-payments' ),
                    $payment_intent
                )
            );
        }
        $order->update_meta_data( '_zionpe_payment_intent_id', $payment_intent );
        if ( $is_pwz ) {
            $order->update_meta_data( '_zionpe_pay_with_zionpe', 'yes' );
            $this->pwz_write_bank_billing_address( $order, $verify_result );
        }
        $order->save();
    }

    /**
     * Mark the order paid only when ZionPe took this order's total (1.25.1).
     *
     * verify-payment answers the PaymentIntent's amount (minor units) and
     * currency. If they do not match the order (more than 1 minor unit apart,
     * the checkout script's own rounding allowance), the money was taken but
     * the order is put On hold with a note for the merchant, never Processing.
     * An answer without an amount (older ZionPe) completes as before.
     *
     * @param WC_Order    $order     Order.
     * @param string      $intent_id PaymentIntent id.
     * @param array|mixed $verified  verify-payment answer.
     * @return bool True when completed, false when put On hold.
     */
    protected function complete_if_amount_matches( $order, $intent_id, $verified ) {
        if ( is_array( $verified ) && isset( $verified['amount'] ) && is_numeric( $verified['amount'] ) ) {
            $paid     = (int) $verified['amount'];
            $expected = (int) round( (float) $order->get_total() * 100 );
            $paid_cur = isset( $verified['currency'] ) ? strtoupper( (string) $verified['currency'] ) : '';
            $cur_ok   = '' === $paid_cur || strtoupper( $order->get_currency() ) === $paid_cur;
            if ( ! $cur_ok || abs( $paid - $expected ) > 1 ) {
                $order->set_transaction_id( $intent_id );
                $order->update_meta_data( '_zionpe_amount_mismatch', wp_json_encode( array( 'paid' => $paid, 'currency' => $paid_cur, 'orderTotal' => $expected ) ) );
                $order->update_status(
                    'on-hold',
                    sprintf(
                        /* translators: 1: amount paid, 2: currency paid, 3: order total, 4: order currency, 5: payment intent id */
                        __( 'ZionPe: the customer paid %1$s %2$s but this order totals %3$s %4$s, so it was not marked paid. Check the order and the payment in your ZionPe dashboard, then refund the difference or mark the order as Processing. Payment Intent: %5$s', 'zionpe-payments' ),
                        wc_format_decimal( $paid / 100, 2 ),
                        $paid_cur ? $paid_cur : '?',
                        wc_format_decimal( $expected / 100, 2 ),
                        strtoupper( $order->get_currency() ),
                        $intent_id
                    )
                );
                $order->save();
                return false;
            }
        }
        $order->payment_complete( $intent_id );
        return true;
    }

    /**
     * Verify payment with ZionPe API
     *
     * @param string $payment_intent_id
     * @param WC_Order $order
     * @return bool|WP_Error
     */
    protected function verify_payment( $payment_intent_id, $order ) {
        $url = rtrim( $this->api_base_url, '/' ) . '/wp/checkout/verify-payment';

        // 1.27.0 card check: ZionPe may ask the shopper for the 4 characters from the payment's
        // bank description; its page sends them back to this order's thank-you page.
        $return_url = add_query_arg(
            array(
                'payment_intent'  => rawurlencode( $payment_intent_id ),
                'redirect_status' => 'succeeded',
            ),
            $order->get_checkout_order_received_url()
        );
        $verify_body = wp_json_encode( array(
            'siteKey'         => $this->site_key,
            'paymentIntentId' => $payment_intent_id,
            'orderId'         => $order->get_id(),
            'orderTotal'      => $order->get_total(),
            'currency'        => $order->get_currency(),
            'cardVerify'      => true,
            'returnUrl'       => $return_url,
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

        if ( ! $body['success'] && ! empty( $body['cardCode'] ) && ! empty( $body['verifyUrl'] ) && 0 === strpos( (string) $body['verifyUrl'], 'https://' ) ) {
            return new WP_Error(
                'zionpe_card_code',
                isset( $body['message'] ) ? $body['message'] : __( 'Please confirm your card with the code from your bank.', 'zionpe-payments' ),
                array( 'verifyUrl' => (string) $body['verifyUrl'] )
            );
        }

        if ( ! $body['success'] ) {
            $message = isset( $body['message'] ) ? $body['message'] : __( 'Payment verification failed.', 'zionpe-payments' );
            // Bank rails sit in flight for minutes or days. That is not a
            // decline — the order goes On hold and the settlement callback
            // completes it when the money lands.
            if ( ! empty( $body['pending'] ) ) {
                return new WP_Error(
                    'zionpe_payment_pending',
                    $message,
                    array(
                        'status'       => isset( $body['status'] ) ? $body['status'] : 'processing',
                        'bankTransfer' => isset( $body['bankTransfer'] ) ? $body['bankTransfer'] : null,
                    )
                );
            }
            return new WP_Error( 'zionpe_verification_failed', $message );
        }

        // The verified answer (truthy), so callers can read payWithZionPe.
        // Nothing here stores paymentMethodId: this plugin never saves cards,
        // and a Pay with ZionPe card must never be saved (§13.2 #5).
        return $body;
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

        if ( empty( $data ) || ! is_array( $data ) ) {
            $this->log( 'Settlement callback: empty payload' );
            wp_die( 'Invalid webhook payload', 'ZionPe Webhook', array( 'response' => 400 ) );
        }

        // ── Authenticity ────────────────────────────────────────────────────
        // The Site KEY is public (it is rendered into checkout markup), so it
        // proves nothing. Only the Site SECRET does. Signature is
        // HMAC-SHA256( secret, "<timestamp>.<raw body>" ) — the same scheme the
        // plugin uses when calling ZionPe, so no new setup for the merchant.
        $secret = trim( (string) $this->get_site_secret() );
        if ( '' === $secret ) {
            $this->log( 'Settlement callback rejected: no Site Secret configured' );
            wp_die( 'Site Secret not configured', 'ZionPe Webhook', array( 'response' => 401 ) );
        }

        $headers   = function_exists( 'getallheaders' ) ? array_change_key_case( (array) getallheaders(), CASE_LOWER ) : array();
        $timestamp = isset( $headers['x-zionpe-timestamp'] ) ? (string) $headers['x-zionpe-timestamp'] : '';
        $signature = isset( $headers['x-zionpe-signature'] ) ? (string) $headers['x-zionpe-signature'] : '';

        if ( '' === $timestamp || '' === $signature ) {
            wp_die( 'Missing signature', 'ZionPe Webhook', array( 'response' => 401 ) );
        }
        // A replayed callback must not be able to re-open a refunded order.
        if ( abs( time() - (int) $timestamp ) > 5 * MINUTE_IN_SECONDS ) {
            wp_die( 'Signature expired', 'ZionPe Webhook', array( 'response' => 401 ) );
        }
        $expected = hash_hmac( 'sha256', $timestamp . '.' . $payload, $secret );
        if ( ! hash_equals( $expected, $signature ) ) {
            $this->log( 'Settlement callback rejected: bad signature' );
            wp_die( 'Invalid signature', 'ZionPe Webhook', array( 'response' => 401 ) );
        }

        // ── Apply ───────────────────────────────────────────────────────────
        $order_id = isset( $data['orderId'] ) ? absint( $data['orderId'] ) : 0;
        $intent   = isset( $data['paymentIntentId'] ) ? sanitize_text_field( $data['paymentIntentId'] ) : '';
        $status   = isset( $data['status'] ) ? sanitize_key( $data['status'] ) : '';
        $order    = $order_id ? wc_get_order( $order_id ) : null;

        if ( ! $order ) {
            // 200 on purpose: the order is gone, retrying will not help.
            $this->log( 'Settlement callback: unknown order ' . $order_id );
            wp_die( 'Order not found', 'ZionPe Webhook', array( 'response' => 200 ) );
        }
        // Only ever touch orders this gateway owns.
        if ( 0 !== strpos( $order->get_payment_method(), 'zionpe' ) ) {
            wp_die( 'Not a ZionPe order', 'ZionPe Webhook', array( 'response' => 200 ) );
        }

        $this->log( sprintf( 'Settlement callback: order %d → %s (%s)', $order_id, $status, $intent ) );

        switch ( $status ) {
            case 'succeeded':
                if ( $order->is_paid() ) {
                    break; // idempotent: Stripe and ZionPe both retry
                }
                $order->payment_complete( $intent );
                $order->add_order_note(
                    sprintf(
                        /* translators: %s: payment intent id */
                        __( 'Payment confirmed by ZionPe. Payment Intent: %s', 'zionpe-payments' ),
                        $intent
                    )
                );
                $order->update_meta_data( '_zionpe_payment_intent_id', $intent );
                $order->save();
                break;

            case 'processing':
                // Bank rails settle later. On hold is the honest state: the
                // shopper has committed, the money has not arrived.
                if ( ! $order->is_paid() && ! $order->has_status( 'on-hold' ) ) {
                    $order->update_status(
                        'on-hold',
                        __( 'ZionPe: payment started at the customer\'s bank. The order completes automatically when the funds settle.', 'zionpe-payments' )
                    );
                }
                break;

            case 'failed':
            case 'canceled':
                // A Pay with ZionPe intent that ZionPe released after a refused
                // try is cancelled, but the order is not lost: the shopper can
                // pay another way, so it stays pending and the next Pay with
                // ZionPe try makes a fresh intent.
                $pwz = $order->get_meta( self::PWZ_META );
                if ( 'canceled' === $status && is_array( $pwz ) && ! empty( $pwz['id'] ) && $intent === $pwz['id'] ) {
                    if ( ! $order->is_paid() ) {
                        $order->delete_meta_data( self::PWZ_META );
                        $order->add_order_note(
                            sprintf(
                                /* translators: %s: payment intent id */
                                __( 'Pay with ZionPe did not go through and its payment was released. Nothing was taken; the order is still waiting for payment. Payment Intent: %s', 'zionpe-payments' ),
                                $intent
                            )
                        );
                        $order->save();
                    }
                    break;
                }
                if ( ! $order->is_paid() ) {
                    $order->update_status(
                        'failed',
                        sprintf(
                            /* translators: %s: payment intent id */
                            __( 'ZionPe reported the payment as not completed. Payment Intent: %s', 'zionpe-payments' ),
                            $intent
                        )
                    );
                }
                break;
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
