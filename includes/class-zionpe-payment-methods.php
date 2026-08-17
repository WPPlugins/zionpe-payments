<?php
/**
 * ZionPe payment-method catalogue.
 *
 * One place that knows every method ZionPe can put on a WooCommerce checkout:
 * its label, its icon, whether it is a Stripe PaymentIntent type or a card
 * wallet, and whether the merchant has switched it on. The merchant's chosen
 * ORDER is stored here too — checkout renders the methods in exactly the order
 * they dragged them into.
 *
 * @package ZionPe_Payments
 * @since 1.19.0
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Zionpe_Payment_Methods {

    /**
     * Wallets ride on top of the `card` PaymentIntent type — they are not types
     * of their own. Switching `card` off therefore switches the wallets off too,
     * which is why they are marked here instead of being special-cased in three
     * different files.
     */
    const WALLETS = array( 'apple_pay', 'google_pay' );

    /**
     * Is this method live on ZionPe yet? Everything else is listed but locked
     * off — a merchant can see what is coming without being able to switch on
     * something the rail has not been tested for end to end.
     *
     * @param string $id Catalogue id.
     * @return bool
     */
    public static function is_supported( $id ) {
        $catalogue = self::catalogue();
        if ( ! isset( $catalogue[ $id ] ) ) {
            return false;
        }
        return ! isset( $catalogue[ $id ]['supported'] ) || false !== $catalogue[ $id ]['supported'];
    }

    /**
     * The catalogue. `stripe_type` null = wallet (no PaymentIntent type).
     *
     * @return array<string,array>
     */
    public static function catalogue() {
        return array(
            'card' => array(
                'label'       => __( 'Credit/Debit Card', 'zionpe-payments' ),
                'description' => __( 'Visa, Mastercard, Amex, Discover.', 'zionpe-payments' ),
                'stripe_type' => 'card',
                'default'     => 'yes',
                'locked'      => true, // wallets depend on it
            ),
            'apple_pay' => array(
                'label'       => __( 'Apple Pay', 'zionpe-payments' ),
                'description' => __( 'Shown on Safari / iOS when the shopper has a card in Wallet.', 'zionpe-payments' ),
                'stripe_type' => null,
                'default'     => 'yes',
            ),
            'google_pay' => array(
                'label'       => __( 'Google Pay', 'zionpe-payments' ),
                'description' => __( 'Shown on Chrome / Android when the shopper has a saved card.', 'zionpe-payments' ),
                'stripe_type' => null,
                'default'     => 'yes',
            ),
            'link' => array(
                'label'       => __( 'Link', 'zionpe-payments' ),
                'description' => __( 'One-click checkout for shoppers who saved their card with Link.', 'zionpe-payments' ),
                'stripe_type' => 'link',
                'default'     => 'yes',
            ),
            'pay_by_bank' => array(
                'label'       => __( 'Pay by Bank', 'zionpe-payments' ),
                'description' => __( 'Bank transfer or open banking, matched to your region automatically.', 'zionpe-payments' ),
                'stripe_type' => 'pay_by_bank',
                'default'     => 'yes',
            ),
            'customer_balance' => array(
                'label'       => __( 'Bank Transfer', 'zionpe-payments' ),
                'description' => __( 'Customer pushes the money from their own bank. The order is held until the funds arrive, then completes on its own.', 'zionpe-payments' ),
                'stripe_type' => 'customer_balance',
                'default'     => 'no',
            ),
            'klarna' => array(
                'label'       => __( 'Klarna', 'zionpe-payments' ),
                'description' => __( 'Pay later and instalments.', 'zionpe-payments' ),
                'stripe_type' => 'klarna',
                'default'     => 'no',
                'supported'   => false,
            ),
            'afterpay_clearpay' => array(
                'label'       => __( 'Clearpay / Afterpay', 'zionpe-payments' ),
                'description' => __( 'Pay in 4 instalments.', 'zionpe-payments' ),
                'stripe_type' => 'afterpay_clearpay',
                'default'     => 'no',
                'supported'   => false,
            ),
            'affirm' => array(
                'label'       => __( 'Affirm', 'zionpe-payments' ),
                'description' => __( 'Pay over time (US).', 'zionpe-payments' ),
                'stripe_type' => 'affirm',
                'default'     => 'no',
                'supported'   => false,
            ),
            'cashapp' => array(
                'label'       => __( 'Cash App Pay', 'zionpe-payments' ),
                'description' => __( 'Cash App balance or linked card (US).', 'zionpe-payments' ),
                'stripe_type' => 'cashapp',
                'default'     => 'no',
                'supported'   => false,
            ),
        );
    }

    /**
     * Default order — the order a fresh install shows at checkout.
     *
     * @return string[]
     */
    public static function default_order() {
        return array_keys( self::catalogue() );
    }

    /**
     * Decode the stored setting into an ordered list of
     * `array( 'id' => string, 'enabled' => bool )`.
     *
     * Unknown ids are dropped and newly-shipped methods are appended, so a
     * plugin update never silently loses (or hides) a method.
     *
     * @param string|array $raw     Stored setting value.
     * @param array        $legacy  Old pm_* settings, used once for migration.
     * @return array<int,array{id:string,enabled:bool}>
     */
    public static function normalize( $raw, $legacy = array() ) {
        $catalogue = self::catalogue();
        $decoded   = array();

        if ( is_string( $raw ) && '' !== trim( $raw ) ) {
            $json = json_decode( $raw, true );
            if ( is_array( $json ) ) {
                $decoded = $json;
            }
        } elseif ( is_array( $raw ) ) {
            $decoded = $raw;
        }

        $out  = array();
        $seen = array();

        foreach ( $decoded as $row ) {
            $id = is_array( $row ) ? ( isset( $row['id'] ) ? $row['id'] : '' ) : (string) $row;
            $id = sanitize_key( $id );
            if ( ! $id || ! isset( $catalogue[ $id ] ) || isset( $seen[ $id ] ) ) {
                continue;
            }
            $enabled     = is_array( $row ) ? ! empty( $row['enabled'] ) : true;
            $out[]       = array( 'id' => $id, 'enabled' => (bool) $enabled );
            $seen[ $id ] = true;
        }

        // First run (or a new method shipped): fall back to the legacy pm_*
        // checkboxes for the ones they map to, then to the catalogue default.
        $legacy_map = array(
            'card'        => 'pm_card',
            'pay_by_bank' => 'pm_bank',
            'link'        => 'pm_link',
            'klarna'      => 'pm_klarna',
        );

        foreach ( $catalogue as $id => $meta ) {
            if ( isset( $seen[ $id ] ) ) {
                continue;
            }
            $enabled = 'yes' === $meta['default'];
            if ( isset( $legacy_map[ $id ], $legacy[ $legacy_map[ $id ] ] ) ) {
                $enabled = 'yes' === $legacy[ $legacy_map[ $id ] ];
            }
            $out[] = array( 'id' => $id, 'enabled' => $enabled );
        }

        return $out;
    }

    /**
     * Ordered ids the merchant switched on.
     *
     * @param array $methods Normalized list.
     * @return string[]
     */
    public static function enabled_ids( $methods ) {
        $ids = array();
        foreach ( $methods as $m ) {
            if ( ! empty( $m['enabled'] ) && self::is_supported( $m['id'] ) ) {
                $ids[] = $m['id'];
            }
        }
        // A wallet without cards cannot render — Stripe needs the `card` type
        // behind Apple Pay / Google Pay.
        if ( ! in_array( 'card', $ids, true ) ) {
            $ids = array_values( array_diff( $ids, self::WALLETS ) );
        }
        return $ids;
    }

    /**
     * Ordered Stripe PaymentIntent types (wallets excluded — they are not types).
     *
     * @param array $methods Normalized list.
     * @return string[]
     */
    public static function stripe_types( $methods ) {
        $catalogue = self::catalogue();
        $types     = array();
        foreach ( self::enabled_ids( $methods ) as $id ) {
            $type = isset( $catalogue[ $id ]['stripe_type'] ) ? $catalogue[ $id ]['stripe_type'] : null;
            if ( $type ) {
                $types[] = $type;
            }
        }
        return array_values( array_unique( $types ) );
    }

    /**
     * Is a wallet switched on? Drives Stripe Elements' `wallets` option, so a
     * merchant who switched Apple Pay off never sees it at checkout.
     *
     * @param array  $methods Normalized list.
     * @param string $wallet  apple_pay|google_pay
     * @return bool
     */
    public static function wallet_enabled( $methods, $wallet ) {
        return in_array( $wallet, self::enabled_ids( $methods ), true );
    }

    /**
     * Inline SVG icon (data URI) for a method — no external requests, renders
     * crisply at any size, and works in the WooCommerce providers list.
     *
     * @param string $id Method id.
     * @return string
     */
    public static function icon_url( $id ) {
        $svg = self::icon_svg( $id );
        if ( ! $svg ) {
            return '';
        }
        return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
    }

    /**
     * @param string $id Method id.
     * @return string
     */
    private static function icon_svg( $id ) {
        $frame = '<rect x="0.5" y="0.5" width="39" height="27" rx="4" fill="#fff" stroke="#e2e5e9"/>';

        switch ( $id ) {
            case 'card':
                return '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="28" viewBox="0 0 40 28">' . $frame .
                    '<rect x="5" y="9" width="30" height="3" fill="#1a1f36"/>' .
                    '<rect x="5" y="17" width="9" height="3" rx="1" fill="#8792a2"/>' .
                    '<rect x="16" y="17" width="6" height="3" rx="1" fill="#c4cdd5"/></svg>';

            case 'apple_pay':
                return '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="28" viewBox="0 0 40 28">' . $frame .
                    '<path d="M13.6 10.2c.4-.5.7-1.2.6-1.9-.6 0-1.4.4-1.8.9-.4.5-.7 1.2-.6 1.9.7.1 1.4-.3 1.8-.9zm.6 1c-1 0-1.9.6-2.4.6-.5 0-1.2-.6-2-.5-1 0-2 .6-2.5 1.5-1.1 1.9-.3 4.6.8 6.1.5.7 1.1 1.5 1.9 1.5.8 0 1-.5 2-.5s1.1.5 2 .5c.8 0 1.3-.7 1.8-1.4.6-.8.8-1.6.8-1.6s-1.5-.6-1.6-2.3c0-1.4 1.2-2.1 1.2-2.2-.6-1-1.7-1.1-2-1.2z" fill="#000"/>' .
                    '<text x="19" y="19" font-family="Helvetica,Arial,sans-serif" font-size="9" font-weight="600" fill="#000">Pay</text></svg>';

            case 'google_pay':
                return '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="28" viewBox="0 0 40 28">' . $frame .
                    '<path d="M14.9 13.9v3.3h-1.1V9.1h2.8c.7 0 1.3.2 1.8.7.5.4.7 1 .7 1.6 0 .7-.2 1.2-.7 1.6-.5.4-1.1.7-1.8.7h-1.7zm0-3.8v2.8h1.7c.4 0 .8-.1 1-.4.3-.3.4-.6.4-1s-.1-.7-.4-1c-.3-.3-.6-.4-1-.4h-1.7z" fill="#5f6368"/>' .
                    '<path d="M21.6 11.4c.8 0 1.4.2 1.9.6.5.4.7 1 .7 1.7v3.5h-1v-.8h-.1c-.4.6-1 1-1.7 1-.6 0-1.1-.2-1.5-.5-.4-.4-.6-.8-.6-1.3 0-.6.2-1 .6-1.3.4-.3 1-.5 1.7-.5.6 0 1.1.1 1.5.3v-.2c0-.4-.1-.7-.4-.9-.3-.2-.6-.4-1-.4-.6 0-1 .2-1.4.7l-.9-.6c.5-.8 1.2-1.3 2.2-1.3zm-1.4 4.2c0 .3.1.5.3.6.2.2.5.2.8.2.4 0 .8-.2 1.1-.5.3-.3.5-.7.5-1.1-.3-.2-.7-.4-1.3-.4-.4 0-.8.1-1 .3-.3.2-.4.5-.4.9z" fill="#5f6368"/>' .
                    '<path d="M29.9 11.6l-3.5 8h-1.1l1.3-2.8-2.3-5.2h1.2l1.7 4 1.6-4h1.1z" fill="#5f6368"/>' .
                    '<path d="M12 13.2c0-.3 0-.7-.1-1H8.2v1.9h2.1c-.1.5-.4 1-.9 1.3v1.1h1.4c.8-.8 1.2-1.9 1.2-3.3z" fill="#4285f4"/>' .
                    '<path d="M8.2 17.2c1.1 0 2-.4 2.6-1l-1.4-1.1c-.4.3-.9.4-1.2.4-.9 0-1.7-.6-2-1.5H4.8v1.1c.7 1.3 2 2.1 3.4 2.1z" fill="#34a853"/>' .
                    '<path d="M6.2 14c-.1-.3-.2-.6-.2-.9s.1-.6.2-.9v-1.1H4.8c-.3.6-.5 1.3-.5 2s.2 1.4.5 2L6.2 14z" fill="#fbbc04"/>' .
                    '<path d="M8.2 10.7c.5 0 1 .2 1.3.5l1.2-1.2c-.7-.7-1.6-1-2.5-1-1.4 0-2.7.8-3.4 2.1l1.4 1.1c.3-.9 1.1-1.5 2-1.5z" fill="#ea4335"/></svg>';

            case 'link':
                return '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="28" viewBox="0 0 40 28">' .
                    '<rect x="0.5" y="0.5" width="39" height="27" rx="4" fill="#00d66f" stroke="#00c063"/>' .
                    '<text x="20" y="18" text-anchor="middle" font-family="Helvetica,Arial,sans-serif" font-size="10" font-weight="700" fill="#011e0f">link</text></svg>';

            case 'customer_balance':
            case 'pay_by_bank':
                return '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="28" viewBox="0 0 40 28">' . $frame .
                    '<path d="M20 7l9 4.5v1.5H11v-1.5L20 7z" fill="#1a1f36"/>' .
                    '<rect x="13" y="14" width="2.5" height="5" fill="#1a1f36"/>' .
                    '<rect x="18.8" y="14" width="2.5" height="5" fill="#1a1f36"/>' .
                    '<rect x="24.5" y="14" width="2.5" height="5" fill="#1a1f36"/>' .
                    '<rect x="11" y="20" width="18" height="2" rx="1" fill="#1a1f36"/></svg>';

            case 'klarna':
                return '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="28" viewBox="0 0 40 28">' .
                    '<rect x="0.5" y="0.5" width="39" height="27" rx="4" fill="#ffb3c7" stroke="#f5a2b8"/>' .
                    '<text x="20" y="18" text-anchor="middle" font-family="Helvetica,Arial,sans-serif" font-size="9" font-weight="700" fill="#0b051d">Klarna.</text></svg>';

            case 'afterpay_clearpay':
                return '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="28" viewBox="0 0 40 28">' .
                    '<rect x="0.5" y="0.5" width="39" height="27" rx="4" fill="#b2fce4" stroke="#93e9cd"/>' .
                    '<text x="20" y="18" text-anchor="middle" font-family="Helvetica,Arial,sans-serif" font-size="8" font-weight="700" fill="#00323c">clearpay</text></svg>';

            case 'affirm':
                return '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="28" viewBox="0 0 40 28">' . $frame .
                    '<text x="20" y="18" text-anchor="middle" font-family="Helvetica,Arial,sans-serif" font-size="9" font-weight="700" fill="#4a4af4">affirm</text></svg>';

            case 'cashapp':
                return '<svg xmlns="http://www.w3.org/2000/svg" width="40" height="28" viewBox="0 0 40 28">' .
                    '<rect x="0.5" y="0.5" width="39" height="27" rx="4" fill="#00d54b" stroke="#00bf43"/>' .
                    '<text x="20" y="19" text-anchor="middle" font-family="Helvetica,Arial,sans-serif" font-size="13" font-weight="700" fill="#fff">$</text></svg>';
        }

        return '';
    }
}
