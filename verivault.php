<?php
/**
 * Plugin Name: VeriVault
 * Plugin URI:  https://github.com/KaziSadibReza
 * Description: Secure document management portal — client uploads, admin review, private storage & OneDrive sync.
 * Version:     1.0.0
 * Author:      Kazi Sadib Reza
 * Author URI:  https://github.com/KaziSadibReza
 * Text Domain: verivault
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP: 8.0
 */

if ( ! defined( 'ABSPATH' ) ) exit;

final class VeriVault {

    const VERSION     = '1.0.0';
    const SLUG        = 'verivault';
    const REST_NS     = 'verivault/v1';
    const TEXT_DOMAIN = 'verivault';

    private static ?self $instance = null;

    public static function instance(): self {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->define_constants();
        $this->includes();
        $this->init_hooks();
    }

    /* ─── Constants ─────────────────────────────────────────── */

    private function define_constants(): void {
        define( 'VERIVAULT_VERSION',     self::VERSION );
        define( 'VERIVAULT_PATH',        plugin_dir_path( __FILE__ ) );
        define( 'VERIVAULT_URL',         plugin_dir_url( __FILE__ ) );
        define( 'VERIVAULT_ASSETS',      VERIVAULT_URL . 'assets/' );
        define( 'VERIVAULT_FRONTEND',    VERIVAULT_PATH . 'frontend/' );
        define( 'VERIVAULT_DEV_MODE',    false ); // Toggle false in production
        define( 'VERIVAULT_DEV_PORT',    5173 );
        define( 'VERIVAULT_STORAGE_DIR', WP_CONTENT_DIR . '/verivault-storage/' );
        define( 'VERIVAULT_STORAGE_URL', content_url( '/verivault-storage/' ) );
    }

    /* ─── Includes ──────────────────────────────────────────── */

    private function includes(): void {
        $base = VERIVAULT_PATH . 'includes/';

        // Database
        require_once $base . 'Database/Schema.php';

        // Middleware
        require_once $base . 'Middleware/AuthMiddleware.php';

        // Services
        require_once $base . 'Services/OtpService.php';
        require_once $base . 'Services/StorageService.php';
        require_once $base . 'Services/OneDriveService.php';
        require_once $base . 'Services/NotificationService.php';

        // API Controllers
        require_once $base . 'Api/AuthController.php';
        require_once $base . 'Api/ProjectController.php';
        require_once $base . 'Api/DocumentController.php';
        require_once $base . 'Api/CategoryController.php';
        require_once $base . 'Api/ClientController.php';
        require_once $base . 'Api/SettingsController.php';
        require_once $base . 'Api/OneDriveController.php';
    }

    /* ─── Hooks ─────────────────────────────────────────────── */

