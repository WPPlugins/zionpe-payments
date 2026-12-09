<?php
/**
 * Plugin Name: ZionPe Payments
 * Plugin URI: https://zionpe.com/zionpe-plugin
 * Description: Accept payments on WordPress & WooCommerce: credit/debit card, Google Pay, Apple Pay, and bank transfer. Sign up at ZionPe, connect your store, and get paid—secure, trusted, and easy.
 * Version: 1.26.3
 * Author: ZionPe
 * Author URI: https://zionpe.com
 * Text Domain: zionpe-payments
 * Domain Path: /languages
 * Requires at least: 5.0
 * Tested up to: 6.9
 * Requires PHP: 7.4
 * WC requires at least: 3.0
 * WC tested up to: 9.5
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

// Plugin constants
define( 'ZIONPE_PAYMENTS_VERSION', '1.26.3' );
define( 'ZIONPE_PAYMENTS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZIONPE_PAYMENTS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * Main ZionPe Payments Class
 */
if ( ! class_exists( 'Zionpe_Payments' ) ) {

    class Zionpe_Payments {

        /**
         * Single instance of the class
         * @var Zionpe_Payments
         */
        private static $instance = null;

        /**
         * Option names
         */
        const OPTION_GROUP = 'zionpe_payments';
        const OPTION_API_BASE_URL = 'zionpe_api_base_url';
        const OPTION_API_KEY = 'zionpe_api_key';
        const OPTION_SITE_SECRET = 'zionpe_site_secret';
        const OPTION_WC_ENABLED = 'zionpe_wc_enabled';
        const OPTION_RETURN_URL = 'zionpe_return_url';
        const OPTION_SUCCESS_MESSAGE = 'zionpe_success_message';
        const OPTION_AUTO_UPDATE = 'zionpe_auto_update';
        const OPTION_PAY_WITH_ZIONPE = 'zionpe_pay_with_zionpe';
        const OPTION_PWZ_PRODUCT = 'zionpe_pwz_product';

        /**
         * Get single instance
         */
        public static function get_instance() {
            if ( null === self::$instance ) {
                self::$instance = new self();
            }
            return self::$instance;
        }

        /**
         * Constructor
         */
        public function __construct() {
            // Admin hooks
            add_action( 'admin_menu', array( $this, 'register_settings_page' ) );
            add_action( 'admin_init', array( $this, 'register_settings' ) );
            // Credentials saved on either screen land on both.
            add_action( 'update_option_' . self::OPTION_API_KEY, array( $this, 'mirror_credentials_to_gateway' ), 10, 0 );
            add_action( 'update_option_' . self::OPTION_SITE_SECRET, array( $this, 'mirror_credentials_to_gateway' ), 10, 0 );
            add_action( 'update_option_' . self::OPTION_API_BASE_URL, array( $this, 'mirror_credentials_to_gateway' ), 10, 0 );
            // After WordPress finishes updating this plugin, land the merchant
            // back here with a real confirmation instead of a stale banner.
            add_action( 'upgrader_process_complete', array( $this, 'flag_self_update' ), 10, 2 );
            add_action( 'admin_init', array( $this, 'maybe_redirect_after_update' ) );
            add_filter( 'update_plugin_complete_actions', array( $this, 'update_complete_actions' ), 10, 2 );
            add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_scripts' ) );
            add_action( 'wp_ajax_zionpe_verify_connection', array( $this, 'ajax_verify_connection' ) );
            
            // Custom update checker - checks ZionPe server for updates
            // Priority 99 to run AFTER WordPress.org checks
            add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_plugin_update' ), 99 );
            add_filter( 'site_transient_update_plugins', array( $this, 'check_for_plugin_update' ), 99 );
            add_filter( 'plugins_api', array( $this, 'plugin_info' ), 20, 3 );

            // Install ZionPe updates in the background, the way WordPress
            // updates itself, unless the merchant turned it off in settings.
            add_filter( 'auto_update_plugin', array( $this, 'auto_update_zionpe' ), 10, 2 );
            
            // Clear stale update cache on admin init
            add_action( 'admin_init', array( $this, 'maybe_clear_update_cache' ) );
            
            // Force refresh update check when visiting plugins page
            add_action( 'load-plugins.php', array( $this, 'force_update_check_on_plugins_page' ) );
            
            // Hide WordPress.org's outdated update row on plugins page
            add_action( 'admin_head-plugins.php', array( $this, 'hide_wp_org_update_notice' ) );

            // Frontend hooks
            add_action( 'wp_enqueue_scripts', array( $this, 'register_frontend_assets' ) );
            add_shortcode( 'zionpe_payment', array( $this, 'render_payment_shortcode' ) );

            // Apple Pay domain verification — serve the association file Apple
            // requires before the wallet may appear on this domain. Runs very
            // early so nothing else can claim the request.
            add_action( 'init', array( $this, 'maybe_serve_apple_pay_domain_file' ), 1 );

            // WooCommerce integration
            add_action( 'plugins_loaded', array( $this, 'init_woocommerce_gateway' ) );
            add_filter( 'woocommerce_payment_gateways', array( $this, 'add_woocommerce_gateway' ) );
            
            // WooCommerce Blocks integration
            add_action( 'woocommerce_blocks_loaded', array( $this, 'register_blocks_support' ) );

            // Declare WooCommerce HPOS compatibility
            add_action( 'before_woocommerce_init', array( $this, 'declare_hpos_compatibility' ) );

            // Plugin action links and row meta (Docs, Rate)
            add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'plugin_action_links' ) );
            add_filter( 'plugin_row_meta', array( $this, 'plugin_row_meta' ), 10, 4 );

            // Admin notices
            add_action( 'admin_notices', array( $this, 'admin_notices' ) );
            
            // Handle dismiss update notice
            add_action( 'admin_init', array( $this, 'handle_dismiss_update' ) );
            
            // Dashboard widget
            add_action( 'wp_dashboard_setup', array( $this, 'add_dashboard_widget' ) );
            add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_dashboard_scripts' ) );
            add_action( 'wp_ajax_zionpe_get_revenue_stats', array( $this, 'ajax_get_revenue_stats' ) );
        }

        /**
         * Register admin menu
         */
        public function register_settings_page() {
            // Custom ZionPe icon (base64 encoded SVG - Yellow Z logo)
            $icon_svg = 'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><g fill="#F5C518"><path d="M10.03,5.24c0,.02-.06,1.46-1.78,3.22H4.61c1.37-1.75,1.39-3.13,1.39-3.21l4.03-.01Z"/><path d="M15.26,5.24c0,.02-.08,2.09-3.01,4.29-3.44,2.59-3.48,5.12-3.48,5.23H4.74c.01-.13.16-2.14,3.01-4.28,3.44-2.59,3.48-5.13,3.48-5.23l4.03-.01Z"/><path d="M15.39,11.54c-1.37,1.75-1.39,3.14-1.39,3.22H9.97c.01-.11.12-1.52,1.78-3.22h3.64Z"/></g></svg>' );
            
            add_menu_page(
                __( 'ZionPe Payments', 'zionpe-payments' ),
                __( 'ZionPe', 'zionpe-payments' ),
                'manage_options',
                'zionpe-payments',
                array( $this, 'render_settings_page' ),
                $icon_svg,
                56
            );
        }

        /**
         * Register settings
         */
        public function register_settings() {
            register_setting( self::OPTION_GROUP, self::OPTION_API_BASE_URL, array(
                'type' => 'string',
                'sanitize_callback' => 'esc_url_raw',
                'default' => 'https://zionpe.com/api',
            ));

            register_setting( self::OPTION_GROUP, self::OPTION_API_KEY, array(
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => '',
            ));

            register_setting( self::OPTION_GROUP, self::OPTION_SITE_SECRET, array(
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => '',
            ));

            register_setting( self::OPTION_GROUP, self::OPTION_WC_ENABLED, array(
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => 'yes',
            ));

            register_setting( self::OPTION_GROUP, self::OPTION_RETURN_URL, array(
                'type' => 'string',
                'sanitize_callback' => 'esc_url_raw',
                'default' => '',
            ));

            register_setting( self::OPTION_GROUP, self::OPTION_AUTO_UPDATE, array(
                'type' => 'string',
                'sanitize_callback' => array( $this, 'sanitize_yes_no' ),
                'default' => 'yes',
            ));

            register_setting( self::OPTION_GROUP, self::OPTION_PAY_WITH_ZIONPE, array(
                'type' => 'string',
                'sanitize_callback' => array( $this, 'sanitize_yes_no' ),
                'default' => 'yes',
            ));

            // Pay with ZionPe on product and cart pages (1.26.0), on by default.
            register_setting( self::OPTION_GROUP, self::OPTION_PWZ_PRODUCT, array(
                'type' => 'string',
                'sanitize_callback' => array( $this, 'sanitize_yes_no' ),
                'default' => 'yes',
            ));

            register_setting( self::OPTION_GROUP, self::OPTION_SUCCESS_MESSAGE, array(
                'type' => 'string',
                'sanitize_callback' => 'sanitize_textarea_field',
                'default' => 'Thank you for your payment! Your transaction has been completed successfully.',
            ));
        }

        /**
         * The Pay with ZionPe Z mark for the settings screen (no WooCommerce
         * needed to draw it).
         */
        public static function pwz_mark_svg_admin() {
            return '<svg aria-hidden="true" focusable="false" viewBox="225 258 575 508" width="22" height="19" fill="currentColor">'
                . '<path d="M513.68,268.51c-.05.86-2.89,74.72-91.07,164.63h-186.56c69.85-89.6,70.92-160.31,70.92-164.32l206.71-.3h0Z"/>'
                . '<path d="M781.25,268.51c0,1.02-4.06,106.71-153.87,219.3-176.2,132.44-178.23,262.25-178.23,267.68h-206.71c.41-6.8,8.43-109.6,153.92-219,176.2-132.39,178.23-262.2,178.23-267.68l206.66-.3Z"/>'
                . '<path d="M787.95,590.86c-70.05,89.75-71.17,160.67-71.17,164.63h-206.71c.3-5.69,5.89-77.67,91.37-164.63h186.51Z"/>'
                . '</svg>';
        }

        /**
         * Settings checkbox: anything but "yes" is "no".
         */
        public function sanitize_yes_no( $value ) {
            return 'yes' === $value ? 'yes' : 'no';
        }

        /**
         * WordPress background updates: on for this plugin unless the
         * merchant switched "Install updates automatically" off. Other
         * plugins keep whatever WordPress decided.
         */
        public function auto_update_zionpe( $update, $item ) {
            $file = isset( $item->plugin ) ? $item->plugin : '';
            if ( plugin_basename( __FILE__ ) !== $file ) {
                return $update;
            }
            return 'no' !== get_option( self::OPTION_AUTO_UPDATE, 'yes' );
        }

        /**
         * Security notice when this server runs a PHP version with a known
         * critical flaw. The safe versions come from ZionPe's update check
         * (php_security in update-info), so a new advisory needs no release.
         */
        private function maybe_show_php_security_notice( $screen ) {
            if ( ! $screen || ! current_user_can( 'manage_options' ) ) {
                return;
            }
            $relevant_screens = array( 'dashboard', 'toplevel_page_zionpe-payments', 'plugins', 'woocommerce_page_wc-settings', 'update-core' );
            if ( ! in_array( $screen->id, $relevant_screens, true ) ) {
                return;
            }
            $info = get_transient( 'zionpe_update_info' );
            if ( ! is_array( $info ) || empty( $info['php_security']['patched'] ) ) {
                return;
            }
            $advisory = $info['php_security'];
            $branch   = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
            $target   = '';
            if ( isset( $advisory['patched'][ $branch ] ) ) {
                if ( version_compare( PHP_VERSION, $advisory['patched'][ $branch ], '<' ) ) {
                    $target = $advisory['patched'][ $branch ];
                }
            } elseif ( ! empty( $advisory['oldestSupportedBranch'] ) && version_compare( $branch, $advisory['oldestSupportedBranch'], '<' ) ) {
                $target = isset( $advisory['patched']['8.4'] ) ? $advisory['patched']['8.4'] : '';
            }
            if ( '' === $target ) {
                return;
            }
            echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'ZionPe security notice:', 'zionpe-payments' ) . '</strong> ' .
                sprintf(
                    /* translators: 1: current PHP version, 2: safe PHP version */
                    esc_html__( 'This server runs PHP %1$s, which has a critical security flaw that can let attackers into your server and read your store\'s keys. Ask your hosting provider to update PHP to %2$s or newer, then create a new Site Secret in your ZionPe dashboard and paste it here.', 'zionpe-payments' ),
                    esc_html( PHP_VERSION ),
                    esc_html( $target )
                ) .
                '</p></div>';
        }

        /**
         * Enqueue admin scripts
         */
        public function enqueue_admin_scripts( $hook ) {
            if ( 'toplevel_page_zionpe-payments' !== $hook ) {
                return;
            }

            wp_enqueue_style( 'zionpe-admin', ZIONPE_PAYMENTS_PLUGIN_URL . 'assets/css/admin.css', array(), ZIONPE_PAYMENTS_VERSION );
            wp_enqueue_script( 'zionpe-admin', ZIONPE_PAYMENTS_PLUGIN_URL . 'assets/js/admin.js', array( 'jquery' ), ZIONPE_PAYMENTS_VERSION, true );
            wp_localize_script( 'zionpe-admin', 'zionpe_admin', array(
                'ajax_url' => admin_url( 'admin-ajax.php' ),
                'nonce' => wp_create_nonce( 'zionpe_admin_nonce' ),
                'version' => ZIONPE_PAYMENTS_VERSION,
                'site_url' => get_site_url(),
            ));
        }

        /**
         * AJAX: Verify connection
         */
        public function ajax_verify_connection() {
            check_ajax_referer( 'zionpe_admin_nonce', 'nonce' );

            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array( 'message' => 'Unauthorized' ) );
            }

            // Get from AJAX request first, then fallback to saved options
            $api_base_url = isset( $_POST['api_base_url'] ) ? sanitize_text_field( wp_unslash( $_POST['api_base_url'] ) ) : '';
            $api_key = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';

            // Fallback to saved options if not provided in request
            if ( empty( $api_base_url ) ) {
                $api_base_url = get_option( self::OPTION_API_BASE_URL, 'https://zionpe.com/api' );
            }
            if ( empty( $api_key ) ) {
                $api_key = get_option( self::OPTION_API_KEY, '' );
            }

            // Trim whitespace
            $api_base_url = trim( $api_base_url );
            $api_key = trim( $api_key );

            if ( empty( $api_key ) ) {
                wp_send_json_error( array( 'message' => 'Please enter your ZionPe Site Key.' ) );
            }

            if ( empty( $api_base_url ) ) {
                $api_base_url = 'https://zionpe.com/api';
            }

            // Test connection - send site URL for auto-registration
            $url = rtrim( $api_base_url, '/' ) . '/wp/plugin/verify';
            $response = wp_remote_post( $url, array(
                'timeout' => 15,
                'headers' => array( 'Content-Type' => 'application/json' ),
                'body' => wp_json_encode( array( 
                    'siteKey' => $api_key,
                    'siteUrl' => get_site_url(),
                    'pluginVersion' => ZIONPE_PAYMENTS_VERSION,
                ) ),
            ));

            if ( is_wp_error( $response ) ) {
                wp_send_json_error( array( 'message' => 'Connection failed: ' . $response->get_error_message() ) );
            }

            $body = json_decode( wp_remote_retrieve_body( $response ), true );

            if ( ! empty( $body['success'] ) ) {
                wp_send_json_success( array(
                    'message' => 'Connection successful! Your ZionPe account is connected.',
                    'account' => $body['account'] ?? '',
                ));
            } else {
                wp_send_json_error( array( 
                    'message' => $body['message'] ?? 'Invalid Site Key or connection failed.',
                ) );
            }
        }


        /**
         * Admin notices
         */
        public function admin_notices() {
            $screen = get_current_screen();
            
            // Show Site Key notice on plugin settings page
            if ( $screen && 'toplevel_page_zionpe-payments' === $screen->id ) {
                $api_key = get_option( self::OPTION_API_KEY, '' );
                if ( empty( $api_key ) ) {
                    echo '<div class="notice notice-warning"><p><strong>ZionPe:</strong> ' . esc_html__( 'Please enter your ZionPe Site Key to start accepting payments.', 'zionpe-payments' ) . '</p></div>';
                }
            }

            // Result of the Site Secret handshake run when gateway settings
            // were just saved — success confirmation or actionable failure.
            $secret_check = get_transient( 'zionpe_secret_check' );
            if ( $secret_check && is_array( $secret_check ) && ! empty( $secret_check['message'] ) ) {
                delete_transient( 'zionpe_secret_check' );
                $status = isset( $secret_check['status'] ) ? $secret_check['status'] : 'unknown';
                $class  = 'ok' === $status ? 'notice-success' : ( 'fail' === $status ? 'notice-error' : 'notice-warning' );
                $icon   = 'ok' === $status ? '✅' : ( 'fail' === $status ? '❌' : '⚠️' );
                echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p><strong>' . esc_html( $icon ) . ' ZionPe:</strong> ' . esc_html( $secret_check['message'] ) . '</p></div>';
            }

            // Nudge for the Site Secret: without it, refunds fail and
            // server-to-server calls run in reduced-security mode.
            $this->maybe_show_site_secret_notice( $screen );

            $this->maybe_show_php_security_notice( $screen );
            
            // Show update notice on all admin pages
            $this->show_update_notice();
        }

        /**
         * Warn when the gateway is configured but no Site Secret is set.
         * Shown only on ZionPe, plugins and WooCommerce settings screens.
         */
        private function maybe_show_site_secret_notice( $screen ) {
            if ( ! $screen || ! current_user_can( 'manage_options' ) ) {
                return;
            }
            $relevant_screens = array( 'toplevel_page_zionpe-payments', 'plugins', 'woocommerce_page_wc-settings' );
            if ( ! in_array( $screen->id, $relevant_screens, true ) ) {
                return;
            }
            // Only nag once the gateway is actually usable (Site Key present).
            $gateway_settings = get_option( 'woocommerce_zionpe_settings', array() );
            $site_key = ! empty( $gateway_settings['site_key'] ) ? $gateway_settings['site_key'] : get_option( self::OPTION_API_KEY, '' );
            if ( empty( $site_key ) ) {
                return;
            }
            $site_secret = ! empty( $gateway_settings['site_secret'] ) ? $gateway_settings['site_secret'] : get_option( 'zionpe_site_secret', '' );
            if ( ! empty( $site_secret ) ) {
                return;
            }
            $settings_url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=zionpe' );
            echo '<div class="notice notice-warning"><p><strong>ZionPe:</strong> ' .
                esc_html__( 'Your Site Secret is not set. Refunds will fail and payment verification runs in reduced-security mode. Copy the Site Secret from your ZionPe dashboard (WooCommerce settings) and paste it into', 'zionpe-payments' ) .
                ' <a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'WooCommerce → Settings → Payments → ZionPe', 'zionpe-payments' ) . '</a>.</p></div>';
        }

        /**
         * Show update available notice on dashboard
         */
        private function show_update_notice() {
            // Only show to admins
            if ( ! current_user_can( 'update_plugins' ) ) {
                return;
            }

            // Check if user dismissed the notice
            $dismissed_version = get_option( 'zionpe_dismissed_update', '' );
            
            // Get cached update info (cache for 12 hours)
            $update_info = get_transient( 'zionpe_update_check' );
            
            // IMPORTANT: Validate cached data - if cached "new_version" is <= current version, clear cache
            if ( $update_info && ! empty( $update_info['new_version'] ) ) {
                if ( version_compare( ZIONPE_PAYMENTS_VERSION, $update_info['new_version'], '>=' ) ) {
                    // Cached data is stale - user has already updated
                    delete_transient( 'zionpe_update_check' );
                    $update_info = false;
                }
            }
            
            if ( false === $update_info ) {
                // Fetch update info from API
                $api_base_url = get_option( self::OPTION_API_BASE_URL, 'https://zionpe.com/api' );
                $response = wp_remote_get( 
                    trailingslashit( $api_base_url ) . 'wp/plugin/update-info?current_version=' . ZIONPE_PAYMENTS_VERSION . '&php=' . rawurlencode( PHP_VERSION ) . '&t=' . time(),
                    array( 'timeout' => 10 )
                );
                
                if ( ! is_wp_error( $response ) ) {
                    $body = json_decode( wp_remote_retrieve_body( $response ), true );
                    if ( ! empty( $body['success'] ) ) {
                        $server_version = $body['current_version'] ?? '';
                        // Double-check: only mark needs_update if server version is actually newer
                        $actual_needs_update = ! empty( $server_version ) && version_compare( ZIONPE_PAYMENTS_VERSION, $server_version, '<' );
                        
                        $update_info = array(
                            'needs_update' => $actual_needs_update,
                            'new_version' => $server_version,
                            'download_url' => $body['data']['download_url'] ?? '',
                            'checked_version' => ZIONPE_PAYMENTS_VERSION, // Store which version we checked from
                        );
                        set_transient( 'zionpe_update_check', $update_info, 12 * HOUR_IN_SECONDS );
                    }
                }
            }
            
            // Final validation: Show notice ONLY if update is truly available
            $should_show_notice = ! empty( $update_info['needs_update'] ) 
                && ! empty( $update_info['new_version'] )
                && version_compare( ZIONPE_PAYMENTS_VERSION, $update_info['new_version'], '<' )
                && $update_info['new_version'] !== $dismissed_version;
            
            if ( $should_show_notice ) {
                $new_version = esc_html( $update_info['new_version'] );
                $current_version = esc_html( ZIONPE_PAYMENTS_VERSION );
                $plugin_file = plugin_basename( ZIONPE_PAYMENTS_PLUGIN_DIR . 'zionpe-payments.php' );
                
                // Use WordPress's native update URL for one-click update
                $update_url = wp_nonce_url( 
                    admin_url( 'update.php?action=upgrade-plugin&plugin=' . urlencode( $plugin_file ) ), 
                    'upgrade-plugin_' . $plugin_file 
                );
                $dismiss_url = wp_nonce_url( admin_url( 'admin.php?page=zionpe-payments&zionpe_dismiss_update=' . $new_version ), 'zionpe_dismiss_update' );
                
                echo '<div class="notice notice-warning zionpe-update-notice" style="padding: 15px; border-left-color: #ff9500;">
                    <div style="display: flex; align-items: center; gap: 15px; flex-wrap: wrap;">
                        <div style="background: linear-gradient(135deg, #ff9500 0%, #ff5e3a 100%); color: #fff; padding: 8px 15px; border-radius: 6px; font-weight: bold;">
                            <span class="dashicons dashicons-update" style="font-size: 18px; vertical-align: middle; margin-right: 5px;"></span>
                            ' . esc_html__( 'Update Available', 'zionpe-payments' ) . '
                        </div>
                        <div style="flex: 1;">
                            <strong>ZionPe Payments ' . esc_html( $new_version ) . '</strong> ' . esc_html__( 'is available!', 'zionpe-payments' ) . ' 
                            ' .
                            /* translators: %s: Current plugin version number */
                            sprintf( esc_html__( 'You are using version %s.', 'zionpe-payments' ), esc_html( $current_version ) ) . '
                        </div>
                        <div>
                            <a href="' . esc_url( $update_url ) . '" class="button button-primary" style="margin-right: 10px;">
                                ' . esc_html__( 'Update Now', 'zionpe-payments' ) . '
                            </a>
                            <a href="' . esc_url( $dismiss_url ) . '" class="button button-secondary">
                                ' . esc_html__( 'Dismiss', 'zionpe-payments' ) . '
                            </a>
                        </div>
                    </div>
                </div>';
            }
        }

        /**
         * Handle dismiss update notice
         */
        public function handle_dismiss_update() {
            if ( isset( $_GET['zionpe_dismiss_update'] ) && isset( $_GET['_wpnonce'] ) ) {
                if ( wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'zionpe_dismiss_update' ) && current_user_can( 'update_plugins' ) ) {
                    $version = sanitize_text_field( wp_unslash( $_GET['zionpe_dismiss_update'] ) );
                    update_option( 'zionpe_dismissed_update', $version );
                    wp_safe_redirect( admin_url( 'admin.php?page=zionpe-payments' ) );
                    exit;
                }
            }
        }

        /**
         * Add dashboard widget
         */
        public function add_dashboard_widget() {
            if ( ! current_user_can( 'manage_options' ) ) {
                return;
            }
            
            // context 'side' + priority 'high' pins the widget to the TOP of
            // the right-hand column by default — merchants should not have to
            // drag it up from the bottom on a fresh install.
            wp_add_dashboard_widget(
                'zionpe_payments_dashboard_widget',
                '<span class="dashicons dashicons-credit-card" style="color: #f5c518;"></span> ZionPe Payments',
                array( $this, 'render_dashboard_widget' ),
                null,
                null,
                'side',
                'high'
            );
        }

        /**
         * Enqueue dashboard widget scripts
         */
        public function enqueue_dashboard_scripts( $hook ) {
            if ( 'index.php' !== $hook ) {
                return;
            }
            
            // Add inline styles for dashboard widget
            wp_add_inline_style( 'dashboard', $this->get_dashboard_widget_styles() );
            
            // Add inline script for dashboard widget
            wp_add_inline_script( 'jquery', $this->get_dashboard_widget_script() );
        }

        /**
         * Get dashboard widget CSS styles
         */
        private function get_dashboard_widget_styles() {
            return '
                #zionpe_payments_dashboard_widget .inside {
                    padding: 0 !important;
                    margin: 0 !important;
                }
                .zionpe-dashboard-widget {
                    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif;
                }
                .zionpe-widget-header {
                    background: linear-gradient(135deg, #1a1a2e 0%, #16213e 50%, #0f3460 100%);
                    color: #fff;
                    padding: 20px;
                    border-radius: 0;
                }
                .zionpe-widget-header h3 {
                    margin: 0 0 8px 0;
                    font-size: 18px;
                    font-weight: 600;
                    color: #f5c518;
                }
                .zionpe-widget-header p {
                    margin: 0;
                    font-size: 13px;
                    opacity: 0.9;
                    line-height: 1.5;
                }
                .zionpe-widget-stats {
                    display: grid;
                    grid-template-columns: 1fr 1fr;
                    gap: 1px;
                    background: #e5e5e5;
                    border-bottom: 1px solid #e5e5e5;
                }
                .zionpe-stat-box {
                    background: #fff;
                    padding: 15px;
                    text-align: center;
                }
                .zionpe-stat-box.full-width {
                    grid-column: 1 / -1;
                }
                .zionpe-stat-label {
                    font-size: 11px;
                    text-transform: uppercase;
                    color: #666;
                    margin-bottom: 5px;
                    letter-spacing: 0.5px;
                }
                .zionpe-stat-value {
                    font-size: 24px;
                    font-weight: 700;
                    color: #1a1a2e;
                }
                .zionpe-stat-value.success {
                    color: #00a32a;
                }
                .zionpe-stat-value.pending {
                    color: #dba617;
                }
                .zionpe-stat-subtext {
                    font-size: 11px;
                    color: #888;
                    margin-top: 3px;
                }
                .zionpe-widget-footer {
                    padding: 15px 20px;
                    background: #fafafa;
                    display: flex;
                    gap: 10px;
                    flex-wrap: wrap;
                    justify-content: center;
                }
                .zionpe-widget-btn {
                    display: inline-flex;
                    align-items: center;
                    gap: 6px;
                    padding: 8px 16px;
                    border-radius: 5px;
                    font-size: 12px;
                    font-weight: 500;
                    text-decoration: none;
                    transition: all 0.2s ease;
                }
                .zionpe-widget-btn-primary {
                    background: linear-gradient(135deg, #f5c518 0%, #e6b800 100%);
                    color: #1a1a2e;
                    border: none;
                }
                .zionpe-widget-btn-primary:hover {
                    background: linear-gradient(135deg, #e6b800 0%, #d4a800 100%);
                    color: #1a1a2e;
                    transform: translateY(-1px);
                    box-shadow: 0 2px 8px rgba(245, 197, 24, 0.4);
                }
                .zionpe-widget-btn-secondary {
                    background: #fff;
                    color: #1a1a2e;
                    border: 1px solid #ddd;
                }
                .zionpe-widget-btn-secondary:hover {
                    background: #f5f5f5;
                    color: #1a1a2e;
                    border-color: #ccc;
                }
                .zionpe-widget-loading {
                    text-align: center;
                    padding: 30px;
                    color: #666;
                }
                .zionpe-widget-loading .spinner {
                    float: none;
                    margin: 0 auto 10px;
                }
                .zionpe-refresh-btn {
                    background: none;
                    border: none;
                    color: #888;
                    cursor: pointer;
                    padding: 5px;
                    font-size: 16px;
                    opacity: 0.7;
                    transition: opacity 0.2s;
                }
                .zionpe-refresh-btn:hover {
                    opacity: 1;
                }
                .zionpe-refresh-btn.spinning .dashicons {
                    animation: zionpe-spin 1s linear infinite;
                }
                @keyframes zionpe-spin {
                    100% { transform: rotate(360deg); }
                }
            ';
        }

        /**
         * Get dashboard widget JavaScript
         */
        private function get_dashboard_widget_script() {
            $ajax_url = admin_url( 'admin-ajax.php' );
            $nonce = wp_create_nonce( 'zionpe_dashboard_nonce' );
            
            return "
                jQuery(document).ready(function($) {
                    function loadZionPeStats() {
                        var container = $('#zionpe-stats-container');
                        if (!container.length) return;
                        
                        container.html('<div class=\"zionpe-widget-loading\"><span class=\"spinner is-active\"></span><p>Loading stats...</p></div>');
                        
                        $.ajax({
                            url: '{$ajax_url}',
                            type: 'POST',
                            data: {
                                action: 'zionpe_get_revenue_stats',
                                nonce: '{$nonce}'
                            },
                            success: function(response) {
                                if (response.success) {
                                    var d = response.data;
                                    var html = '<div class=\"zionpe-widget-stats\">' +
                                        '<div class=\"zionpe-stat-box\">' +
                                            '<div class=\"zionpe-stat-label\">Today\\'s Revenue</div>' +
                                            '<div class=\"zionpe-stat-value success\">' + d.today_revenue + '</div>' +
                                            '<div class=\"zionpe-stat-subtext\">' + d.today_sub + '</div>' +
                                        '</div>' +
                                        '<div class=\"zionpe-stat-box\">' +
                                            '<div class=\"zionpe-stat-label\">This Month</div>' +
                                            '<div class=\"zionpe-stat-value\">' + d.month_revenue + '</div>' +
                                            '<div class=\"zionpe-stat-subtext\">' + d.month_sub + '</div>' +
                                        '</div>' +
                                        '<div class=\"zionpe-stat-box\">' +
                                            '<div class=\"zionpe-stat-label\">Pending Payments</div>' +
                                            '<div class=\"zionpe-stat-value pending\">' + d.pending_revenue + '</div>' +
                                            '<div class=\"zionpe-stat-subtext\">' + d.pending_sub + '</div>' +
                                        '</div>' +
                                        '<div class=\"zionpe-stat-box\">' +
                                            '<div class=\"zionpe-stat-label\">Total Revenue</div>' +
                                            '<div class=\"zionpe-stat-value\">' + d.total_revenue + '</div>' +
                                            '<div class=\"zionpe-stat-subtext\">' + d.total_sub + '</div>' +
                                        '</div>' +
                                    '</div>';
                                    if (d.notes && d.notes.length) {
                                        html += '<div style=\"padding:8px 15px 10px;font-size:11px;color:#777;line-height:1.5;border-top:1px solid #eee;background:#fff;\">' +
                                            d.notes.map(function(n){ return '<div>' + n + '</div>'; }).join('') +
                                        '</div>';
                                    }
                                    container.html(html);
                                } else {
                                    container.html('<div class=\"zionpe-widget-loading\"><p>' + (response.data.message || 'Could not load stats') + '</p></div>');
                                }
                            },
                            error: function() {
                                container.html('<div class=\"zionpe-widget-loading\"><p>Connection error</p></div>');
                            }
                        });
                    }
                    
                    // Load stats on page load
                    loadZionPeStats();
                    
                    // Refresh button
                    $(document).on('click', '.zionpe-refresh-btn', function(e) {
                        e.preventDefault();
                        var btn = $(this);
                        btn.addClass('spinning');
                        loadZionPeStats();
                        setTimeout(function() { btn.removeClass('spinning'); }, 1000);
                    });
                });
            ";
        }

        /**
         * Render dashboard widget content
         */
        public function render_dashboard_widget() {
            $api_key = get_option( self::OPTION_API_KEY, '' );
            $woo_active = class_exists( 'WooCommerce' );
            ?>
            <div class="zionpe-dashboard-widget">
                <!-- Header with welcome message -->
                <div class="zionpe-widget-header">
                    <h3><?php esc_html_e( 'Welcome to ZionPe!', 'zionpe-payments' ); ?></h3>
                    <p>
                        <?php if ( empty( $api_key ) ) : ?>
                            <?php esc_html_e( 'Connect your ZionPe account to start accepting payments with the lowest fees in the UK.', 'zionpe-payments' ); ?>
                        <?php else : ?>
                            <?php esc_html_e( 'Your store is connected and ready to accept payments. Track your revenue below.', 'zionpe-payments' ); ?>
                        <?php endif; ?>
                    </p>
                </div>

                <!-- Stats Container (loaded via AJAX; works with or without WooCommerce) -->
                <?php if ( ! empty( $api_key ) ) : ?>
                    <div id="zionpe-stats-container">
                        <div class="zionpe-widget-loading">
                            <span class="spinner is-active"></span>
                            <p><?php esc_html_e( 'Loading stats...', 'zionpe-payments' ); ?></p>
                        </div>
                    </div>
                <?php else : ?>
                    <div class="zionpe-widget-stats">
                        <div class="zionpe-stat-box full-width">
                            <div class="zionpe-stat-label"><?php esc_html_e( 'Not Connected', 'zionpe-payments' ); ?></div>
                            <div class="zionpe-stat-value" style="font-size: 16px; color: #666;">
                                <?php esc_html_e( 'Enter your Site Key to view stats', 'zionpe-payments' ); ?>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Footer with actions -->
                <div class="zionpe-widget-footer">
                    <?php if ( empty( $api_key ) ) : ?>
                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=zionpe-payments' ) ); ?>" class="zionpe-widget-btn zionpe-widget-btn-primary">
                            <span class="dashicons dashicons-admin-network"></span>
                            <?php esc_html_e( 'Connect Account', 'zionpe-payments' ); ?>
                        </a>
                    <?php else : ?>
                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=zionpe-payments' ) ); ?>" class="zionpe-widget-btn zionpe-widget-btn-primary">
                            <span class="dashicons dashicons-admin-settings"></span>
                            <?php esc_html_e( 'Settings', 'zionpe-payments' ); ?>
                        </a>
                        <button type="button" class="zionpe-refresh-btn" title="<?php esc_attr_e( 'Refresh Stats', 'zionpe-payments' ); ?>">
                            <span class="dashicons dashicons-update"></span>
                        </button>
                    <?php endif; ?>
                    <a href="https://zionpe.com/user-app/zionpe" target="_blank" rel="noopener noreferrer" class="zionpe-widget-btn zionpe-widget-btn-secondary">
                        <span class="dashicons dashicons-external"></span>
                        <?php esc_html_e( 'ZionPe Dashboard', 'zionpe-payments' ); ?>
                    </a>
                    <a href="https://zionpe.com/contact" target="_blank" class="zionpe-widget-btn zionpe-widget-btn-secondary">
                        <span class="dashicons dashicons-email"></span>
                        <?php esc_html_e( 'Contact Support', 'zionpe-payments' ); ?>
                    </a>
                </div>
            </div>
            <?php
        }

        /**
         * AJAX: Get revenue stats for dashboard widget
         */
        /**
         * Shortcode/donation-form payments never create WooCommerce orders, so
         * the widget fetches them from ZionPe. Server-to-server + revenue data
         * → HMAC-signed with the Site Secret; without a secret this quietly
         * returns null and the widget shows WooCommerce figures only.
         */
        private function fetch_shortcode_stats( $site_key ) {
            $gateway_settings = get_option( 'woocommerce_zionpe_settings', array() );
            $secret = ! empty( $gateway_settings['site_secret'] ) ? $gateway_settings['site_secret'] : get_option( 'zionpe_site_secret', '' );
            $secret = trim( (string) $secret );
            if ( '' === $secret || '' === $site_key ) {
                return null;
            }

            $api_base = get_option( self::OPTION_API_BASE_URL, 'https://zionpe.com/api' );
            $body     = wp_json_encode( array( 'siteKey' => $site_key ) );
            $ts       = (string) time();

            $response = wp_remote_post( rtrim( $api_base, '/' ) . '/wp/checkout/site-stats', array(
                'timeout' => 15,
                'headers' => array(
                    'Content-Type'        => 'application/json',
                    'X-ZionPe-Timestamp'  => $ts,
                    'X-ZionPe-Signature'  => hash_hmac( 'sha256', $ts . '.' . $body, $secret ),
                ),
                'body'    => $body,
            ) );

            if ( is_wp_error( $response ) ) {
                return null;
            }
            $data = json_decode( wp_remote_retrieve_body( $response ), true );
            if ( empty( $data['success'] ) || ! isset( $data['currencies'] ) || ! is_array( $data['currencies'] ) ) {
                return null;
            }
            return $data['currencies'];
        }

        public function ajax_get_revenue_stats() {
            check_ajax_referer( 'zionpe_dashboard_nonce', 'nonce' );

            if ( ! current_user_can( 'manage_options' ) ) {
                wp_send_json_error( array( 'message' => 'Unauthorized' ) );
            }

            $woo_active = class_exists( 'WooCommerce' );

            // Store currency drives every figure in the widget so the merchant
            // knows exactly which currency they are looking at.
            if ( $woo_active ) {
                $currency_code = get_woocommerce_currency();
                $currency      = get_woocommerce_currency_symbol();
            } else {
                $currency_code = 'GBP';
                $currency      = '£';
            }

            $today_revenue = 0;
            $month_revenue = 0;
            $pending_revenue = 0;
            $total_revenue = 0;
            $today_orders = array();
            $month_orders = array();
            $pending_orders = array();
            $all_orders = array();

            if ( $woo_active ) {
                $today_start = gmdate( 'Y-m-d 00:00:00' );
                $today_end   = gmdate( 'Y-m-d 23:59:59' );
                $month_start = gmdate( 'Y-m-01 00:00:00' );
                $month_end   = gmdate( 'Y-m-t 23:59:59' );

                $today_orders = wc_get_orders( array(
                    'status' => array( 'completed', 'processing' ),
                    'payment_method' => 'zionpe',
                    'date_created' => $today_start . '...' . $today_end,
                    'return' => 'ids',
                ) );
                foreach ( $today_orders as $order_id ) {
                    $order = wc_get_order( $order_id );
                    if ( $order ) {
                        $today_revenue += $order->get_total();
                    }
                }

                $month_orders = wc_get_orders( array(
                    'status' => array( 'completed', 'processing' ),
                    'payment_method' => 'zionpe',
                    'date_created' => $month_start . '...' . $month_end,
                    'return' => 'ids',
                ) );
                foreach ( $month_orders as $order_id ) {
                    $order = wc_get_order( $order_id );
                    if ( $order ) {
                        $month_revenue += $order->get_total();
                    }
                }

                $pending_orders = wc_get_orders( array(
                    'status' => array( 'pending', 'on-hold' ),
                    'payment_method' => 'zionpe',
                    'return' => 'ids',
                ) );
                foreach ( $pending_orders as $order_id ) {
                    $order = wc_get_order( $order_id );
                    if ( $order ) {
                        $pending_revenue += $order->get_total();
                    }
                }

                $all_orders = wc_get_orders( array(
                    'status' => array( 'completed', 'processing' ),
                    'payment_method' => 'zionpe',
                    'limit' => -1,
                    'return' => 'ids',
                ) );
                foreach ( $all_orders as $order_id ) {
                    $order = wc_get_order( $order_id );
                    if ( $order ) {
                        $total_revenue += $order->get_total();
                    }
                }
            }

            // Shortcode/donation-form payments (from ZionPe, store currency
            // only — other currencies are surfaced as a note, never mixed in).
            $form_today = 0;
            $form_today_count = 0;
            $form_month = 0;
            $form_month_count = 0;
            $form_total = 0;
            $form_total_count = 0;
            $other_currency_total = array();

            $site_key = get_option( self::OPTION_API_KEY, '' );
            $shortcode_stats = $this->fetch_shortcode_stats( $site_key );
            if ( is_array( $shortcode_stats ) ) {
                foreach ( $shortcode_stats as $row ) {
                    if ( ! is_array( $row ) || empty( $row['currency'] ) ) {
                        continue;
                    }
                    if ( strtoupper( $row['currency'] ) === strtoupper( $currency_code ) ) {
                        $form_today       += floatval( $row['today'] );
                        $form_today_count += intval( $row['todayCount'] );
                        $form_month       += floatval( $row['month'] );
                        $form_month_count += intval( $row['monthCount'] );
                        $form_total       += floatval( $row['total'] );
                        $form_total_count += intval( $row['totalCount'] );
                    } elseif ( floatval( $row['total'] ) > 0 ) {
                        $other_currency_total[] = strtoupper( $row['currency'] ) . ' ' . number_format( floatval( $row['total'] ), 2 );
                    }
                }
            }

            $sub = function( $orders, $forms ) {
                $parts = array();
                if ( $orders > 0 || $forms === 0 ) {
                    /* translators: %d: number of WooCommerce orders */
                    $parts[] = sprintf( _n( '%d order', '%d orders', $orders, 'zionpe-payments' ), $orders );
                }
                if ( $forms > 0 ) {
                    /* translators: %d: number of payment-form payments */
                    $parts[] = sprintf( _n( '%d form payment', '%d form payments', $forms, 'zionpe-payments' ), $forms );
                }
                return implode( ' · ', $parts );
            };

            $notes = array();
            /* translators: 1: currency code, 2: currency symbol */
            $notes[] = sprintf( __( 'Store currency: %1$s (%2$s)', 'zionpe-payments' ), $currency_code, html_entity_decode( $currency ) );
            if ( ! empty( $other_currency_total ) ) {
                /* translators: %s: comma-separated other-currency totals */
                $notes[] = sprintf( __( 'Not included (other currencies): %s', 'zionpe-payments' ), implode( ', ', $other_currency_total ) );
            }
            if ( null === $shortcode_stats ) {
                $notes[] = __( 'Payment-form revenue needs your Site Secret (WooCommerce → Payments → ZionPe).', 'zionpe-payments' );
            }

            wp_send_json_success( array(
                'today_revenue'   => $currency . number_format( $today_revenue + $form_today, 2 ),
                'today_sub'       => $sub( count( $today_orders ), $form_today_count ),
                'month_revenue'   => $currency . number_format( $month_revenue + $form_month, 2 ),
                'month_sub'       => $sub( count( $month_orders ), $form_month_count ),
                'pending_revenue' => $currency . number_format( $pending_revenue, 2 ),
                'pending_sub'     => $sub( count( $pending_orders ), 0 ),
                'total_revenue'   => $currency . number_format( $total_revenue + $form_total, 2 ),
                'total_sub'       => __( 'All time via ZionPe', 'zionpe-payments' ) . ( $form_total_count > 0 ? ' · ' . $sub( count( $all_orders ), $form_total_count ) : '' ),
                'notes'           => $notes,
            ) );
        }

        /**
         * Force update check when visiting plugins page
         */
        public function force_update_check_on_plugins_page() {
            // Clear our update caches to get fresh data
            delete_transient( 'zionpe_update_info' );
            delete_transient( 'zionpe_update_check' );
            
            // Force WordPress to re-check updates
            delete_site_transient( 'update_plugins' );
        }

        /**
         * Clear stale update cache if WordPress.org version doesn't match ZionPe server
         * This ensures our version always takes precedence
         */
        public function maybe_clear_update_cache() {
            // Only run once per page load
            static $checked = false;
            if ( $checked ) {
                return;
            }
            $checked = true;
            
            // Always clear our internal caches if they have stale data
            $update_info = get_transient( 'zionpe_update_info' );
            if ( $update_info && isset( $update_info['version'] ) ) {
                // If cached version is older than or equal to current, it's stale
                if ( version_compare( $update_info['version'], ZIONPE_PAYMENTS_VERSION, '<=' ) ) {
                    delete_transient( 'zionpe_update_info' );
                }
            }
            
            $update_check = get_transient( 'zionpe_update_check' );
            if ( $update_check && isset( $update_check['new_version'] ) ) {
                // If cached "new" version is older than or equal to current, it's stale
                if ( version_compare( $update_check['new_version'], ZIONPE_PAYMENTS_VERSION, '<=' ) ) {
                    delete_transient( 'zionpe_update_check' );
                }
            }
            
            // Check if we need to clear the WordPress update cache
            $update_plugins = get_site_transient( 'update_plugins' );
            if ( ! $update_plugins ) {
                return;
            }
            
            $plugin_file = plugin_basename( __FILE__ );
            
            // If WordPress thinks there's an update, check if it's valid
            if ( isset( $update_plugins->response[ $plugin_file ] ) ) {
                $suggested_version = $update_plugins->response[ $plugin_file ]->new_version ?? '';
                
                // If the suggested version is OLDER than or equal to current version, it's stale
                if ( version_compare( ZIONPE_PAYMENTS_VERSION, $suggested_version, '>=' ) ) {
                    // Forcefully remove the stale update info
                    unset( $update_plugins->response[ $plugin_file ] );
                    
                    // Add to no_update list to prevent WordPress from checking again
                    if ( ! isset( $update_plugins->no_update ) ) {
                        $update_plugins->no_update = array();
                    }
                    $update_plugins->no_update[ $plugin_file ] = (object) array(
                        'slug'        => 'zionpe-payments',
                        'plugin'      => $plugin_file,
                        'new_version' => ZIONPE_PAYMENTS_VERSION,
                        'url'         => 'https://zionpe.com',
                        'package'     => '',
                    );
                    
                    // Save the corrected transient
                    set_site_transient( 'update_plugins', $update_plugins );
                }
            }
        }

        /**
         * Hide WordPress.org's outdated update notice on the plugins page
         * This is needed because WordPress.org may show an older version (1.7.6)
         * while we've already updated via our custom update server
         */
        public function hide_wp_org_update_notice() {
            $plugin_file = plugin_basename( __FILE__ );
            
            // Get update info from WordPress
            $update_plugins = get_site_transient( 'update_plugins' );
            
            // Check if WordPress thinks there's an update
            if ( isset( $update_plugins->response[ $plugin_file ] ) ) {
                $suggested_version = $update_plugins->response[ $plugin_file ]->new_version ?? '';
                
                // If the suggested version is OLDER than current version, hide the notice
                if ( version_compare( ZIONPE_PAYMENTS_VERSION, $suggested_version, '>=' ) ) {
                    // Add inline CSS to hide the outdated update row
                    echo '<style>
                        tr.plugin-update-tr[data-plugin="' . esc_attr( $plugin_file ) . '"] {
                            display: none !important;
                        }
                        /* Also hide if it shows old version */
                        tr.plugin-update-tr[data-plugin="' . esc_attr( $plugin_file ) . '"] .update-message {
                            display: none !important;
                        }
                    </style>';
                    
                    // Also use JavaScript to remove the notice row entirely
                    echo '<script>
                        document.addEventListener("DOMContentLoaded", function() {
                            var rows = document.querySelectorAll(\'tr.plugin-update-tr[data-plugin="' . esc_js( $plugin_file ) . '"]\');
                            rows.forEach(function(row) {
                                var msgDiv = row.querySelector(".update-message");
                                if (msgDiv) {
                                    var text = msgDiv.textContent || "";
                                    // If showing an old version, hide it
                                    if (text.indexOf("1.7.") !== -1 || text.indexOf("1.6.") !== -1) {
                                        row.style.display = "none";
                                    }
                                }
                            });
                        });
                    </script>';
                }
            }
        }

        /**
         * Check for plugin updates from ZionPe server
         * This allows us to push updates faster than WordPress.org review process
         * IMPORTANT: This OVERRIDES WordPress.org updates to ensure correct version shows
         *
         * @param object $transient The update_plugins transient.
         * @return object Modified transient with our update info.
         */
        public function check_for_plugin_update( $transient ) {
            if ( empty( $transient->checked ) ) {
                return $transient;
            }

            $plugin_file = plugin_basename( __FILE__ );

            // Get remote version info (cached for 30 minutes only)
            $remote_info = get_transient( 'zionpe_update_info' );
            
            // Validate cache - if cached version is older than current, clear it
            if ( $remote_info && isset( $remote_info['version'] ) ) {
                if ( version_compare( $remote_info['version'], ZIONPE_PAYMENTS_VERSION, '<=' ) ) {
                    delete_transient( 'zionpe_update_info' );
                    $remote_info = false;
                }
            }
            
            if ( false === $remote_info ) {
                $api_base_url = get_option( self::OPTION_API_BASE_URL, 'https://zionpe.com/api' );
                $response = wp_remote_get(
                    trailingslashit( $api_base_url ) . 'wp/plugin/update-info?current_version=' . ZIONPE_PAYMENTS_VERSION . '&t=' . time(),
                    array( 
                        'timeout' => 15,
                        'headers' => array(
                            'Cache-Control' => 'no-cache',
                        ),
                    )
                );

                if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
                    return $transient;
                }

                $body = json_decode( wp_remote_retrieve_body( $response ), true );
                
                if ( empty( $body['success'] ) || empty( $body['data'] ) ) {
                    return $transient;
                }

                $remote_info = $body['data'];
                set_transient( 'zionpe_update_info', $remote_info, 30 * MINUTE_IN_SECONDS ); // 30 minutes cache
            }

            // Get the ZionPe server version (this is the authoritative source)
            $remote_version = isset( $remote_info['version'] ) ? $remote_info['version'] : '0.0.0';
            
            // ALWAYS remove any WordPress.org update for this plugin first
            // This ensures our version takes precedence
            if ( isset( $transient->response[ $plugin_file ] ) ) {
                unset( $transient->response[ $plugin_file ] );
            }
            
            // Only show update if ZionPe server has a newer version
            if ( version_compare( ZIONPE_PAYMENTS_VERSION, $remote_version, '<' ) ) {
                $transient->response[ $plugin_file ] = (object) array(
                    'slug'        => 'zionpe-payments',
                    'plugin'      => $plugin_file,
                    'new_version' => $remote_version,
                    'url'         => isset( $remote_info['homepage'] ) ? $remote_info['homepage'] : 'https://zionpe.com',
                    'package'     => isset( $remote_info['download_url'] ) ? $remote_info['download_url'] : '',
                    'icons'       => array(
                        '1x' => 'https://zionpe.com/ZionPe%20icon.jpg',
                        '2x' => 'https://zionpe.com/ZionPe%20icon.jpg',
                    ),
                    'banners'     => array(),
                    'tested'      => isset( $remote_info['tested'] ) ? $remote_info['tested'] : '',
                    'requires'    => isset( $remote_info['requires'] ) ? $remote_info['requires'] : '',
                    'requires_php'=> isset( $remote_info['requires_php'] ) ? $remote_info['requires_php'] : '',
                );
            } else {
                // No update needed - make sure plugin is in no_update list
                if ( ! isset( $transient->no_update ) ) {
                    $transient->no_update = array();
                }
                $transient->no_update[ $plugin_file ] = (object) array(
                    'slug'        => 'zionpe-payments',
                    'plugin'      => $plugin_file,
                    'new_version' => ZIONPE_PAYMENTS_VERSION,
                    'url'         => 'https://zionpe.com',
                    'package'     => '',
                );
            }

            return $transient;
        }

        /**
         * Plugin information for the update details popup
         *
         * @param false|object|array $result The result object or array.
         * @param string            $action The type of information being requested.
         * @param object            $args   Plugin API arguments.
         * @return false|object Plugin info or false.
         */
        public function plugin_info( $result, $action, $args ) {
            if ( 'plugin_information' !== $action ) {
                return $result;
            }

            if ( 'zionpe-payments' !== $args->slug ) {
                return $result;
            }

            // Get remote version info
            $remote_info = get_transient( 'zionpe_update_info' );
            
            if ( false === $remote_info ) {
                $api_base_url = get_option( self::OPTION_API_BASE_URL, 'https://zionpe.com/api' );
                $response = wp_remote_get(
                    trailingslashit( $api_base_url ) . 'wp/plugin/update-info?current_version=' . ZIONPE_PAYMENTS_VERSION,
                    array( 'timeout' => 10 )
                );

                if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
                    return $result;
                }

                $body = json_decode( wp_remote_retrieve_body( $response ), true );
                
                if ( empty( $body['success'] ) || empty( $body['data'] ) ) {
                    return $result;
                }

                $remote_info = $body['data'];
                set_transient( 'zionpe_update_info', $remote_info, 6 * HOUR_IN_SECONDS );
            }

            return (object) array(
                'name'          => isset( $remote_info['name'] ) ? $remote_info['name'] : 'ZionPe Payments',
                'slug'          => 'zionpe-payments',
                'version'       => isset( $remote_info['version'] ) ? $remote_info['version'] : ZIONPE_PAYMENTS_VERSION,
                'author'        => isset( $remote_info['author'] ) ? $remote_info['author'] : '<a href="https://zionpe.com">ZionPe</a>',
                'homepage'      => isset( $remote_info['homepage'] ) ? $remote_info['homepage'] : 'https://zionpe.com',
                'requires'      => isset( $remote_info['requires'] ) ? $remote_info['requires'] : '5.0',
                'tested'        => isset( $remote_info['tested'] ) ? $remote_info['tested'] : '6.9',
                'requires_php'  => isset( $remote_info['requires_php'] ) ? $remote_info['requires_php'] : '7.4',
                'downloaded'    => isset( $remote_info['downloaded'] ) ? $remote_info['downloaded'] : 100,
                'last_updated'  => isset( $remote_info['last_updated'] ) ? $remote_info['last_updated'] : gmdate( 'Y-m-d' ),
                'sections'      => array(
                    'description'  => isset( $remote_info['description'] ) ? $remote_info['description'] : '',
                    'installation' => isset( $remote_info['installation'] ) ? $remote_info['installation'] : '',
                    'changelog'    => isset( $remote_info['changelog'] ) ? $remote_info['changelog'] : '',
                ),
                'download_link' => isset( $remote_info['download_url'] ) ? $remote_info['download_url'] : '',
            );
        }

        /**
         * Render settings page
         */
        public function render_settings_page() {
            if ( ! current_user_can( 'manage_options' ) ) {
                return;
            }

            // Credentials live in two places a merchant might have used: this
            // page and the WooCommerce gateway. Whichever they filled in, both
            // screens show the same values and both keep working.
            $gateway_settings = get_option( 'woocommerce_zionpe_settings', array() );
            if ( ! is_array( $gateway_settings ) ) {
                $gateway_settings = array();
            }
            $api_base_url = get_option( self::OPTION_API_BASE_URL, '' );
            if ( empty( $api_base_url ) ) {
                $api_base_url = ! empty( $gateway_settings['api_base_url'] ) ? $gateway_settings['api_base_url'] : 'https://zionpe.com/api';
            }
            $api_key = get_option( self::OPTION_API_KEY, '' );
            if ( empty( $api_key ) && ! empty( $gateway_settings['site_key'] ) ) {
                $api_key = $gateway_settings['site_key'];
            }
            $site_secret = get_option( self::OPTION_SITE_SECRET, '' );
            if ( empty( $site_secret ) && ! empty( $gateway_settings['site_secret'] ) ) {
                $site_secret = $gateway_settings['site_secret'];
            }
            $wc_enabled = get_option( self::OPTION_WC_ENABLED, 'yes' );
            $return_url = get_option( self::OPTION_RETURN_URL, '' );
            $success_message = get_option( self::OPTION_SUCCESS_MESSAGE, 'Thank you for your payment! Your transaction has been completed successfully.' );
            $woo_active = class_exists( 'WooCommerce' );
            ?>
            <div class="wrap zionpe-settings-wrap">
                <h1>
                    <span class="dashicons dashicons-credit-card" style="font-size: 30px; margin-right: 10px;"></span>
                    <?php esc_html_e( 'ZionPe Payments Settings', 'zionpe-payments' ); ?>
                </h1>

                <?php
                // The Site Key carries the mode, so this banner needs no
                // setting of its own. It is the one place a merchant is told
                // their whole store is currently taking no money, which is the
                // single most expensive thing to leave switched on by mistake.
                // $api_key is where this screen keeps the Site Key (falling back
                // to the gateway's own setting just above). Reading a $site_key
                // that does not exist here is why this banner never appeared.
                $zionpe_sandbox = class_exists( 'Zionpe_WC_Gateway' )
                    && Zionpe_WC_Gateway::key_is_sandbox( $api_key );
                if ( $zionpe_sandbox ) :
                    ?>
                    <div class="notice notice-warning" style="margin:12px 0;display:flex;align-items:center;gap:10px;">
                        <p style="margin:10px 0;">
                            <strong><?php esc_html_e( 'Sandbox mode.', 'zionpe-payments' ); ?></strong>
                            <?php esc_html_e( 'This store is using a sandbox Site Key, so checkout takes no real money and nothing reaches your payouts. Paste your live Site Key and Site Secret when you are ready to sell.', 'zionpe-payments' ); ?>
                        </p>
                    </div>
                    <?php
                endif;
                ?>

                <!-- Version Box -->
                <div class="zionpe-status-box">
                    <div class="zionpe-status-row">
                        <div class="zionpe-status-item">
                            <span class="dashicons dashicons-info-outline"></span>
                            <strong><?php esc_html_e( 'Installed Version:', 'zionpe-payments' ); ?></strong>
                            <span class="zionpe-version"><?php echo esc_html( ZIONPE_PAYMENTS_VERSION ); ?></span>
                        </div>
                        <div class="zionpe-status-item">
                            <button type="button" id="zionpe-check-updates-btn" class="button button-secondary" style="display:inline-flex;align-items:center;gap:6px;line-height:1;">
                                <span class="dashicons dashicons-update" style="width:18px;height:18px;font-size:18px;line-height:1;margin:0;"></span>
                                <span><?php esc_html_e( 'Check for Updates', 'zionpe-payments' ); ?></span>
                            </button>
                        </div>
                    </div>
                </div>

                <?php
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
                $zionpe_updated = isset( $_GET['zionpe_updated'] ) ? sanitize_text_field( wp_unslash( $_GET['zionpe_updated'] ) ) : '';
                if ( $zionpe_updated ) :
                    ?>
                    <div class="notice notice-success" style="margin:12px 0;">
                        <p>
                            <strong><?php esc_html_e( 'ZionPe Payments updated.', 'zionpe-payments' ); ?></strong>
                            <?php
                            printf(
                                /* translators: %s: version number */
                                esc_html__( 'You are now running version %s.', 'zionpe-payments' ),
                                esc_html( ZIONPE_PAYMENTS_VERSION )
                            );
                            ?>
                        </p>
                    </div>
                <?php endif; ?>

                <!-- Update Available Alert (hidden by default) -->
                <div id="zionpe-update-alert" class="zionpe-update-alert" style="display: none;">
                    <div class="zionpe-update-content">
                        <span class="dashicons dashicons-warning"></span>
                        <div class="zionpe-update-text">
                            <strong><?php esc_html_e( 'New Version Available!', 'zionpe-payments' ); ?></strong>
                            <span id="zionpe-update-message"></span>
                        </div>
                        <a id="zionpe-update-link" href="<?php echo esc_url( admin_url( 'plugins.php' ) ); ?>" class="button button-primary">
                            <?php esc_html_e( 'Update Now', 'zionpe-payments' ); ?>
                        </a>
                    </div>
                </div>

                <!-- Connection Status Box -->
                <div class="zionpe-connection-box" id="zionpe-connection-status">
                    <?php if ( ! empty( $api_key ) ) : ?>
                        <div class="zionpe-checking">
                            <span class="spinner is-active" style="float: none;"></span>
                            <?php esc_html_e( 'Verifying connection...', 'zionpe-payments' ); ?>
                        </div>
                    <?php else : ?>
                        <div class="zionpe-not-configured">
                            <span class="dashicons dashicons-warning"></span>
                            <?php esc_html_e( 'Site Key not configured. Enter your ZionPe Site Key below.', 'zionpe-payments' ); ?>
                        </div>
                    <?php endif; ?>
                </div>

                <?php
                // The page had grown into one very long scroll. Three tabs:
                // the connection settings, the payment methods that used to be
                // buried in WooCommerce, and the shortcode builder.
                $zionpe_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only refresh
                if ( isset( $_GET['zionpe_refresh'] ) ) {
                    delete_transient( 'zionpe_finance_summary' );
                }
                $zionpe_tabs = array(
                    'settings' => __( 'Settings', 'zionpe-payments' ),
                    'methods'  => __( 'Payment methods', 'zionpe-payments' ),
                    'finance'  => __( 'Finance', 'zionpe-payments' ),
                    'shortcode'=> __( 'Shortcode builder', 'zionpe-payments' ),
                );
                if ( ! isset( $zionpe_tabs[ $zionpe_tab ] ) ) {
                    $zionpe_tab = 'settings';
                }
                ?>
                <h2 class="nav-tab-wrapper" style="margin:18px 0 20px;">
                    <?php foreach ( $zionpe_tabs as $tab_key => $tab_label ) : ?>
                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=zionpe-payments&tab=' . $tab_key ) ); ?>"
                           class="nav-tab <?php echo $zionpe_tab === $tab_key ? 'nav-tab-active' : ''; ?>">
                            <?php echo esc_html( $tab_label ); ?>
                        </a>
                    <?php endforeach; ?>
                </h2>

                <div class="zionpe-tab-panel" <?php echo 'settings' === $zionpe_tab ? '' : 'style="display:none;"'; ?>>
                <form method="post" action="options.php" id="zionpe-settings-form">
                    <?php settings_fields( self::OPTION_GROUP ); ?>

                    <!-- API Configuration -->
                    <div class="zionpe-card">
                        <h2>
                            <span class="dashicons dashicons-admin-network"></span>
                            <?php esc_html_e( 'API Configuration', 'zionpe-payments' ); ?>
                        </h2>
                        <table class="form-table">
                            <tr>
                                <th scope="row">
                                    <label for="zionpe_api_base_url"><?php esc_html_e( 'ZionPe API Base URL', 'zionpe-payments' ); ?></label>
                                </th>
                                <td>
                                    <input name="<?php echo esc_attr( self::OPTION_API_BASE_URL ); ?>" type="url" id="zionpe_api_base_url" value="<?php echo esc_attr( $api_base_url ); ?>" class="regular-text" placeholder="https://zionpe.com/api" />
                                                        <p class="description"><?php esc_html_e( 'Default: https://zionpe.com/api', 'zionpe-payments' ); ?></p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">
                                    <label for="zionpe_api_key"><?php esc_html_e( 'ZionPe Site Key', 'zionpe-payments' ); ?></label>
                                </th>
                                <td>
                                    <input name="<?php echo esc_attr( self::OPTION_API_KEY ); ?>" type="text" id="zionpe_api_key" value="<?php echo esc_attr( $api_key ); ?>" class="regular-text" placeholder="zionpe_xxxxxxxxxxxxxxxx" />
                                    <button type="button" id="zionpe-verify-btn" class="button button-secondary">
                                        <span class="dashicons dashicons-yes-alt" style="vertical-align: middle;"></span>
                                        <?php esc_html_e( 'Verify Connection', 'zionpe-payments' ); ?>
                                    </button>
                                    <p class="description"><?php esc_html_e( 'Get your Site Key from your ZionPe dashboard → WP Plugin page.', 'zionpe-payments' ); ?></p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">
                                    <label for="zionpe_site_secret"><?php esc_html_e( 'ZionPe Site Secret', 'zionpe-payments' ); ?></label>
                                </th>
                                <td>
                                    <input name="<?php echo esc_attr( self::OPTION_SITE_SECRET ); ?>" type="password" id="zionpe_site_secret" value="<?php echo esc_attr( $site_secret ); ?>" class="regular-text" autocomplete="new-password" />
                                    <p class="description">
                                        <?php esc_html_e( 'Required for refunds. Saving it here also fills it in on the WooCommerce gateway, and the other way round.', 'zionpe-payments' ); ?>
                                    </p>
                                </td>
                            </tr>
                        </table>
                    </div>

                    <!-- WooCommerce Settings -->
                    <?php if ( $woo_active ) : ?>
                    <div class="zionpe-card">
                        <h2>
                            <span class="dashicons dashicons-cart"></span>
                            <?php esc_html_e( 'WooCommerce Settings', 'zionpe-payments' ); ?>
                        </h2>
                        <table class="form-table">
                            <tr>
                                <th scope="row"><?php esc_html_e( 'Enable on Checkout', 'zionpe-payments' ); ?></th>
                                <td>
                                    <label class="zionpe-toggle">
                                        <input type="checkbox" name="<?php echo esc_attr( self::OPTION_WC_ENABLED ); ?>" value="yes" <?php checked( $wc_enabled, 'yes' ); ?> />
                                        <span class="zionpe-toggle-slider"></span>
                                    </label>
                                    <span class="zionpe-toggle-label">
                                        <?php esc_html_e( 'Show ZionPe as payment option on WooCommerce checkout page', 'zionpe-payments' ); ?>
                                    </span>
                                    <p class="description"><?php esc_html_e( 'When enabled, customers can pay with Credit/Debit Card at checkout.', 'zionpe-payments' ); ?></p>
                                </td>
                            </tr>
                        </table>
                    </div>

                    <!-- Pay with ZionPe (1.25.0) -->
                    <?php
                    $pwz_on     = 'no' !== get_option( self::OPTION_PAY_WITH_ZIONPE, 'yes' );
                    $pwz_status = class_exists( 'Zionpe_WC_Gateway' )
                        ? Zionpe_WC_Gateway::pwz_remote_status( $api_key, $api_base_url, true )
                        : array( 'status' => 'error', 'message' => '' );
                    // 1.26.2: Pay with ZionPe needs the Site Secret (its payments are signed with it).
                    $pwz_gw_settings = get_option( 'woocommerce_zionpe_settings', array() );
                    $pwz_secret      = is_array( $pwz_gw_settings ) && ! empty( $pwz_gw_settings['site_secret'] ) ? $pwz_gw_settings['site_secret'] : get_option( self::OPTION_SITE_SECRET, '' );
                    if ( 'on' === $pwz_status['status'] && '' === trim( (string) $pwz_secret ) ) {
                        $pwz_status = array( 'status' => 'needs_secret', 'message' => '' );
                    }
                    switch ( $pwz_status['status'] ) {
                        case 'needs_secret':
                            $pwz_line  = __( 'Add your Site Secret above to turn it on (it signs these payments)', 'zionpe-payments' );
                            $pwz_color = '#92400e';
                            break;
                        case 'on':
                            // 1.26.3: a sandbox key runs Pay with ZionPe with test cards.
                            $pwz_line  = Zionpe_WC_Gateway::key_is_sandbox( $api_key )
                                ? __( 'On in sandbox (save and pay with Stripe test cards)', 'zionpe-payments' )
                                : __( 'On for your account', 'zionpe-payments' );
                            $pwz_color = '#15803d';
                            break;
                        case 'off':
                            $pwz_line  = __( 'Turned off in your ZionPe dashboard', 'zionpe-payments' );
                            $pwz_color = '#92400e';
                            break;
                        case 'missing_key':
                            $pwz_line  = __( 'Needs your Site Key', 'zionpe-payments' );
                            $pwz_color = '#92400e';
                            break;
                        case 'unavailable':
                            $pwz_line  = __( 'Not available for your account yet', 'zionpe-payments' );
                            $pwz_color = '#6b7280';
                            break;
                        default:
                            $pwz_line  = __( 'Could not check with ZionPe right now', 'zionpe-payments' )
                                . ( '' !== $pwz_status['message'] ? ': ' . $pwz_status['message'] : '' );
                            $pwz_color = '#6b7280';
                    }
                    ?>
                    <div class="zionpe-card">
                        <h2 style="display:flex;align-items:center;gap:8px;">
                            <span style="color:#111827;display:inline-flex;"><?php echo Zionpe_Payments::pwz_mark_svg_admin(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG ?></span>
                            <?php esc_html_e( 'Pay with ZionPe', 'zionpe-payments' ); ?>
                        </h2>
                        <table class="form-table">
                            <tr>
                                <th scope="row"><?php esc_html_e( 'Pay with ZionPe', 'zionpe-payments' ); ?></th>
                                <td>
                                    <input type="hidden" name="<?php echo esc_attr( self::OPTION_PAY_WITH_ZIONPE ); ?>" value="no" />
                                    <label class="zionpe-toggle">
                                        <input type="checkbox" name="<?php echo esc_attr( self::OPTION_PAY_WITH_ZIONPE ); ?>" value="yes" <?php checked( $pwz_on ); ?> />
                                        <span class="zionpe-toggle-slider"></span>
                                    </label>
                                    <span class="zionpe-toggle-label">
                                        <?php esc_html_e( 'Show the Pay with ZionPe button at checkout', 'zionpe-payments' ); ?>
                                    </span>
                                    <p class="description"><?php esc_html_e( 'Shoppers who saved a card with ZionPe pay in one tap. Their bank approves every payment.', 'zionpe-payments' ); ?></p>
                                    <p class="description" style="margin-top:8px;">
                                        <strong><?php esc_html_e( 'Status:', 'zionpe-payments' ); ?></strong>
                                        <span style="color:<?php echo esc_attr( $pwz_color ); ?>;font-weight:600;"><?php echo esc_html( $pwz_line ); ?></span>
                                    </p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row"><?php esc_html_e( 'Product and cart pages', 'zionpe-payments' ); ?></th>
                                <td>
                                    <input type="hidden" name="<?php echo esc_attr( self::OPTION_PWZ_PRODUCT ); ?>" value="no" />
                                    <label class="zionpe-toggle">
                                        <input type="checkbox" name="<?php echo esc_attr( self::OPTION_PWZ_PRODUCT ); ?>" value="yes" <?php checked( 'no' !== get_option( self::OPTION_PWZ_PRODUCT, 'yes' ) ); ?> />
                                        <span class="zionpe-toggle-slider"></span>
                                    </label>
                                    <span class="zionpe-toggle-label">
                                        <?php esc_html_e( 'Show Pay with ZionPe under Add to cart and on the cart page', 'zionpe-payments' ); ?>
                                    </span>
                                    <p class="description"><?php esc_html_e( 'The customer gives their email and delivery address on your store, then pays with their saved card. The order is created by WooCommerce checkout with every detail.', 'zionpe-payments' ); ?></p>
                                </td>
                            </tr>
                        </table>
                    </div>
                    <?php else : ?>
                    <?php // Keep the Pay with ZionPe choice when the form is saved without WooCommerce. ?>
                    <input type="hidden" name="<?php echo esc_attr( self::OPTION_PAY_WITH_ZIONPE ); ?>" value="<?php echo esc_attr( 'no' === get_option( self::OPTION_PAY_WITH_ZIONPE, 'yes' ) ? 'no' : 'yes' ); ?>" />
                    <input type="hidden" name="<?php echo esc_attr( self::OPTION_PWZ_PRODUCT ); ?>" value="<?php echo esc_attr( 'no' === get_option( self::OPTION_PWZ_PRODUCT, 'yes' ) ? 'no' : 'yes' ); ?>" />
                    <div class="zionpe-card zionpe-card-disabled">
                        <h2>
                            <span class="dashicons dashicons-cart"></span>
                            <?php esc_html_e( 'WooCommerce Settings', 'zionpe-payments' ); ?>
                        </h2>
                        <p class="zionpe-notice-info">
                            <span class="dashicons dashicons-info"></span>
                            <?php esc_html_e( 'WooCommerce is not installed. Install WooCommerce to enable checkout integration.', 'zionpe-payments' ); ?>
                        </p>
                    </div>
                    <?php endif; ?>

                    <!-- Payment Settings -->
                    <div class="zionpe-card">
                        <h2>
                            <span class="dashicons dashicons-admin-settings"></span>
                            <?php esc_html_e( 'Payment Settings', 'zionpe-payments' ); ?>
                        </h2>
                        <table class="form-table">
                            <tr>
                                <th scope="row">
                                    <label for="zionpe_return_url"><?php esc_html_e( 'Return URL After Payment', 'zionpe-payments' ); ?></label>
                                </th>
                                <td>
                                    <input name="<?php echo esc_attr( self::OPTION_RETURN_URL ); ?>" type="url" id="zionpe_return_url" value="<?php echo esc_attr( $return_url ); ?>" class="regular-text" placeholder="<?php echo esc_attr( home_url( '/thank-you/' ) ); ?>" />
                                    <p class="description"><?php esc_html_e( 'URL to redirect customers after successful payment (for shortcode payments). Leave empty to stay on same page.', 'zionpe-payments' ); ?></p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">
                                    <label for="zionpe_auto_update"><?php esc_html_e( 'Automatic updates', 'zionpe-payments' ); ?></label>
                                </th>
                                <td>
                                    <input type="hidden" name="<?php echo esc_attr( self::OPTION_AUTO_UPDATE ); ?>" value="no" />
                                    <label><input name="<?php echo esc_attr( self::OPTION_AUTO_UPDATE ); ?>" type="checkbox" id="zionpe_auto_update" value="yes" <?php checked( 'no' !== get_option( self::OPTION_AUTO_UPDATE, 'yes' ) ); ?> /> <?php esc_html_e( 'Install ZionPe updates automatically', 'zionpe-payments' ); ?></label>
                                    <p class="description"><?php esc_html_e( 'WordPress installs new ZionPe versions in the background, so security and payment fixes reach your store without you having to click Update.', 'zionpe-payments' ); ?></p>
                                </td>
                            </tr>
                            <tr>
                                <th scope="row">
                                    <label for="zionpe_success_message"><?php esc_html_e( 'Success Message', 'zionpe-payments' ); ?></label>
                                </th>
                                <td>
                                    <textarea name="<?php echo esc_attr( self::OPTION_SUCCESS_MESSAGE ); ?>" id="zionpe_success_message" class="large-text" rows="3"><?php echo esc_textarea( $success_message ); ?></textarea>
                                    <p class="description"><?php esc_html_e( 'Message shown to customers after successful payment.', 'zionpe-payments' ); ?></p>
                                </td>
                            </tr>
                        </table>
                    </div>

                    <?php submit_button( __( 'Save Settings', 'zionpe-payments' ), 'primary large', 'submit', true ); ?>
                </form>

                </div><!-- /settings tab -->

                <div class="zionpe-tab-panel" <?php echo 'methods' === $zionpe_tab ? '' : 'style="display:none;"'; ?>>
                    <?php $this->render_payment_methods_tab(); ?>
                </div><!-- /methods tab -->

                <div class="zionpe-tab-panel" <?php echo 'finance' === $zionpe_tab ? '' : 'style="display:none;"'; ?>>
                    <?php if ( 'finance' === $zionpe_tab ) { $this->render_finance_tab(); } ?>
                </div><!-- /finance tab -->

                <div class="zionpe-tab-panel" <?php echo 'shortcode' === $zionpe_tab ? '' : 'style="display:none;"'; ?>>
                <!-- Shortcode Builder -->
                <div class="zionpe-card">
                    <h2>
                        <span class="dashicons dashicons-admin-tools"></span>
                        <?php esc_html_e( 'Shortcode Builder', 'zionpe-payments' ); ?>
                    </h2>
                    <p><?php esc_html_e( 'Build your payment form here. The shortcode updates live. Copy it into any page or post.', 'zionpe-payments' ); ?></p>

                    <?php $store_currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : 'GBP'; ?>
                    <table class="form-table" role="presentation" style="margin-top:0;">
                        <tr>
                            <th scope="row"><?php esc_html_e( 'Form type', 'zionpe-payments' ); ?></th>
                            <td>
                                <label style="margin-right:16px;"><input type="radio" name="zionpe_sb_type" value="fixed" checked> <?php esc_html_e( 'Fixed price', 'zionpe-payments' ); ?></label>
                                <label><input type="radio" name="zionpe_sb_type" value="flex"> <?php esc_html_e( 'Donation / flexible amount', 'zionpe-payments' ); ?></label>
                            </td>
                        </tr>
                        <tr class="zionpe-sb-fixed-row">
                            <th scope="row"><label for="zionpe_sb_amount"><?php esc_html_e( 'Amount', 'zionpe-payments' ); ?></label></th>
                            <td><input type="number" id="zionpe_sb_amount" min="0" step="0.01" value="100" class="small-text" style="width:120px;"></td>
                        </tr>
                        <tr class="zionpe-sb-flex-row" style="display:none;">
                            <th scope="row"><label for="zionpe_sb_amounts"><?php esc_html_e( 'Preset amounts', 'zionpe-payments' ); ?></label></th>
                            <td>
                                <input type="text" id="zionpe_sb_amounts" value="10,25,50" class="regular-text" style="max-width:220px;">
                                <p class="description"><?php esc_html_e( 'Comma-separated, shown as buttons (max 6).', 'zionpe-payments' ); ?></p>
                            </td>
                        </tr>
                        <tr class="zionpe-sb-flex-row" style="display:none;">
                            <th scope="row"><?php esc_html_e( 'Custom amount', 'zionpe-payments' ); ?></th>
                            <td>
                                <label><input type="checkbox" id="zionpe_sb_custom" checked> <?php esc_html_e( 'Let customers enter their own amount', 'zionpe-payments' ); ?></label>
                                <span style="margin-left:14px;"><?php esc_html_e( 'Minimum:', 'zionpe-payments' ); ?> <input type="number" id="zionpe_sb_min" min="0" step="0.01" value="1" class="small-text" style="width:80px;"></span>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="zionpe_sb_currency"><?php esc_html_e( 'Currency', 'zionpe-payments' ); ?></label></th>
                            <td>
                                <select id="zionpe_sb_currency">
                                    <?php foreach ( array( 'GBP', 'USD', 'EUR', 'CAD', 'AUD' ) as $cur ) : ?>
                                        <option value="<?php echo esc_attr( $cur ); ?>" <?php selected( $store_currency, $cur ); ?>><?php echo esc_html( $cur ); ?></option>
                                    <?php endforeach; ?>
                                    <?php if ( ! in_array( $store_currency, array( 'GBP', 'USD', 'EUR', 'CAD', 'AUD' ), true ) ) : ?>
                                        <option value="<?php echo esc_attr( $store_currency ); ?>" selected><?php echo esc_html( $store_currency ); ?></option>
                                    <?php endif; ?>
                                </select>
                                <p class="description"><?php esc_html_e( 'Defaults to your store currency.', 'zionpe-payments' ); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="zionpe_sb_title"><?php esc_html_e( 'Title (optional)', 'zionpe-payments' ); ?></label></th>
                            <td><input type="text" id="zionpe_sb_title" value="" class="regular-text" placeholder="<?php esc_attr_e( 'Support our work', 'zionpe-payments' ); ?>"></td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="zionpe_sb_button"><?php esc_html_e( 'Button text (optional)', 'zionpe-payments' ); ?></label></th>
                            <td>
                                <input type="text" id="zionpe_sb_button" value="" class="regular-text" style="max-width:220px;" placeholder="<?php esc_attr_e( 'Donate', 'zionpe-payments' ); ?>">
                                <p class="description"><?php esc_html_e( 'The amount is appended automatically, e.g. "Donate • £25.00".', 'zionpe-payments' ); ?></p>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="zionpe_sb_desc"><?php esc_html_e( 'Description (optional)', 'zionpe-payments' ); ?></label></th>
                            <td><input type="text" id="zionpe_sb_desc" value="" class="regular-text" placeholder="<?php esc_attr_e( 'Product or service name', 'zionpe-payments' ); ?>"></td>
                        </tr>
                        <tr>
                            <th scope="row"><?php esc_html_e( 'Email field', 'zionpe-payments' ); ?></th>
                            <td><label><input type="checkbox" id="zionpe_sb_email" checked> <?php esc_html_e( 'Ask for the customer\'s email (recommended, it powers their receipt)', 'zionpe-payments' ); ?></label></td>
                        </tr>
                    </table>

                    <h4 style="margin-bottom:6px;"><?php esc_html_e( 'Your shortcode:', 'zionpe-payments' ); ?></h4>
                    <div class="zionpe-code-box" style="display:flex;align-items:center;gap:12px;">
                        <code id="zionpe_sb_output" style="flex:1;word-break:break-all;">[zionpe_payment amount="100" currency="<?php echo esc_html( $store_currency ); ?>"]</code>
                        <button type="button" class="button button-primary" id="zionpe_sb_copy"><?php esc_html_e( 'Copy', 'zionpe-payments' ); ?></button>
                    </div>

                    <script>
                    (function() {
                        function q(id) { return document.getElementById(id); }
                        function radios() { return document.querySelectorAll('input[name="zionpe_sb_type"]'); }
                        function currentType() {
                            var r = document.querySelector('input[name="zionpe_sb_type"]:checked');
                            return r ? r.value : 'fixed';
                        }
                        function esc(v) { return String(v).replace(/"/g, '&quot;'); }
                        function build() {
                            var type = currentType();
                            var parts = ['zionpe_payment'];
                            if (type === 'fixed') {
                                var amount = parseFloat(q('zionpe_sb_amount').value);
                                if (isFinite(amount) && amount > 0) parts.push('amount="' + amount + '"');
                            } else {
                                var amounts = q('zionpe_sb_amounts').value.split(',').map(function(s){ return parseFloat(s.trim()); }).filter(function(n){ return isFinite(n) && n > 0; });
                                if (amounts.length) parts.push('amounts="' + amounts.join(',') + '"');
                                parts.push('custom_amount="' + (q('zionpe_sb_custom').checked ? 'yes' : 'no') + '"');
                                var min = parseFloat(q('zionpe_sb_min').value);
                                if (q('zionpe_sb_custom').checked && isFinite(min) && min > 0 && min !== 1) parts.push('min_amount="' + min + '"');
                            }
                            var cur = q('zionpe_sb_currency').value;
                            if (cur) parts.push('currency="' + esc(cur) + '"');
                            if (q('zionpe_sb_title').value.trim()) parts.push('title="' + esc(q('zionpe_sb_title').value.trim()) + '"');
                            if (q('zionpe_sb_button').value.trim()) parts.push('button_text="' + esc(q('zionpe_sb_button').value.trim()) + '"');
                            if (q('zionpe_sb_desc').value.trim()) parts.push('description="' + esc(q('zionpe_sb_desc').value.trim()) + '"');
                            if (!q('zionpe_sb_email').checked) parts.push('collect_email="no"');
                            q('zionpe_sb_output').textContent = '[' + parts.join(' ') + ']';
                        }
                        function toggleRows() {
                            var flex = currentType() === 'flex';
                            document.querySelectorAll('.zionpe-sb-fixed-row').forEach(function(el){ el.style.display = flex ? 'none' : ''; });
                            document.querySelectorAll('.zionpe-sb-flex-row').forEach(function(el){ el.style.display = flex ? '' : 'none'; });
                            build();
                        }
                        radios().forEach(function(r){ r.addEventListener('change', toggleRows); });
                        ['zionpe_sb_amount','zionpe_sb_amounts','zionpe_sb_custom','zionpe_sb_min','zionpe_sb_currency','zionpe_sb_title','zionpe_sb_button','zionpe_sb_desc','zionpe_sb_email'].forEach(function(id){
                            var el = q(id);
                            if (el) { el.addEventListener('input', build); el.addEventListener('change', build); }
                        });
                        q('zionpe_sb_copy').addEventListener('click', function() {
                            var text = q('zionpe_sb_output').textContent;
                            var done = function() {
                                var btn = q('zionpe_sb_copy');
                                var old = btn.textContent;
                                btn.textContent = '<?php echo esc_js( __( 'Copied!', 'zionpe-payments' ) ); ?>';
                                setTimeout(function(){ btn.textContent = old; }, 1500);
                            };
                            if (navigator.clipboard && navigator.clipboard.writeText) {
                                navigator.clipboard.writeText(text).then(done);
                            } else {
                                var ta = document.createElement('textarea');
                                ta.value = text; document.body.appendChild(ta); ta.select();
                                document.execCommand('copy'); document.body.removeChild(ta); done();
                            }
                        });
                        build();
                    })();
                    </script>
                </div>

                <!-- Shortcode Usage -->
                <div class="zionpe-card">
                    <h2>
                        <span class="dashicons dashicons-shortcode"></span>
                        <?php esc_html_e( 'Shortcode Usage', 'zionpe-payments' ); ?>
                    </h2>
                    <p><?php esc_html_e( 'Use shortcodes to add payment forms to any page or post:', 'zionpe-payments' ); ?></p>
                    <p style="margin-bottom:4px;"><strong><?php esc_html_e( 'Fixed price:', 'zionpe-payments' ); ?></strong></p>
                    <div class="zionpe-code-box">
                        <code>[zionpe_payment amount="100" currency="GBP" description="Product Name"]</code>
                    </div>
                    <p style="margin:12px 0 4px;"><strong><?php esc_html_e( 'Donation form (preset amounts + custom amount):', 'zionpe-payments' ); ?></strong></p>
                    <div class="zionpe-code-box">
                        <code>[zionpe_payment amounts="10,25,50" custom_amount="yes" title="Support our work" button_text="Donate" currency="GBP"]</code>
                    </div>
                    <h4><?php esc_html_e( 'Parameters:', 'zionpe-payments' ); ?></h4>
                    <ul>
                        <li><strong>amount</strong> - <?php esc_html_e( 'Fixed payment amount (e.g., 100 = £100)', 'zionpe-payments' ); ?></li>
                        <li><strong>amounts</strong> - <?php esc_html_e( 'Comma-separated preset amounts shown as buttons (e.g., 10,25,50)', 'zionpe-payments' ); ?></li>
                        <li><strong>custom_amount</strong> - <?php esc_html_e( 'yes/no: let customers type their own amount (default: yes when amounts is set)', 'zionpe-payments' ); ?></li>
                        <li><strong>min_amount</strong> - <?php esc_html_e( 'Minimum custom amount (default: 1)', 'zionpe-payments' ); ?></li>
                        <li><strong>title</strong> - <?php esc_html_e( 'Optional heading above the form (e.g., "Support our work")', 'zionpe-payments' ); ?></li>
                        <li><strong>button_text</strong> - <?php esc_html_e( 'Custom button label (e.g., "Donate"). The amount is appended automatically', 'zionpe-payments' ); ?></li>
                        <li><strong>collect_email</strong> - <?php esc_html_e( 'yes/no: ask for the customer\'s email for their receipt (default: yes)', 'zionpe-payments' ); ?></li>
                        <li><strong>currency</strong> - <?php esc_html_e( 'Currency code: GBP, USD, EUR (default: GBP)', 'zionpe-payments' ); ?></li>
                        <li><strong>description</strong> - <?php esc_html_e( 'Payment description', 'zionpe-payments' ); ?></li>
                    </ul>
                    <p class="description"><?php esc_html_e( 'The Success Message and Redirect URL configured above are applied to every shortcode form.', 'zionpe-payments' ); ?></p>
                </div>

                </div><!-- /shortcode tab -->

                <!-- Help & Support -->
                <div class="zionpe-card">
                    <h2>
                        <span class="dashicons dashicons-sos"></span>
                        <?php esc_html_e( 'Help & Support', 'zionpe-payments' ); ?>
                    </h2>
                    <p>
                        <?php esc_html_e( 'Need help? Visit your', 'zionpe-payments' ); ?>
                        <a href="https://zionpe.com/user-app/zionpe" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'ZionPe Dashboard', 'zionpe-payments' ); ?></a>
                        <?php esc_html_e( 'or contact support.', 'zionpe-payments' ); ?>
                    </p>
                </div>
            </div>
            <?php
        }

        /**
         * "Finance" tab — what the shop actually earned through ZionPe.
         *
         * The dashboard widget answers "how much today"; a shop owner needs the
         * shape of the year: twelve months side by side, what came back as
         * refunds, what is disputed, and how much of what was attempted
         * succeeded. Rendered as inline SVG — no chart library, nothing loaded
         * from outside the merchant's admin.
         */
        private function render_finance_tab() {
            $site_key = get_option( self::OPTION_API_KEY, '' );
            if ( empty( $site_key ) ) {
                $gateway_settings = get_option( 'woocommerce_zionpe_settings', array() );
                $site_key = is_array( $gateway_settings ) && ! empty( $gateway_settings['site_key'] ) ? $gateway_settings['site_key'] : '';
            }
            if ( empty( $site_key ) ) {
                echo '<div class="zionpe-card"><p>' . esc_html__( 'Add your ZionPe Site Key on the Settings tab to see your finance summary.', 'zionpe-payments' ) . '</p></div>';
                return;
            }

            $api  = rtrim( get_option( self::OPTION_API_BASE_URL, 'https://zionpe.com/api' ), '/' );
            $data = get_transient( 'zionpe_finance_summary' );

            if ( false === $data ) {
                $response = wp_remote_post(
                    $api . '/wp/checkout/store-analytics',
                    array(
                        'timeout' => 25,
                        'headers' => array( 'Content-Type' => 'application/json' ),
                        'body'    => wp_json_encode( array( 'siteKey' => $site_key ) ),
                    )
                );
                if ( is_wp_error( $response ) ) {
                    echo '<div class="zionpe-card"><p>' . esc_html__( 'Could not reach ZionPe for your finance summary. Try again shortly.', 'zionpe-payments' ) . '</p></div>';
                    return;
                }
                $data = json_decode( wp_remote_retrieve_body( $response ), true );
                if ( ! is_array( $data ) || empty( $data['success'] ) ) {
                    $message = is_array( $data ) && ! empty( $data['message'] ) ? $data['message'] : __( 'Finance summary unavailable.', 'zionpe-payments' );
                    echo '<div class="zionpe-card"><p>' . esc_html( $message ) . '</p></div>';
                    return;
                }
                // Five minutes is enough to stop every page load hitting the API
                // without the numbers ever feeling stale.
                set_transient( 'zionpe_finance_summary', $data, 5 * MINUTE_IN_SECONDS );
            }

            $store    = isset( $data['store'] ) ? $data['store'] : array();
            $totals   = isset( $data['totals'] ) ? $data['totals'] : array();
            $months   = isset( $data['months'] ) && is_array( $data['months'] ) ? $data['months'] : array();
            $currency = isset( $data['currency'] ) ? $data['currency'] : get_woocommerce_currency();
            $symbol   = function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol( $currency ) ) : '';

            $money = function ( $value ) use ( $symbol ) {
                return $symbol . number_format( (float) $value, 2 );
            };

            // ── Store identity ────────────────────────────────────────────
            echo '<div class="zionpe-card">';
            echo '<h2><span class="dashicons dashicons-store"></span> ' . esc_html( ! empty( $store['name'] ) ? $store['name'] : get_bloginfo( 'name' ) ) . '</h2>';
            if ( ! empty( $store['description'] ) ) {
                echo '<p style="margin:0 0 6px;color:#50575e;">' . esc_html( $store['description'] ) . '</p>';
            }
            if ( ! empty( $store['location'] ) ) {
                echo '<p style="margin:0;color:#646970;font-size:13px;"><span class="dashicons dashicons-location" style="font-size:16px;height:16px;width:16px;vertical-align:text-bottom;"></span> ' . esc_html( $store['location'] ) . '</p>';
            }
            echo '</div>';

            // ── Headline numbers ──────────────────────────────────────────
            $cards = array(
                array(
                    'label' => __( 'Collected via ZionPe (12 months)', 'zionpe-payments' ),
                    'value' => $money( isset( $totals['gross'] ) ? $totals['gross'] : 0 ),
                    'sub'   => sprintf( /* translators: %d: payment count */ _n( '%d payment', '%d payments', (int) ( isset( $totals['payments'] ) ? $totals['payments'] : 0 ), 'zionpe-payments' ), (int) ( isset( $totals['payments'] ) ? $totals['payments'] : 0 ) ),
                    'tone'  => '#046b2f',
                ),
                array(
                    'label' => __( 'Refunded', 'zionpe-payments' ),
                    'value' => $money( isset( $totals['refunded'] ) ? $totals['refunded'] : 0 ),
                    'sub'   => sprintf( /* translators: %d: refund count */ _n( '%d refund', '%d refunds', (int) ( isset( $totals['refundCount'] ) ? $totals['refundCount'] : 0 ), 'zionpe-payments' ), (int) ( isset( $totals['refundCount'] ) ? $totals['refundCount'] : 0 ) ),
                    'tone'  => '#8a2424',
                ),
                array(
                    'label' => __( 'Success rate', 'zionpe-payments' ),
                    'value' => null === ( isset( $totals['successRate'] ) ? $totals['successRate'] : null ) ? '—' : $totals['successRate'] . '%',
                    'sub'   => sprintf( /* translators: %d: attempts */ __( '%d attempts', 'zionpe-payments' ), (int) ( isset( $totals['attempted'] ) ? $totals['attempted'] : 0 ) ),
                    'tone'  => '#1d2327',
                ),
                array(
                    'label' => __( 'Disputes', 'zionpe-payments' ),
                    'value' => (string) (int) ( isset( $totals['disputes'] ) ? $totals['disputes'] : 0 ),
                    'sub'   => __( 'all time', 'zionpe-payments' ),
                    'tone'  => '#674600',
                ),
            );

            echo '<div class="zionpe-card"><div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:14px;">';
            foreach ( $cards as $card ) {
                echo '<div style="border:1px solid #e0e0e2;border-radius:10px;padding:14px;background:#fff;">';
                echo '<p style="margin:0;font-size:11px;text-transform:uppercase;letter-spacing:.06em;color:#646970;">' . esc_html( $card['label'] ) . '</p>';
                echo '<p style="margin:6px 0 2px;font-size:24px;font-weight:700;color:' . esc_attr( $card['tone'] ) . ';">' . esc_html( $card['value'] ) . '</p>';
                echo '<p style="margin:0;font-size:12px;color:#646970;">' . esc_html( $card['sub'] ) . '</p>';
                echo '</div>';
            }
            echo '</div></div>';

            // ── Twelve-month volume ───────────────────────────────────────
            $max = 0.0;
            foreach ( $months as $m ) {
                $max = max( $max, (float) $m['gross'] );
            }

            echo '<div class="zionpe-card">';
            echo '<h2><span class="dashicons dashicons-chart-bar"></span> ' . esc_html__( 'Monthly volume through ZionPe', 'zionpe-payments' ) . '</h2>';

            if ( $max <= 0 ) {
                echo '<p>' . esc_html__( 'No payments in the last twelve months yet. As soon as your store takes one, it appears here.', 'zionpe-payments' ) . '</p>';
            } else {
                $width    = 760;
                $height   = 220;
                $pad      = 28;
                $count    = max( 1, count( $months ) );
                $slot     = ( $width - $pad * 2 ) / $count;
                $bar      = min( 42, $slot * 0.62 );

                echo '<svg viewBox="0 0 ' . (int) $width . ' ' . (int) ( $height + 34 ) . '" style="width:100%;height:auto;max-width:' . (int) $width . 'px;" role="img" aria-label="' . esc_attr__( 'Monthly volume', 'zionpe-payments' ) . '">';
                // baseline
                echo '<line x1="' . (int) $pad . '" y1="' . (int) $height . '" x2="' . (int) ( $width - $pad ) . '" y2="' . (int) $height . '" stroke="#dcdcde" stroke-width="1" />';

                $i = 0;
                foreach ( $months as $m ) {
                    $value = (float) $m['gross'];
                    $h     = $max > 0 ? ( $value / $max ) * ( $height - $pad ) : 0;
                    $x     = $pad + $i * $slot + ( $slot - $bar ) / 2;
                    $y     = $height - $h;

                    echo '<rect x="' . round( $x, 1 ) . '" y="' . round( $y, 1 ) . '" width="' . round( $bar, 1 ) . '" height="' . round( max( $h, 1 ), 1 ) . '" rx="4" fill="' . ( $value > 0 ? '#2271b1' : '#e5e5e5' ) . '"><title>' . esc_html( $m['label'] . ': ' . $money( $value ) . ' (' . (int) $m['count'] . ')' ) . '</title></rect>';

                    if ( $value > 0 ) {
                        echo '<text x="' . round( $x + $bar / 2, 1 ) . '" y="' . round( $y - 6, 1 ) . '" text-anchor="middle" font-size="10" fill="#50575e">' . esc_html( $money( $value ) ) . '</text>';
                    }
                    echo '<text x="' . round( $x + $bar / 2, 1 ) . '" y="' . (int) ( $height + 18 ) . '" text-anchor="middle" font-size="11" fill="#646970">' . esc_html( $m['label'] ) . '</text>';
                    $i++;
                }
                echo '</svg>';
            }

            echo '<p class="description" style="margin-top:12px;">' . esc_html__( 'Payments taken through ZionPe on this store, by month. Refunds and disputes are shown above rather than netted off, so you can see both sides.', 'zionpe-payments' ) . '</p>';
            echo '<p style="margin-top:14px;">';
            echo '<a class="button button-primary" href="https://zionpe.com/user-app/invoices/transactions" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open full analytics in ZionPe', 'zionpe-payments' ) . '</a> ';
            echo '<a class="button" href="' . esc_url( admin_url( 'admin.php?page=zionpe-payments&tab=finance&zionpe_refresh=1' ) ) . '">' . esc_html__( 'Refresh', 'zionpe-payments' ) . '</a>';
            echo '</p>';
            echo '</div>';
        }

        /**
         * Push credentials saved on this page into the WooCommerce gateway, so
         * a merchant only ever has to type them once — in either place.
         */
        public function mirror_credentials_to_gateway() {
            $settings = get_option( 'woocommerce_zionpe_settings', array() );
            if ( ! is_array( $settings ) ) {
                $settings = array();
            }

            $key    = get_option( self::OPTION_API_KEY, '' );
            $secret = get_option( self::OPTION_SITE_SECRET, '' );
            $base   = get_option( self::OPTION_API_BASE_URL, '' );

            $changed = false;
            if ( '' !== $key && ( ! isset( $settings['site_key'] ) || $settings['site_key'] !== $key ) ) {
                $settings['site_key'] = $key;
                $changed              = true;
            }
            if ( '' !== $secret && ( ! isset( $settings['site_secret'] ) || $settings['site_secret'] !== $secret ) ) {
                $settings['site_secret'] = $secret;
                $changed                 = true;
            }
            if ( '' !== $base && ( ! isset( $settings['api_base_url'] ) || $settings['api_base_url'] !== $base ) ) {
                $settings['api_base_url'] = $base;
                $changed                  = true;
            }

            if ( $changed ) {
                update_option( 'woocommerce_zionpe_settings', $settings );
            }
        }

        /**
         * Remember that WordPress just updated THIS plugin.
         *
         * @param WP_Upgrader $upgrader Upgrader instance.
         * @param array       $data     Upgrade data.
         */
        public function flag_self_update( $upgrader, $data ) {
            if ( ! is_array( $data ) || empty( $data['type'] ) || 'plugin' !== $data['type'] ) {
                return;
            }
            $ours    = plugin_basename( __FILE__ );
            $plugins = isset( $data['plugins'] ) ? (array) $data['plugins'] : array();
            if ( isset( $data['plugin'] ) ) {
                $plugins[] = $data['plugin'];
            }
            if ( ! in_array( $ours, $plugins, true ) ) {
                return;
            }

            // The cached "a new version exists" answer is now stale — it is what
            // kept the update banner up after a successful update.
            delete_transient( 'zionpe_update_check' );
            delete_site_transient( 'update_plugins' );
            set_transient( 'zionpe_just_updated', ZIONPE_PAYMENTS_VERSION, 5 * MINUTE_IN_SECONDS );
        }

        /**
         * Replace the links WordPress shows after updating THIS plugin, and send
         * the merchant to the ZionPe page rather than leaving them on a bare
         * "Plugin updated successfully" screen.
         *
         * @param string[] $actions Action links.
         * @param string   $plugin  Plugin file that was updated.
         * @return string[]
         */
        public function update_complete_actions( $actions, $plugin ) {
            if ( plugin_basename( __FILE__ ) !== $plugin ) {
                return $actions;
            }

            $url = admin_url( 'admin.php?page=zionpe-payments&zionpe_updated=' . rawurlencode( ZIONPE_PAYMENTS_VERSION ) );

            // Give them a moment to read "updated successfully", then go.
            echo '<script>setTimeout(function(){ window.location.href = ' . wp_json_encode( $url ) . '; }, 1200);</script>';

            return array(
                'zionpe_settings' => '<a href="' . esc_url( $url ) . '" class="button button-primary">' .
                    esc_html__( 'Go to ZionPe Payments', 'zionpe-payments' ) . '</a>',
                'plugins_page'    => '<a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">' .
                    esc_html__( 'Return to Plugins page', 'zionpe-payments' ) . '</a>',
            );
        }

        /**
         * Land the merchant on the ZionPe page after the update finishes.
         */
        public function maybe_redirect_after_update() {
            if ( wp_doing_ajax() || ! is_admin() || ! current_user_can( 'manage_options' ) ) {
                return;
            }
            $version = get_transient( 'zionpe_just_updated' );
            if ( ! $version ) {
                return;
            }
            // Only bounce from the plugins/updates screens — never interrupt
            // someone in the middle of another task.
            $screen = isset( $GLOBALS['pagenow'] ) ? $GLOBALS['pagenow'] : '';
            if ( 'plugins.php' !== $screen ) {
                return;
            }
            delete_transient( 'zionpe_just_updated' );
            wp_safe_redirect( admin_url( 'admin.php?page=zionpe-payments&zionpe_updated=' . rawurlencode( $version ) ) );
            exit;
        }

        /**
         * "Payment methods" tab — the switch-and-drag list plus the Apple Pay
         * readiness panel, rendered here instead of making the merchant hunt
         * through WooCommerce → Settings → Payments → ZionPe → scroll.
         *
         * It is the SAME field the gateway renders, saving to the same option,
         * so there is still exactly one place the configuration lives.
         */
        private function render_payment_methods_tab() {
            if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'WC' ) ) {
                echo '<div class="zionpe-card"><p>' . esc_html__( 'WooCommerce is not active, so there are no checkout payment methods to configure.', 'zionpe-payments' ) . '</p></div>';
                return;
            }

            $gateways = WC()->payment_gateways ? WC()->payment_gateways->payment_gateways() : array();
            $gateway  = isset( $gateways['zionpe'] ) ? $gateways['zionpe'] : null;

            if ( ! $gateway || ! method_exists( $gateway, 'generate_zionpe_methods_html' ) ) {
                echo '<div class="zionpe-card"><p>' . esc_html__( 'The ZionPe payment gateway is not available yet. Connect your Site Key first.', 'zionpe-payments' ) . '</p></div>';
                return;
            }

            // Save
            if ( isset( $_POST['zionpe_methods_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['zionpe_methods_nonce'] ) ), 'zionpe_save_methods' ) && current_user_can( 'manage_woocommerce' ) ) {
                $posted   = isset( $_POST['woocommerce_zionpe_payment_methods'] ) ? wp_unslash( $_POST['woocommerce_zionpe_payment_methods'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalized below
                $settings = get_option( 'woocommerce_zionpe_settings', array() );
                if ( ! is_array( $settings ) ) {
                    $settings = array();
                }
                $settings['payment_methods'] = wp_json_encode( Zionpe_Payment_Methods::normalize( $posted ) );

                // Express Checkout is configured here too — a merchant should not
                // have to go hunting through WooCommerce settings for the switch
                // that decides whether the buttons appear at all.
                $checkboxes = array( 'express_on_product', 'express_on_cart', 'express_on_checkout' );
                foreach ( $checkboxes as $key ) {
                    $settings[ $key ] = isset( $_POST[ 'woocommerce_zionpe_' . $key ] ) ? 'yes' : 'no';
                }
                $selects = array(
                    'express_button_theme'  => array( 'black', 'white' ),
                    'express_button_height' => array( '40', '48', '55' ),
                    'express_button_width'  => array( 'full', 'auto', 'center' ),
                );
                foreach ( $selects as $key => $allowed ) {
                    $value = isset( $_POST[ 'woocommerce_zionpe_' . $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ 'woocommerce_zionpe_' . $key ] ) ) : '';
                    if ( in_array( $value, $allowed, true ) ) {
                        $settings[ $key ] = $value;
                    }
                }

                update_option( 'woocommerce_zionpe_settings', $settings );
                echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Payment methods saved.', 'zionpe-payments' ) . '</p></div>';

                // Re-read so the list below shows what was just saved.
                $gateway->init_settings();
            }

            echo '<div class="zionpe-card">';
            echo '<h2><span class="dashicons dashicons-money-alt"></span> ' . esc_html__( 'Payment methods', 'zionpe-payments' ) . '</h2>';
            echo '<p class="description">' . esc_html__( 'Switch on the methods you want to offer and drag them into the order your shoppers should see at checkout. The top one appears first.', 'zionpe-payments' ) . '</p>';
            echo '<form method="post">';
            wp_nonce_field( 'zionpe_save_methods', 'zionpe_methods_nonce' );
            echo '<table class="form-table">';
            echo $gateway->generate_zionpe_methods_html( 'payment_methods', array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with escaping inside
            if ( method_exists( $gateway, 'generate_zionpe_wallet_status_html' ) ) {
                echo $gateway->generate_zionpe_wallet_status_html( 'wallet_status', array( 'title' => __( 'Apple Pay status', 'zionpe-payments' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            }
            echo '</table>';

            // Express Checkout — same fields the gateway screen shows, rendered
            // from the same definitions so the two can never disagree.
            $fields  = $gateway->get_form_fields();
            $express = array();
            foreach ( array( 'express_heading', 'express_on_product', 'express_on_cart', 'express_on_checkout', 'express_button_theme', 'express_button_height', 'express_button_width' ) as $key ) {
                if ( isset( $fields[ $key ] ) ) {
                    $express[ $key ] = $fields[ $key ];
                }
            }
            if ( ! empty( $express ) ) {
                echo '<table class="form-table">';
                echo $gateway->generate_settings_html( $express, false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce escapes its own fields
                echo '</table>';
            }

            submit_button( __( 'Save payment methods', 'zionpe-payments' ) );
            echo '</form>';
            echo '<p class="description">' . sprintf(
                /* translators: %s: link to the WooCommerce gateway settings */
                esc_html__( 'Title, description, Express Checkout and debug logging live in %s.', 'zionpe-payments' ),
                '<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=zionpe' ) ) . '">' . esc_html__( 'the WooCommerce gateway settings', 'zionpe-payments' ) . '</a>'
            ) . '</p>';
            echo '</div>';
        }

        /**
         * Register frontend assets
         */
        public function register_frontend_assets() {
            // Stripe.js
            wp_register_script( 'stripe-js', 'https://js.stripe.com/v3/', array(), '3.0', true );

            // Shortcode payment handler
            wp_register_script( 'zionpe-payments', ZIONPE_PAYMENTS_PLUGIN_URL . 'assets/js/zionpe-payments.js', array( 'stripe-js' ), ZIONPE_PAYMENTS_VERSION, true );

            // Global config for shortcode
            wp_localize_script( 'zionpe-payments', 'ZionpePaymentsConfig', array(
                'apiBaseUrl' => get_option( self::OPTION_API_BASE_URL, 'https://zionpe.com/api' ),
                'siteKey' => get_option( self::OPTION_API_KEY, '' ),
                'returnUrl' => get_option( self::OPTION_RETURN_URL, '' ),
                'successMessage' => get_option( self::OPTION_SUCCESS_MESSAGE, 'Thank you for your payment!' ),
            ));
        }

        /**
         * Render payment shortcode
         */
        public function render_payment_shortcode( $atts ) {
            $atts = shortcode_atts( array(
                'amount'        => '',
                'currency'      => 'GBP',
                'description'   => '',
                'amounts'       => '',   // preset pills, e.g. "10,25,50"
                'custom_amount' => '',   // yes|no — defaults to yes when amounts set or amount empty
                'min_amount'    => '1',
                'title'         => '',
                'button_text'   => '',
                'collect_email' => 'yes',
            ), $atts, 'zionpe_payment' );

            // Presets: positive numbers only, max 6 pills.
            $presets = array();
            foreach ( explode( ',', (string) $atts['amounts'] ) as $p ) {
                $p = floatval( trim( $p ) );
                if ( $p > 0 && count( $presets ) < 6 ) {
                    $presets[] = $p;
                }
            }

            // Custom amount defaults on when presets exist or no fixed amount given.
            $custom_amount = $atts['custom_amount'];
            if ( '' === $custom_amount ) {
                $custom_amount = ( ! empty( $presets ) || empty( $atts['amount'] ) ) ? 'yes' : 'no';
            }
            $custom_amount = ( 'yes' === $custom_amount ) ? 'yes' : 'no';

            if ( empty( $atts['amount'] ) && empty( $presets ) && 'yes' !== $custom_amount ) {
                return '<p class="zionpe-error">' . esc_html__( 'ZionPe: Please provide an amount, amounts presets, or enable custom_amount.', 'zionpe-payments' ) . '</p>';
            }

            wp_enqueue_script( 'stripe-js' );
            wp_enqueue_script( 'zionpe-payments' );

            $container_id = 'zionpe-payment-form-' . wp_generate_uuid4();
            $api_base_url = get_option( self::OPTION_API_BASE_URL, 'https://zionpe.com/api' );
            $api_key = get_option( self::OPTION_API_KEY, '' );
            $return_url = get_option( self::OPTION_RETURN_URL, '' );

            // Respect the merchant's WooCommerce payment-method toggles on
            // shortcode forms too — turning Link/Klarna off keeps the form
            // short and consistent with checkout.
            $gw = get_option( 'woocommerce_zionpe_settings', array() );
            $pm_types = array();
            if ( ! isset( $gw['pm_card'] ) || 'yes' === $gw['pm_card'] ) {
                $pm_types[] = 'card';
            }
            if ( ! isset( $gw['pm_bank'] ) || 'yes' === $gw['pm_bank'] ) {
                $pm_types[] = 'pay_by_bank';
            }
            if ( ! isset( $gw['pm_link'] ) || 'yes' === $gw['pm_link'] ) {
                $pm_types[] = 'link';
            }
            if ( isset( $gw['pm_klarna'] ) && 'yes' === $gw['pm_klarna'] ) {
                $pm_types[] = 'klarna';
            }

            ob_start();
            ?>
            <div class="zionpe-payment-wrapper" style="max-width: 560px; margin: 24px auto;">
                <?php if ( ! empty( $atts['title'] ) ) : ?>
                    <h3 class="zionpe-payment-title" style="margin: 0 0 12px 0; font-size: 19px;"><?php echo esc_html( sanitize_text_field( $atts['title'] ) ); ?></h3>
                <?php endif; ?>
                <div id="<?php echo esc_attr( $container_id ); ?>" class="zionpe-payment-form"
                    data-zionpe-mode="checkout"
                    data-zionpe-amount="<?php echo esc_attr( floatval( $atts['amount'] ) ); ?>"
                    data-zionpe-amounts="<?php echo esc_attr( implode( ',', $presets ) ); ?>"
                    data-zionpe-custom-amount="<?php echo esc_attr( $custom_amount ); ?>"
                    data-zionpe-min-amount="<?php echo esc_attr( floatval( $atts['min_amount'] ) ); ?>"
                    data-zionpe-button-text="<?php echo esc_attr( sanitize_text_field( $atts['button_text'] ) ); ?>"
                    data-zionpe-collect-email="<?php echo esc_attr( 'no' === $atts['collect_email'] ? 'no' : 'yes' ); ?>"
                    data-zionpe-pm-types="<?php echo esc_attr( implode( ',', $pm_types ) ); ?>"
                    data-zionpe-currency="<?php echo esc_attr( strtoupper( sanitize_text_field( $atts['currency'] ) ) ); ?>"
                    data-zionpe-description="<?php echo esc_attr( sanitize_text_field( $atts['description'] ) ); ?>"
                    data-zionpe-api-base="<?php echo esc_attr( $api_base_url ); ?>"
                    data-zionpe-api-key="<?php echo esc_attr( $api_key ); ?>"
                    data-zionpe-return-url="<?php echo esc_attr( $return_url ); ?>"
                    style="padding: 20px; border: 1px solid #e5e7eb; border-radius: 12px; background: #ffffff; box-shadow: 0 1px 3px rgba(0,0,0,0.06);">
                </div>
                <div class="zionpe-payment-messages" id="<?php echo esc_attr( $container_id ); ?>-messages" style="margin-top: 10px;"></div>
            </div>
            <?php
            return ob_get_clean();
        }

        /**
         * Serve Apple's domain-association file.
         *
         * Apple Pay will not render on a domain until Apple can read
         * `/.well-known/apple-developer-merchantid-domain-association` on it.
         * ZionPe registers the store's domain with Stripe on the first checkout,
         * but that registration stays INACTIVE until this file answers — which
         * is why Apple Pay used to appear on some stores and never on others.
         *
         * The file's contents are the same for every Stripe merchant, so we
         * fetch Stripe's copy and cache it for a week rather than shipping a
         * token that could go stale.
         */
        public function maybe_serve_apple_pay_domain_file() {
            $request = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
            if ( false === strpos( $request, '.well-known/apple-developer-merchantid-domain-association' ) ) {
                return;
            }

            $cache_key = 'zionpe_apple_pay_domain_file';
            $contents  = get_transient( $cache_key );

            if ( false === $contents ) {
                $response = wp_remote_get(
                    'https://stripe.com/files/apple-pay/apple-developer-merchantid-domain-association',
                    array( 'timeout' => 10 )
                );
                if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
                    status_header( 404 );
                    exit;
                }
                $contents = wp_remote_retrieve_body( $response );
                if ( empty( $contents ) ) {
                    status_header( 404 );
                    exit;
                }
                set_transient( $cache_key, $contents, WEEK_IN_SECONDS );
            }

            status_header( 200 );
            header( 'Content-Type: text/plain; charset=utf-8' );
            header( 'Cache-Control: public, max-age=3600' );
            echo $contents; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- verbatim token file, must not be altered
            exit;
        }

        /**
         * Initialize WooCommerce gateway
         */
        public function init_woocommerce_gateway() {
            if ( ! class_exists( 'WooCommerce' ) ) {
                return;
            }

            // Payment-method catalogue (labels, icons, order, toggles) — the
            // gateway and the Blocks integration both read it.
            if ( file_exists( ZIONPE_PAYMENTS_PLUGIN_DIR . 'includes/class-zionpe-payment-methods.php' ) ) {
                require_once ZIONPE_PAYMENTS_PLUGIN_DIR . 'includes/class-zionpe-payment-methods.php';
            }

            // Always load gateway class - let WooCommerce handle enable/disable
            if ( file_exists( ZIONPE_PAYMENTS_PLUGIN_DIR . 'includes/class-zionpe-wc-gateway.php' ) ) {
                require_once ZIONPE_PAYMENTS_PLUGIN_DIR . 'includes/class-zionpe-wc-gateway.php';
            }


            // Pay with ZionPe: the shopper came back from ZionPe's sheet
            // without paying (cancelled, or released after a refused try).
            if ( class_exists( 'Zionpe_WC_Gateway' ) && method_exists( 'Zionpe_WC_Gateway', 'handle_pwz_back' ) ) {
                add_action( 'template_redirect', array( 'Zionpe_WC_Gateway', 'handle_pwz_back' ), 5 );
            }

            // Apple Pay / Google Pay express buttons on cart + checkout.
            if ( file_exists( ZIONPE_PAYMENTS_PLUGIN_DIR . 'includes/class-zionpe-express-checkout.php' ) ) {
                require_once ZIONPE_PAYMENTS_PLUGIN_DIR . 'includes/class-zionpe-express-checkout.php';
                Zionpe_Express_Checkout::instance();
            }

            // Pay with ZionPe on product and cart pages (1.26.0).
            if ( file_exists( ZIONPE_PAYMENTS_PLUGIN_DIR . 'includes/class-zionpe-pwz-product.php' ) ) {
                require_once ZIONPE_PAYMENTS_PLUGIN_DIR . 'includes/class-zionpe-pwz-product.php';
                Zionpe_Pwz_Product::instance();
            }
        }

        /**
         * Add WooCommerce gateway
         */
        public function add_woocommerce_gateway( $gateways ) {
            // Check main plugin toggle - accept 'yes', '1', or true
            $wc_enabled = get_option( self::OPTION_WC_ENABLED, 'yes' );
            $is_enabled = in_array( $wc_enabled, array( 'yes', '1', 1, true, 'true', 'on' ), true ) || $wc_enabled === true;
            
            if ( ! $is_enabled || ! class_exists( 'Zionpe_WC_Gateway' ) ) {
                return $gateways;
            }

            // ONE row in WooCommerce → Settings → Payments, always. A row per
            // method turned that screen into a wall of ZionPe entries and made
            // it ambiguous which one a shopper had actually picked. Everything
            // is managed in one place instead: ZionPe Payments → Manage →
            // Payment methods.
            $gateways[] = 'Zionpe_WC_Gateway';

            return $gateways;
        }

        /**
         * Declare HPOS and Cart/Checkout Blocks compatibility
         */
        public function declare_hpos_compatibility() {
            if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
                // HPOS compatibility
                \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
                // Cart/Checkout Blocks compatibility
                \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
            }
        }

        /**
         * Plugin action links
         */
        public function plugin_action_links( $links ) {
            $settings_link = '<a href="' . esc_url( admin_url( 'admin.php?page=zionpe-payments' ) ) . '">' . esc_html__( 'Settings', 'zionpe-payments' ) . '</a>';
            array_unshift( $links, $settings_link );
            return $links;
        }

        /**
         * Plugin row meta: Docs and Rate (open in new tab)
         */
        public function plugin_row_meta( $plugin_meta, $plugin_file, $plugin_data, $status ) {
            if ( plugin_basename( __FILE__ ) !== $plugin_file ) {
                return $plugin_meta;
            }
            $plugin_meta[] = '<a href="https://docs.zionpe.com/plugins/woocommerce" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Docs', 'zionpe-payments' ) . '</a>';
            $plugin_meta[] = '<a href="https://wordpress.org/support/plugin/zionpe-payments/reviews/#new-post" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Rate the plugin ★★★★★', 'zionpe-payments' ) . '</a>';
            return $plugin_meta;
        }

        /**
         * Register WooCommerce Blocks support
         * This is REQUIRED for checkout using WooCommerce Blocks
         */
        public function register_blocks_support() {
            if ( ! class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
                return;
            }

            // Include the Blocks support class
            require_once ZIONPE_PAYMENTS_PLUGIN_DIR . 'includes/class-zionpe-blocks-support.php';

            // Register our payment method with WooCommerce Blocks
            add_action(
                'woocommerce_blocks_payment_method_type_registration',
                function( $payment_method_registry ) {
                    $payment_method_registry->register( new Zionpe_WC_Gateway_Blocks_Support( 'zionpe' ) );
                }
            );
        }
    }
}

/**
 * Initialize plugin
 */
function zionpe_payments_init() {
    return Zionpe_Payments::get_instance();
}

zionpe_payments_init();
