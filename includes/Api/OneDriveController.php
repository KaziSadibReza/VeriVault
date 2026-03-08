<?php
namespace VeriVault\Api;

use VeriVault\Database\Schema;
use VeriVault\Middleware\AuthMiddleware;
use VeriVault\Services\OneDriveService;
use VeriVault\Services\StorageService;

if ( ! defined( 'ABSPATH' ) ) exit;

class OneDriveController {

    private string $ns = 'verivault/v1';

    public function register_routes(): void {

        // ── Get OAuth URL ──
        register_rest_route( $this->ns, '/admin/onedrive/auth-url', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_auth_url' ],
            'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
        ] );

        // ── Handle OAuth callback (Microsoft redirects via GET, SPA may POST) ──
        register_rest_route( $this->ns, '/admin/onedrive/callback', [
            'methods'             => \WP_REST_Server::CREATABLE . ',' . \WP_REST_Server::READABLE,
            'callback'            => [ $this, 'handle_callback' ],
            'permission_callback' => '__return_true',
        ] );

        // ── Disconnect ──
        register_rest_route( $this->ns, '/admin/onedrive/disconnect', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'disconnect' ],
            'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
        ] );

        // ── Status ──
        register_rest_route( $this->ns, '/admin/onedrive/status', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'status' ],
            'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
        ] );

        // ── Manual sync ──
        register_rest_route( $this->ns, '/admin/onedrive/sync', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'sync_pending' ],
            'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
        ] );

        // ── Re-sync all (reset flags + sync) ──
        register_rest_route( $this->ns, '/admin/onedrive/resync', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'resync_all' ],
            'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
        ] );

        // ── Cleanup local files (for switching to OneDrive-only) ──
        register_rest_route( $this->ns, '/admin/onedrive/cleanup-local', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'cleanup_local' ],
            'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
        ] );
    }

    public function get_auth_url(): \WP_REST_Response|\WP_Error {
        $client_id = Schema::get_setting( 'onedrive_client_id' );
        $tenant    = Schema::get_setting( 'onedrive_tenant_id' );

        if ( empty( $client_id ) || empty( $tenant ) ) {
            return new \WP_Error( 'missing_config', 'OneDrive Client ID and Tenant ID are required. Configure them in Settings.', [ 'status' => 400 ] );
        }

        $redirect = rest_url( $this->ns . '/admin/onedrive/callback' );
        $url      = OneDriveService::get_auth_url( $redirect );

        return new \WP_REST_Response( [
            'auth_url'     => $url,
            'redirect_uri' => $redirect,
        ] );
    }

    public function handle_callback( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        $code  = sanitize_text_field( $request->get_param( 'code' ) ?? '' );
        $state = sanitize_text_field( $request->get_param( 'state' ) ?? '' );

        if ( empty( $code ) ) {
            return new \WP_Error( 'missing_code', 'Authorization code is required.', [ 'status' => 400 ] );
        }

        // Verify state token
        $expected = Schema::get_setting( 'onedrive_oauth_state' );
        if ( empty( $expected ) || ! hash_equals( $expected, $state ) ) {
            return new \WP_Error( 'invalid_state', 'Invalid state parameter.', [ 'status' => 400 ] );
        }
        // Clear the state token so it can't be reused
        Schema::set_setting( 'onedrive_oauth_state', '' );

        $redirect = rest_url( $this->ns . '/admin/onedrive/callback' );
        $result   = OneDriveService::exchange_code( $code, $redirect );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        // Redirect back to admin settings page after successful OAuth
        $admin_url = admin_url( 'admin.php?page=verivault#/settings?onedrive=connected' );
        wp_redirect( $admin_url );
        exit;
    }

    public function disconnect(): \WP_REST_Response {
        OneDriveService::disconnect();
        return new \WP_REST_Response( [
            'success' => true,
            'message' => 'OneDrive disconnected.',
        ] );
    }

    public function status(): \WP_REST_Response {
        global $wpdb;

        $connected  = OneDriveService::is_connected();
        $mode       = Schema::get_setting( 'storage_mode', 'local' );
        $total_docs = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . Schema::table( 'documents' ) );
        $synced     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . Schema::table( 'documents' ) . " WHERE onedrive_synced = 1" );
        $pending    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . Schema::table( 'documents' ) . " WHERE onedrive_synced = 0 AND file_path != ''" );

        return new \WP_REST_Response( [
            'connected'    => $connected,
            'account_name' => Schema::get_setting( 'onedrive_account_name', '' ),
            'storage_mode' => $mode,
            'total_docs'   => $total_docs,
            'synced'       => $synced,
            'pending'      => $pending,
            'root_folder'  => Schema::get_setting( 'onedrive_root_folder', 'VeriVault' ),
        ] );
    }

    public function sync_pending(): \WP_REST_Response|\WP_Error {
        if ( ! OneDriveService::is_connected() ) {
            return new \WP_Error( 'not_connected', 'OneDrive is not connected.', [ 'status' => 400 ] );
        }

        global $wpdb;

        // Get unsynced documents with local files
        $docs = $wpdb->get_results(
            "SELECT d.*, p.name AS project_name, c.name AS client_name, c.email AS client_email, cat.name AS category_name
             FROM " . Schema::table( 'documents' ) . " d
             LEFT JOIN " . Schema::table( 'projects' ) . " p ON p.id = d.project_id
             LEFT JOIN " . Schema::table( 'clients' ) . " c ON c.id = d.client_id
             LEFT JOIN " . Schema::table( 'categories' ) . " cat ON cat.id = d.category_id
             WHERE d.onedrive_synced = 0 AND d.file_path != ''
             ORDER BY d.created_at ASC
             LIMIT 10"
        );

        $synced  = 0;
        $failed  = 0;
        $errors  = [];

        foreach ( $docs as $doc ) {
            $client_folder = StorageService::client_folder_name( $doc->client_name, $doc->client_email );
            $result = OneDriveService::sync_document(
                $doc, $doc->project_name, $client_folder, $doc->category_name
            );

            if ( is_wp_error( $result ) ) {
                $failed++;
                $errors[] = $doc->original_name . ': ' . $result->get_error_message();
            } else {
                $synced++;
            }
        }

        return new \WP_REST_Response( [
            'success' => true,
            'synced'  => $synced,
            'failed'  => $failed,
            'errors'  => $errors,
        ] );
    }

    /**
     * Re-sync all: reset onedrive_synced flag for docs with local files, then sync.
     */
    public function resync_all(): \WP_REST_Response|\WP_Error {
        if ( ! OneDriveService::is_connected() ) {
            return new \WP_Error( 'not_connected', 'OneDrive is not connected.', [ 'status' => 400 ] );
        }

        global $wpdb;
        $table = Schema::table( 'documents' );

        // Reset sync flag for all documents that have local files
        $reset = $wpdb->query(
            "UPDATE {$table} SET onedrive_synced = 0, onedrive_id = '', onedrive_path = '' WHERE file_path != ''"
        );

        // Now run the normal sync
        return $this->sync_pending();
    }

    /**
     * Cleanup local files for documents already synced to OneDrive.
     * Used when switching to OneDrive-only mode.
     */
    public function cleanup_local(): \WP_REST_Response|\WP_Error {
        if ( ! OneDriveService::is_connected() ) {
            return new \WP_Error( 'not_connected', 'OneDrive is not connected.', [ 'status' => 400 ] );
        }

        global $wpdb;
        $table = Schema::table( 'documents' );

        // Only delete local files that have ALREADY been synced to OneDrive
        $docs = $wpdb->get_results(
            "SELECT id, file_path FROM {$table} WHERE onedrive_synced = 1 AND file_path != ''"
        );

        $cleaned = 0;
        foreach ( $docs as $doc ) {
            if ( ! empty( $doc->file_path ) && file_exists( $doc->file_path ) ) {
                StorageService::delete( $doc->file_path );
                $cleaned++;
            }
            // Clear the local path since file is on OneDrive only now
            $wpdb->update( $table, [ 'file_path' => '' ], [ 'id' => $doc->id ] );
        }

        // Count docs NOT yet synced (these still need local files)
        $unsynced = (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$table} WHERE onedrive_synced = 0 AND file_path != ''"
        );

        return new \WP_REST_Response( [
            'success'  => true,
            'cleaned'  => $cleaned,
            'unsynced' => $unsynced,
        ] );
    }
}
