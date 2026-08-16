<?php
/**
 * One WooCommerce gateway per ZionPe payment method.
 *
 * WooPayments registers a gateway per method so each one gets its own row in
 * WooCommerce → Settings → Payments: its own enable toggle, its own drag handle
 * among every other plugin's gateways, and its own radio button at checkout.
 * This class does the same for ZionPe without duplicating any payment logic —
 * credentials, PaymentIntent verification, refunds and the redirect flow all
 * come from the main gateway it extends.
 *
 * A per-method gateway is only ever offered when the merchant has that method
 * switched on in ZionPe → Payment methods, so there is exactly one place to
 * turn a method off.
 *
 * @package ZionPe_Payments
 * @since 1.19.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Zionpe_WC_Gateway_Method extends Zionpe_WC_Gateway {

    /**
     * Catalogue id of the method this gateway offers (klarna, pay_by_bank, …).
     *
     * @var string
     */
    protected $method_key = '';

    /**
     * Catalogue row for the method.
     *
     * @var array
     */
    protected $method_meta = array();

    /**
     * @param string $method_key Catalogue id.
     */
    public function __construct( $method_key = '' ) {
        $catalogue         = class_exists( 'Zionpe_Payment_Methods' ) ? Zionpe_Payment_Methods::catalogue() : array();
        $this->method_key  = $method_key;
        $this->method_meta = isset( $catalogue[ $method_key ] ) ? $catalogue[ $method_key ] : array();

        parent::__construct();

        // Method icon instead of the composite strip — this row IS one method.
        if ( class_exists( 'Zionpe_Payment_Methods' ) ) {
            $icon = Zionpe_Payment_Methods::icon_url( $this->method_key );
            if ( $icon ) {
                $this->icon = $icon;
            }
        }
    }

    /** @return string */
    protected function get_gateway_id() {
        return 'zionpe_' . $this->method_key;
    }

    /** @return string */
    protected function get_gateway_method_title() {
        $label = isset( $this->method_meta['label'] ) ? $this->method_meta['label'] : $this->method_key;
        /* translators: %s: payment method name, e.g. Klarna */
        return sprintf( __( 'ZionPe — %s', 'zionpe-payments' ), $label );
    }

    /** @return string */
    protected function get_gateway_method_description() {
        $label = isset( $this->method_meta['label'] ) ? $this->method_meta['label'] : $this->method_key;
        /* translators: %s: payment method name */
        return sprintf( __( 'Offer %s as its own option at checkout, powered by your ZionPe account.', 'zionpe-payments' ), $label );
    }

    /**
     * Its own row, so only the fields that make sense per method. Credentials
     * stay on the main ZionPe gateway — one place to change them.
     */
    public function init_form_fields() {
        $label = isset( $this->method_meta['label'] ) ? $this->method_meta['label'] : $this->method_key;
        $this->form_fields = array(
            'enabled' => array(
                'title'       => __( 'Enable/Disable', 'zionpe-payments' ),
                'type'        => 'checkbox',
                /* translators: %s: payment method name */
                'label'       => sprintf( __( 'Show %s as its own payment option', 'zionpe-payments' ), $label ),
                'default'     => 'no',
                'description' => __( 'Credentials and the method list live on the main ZionPe Payments gateway.', 'zionpe-payments' ),
            ),
            'title' => array(
                'title'       => __( 'Title', 'zionpe-payments' ),
                'type'        => 'text',
                'description' => __( 'What the shopper sees at checkout.', 'zionpe-payments' ),
                'default'     => $label,
                'desc_tip'    => true,
            ),
            'description' => array(
                'title'    => __( 'Description', 'zionpe-payments' ),
                'type'     => 'textarea',
                'default'  => isset( $this->method_meta['description'] ) ? $this->method_meta['description'] : '',
                'desc_tip' => true,
            ),
        );
    }

    /**
     * Available only when the merchant switched this method on in ZionPe →
     * Payment methods AND the main gateway is usable (site key, Connect, …).
     *
     * @return bool
     */
    public function is_available() {
        if ( 'yes' !== $this->enabled ) {
            return false;
        }
        $primary = $this->get_primary_gateway();
        if ( ! $primary || ! $primary->is_available() ) {
            return false;
        }
        return in_array( $this->method_key, $primary->get_enabled_method_ids(), true );
    }

    /**
     * The main ZionPe gateway instance (credentials + method catalogue owner).
     *
     * @return Zionpe_WC_Gateway|null
     */
    protected function get_primary_gateway() {
        if ( ! function_exists( 'WC' ) || ! WC()->payment_gateways ) {
            return null;
        }
        $gateways = WC()->payment_gateways->payment_gateways();
        return isset( $gateways['zionpe'] ) ? $gateways['zionpe'] : null;
    }

    /**
     * This gateway offers exactly one method, so its PaymentIntent asks Stripe
     * for exactly that one — the shopper never sees a tab strip inside a row
     * they already chose.
     *
     * @return array
     */
    public function get_enabled_payment_method_types() {
        $type = isset( $this->method_meta['stripe_type'] ) ? $this->method_meta['stripe_type'] : null;
        if ( $type ) {
            return array( $type );
        }
        // Wallet-only rows (Apple Pay / Google Pay) ride on `card`.
        return array( 'card' );
    }

    /**
     * Ordered ids for the Element — one row, one method.
     *
     * @return array
     */
    public function get_enabled_method_ids() {
        return array( $this->method_key );
    }

    /**
     * @param string $wallet apple_pay|google_pay
     * @return bool
     */
    public function is_wallet_enabled( $wallet ) {
        return $wallet === $this->method_key;
    }

    /**
     * The main gateway enqueues the one checkout script for every ZionPe row
     * and localises the whole gateway map, so a per-method gateway must not
     * enqueue (or re-localise) anything.
     */
    public function payment_scripts() {
    }

    /**
     * Icons: this row is a single method, so show that one mark.
     *
     * @return string
     */
    public function get_icon() {
        if ( ! $this->icon ) {
            return '';
        }
        $html = '<img src="' . esc_attr( $this->icon ) . '" alt="' . esc_attr( $this->get_title() ) . '" style="max-height:24px;width:auto;margin-left:4px;vertical-align:middle;" />';
        return apply_filters( 'woocommerce_gateway_icon', $html, $this->id );
    }
}