    private function init_hooks(): void {
        register_activation_hook( __FILE__, [ $this, 'on_activate' ] );
        register_deactivation_hook( __FILE__, [ \VeriVault\Database\Schema::class, 'deactivate' ] );

        add_action( 'rest_api_init',          [ $this, 'register_api_routes' ] );
        add_action( 'admin_menu',             [ $this, 'register_admin_menu' ] );
        add_action( 'admin_enqueue_scripts',  [ $this, 'enqueue_admin_assets' ] );
        add_action( 'init',                   [ $this, 'register_portal_rewrites' ] );
        add_action( 'init',                   [ $this, 'maybe_run_migrations' ] );
        add_action( 'template_redirect',      [ $this, 'handle_portal_template' ] );
        add_action( 'template_redirect',      [ $this, 'maybe_redirect_homepage' ] );
        add_filter( 'query_vars',             [ $this, 'add_query_vars' ] );
        add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), [ $this, 'plugin_links' ] );
    }

    /* ─── REST API ──────────────────────────────────────────── */

    public function register_api_routes(): void {
        $controllers = [
            \VeriVault\Api\AuthController::class,
            \VeriVault\Api\ProjectController::class,
            \VeriVault\Api\DocumentController::class,
            \VeriVault\Api\CategoryController::class,
            \VeriVault\Api\ClientController::class,
            \VeriVault\Api\SettingsController::class,
            \VeriVault\Api\OneDriveController::class,
        ];
        foreach ( $controllers as $ctrl ) {
            ( new $ctrl() )->register_routes();
        }
    }

    /* ─── Admin Menu ────────────────────────────────────────── */

    public function register_admin_menu(): void {
        global $wpdb;
        $pending = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM " . \VeriVault\Database\Schema::table( 'join_requests' ) . " WHERE status = 'pending'"
        );
        $received = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM " . \VeriVault\Database\Schema::table( 'documents' ) . " WHERE status = 'received'"
        );
        $total_badge = $pending + $received;
        $badge = $total_badge ? ' <span class="awaiting-mod">' . $total_badge . '</span>' : '';

        add_menu_page(
            __( 'VeriVault', self::TEXT_DOMAIN ),
            __( 'VeriVault', self::TEXT_DOMAIN ) . $badge,
            'manage_options',
            self::SLUG,
            [ $this, 'render_admin_page' ],
            'dashicons-shield',
            30
        );
    }

    public function render_admin_page(): void {
        echo '<div id="verivault-admin"></div>';
    }

    /* ─── Admin Assets (Hybrid dev/build) ───────────────────── */

    public function enqueue_admin_assets( string $hook ): void {
        if ( 'toplevel_page_' . self::SLUG !== $hook ) return;
        global $wpdb;

        // Add custom body class to scope our CSS overrides (avoids dequeuing wp-admin globally)
        add_filter( 'admin_body_class', function ( $classes ) {
            return $classes . ' verivault-admin-page';
        } );

        // Load WP media library for logo picker in Settings
        wp_enqueue_media();

        $handle  = self::SLUG . '-admin';
        $css_hnd = self::SLUG . '-admin-css';

        $localize = [
            'apiUrl'    => esc_url_raw( rest_url( self::REST_NS . '/' ) ),
            'nonce'     => wp_create_nonce( 'wp_rest' ),
            'version'   => self::VERSION,
            'portalUrl' => esc_url_raw( site_url( '/portal/' ) ),
            'portalName'    => \VeriVault\Database\Schema::get_setting( 'portal_name', '' ),
            'portalLogoUrl' => \VeriVault\Database\Schema::get_setting( 'portal_logo_url', '' ),
            'pendingJoinRequests' => (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM " . \VeriVault\Database\Schema::table( 'join_requests' ) . " WHERE status = 'pending'"
            ),
            'receivedDocs' => (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM " . \VeriVault\Database\Schema::table( 'documents' ) . " WHERE status = 'received'"
            ),
        ];

        if ( $this->is_dev_server_running() ) {
            $dev = 'http://localhost:' . VERIVAULT_DEV_PORT;

            // React Refresh preamble
            add_action( 'admin_head', function () use ( $dev ) {
                echo '<script type="module">
                    import RefreshRuntime from "' . esc_url( $dev ) . '/@react-refresh"
                    RefreshRuntime.injectIntoGlobalHook(window)
                    window.$RefreshReg$ = () => {}
                    window.$RefreshSig$ = () => (type) => type
                    window.__vite_plugin_react_preamble_installed__ = true
                </script>';
            });

            wp_enqueue_script( 'vite-client', $dev . '/@vite/client', [], null, false );
            wp_enqueue_script( $handle, $dev . '/src/admin.tsx', [ 'vite-client' ], null, true );
            $encoded = base64_encode( wp_json_encode( $localize ) );
            wp_add_inline_script( $handle, "(function(){var _0x=atob('{$encoded}');window.VeriVaultAdmin=JSON.parse(_0x);})()", 'before' );
        } else {
            wp_enqueue_script( $handle, VERIVAULT_ASSETS . 'js/admin.js', [], self::VERSION, true );
            wp_enqueue_style( $css_hnd, VERIVAULT_ASSETS . 'css/admin.css', [], self::VERSION );
            $encoded = base64_encode( wp_json_encode( $localize ) );
            wp_add_inline_script( $handle, "(function(){var _0x=atob('{$encoded}');window.VeriVaultAdmin=JSON.parse(_0x);})()", 'before' );
        }

        // Add type="module" to Vite-built scripts (both dev and production)
        add_filter( 'script_loader_tag', function ( $tag, $h ) use ( $handle ) {
            if ( $h === $handle || $h === 'vite-client' ) {
                return str_replace( '<script ', '<script type="module" ', $tag );
            }
            return $tag;
        }, 10, 2 );
    }

    /* ─── Portal Rewrites & Template ────────────────────────── */

    public function register_portal_rewrites(): void {
        add_rewrite_rule( '^portal/?$',       'index.php?verivault_portal=1', 'top' );
        add_rewrite_rule( '^portal/(.+)/?$',  'index.php?verivault_portal=1&verivault_route=$matches[1]', 'top' );
    }

    public function add_query_vars( array $vars ): array {
        $vars[] = 'verivault_portal';
        $vars[] = 'verivault_route';
        return $vars;
    }

    public function handle_portal_template(): void {
        if ( ! get_query_var( 'verivault_portal' ) ) return;

        // Enqueue portal assets
        $this->enqueue_portal_assets();

        include VERIVAULT_PATH . 'templates/portal.php';
        exit;
    }

    /**
     * Redirect homepage to /portal/ when the setting is enabled.
     */
    public function maybe_redirect_homepage(): void {
        if ( ! is_front_page() ) return;
        if ( is_admin() ) return;

        $redirect = \VeriVault\Database\Schema::get_setting( 'redirect_homepage', '0' );
        if ( $redirect === '1' ) {
            wp_redirect( site_url( '/portal/' ), 302 );
            exit;
        }
    }

    private function enqueue_portal_assets(): void {
        // Portal assets are loaded directly by the template (templates/portal.php).
        // No wp_enqueue needed since the portal doesn't use wp_head()/wp_footer().
    }

    /* ─── Dev Server Detection ──────────────────────────────── */

    private function is_dev_server_running(): bool {
        if ( ! defined( 'VERIVAULT_DEV_MODE' ) || ! VERIVAULT_DEV_MODE ) {
            return false;
        }

        $cache_key = 'verivault_dev_server_check';
        $cached    = get_transient( $cache_key );
        if ( $cached !== false ) {
            return $cached === '1';
        }

        $url    = 'http://localhost:' . VERIVAULT_DEV_PORT . '/@vite/client';
        $ctx    = stream_context_create( [ 'http' => [ 'timeout' => 0.3 ] ] );
        $result = @file_get_contents( $url, false, $ctx );
        $alive  = $result !== false;

        set_transient( $cache_key, $alive ? '1' : '0', 5 );
        return $alive;
    }

    /* ─── Misc ──────────────────────────────────────────────── */

    public function on_activate(): void {
        \VeriVault\Database\Schema::activate();
        // Register rewrites BEFORE flushing so they take effect
        $this->register_portal_rewrites();
        flush_rewrite_rules();
    }

    /**
     * Run DB migrations if needed (adds columns/tables that dbDelta can't handle on existing installs).
     */
    public function maybe_run_migrations(): void {
        $db_version = get_option( 'verivault_db_version', '0' );
        if ( version_compare( $db_version, '1.6', '>=' ) ) {
            return;
        }

        global $wpdb;

        // v1.1: Add password_hash column to clients
        $clients_table = $wpdb->prefix . 'vv_clients';
        $col = $wpdb->get_results( "SHOW COLUMNS FROM {$clients_table} LIKE 'password_hash'" );
        if ( empty( $col ) ) {
            $wpdb->query( "ALTER TABLE {$clients_table} ADD COLUMN password_hash VARCHAR(255) DEFAULT '' AFTER phone" );
        }

        // v1.2: Create join_requests table
        \VeriVault\Database\Schema::create_tables();

        // v1.3: Seed portal branding settings
        $settings_table = $wpdb->prefix . 'vv_settings';
        $branding_defaults = [
            [ 'portal_name',     'VeriVault' ],
            [ 'portal_logo_url', '' ],
        ];
        foreach ( $branding_defaults as [ $key, $val ] ) {
            $exists = $wpdb->get_var( $wpdb->prepare(
                "SELECT setting_key FROM {$settings_table} WHERE setting_key = %s", $key
            ) );
            if ( ! $exists ) {
                $wpdb->insert( $settings_table, [
                    'setting_key' => $key,
                    'setting_val' => $val,
                ] );
            }
        }

        // v1.4: Add avatar_url, password_setup_token, password_setup_expires columns
        $avatar_col = $wpdb->get_results( "SHOW COLUMNS FROM {$clients_table} LIKE 'avatar_url'" );
        if ( empty( $avatar_col ) ) {
            $wpdb->query( "ALTER TABLE {$clients_table} ADD COLUMN avatar_url VARCHAR(500) DEFAULT '' AFTER password_hash" );
        }
        $setup_col = $wpdb->get_results( "SHOW COLUMNS FROM {$clients_table} LIKE 'password_setup_token'" );
        if ( empty( $setup_col ) ) {
            $wpdb->query( "ALTER TABLE {$clients_table} ADD COLUMN password_setup_token VARCHAR(64) DEFAULT '' AFTER avatar_url" );
            $wpdb->query( "ALTER TABLE {$clients_table} ADD COLUMN password_setup_expires DATETIME DEFAULT NULL AFTER password_setup_token" );
        }

        // v1.6: Add uploaded_by column to documents
        $docs_table = $wpdb->prefix . 'vv_documents';
        $uploaded_by_col = $wpdb->get_results( "SHOW COLUMNS FROM {$docs_table} LIKE 'uploaded_by'" );
        if ( empty( $uploaded_by_col ) ) {
            $wpdb->query( "ALTER TABLE {$docs_table} ADD COLUMN uploaded_by VARCHAR(20) NOT NULL DEFAULT 'client' AFTER mime_type" );
        }

        update_option( 'verivault_db_version', '1.6' );
    }

    public function plugin_links( array $links ): array {
        array_unshift( $links,
            '<a href="' . admin_url( 'admin.php?page=' . self::SLUG ) . '">Dashboard</a>'
        );
        return $links;
    }
}

/* ─── Boot ──────────────────────────────────────────────────── */
function verivault(): VeriVault {
    return VeriVault::instance();
}
verivault();
