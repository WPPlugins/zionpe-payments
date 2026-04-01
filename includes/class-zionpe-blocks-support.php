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
     * Gateway instance
     *
     * @var Zionpe_WC_Gateway
     */
    private $gateway;

    /**
     * Initializes the payment method type
     */
    public function initialize() {
        $this->settings = get_option( 'woocommerce_zionpe_settings', array() );
        $gateways       = WC()->payment_gateways->payment_gateways();
        $this->gateway  = isset( $gateways['zionpe'] ) ? $gateways['zionpe'] : null;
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

        wp_register_script(
            'wc-zionpe-blocks',
            $script_url,
            array_merge( $script_asset['dependencies'], array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n' ) ),
            $script_asset['version'],
            true
        );

        // Enqueue Stripe.js
        wp_enqueue_script( 'stripe-js', 'https://js.stripe.com/v3/', array(), '3.0', true );

        return array( 'wc-zionpe-blocks' );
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
        
        // Fallback to main plugin settings
        if ( empty( $site_key ) ) {
            $site_key = get_option( 'zionpe_api_key', '' );
        }
        if ( empty( $api_url ) ) {
            $api_url = get_option( 'zionpe_api_base_url', 'https://zionpe.com/api' );
        }

        return array(
            'title'        => $this->get_setting( 'title', __( 'Credit/Debit Card', 'zionpe-payments' ) ),
            'description'  => $this->get_setting( 'description', __( 'Pay securely using your credit or debit card.', 'zionpe-payments' ) ),
            'supports'     => array_filter( $this->gateway ? $this->gateway->supports : array(), array( $this->gateway, 'supports' ) ),
            'api_base_url' => $api_url,
            'site_key'     => $site_key,
            'currency'     => get_woocommerce_currency(),
            'enabled_payment_method_types' => $this->gateway ? $this->gateway->get_enabled_payment_method_types() : array( 'card' ),
        );
    }
}
