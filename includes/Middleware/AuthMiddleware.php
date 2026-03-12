<?php
namespace VeriVault\Middleware;

use VeriVault\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) exit;

class AuthMiddleware {

    /**
     * Validate portal client auth token from request.
     * Returns client object or WP_Error.
     */
    public static function authenticate( \WP_REST_Request $request ): object {
        $header = $request->get_header( 'X-VeriVault-Token' );
        // Also accept token as query parameter (for download links)
        $token_param = $request->get_param( 'token' );
        $raw = $header ?: $token_param;

        if ( empty( $raw ) ) {
            return new \WP_Error( 'no_token', 'Authentication token required.', [ 'status' => 401 ] );
        }

        $token = sanitize_text_field( $raw );

        global $wpdb;
        $tokens_table  = Schema::table( 'auth_tokens' );
        $clients_table = Schema::table( 'clients' );

        $client = $wpdb->get_row( $wpdb->prepare(
            "SELECT c.* FROM {$clients_table} c
             INNER JOIN {$tokens_table} t ON t.client_id = c.id
             WHERE t.token = %s AND t.expires_at > %s AND c.is_active = 1
             LIMIT 1",
            $token,
            gmdate( 'Y-m-d H:i:s' )
        ) );

        if ( ! $client ) {
            return new \WP_Error( 'invalid_token', 'Invalid or expired token.', [ 'status' => 401 ] );
        }

        return $client;
    }

    /**
     * Permission callback for portal endpoints.
     */
    public static function portal_permission( \WP_REST_Request $request ): bool|\WP_Error {
        $result = self::authenticate( $request );
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        // Store client on request for later use
        $request->set_param( '_vv_client', $result );
        return true;
    }

    /**
     * Permission callback for admin endpoints.
     */
    public static function admin_permission( \WP_REST_Request $request ): bool {
        return current_user_can( 'manage_options' );
    }

    /**
     * Get the authenticated client from a request.
     */
    public static function get_client( \WP_REST_Request $request ): ?object {
        return $request->get_param( '_vv_client' ) ?: null;
    }
}
