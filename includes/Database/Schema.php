<?php
namespace VeriVault\Database;

if ( ! defined( 'ABSPATH' ) ) exit;

class Schema {

    /**
     * Run on plugin activation — create all tables + seed defaults.
     */
    public static function activate(): void {
        self::create_tables();
        self::seed_defaults();
        self::create_storage_directory();
        flush_rewrite_rules();
    }

    /**
     * Run on plugin deactivation.
     */
    public static function deactivate(): void {
        flush_rewrite_rules();
    }

    /* ─── Table Creation ────────────────────────────────────── */

    public static function create_tables(): void {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        $prefix  = $wpdb->prefix . 'vv_';

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        // ── Clients (portal users) ──
        dbDelta( "CREATE TABLE {$prefix}clients (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            email           VARCHAR(255)    NOT NULL,
            name            VARCHAR(255)    NOT NULL,
            company         VARCHAR(255)    DEFAULT '',
            phone           VARCHAR(50)     DEFAULT '',
            password_hash          VARCHAR(255)    DEFAULT '',
            avatar_url             VARCHAR(500)    DEFAULT '',
            password_setup_token   VARCHAR(64)     DEFAULT '',
            password_setup_expires DATETIME        DEFAULT NULL,
            is_active              TINYINT(1)      NOT NULL DEFAULT 1,
            created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY email (email)
        ) {$charset};" );

        // ── OTP Codes ──
        dbDelta( "CREATE TABLE {$prefix}otp_codes (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            client_id   BIGINT UNSIGNED NOT NULL,
            code        VARCHAR(6)      NOT NULL,
            expires_at  DATETIME        NOT NULL,
            used        TINYINT(1)      NOT NULL DEFAULT 0,
            created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY client_id (client_id)
        ) {$charset};" );

        // ── Auth Tokens ──
        dbDelta( "CREATE TABLE {$prefix}auth_tokens (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            client_id   BIGINT UNSIGNED NOT NULL,
            token       VARCHAR(64)     NOT NULL,
            expires_at  DATETIME        NOT NULL,
            created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY token (token),
            KEY client_id (client_id)
        ) {$charset};" );

        // ── Projects ──
        dbDelta( "CREATE TABLE {$prefix}projects (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name            VARCHAR(255)    NOT NULL,
            description     TEXT            DEFAULT NULL,
            status          VARCHAR(20)     NOT NULL DEFAULT 'active',
            created_by      BIGINT UNSIGNED DEFAULT NULL,
            created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id)
        ) {$charset};" );

        // ── Project ↔ Client assignments ──
        dbDelta( "CREATE TABLE {$prefix}project_clients (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            project_id  BIGINT UNSIGNED NOT NULL,
            client_id   BIGINT UNSIGNED NOT NULL,
            assigned_at DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY project_client (project_id, client_id),
            KEY project_id (project_id),
            KEY client_id (client_id)
        ) {$charset};" );

        // ── Project ↔ Category assignments ──
        dbDelta( "CREATE TABLE {$prefix}project_categories (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            project_id  BIGINT UNSIGNED NOT NULL,
            category_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY project_category (project_id, category_id),
            KEY project_id (project_id),
            KEY category_id (category_id)
        ) {$charset};" );

        // ── Project Join Requests ──
        dbDelta( "CREATE TABLE {$prefix}join_requests (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            project_id  BIGINT UNSIGNED NOT NULL,
            client_id   BIGINT UNSIGNED NOT NULL,
            message     TEXT            DEFAULT NULL,
            status      VARCHAR(20)     NOT NULL DEFAULT 'pending',
            reviewed_at DATETIME        DEFAULT NULL,
            created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY request_unique (project_id, client_id, status),
            KEY project_id (project_id),
            KEY client_id (client_id),
            KEY status (status)
        ) {$charset};" );

        // ── Document Categories ──
        dbDelta( "CREATE TABLE {$prefix}categories (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name        VARCHAR(255)    NOT NULL,
            slug        VARCHAR(255)    NOT NULL,
            sort_order  INT             NOT NULL DEFAULT 0,
            is_default  TINYINT(1)      NOT NULL DEFAULT 0,
            created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY slug (slug)
        ) {$charset};" );

        // ── Documents ──
        dbDelta( "CREATE TABLE {$prefix}documents (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            project_id      BIGINT UNSIGNED NOT NULL,
            category_id     BIGINT UNSIGNED NOT NULL,
            client_id       BIGINT UNSIGNED NOT NULL,
            original_name   VARCHAR(255)    NOT NULL,
            stored_name     VARCHAR(255)    NOT NULL,
            file_path       TEXT            NOT NULL,
            file_size       BIGINT UNSIGNED NOT NULL DEFAULT 0,
            mime_type       VARCHAR(100)    DEFAULT '',
            uploaded_by     VARCHAR(20)     NOT NULL DEFAULT 'client',
            status          VARCHAR(20)     NOT NULL DEFAULT 'received',
            upload_ip       VARCHAR(45)     DEFAULT '',
            onedrive_synced TINYINT(1)      NOT NULL DEFAULT 0,
            onedrive_path   TEXT            DEFAULT NULL,
            onedrive_id     VARCHAR(255)    DEFAULT NULL,
            created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY project_id (project_id),
            KEY category_id (category_id),
            KEY client_id (client_id),
            KEY status (status)
        ) {$charset};" );

        // ── Plugin Settings (key/value) ──
        dbDelta( "CREATE TABLE {$prefix}settings (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            setting_key VARCHAR(255)    NOT NULL,
            setting_val LONGTEXT        NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY setting_key (setting_key)
        ) {$charset};" );

