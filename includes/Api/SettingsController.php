<?php
namespace VeriVault\Api;

use VeriVault\Database\Schema;
use VeriVault\Middleware\AuthMiddleware;

if ( ! defined( 'ABSPATH' ) ) exit;

class SettingsController {

    private string $ns = 'verivault/v1';

    public function register_routes(): void {

        register_rest_route( $this->ns, '/admin/settings', [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'get_settings' ],
                'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'save_settings' ],
                'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
            ],
        ] );

        // Public portal branding (no auth required)
        register_rest_route( $this->ns, '/portal/branding', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'get_branding' ],
            'permission_callback' => '__return_true',
        ] );
    }

    public function get_settings(): \WP_REST_Response {
        $keys = [
            'notification_email',
            'storage_mode',
            'onedrive_client_id',
            'onedrive_tenant_id',
            'onedrive_root_folder',
            'otp_expiry_minutes',
            'token_expiry_hours',
            'max_file_size_mb',
            'allowed_file_types',
            'portal_name',
            'portal_logo_url',
            'redirect_homepage',
            'browse_projects_enabled',
        ];

        $defaults = [
            'otp_expiry_minutes'    => '10',
            'token_expiry_hours'    => '24',
            'max_file_size_mb'      => '50',
            'storage_mode'          => 'local',
            'redirect_homepage'     => '0',
            'browse_projects_enabled' => '1',
        ];

        $settings = [];
        foreach ( $keys as $key ) {
            $val = Schema::get_setting( $key );
            $settings[ $key ] = ( $val === '' && isset( $defaults[ $key ] ) ) ? $defaults[ $key ] : $val;
        }

        // Add OneDrive connection status (don't expose secrets)
        $settings['onedrive_connected'] = ! empty( Schema::get_setting( 'onedrive_access_token' ) )
                                          && ! empty( Schema::get_setting( 'onedrive_refresh_token' ) );

        return new \WP_REST_Response( $settings );
    }

    public function save_settings( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        $allowed_keys = [
            'notification_email',
            'storage_mode',
            'onedrive_client_id',
            'onedrive_client_secret',
            'onedrive_tenant_id',
            'onedrive_root_folder',
            'otp_expiry_minutes',
            'token_expiry_hours',
            'max_file_size_mb',
            'allowed_file_types',
            'portal_name',
            'portal_logo_url',
            'redirect_homepage',
            'browse_projects_enabled',
        ];

        $params = $request->get_json_params();
        $saved  = [];

        foreach ( $params as $key => $value ) {
            if ( ! in_array( $key, $allowed_keys, true ) ) continue;

            $value = sanitize_text_field( (string) $value );

            // Validate specific fields
            if ( $key === 'notification_email' && ! is_email( $value ) && ! empty( $value ) ) {
                return new \WP_Error( 'invalid_email', 'Invalid notification email.', [ 'status' => 400 ] );
            }
            if ( $key === 'storage_mode' && ! in_array( $value, [ 'local', 'onedrive', 'hybrid' ], true ) ) {
                return new \WP_Error( 'invalid_mode', 'Storage mode must be local, onedrive, or hybrid.', [ 'status' => 400 ] );
            }

            Schema::set_setting( $key, $value );
            $saved[] = $key;
        }

        return new \WP_REST_Response( [
            'success' => true,
            'saved'   => $saved,
        ] );
    }

    /**
     * Public portal branding — returns portal_name and portal_logo_url.
     */
    public function get_branding(): \WP_REST_Response {
        return new \WP_REST_Response( [
            'portal_name'     => Schema::get_setting( 'portal_name', 'VeriVault' ),
            'portal_logo_url' => Schema::get_setting( 'portal_logo_url', '' ),
        ] );
    }
}
