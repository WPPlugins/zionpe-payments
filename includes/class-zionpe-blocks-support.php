<?php
/**
 * ZionPe WooCommerce Blocks Support
 *
 * @package ZionPe_Payments
 * @since 1.3.3
 */

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * ZionPe Blocks Support Class
 */
final class Zionpe_WC_Gateway_Blocks_Support extends AbstractPaymentMethodType {

    /**
     * Payment method name/id/slug
     *
     * @var string
     */
    protected $name = 'zionpe';

    /**
     * WooCommerce gateway id this Blocks type represents. The combined gateway
     * uses 'zionpe'; a method the merchant split out uses 'zionpe_<method>'.
     *
     * @var string
     */
    private $gateway_id = 'zionpe';

    /**
     * @param string $gateway_id WooCommerce gateway id.
     */
    public function __construct( $gateway_id = 'zionpe' ) {
        $this->gateway_id = $gateway_id;
        $this->name       = $gateway_id;
    }

    /**
     * Gateway instance
     *
     * @var Zionpe_WC_Gateway
     */
    private $gateway;

    /**
     * Initializes the payment method type
     */
    public function initialize() {
        $this->settings = get_option( 'woocommerce_' . $this->gateway_id . '_settings', array() );
        $gateways       = WC()->payment_gateways->payment_gateways();
        $this->gateway  = isset( $gateways[ $this->gateway_id ] ) ? $gateways[ $this->gateway_id ] : null;
    }

    /**
     * Returns if this payment method should be active
     *
     * @return boolean
     */
    public function is_active() {
        if ( ! $this->gateway ) {
            return false;
        }
        return $this->gateway->is_available();
    }

    /**
     * Returns an array of scripts/handles to be registered for this payment method
     *
     * @return array
     */
    public function get_payment_method_script_handles() {
        $script_path       = 'assets/js/zionpe-blocks-checkout.js';
        $script_asset_path = ZIONPE_PAYMENTS_PLUGIN_DIR . 'assets/js/zionpe-blocks-checkout.asset.php';
        
        $script_asset = file_exists( $script_asset_path )
            ? require( $script_asset_path )
            : array(
                'dependencies' => array(),
                'version'      => ZIONPE_PAYMENTS_VERSION
            );

        $script_url = ZIONPE_PAYMENTS_PLUGIN_URL . $script_path;

        // Shared checkout UI (dialog + the one cancellation sentence) — the
        // Blocks checkout must ask the same question the classic one does.
        wp_register_script(
            'zionpe-ui',
            ZIONPE_PAYMENTS_PLUGIN_URL . 'assets/js/zionpe-ui.js',
            array(),
            ZIONPE_PAYMENTS_VERSION,
            true
        );

        wp_register_script(
            'wc-zionpe-blocks',
            $script_url,
            array_merge( $script_asset['dependencies'], array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n', 'zionpe-ui' ) ),
            $script_asset['version'],
            true
        );

        // Enqueue Stripe.js
        wp_enqueue_script( 'stripe-js', 'https://js.stripe.com/v3/', array(), '3.0', true );

        $handles = array( 'zionpe-ui', 'wc-zionpe-blocks' );
        // Pay with ZionPe in the Cart block's express area (1.26.0).
        if ( class_exists( 'Zionpe_Pwz_Product' ) ) {
            $cart_handle = Zionpe_Pwz_Product::instance()->cart_block_handle();
            if ( $cart_handle ) {
                $handles[] = $cart_handle;
            }
        }
        return $handles;
    }

    /**
     * Returns an array of key=>value pairs of data made available to the payment methods script
     *
     * @return array
     */
    public function get_payment_method_data() {
        // Get site key from gateway or main plugin settings
        $site_key = '';
        $api_url = 'https://zionpe.com/api';
        
        if ( $this->gateway ) {
            $site_key = $this->gateway->get_option( 'site_key', '' );
            $api_url = $this->gateway->get_option( 'api_base_url', '' );
        }
        // Per-method rows never carry their own credentials.
        if ( empty( $site_key ) && 'zionpe' !== $this->gateway_id ) {
            $main     = get_option( 'woocommerce_zionpe_settings', array() );
            $site_key = isset( $main['site_key'] ) ? $main['site_key'] : '';
            $api_url  = isset( $main['api_base_url'] ) ? $main['api_base_url'] : '';
        }
        
        // Fallback to main plugin settings
        if ( empty( $site_key ) ) {
            $site_key = get_option( 'zionpe_api_key', '' );
        }
        if ( empty( $api_url ) ) {
            $api_url = get_option( 'zionpe_api_base_url', 'https://zionpe.com/api' );
        }

        return array(
            // get_title() is the RESOLVED heading (it describes the group when
            // several methods are on). Reading the raw setting here is why a
            // Blocks checkout still said "Credit/Debit Card" above Google Pay.
            'title'        => $this->gateway ? $this->gateway->get_title() : $this->get_setting( 'title', __( 'ZionPe Payments', 'zionpe-payments' ) ),
            'description'  => $this->gateway ? $this->gateway->get_description() : $this->get_setting( 'description', '' ),
            'supports'     => array_filter( $this->gateway ? $this->gateway->supports : array(), array( $this->gateway, 'supports' ) ),
            'api_base_url' => $api_url,
            'site_key'     => $site_key,
            // The Site Key carries the mode, so Blocks can label the checkout
            // without a second setting to keep in sync.
            'sandbox'      => class_exists( 'Zionpe_WC_Gateway' ) ? Zionpe_WC_Gateway::key_is_sandbox( $site_key ) : false,
            'currency'     => get_woocommerce_currency(),
            'enabled_payment_method_types' => $this->gateway ? $this->gateway->get_enabled_payment_method_types() : array( 'card' ),
            // Same source of truth as the classic checkout: the merchant's
            // drag order and their wallet switches.
            'payment_method_order'         => $this->gateway
                ? ( method_exists( $this->gateway, 'get_own_checkout_method_ids' )
                    ? $this->gateway->get_own_checkout_method_ids()
                    : $this->gateway->get_enabled_method_ids() )
                : array( 'card' ),
            'wallets'                      => array(
                'applePay'  => ( $this->gateway && $this->gateway->is_wallet_enabled( 'apple_pay' ) ) ? 'auto' : 'never',
                'googlePay' => ( $this->gateway && $this->gateway->is_wallet_enabled( 'google_pay' ) ) ? 'auto' : 'never',
            ),
            // Pay with ZionPe button above the card form (1.25.0). Same rule as
            // the classic checkout: main row only, plugin switch on, ZionPe
            // says on, live key, total above zero, no subscription.
            'pay_with_zionpe'              => ( 'zionpe' === $this->gateway_id && $this->gateway
                && method_exists( $this->gateway, 'pwz_button_allowed' )
                && WC()->cart && $this->gateway->pwz_button_allowed( null ) ),
            'pay_with_zionpe_label'        => __( 'Pay with ZionPe', 'zionpe-payments' ),
            'pay_with_zionpe_or'           => __( 'Or pay another way', 'zionpe-payments' ),
        );
    }
}