        // ── Activity Log ──
        dbDelta( "CREATE TABLE {$prefix}activity_log (
            id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            actor_type  VARCHAR(20)     NOT NULL DEFAULT 'client',
            actor_id    BIGINT UNSIGNED NOT NULL,
            action      VARCHAR(100)    NOT NULL,
            entity_type VARCHAR(50)     DEFAULT '',
            entity_id   BIGINT UNSIGNED DEFAULT NULL,
            meta        TEXT            DEFAULT NULL,
            ip_address  VARCHAR(45)     DEFAULT '',
            created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY actor (actor_type, actor_id),
            KEY action (action),
            KEY created_at (created_at)
        ) {$charset};" );
    }

    /* ─── Seed Default Categories ───────────────────────────── */

    private static function seed_defaults(): void {
        global $wpdb;
        $table = $wpdb->prefix . 'vv_categories';

        $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
        if ( $count > 0 ) return;

        $defaults = [
            [ 'Contracts',                  'contracts',       1, 1 ],
            [ 'Invoices',                   'invoices',        2, 1 ],
            [ 'Change Orders (ÄTA)',        'change-orders',   3, 1 ],
            [ 'Time Reports / Work Logs',   'time-reports',    4, 1 ],
            [ 'Other',                      'other',           5, 1 ],
        ];

        foreach ( $defaults as [ $name, $slug, $order, $is_default ] ) {
            $wpdb->insert( $table, [
                'name'       => $name,
                'slug'       => $slug,
                'sort_order' => $order,
                'is_default' => $is_default,
            ]);
        }

        // Seed default settings
        $settings_table = $wpdb->prefix . 'vv_settings';
        $default_settings = [
            [ 'notification_email',   '' ],
            [ 'storage_mode',         'local' ],       // 'local' | 'onedrive' | 'hybrid'
            [ 'onedrive_client_id',   '' ],
            [ 'onedrive_client_secret', '' ],
            [ 'onedrive_tenant_id',   '' ],
            [ 'onedrive_access_token', '' ],
            [ 'onedrive_refresh_token', '' ],
            [ 'onedrive_token_expires', '' ],
            [ 'onedrive_root_folder', 'VeriVault' ],
            [ 'otp_expiry_minutes',   '10' ],
            [ 'token_expiry_hours',   '24' ],
            [ 'max_file_size_mb',     '50' ],
            [ 'allowed_file_types',   'pdf,doc,docx,xls,xlsx,csv,jpg,jpeg,png,zip' ],
            [ 'portal_name',          'VeriVault' ],
            [ 'portal_logo_url',      '' ],
            [ 'redirect_homepage',    '0' ],
            [ 'browse_projects_enabled', '1' ],
        ];

        foreach ( $default_settings as [ $key, $val ] ) {
            $wpdb->insert( $settings_table, [
                'setting_key' => $key,
                'setting_val' => $val,
            ]);
        }
    }

    /* ─── Storage Directory ─────────────────────────────────── */

    private static function create_storage_directory(): void {
        $dir = VERIVAULT_STORAGE_DIR;
        if ( ! file_exists( $dir ) ) {
            wp_mkdir_p( $dir );
        }

        // .htaccess — deny all
        $htaccess = $dir . '.htaccess';
        if ( ! file_exists( $htaccess ) ) {
            file_put_contents( $htaccess, "Order deny,allow\nDeny from all\n" );
        }

        // index.php — prevent directory listing
        $index = $dir . 'index.php';
        if ( ! file_exists( $index ) ) {
            file_put_contents( $index, "<?php\n// Silence is golden.\n" );
        }

        // Avatars subdirectory — allow only image access
        $avatar_dir = $dir . 'avatars/';
        if ( ! file_exists( $avatar_dir ) ) {
            wp_mkdir_p( $avatar_dir );
        }
        $avatar_htaccess = $avatar_dir . '.htaccess';
        if ( ! file_exists( $avatar_htaccess ) ) {
            file_put_contents( $avatar_htaccess, implode( "\n", [
                'Order deny,allow',
                'Deny from all',
                '<FilesMatch "\.(jpg|jpeg|png|webp|gif)$">',
                '  Allow from all',
                '</FilesMatch>',
            ] ) );
        }
    }

    /* ─── Helpers ───────────────────────────────────────────── */

    public static function table( string $name ): string {
        global $wpdb;
        return $wpdb->prefix . 'vv_' . $name;
    }

    public static function get_setting( string $key, $default = '' ) {
        global $wpdb;
        $table = self::table( 'settings' );
        $val   = $wpdb->get_var( $wpdb->prepare(
            "SELECT setting_val FROM {$table} WHERE setting_key = %s", $key
        ) );
        return $val !== null ? $val : $default;
    }

    public static function set_setting( string $key, string $val ): void {
        global $wpdb;
        $table = self::table( 'settings' );
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$table} WHERE setting_key = %s", $key
        ) );
        if ( $exists ) {
            $wpdb->update( $table, [ 'setting_val' => $val ], [ 'setting_key' => $key ] );
        } else {
            $wpdb->insert( $table, [ 'setting_key' => $key, 'setting_val' => $val ] );
        }
    }

    /* ─── Drop (for uninstall) ──────────────────────────────── */

    public static function drop_tables(): void {
        global $wpdb;
        $prefix = $wpdb->prefix . 'vv_';
        $tables = [
            'activity_log', 'documents', 'join_requests', 'project_clients',
            'categories', 'projects', 'auth_tokens',
            'otp_codes', 'clients', 'settings',
        ];
        foreach ( $tables as $t ) {
            $wpdb->query( "DROP TABLE IF EXISTS {$prefix}{$t}" );
        }
    }
}
