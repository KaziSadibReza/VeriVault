<?php
namespace VeriVault\Api;

use VeriVault\Database\Schema;
use VeriVault\Services\OtpService;
use VeriVault\Middleware\AuthMiddleware;

if ( ! defined( 'ABSPATH' ) ) exit;

class AuthController {

    private string $namespace = 'verivault/v1';

    public function register_routes(): void {

        // ── Register — Step 1: collect info + send OTP ──
        register_rest_route( $this->namespace, '/auth/register', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'register_request' ],
            'permission_callback' => '__return_true',
            'args' => [
                'email'    => [ 'required' => true, 'type' => 'string', 'format' => 'email', 'sanitize_callback' => 'sanitize_email' ],
                'password' => [ 'required' => true, 'type' => 'string' ],
                'name'     => [ 'required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
                'company'  => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
            ],
        ] );

        // ── Register — Step 2: verify OTP + create account ──
        register_rest_route( $this->namespace, '/auth/register/verify', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'register_verify' ],
            'permission_callback' => '__return_true',
            'args' => [
                'email' => [ 'required' => true, 'type' => 'string', 'format' => 'email', 'sanitize_callback' => 'sanitize_email' ],
                'code'  => [ 'required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
            ],
        ] );

        // ── Forgot Password — send OTP ──
        register_rest_route( $this->namespace, '/auth/forgot-password', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'forgot_password' ],
            'permission_callback' => '__return_true',
            'args' => [
                'email' => [ 'required' => true, 'type' => 'string', 'format' => 'email', 'sanitize_callback' => 'sanitize_email' ],
            ],
        ] );

        // ── Verify Reset OTP — verify code only ──
        register_rest_route( $this->namespace, '/auth/verify-reset-otp', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'verify_reset_otp' ],
            'permission_callback' => '__return_true',
            'args' => [
                'email' => [ 'required' => true, 'type' => 'string', 'format' => 'email', 'sanitize_callback' => 'sanitize_email' ],
                'code'  => [ 'required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
            ],
        ] );

        // ── Reset Password — set new password (after OTP verified) ──
        register_rest_route( $this->namespace, '/auth/reset-password', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'reset_password' ],
            'permission_callback' => '__return_true',
            'args' => [
                'email'    => [ 'required' => true, 'type' => 'string', 'format' => 'email', 'sanitize_callback' => 'sanitize_email' ],
                'password' => [ 'required' => true, 'type' => 'string' ],
            ],
        ] );

        // ── Login (password-based) ──
        register_rest_route( $this->namespace, '/auth/login', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'login' ],
            'permission_callback' => '__return_true',
            'args' => [
                'email' => [
                    'required'          => true,
                    'type'              => 'string',
                    'format'            => 'email',
                    'sanitize_callback' => 'sanitize_email',
                ],
                'password' => [
                    'required' => true,
                    'type'     => 'string',
                ],
            ],
        ] );

        // ── Request OTP ──
        register_rest_route( $this->namespace, '/auth/request-otp', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'request_otp' ],
            'permission_callback' => '__return_true',
            'args' => [
                'email' => [
                    'required' => true,
                    'type'     => 'string',
                    'format'   => 'email',
                    'sanitize_callback' => 'sanitize_email',
                ],
            ],
        ] );

        // ── Verify OTP ──
        register_rest_route( $this->namespace, '/auth/verify-otp', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'verify_otp' ],
            'permission_callback' => '__return_true',
            'args' => [
                'email' => [
                    'required' => true,
                    'type'     => 'string',
                    'format'   => 'email',
                    'sanitize_callback' => 'sanitize_email',
                ],
                'code' => [
                    'required' => true,
                    'type'     => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
            ],
        ] );

        // ── Get Current Client ──
        register_rest_route( $this->namespace, '/auth/me', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'me' ],
            'permission_callback' => [ AuthMiddleware::class, 'portal_permission' ],
        ] );

        // ── Update Profile ──
        register_rest_route( $this->namespace, '/auth/profile', [
            'methods'             => 'PUT',
            'callback'            => [ $this, 'update_profile' ],
            'permission_callback' => [ AuthMiddleware::class, 'portal_permission' ],
            'args' => [
                'name'    => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
                'company' => [ 'required' => false, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
            ],
        ] );

        // ── Upload Avatar ──
        register_rest_route( $this->namespace, '/auth/avatar', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'upload_avatar' ],
            'permission_callback' => [ AuthMiddleware::class, 'portal_permission' ],
        ] );

        // ── Delete Avatar ──
        register_rest_route( $this->namespace, '/auth/avatar', [
            'methods'             => 'DELETE',
            'callback'            => [ $this, 'delete_avatar' ],
            'permission_callback' => [ AuthMiddleware::class, 'portal_permission' ],
        ] );

        // ── Setup Password (for admin-created clients) ──
        register_rest_route( $this->namespace, '/auth/setup-password', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'setup_password' ],
            'permission_callback' => '__return_true',
            'args' => [
                'token'    => [ 'required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ],
                'password' => [ 'required' => true, 'type' => 'string' ],
            ],
        ] );

        // ── Logout ──
        register_rest_route( $this->namespace, '/auth/logout', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'logout' ],
            'permission_callback' => '__return_true',
        ] );
    }

    /* ─── Handlers ──────────────────────────────────────────── */

    /**
     * Register Step 1: validate input, store in transient, send OTP email.
     */
    public function register_request( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        $email    = $request->get_param( 'email' );
        $password = $request->get_param( 'password' );
        $name     = $request->get_param( 'name' );
        $company  = sanitize_text_field( $request->get_param( 'company' ) ?? '' );
        $phone    = sanitize_text_field( $request->get_param( 'phone' ) ?? '' );

        if ( strlen( $password ) < 8 ) {
            return new \WP_Error( 'weak_password', 'Password must be at least 8 characters.', [ 'status' => 400 ] );
        }
        if ( empty( $name ) ) {
            return new \WP_Error( 'missing_name', 'Name is required.', [ 'status' => 400 ] );
        }

        // Rate limit: max 5 attempts per email per 15 min
        $rate_key = 'vv_reg_rate_' . md5( $email );
        $attempts = (int) get_transient( $rate_key );

        global $wpdb;
        $table = Schema::table( 'clients' );

        // Check if email already taken — send generic response to avoid enumeration
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$table} WHERE email = %s", $email
        ) );
        if ( $exists ) {
            set_transient( $rate_key, $attempts + 1, 900 );
            return new \WP_REST_Response( [
                'success' => true,
                'message' => 'Verification code sent to your email.',
            ] );
        }
        if ( $attempts >= 5 ) {
            return new \WP_Error( 'rate_limit', 'Too many registration attempts. Try again later.', [ 'status' => 429 ] );
        }
        set_transient( $rate_key, $attempts + 1, 900 );

        // Generate OTP and store registration data in transient
        $code = str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
        $expiry_minutes = (int) Schema::get_setting( 'otp_expiry_minutes', '10' );

        set_transient( 'vv_register_' . md5( $email ), [
            'code'          => $code,
            'name'          => $name,
            'password_hash' => wp_hash_password( $password ),
            'company'       => $company,
            'phone'         => $phone,
        ], $expiry_minutes * 60 );

        // Send verification email
        $sent = OtpService::send_verification_email( $email, $code );
        if ( is_wp_error( $sent ) ) {
            return $sent;
        }

        return new \WP_REST_Response( [
            'success' => true,
            'message' => 'Verification code sent to your email.',
        ] );
    }

    /**
     * Register Step 2: verify OTP code, create account, return auth token.
     */
    public function register_verify( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        $email = $request->get_param( 'email' );
        $code  = $request->get_param( 'code' );

        // Rate limit verification attempts
        $rate_key = 'vv_regverify_' . md5( $email );
        $attempts = (int) get_transient( $rate_key );
        if ( $attempts >= 5 ) {
            return new \WP_Error( 'rate_limit', 'Too many attempts. Try again in 15 minutes.', [ 'status' => 429 ] );
        }

        $key  = 'vv_register_' . md5( $email );
        $data = get_transient( $key );

        if ( ! $data || ! isset( $data['code'] ) || ! hash_equals( $data['code'], $code ) ) {
            set_transient( $rate_key, $attempts + 1, 900 );
            return new \WP_Error( 'invalid_code', 'Invalid or expired verification code.', [ 'status' => 401 ] );
        }

        // Delete transient so code can't be reused
        delete_transient( $key );

        global $wpdb;
        $table = Schema::table( 'clients' );

        // Double-check email uniqueness (race condition guard)
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$table} WHERE email = %s", $email
        ) );
        if ( $exists ) {
            return new \WP_Error( 'email_taken', 'An account with this email already exists.', [ 'status' => 409 ] );
        }

        $wpdb->insert( $table, [
            'email'         => $email,
            'name'          => $data['name'],
            'company'       => $data['company'],
            'phone'         => $data['phone'] ?? '',
            'password_hash' => $data['password_hash'],
        ] );

        $client_id = $wpdb->insert_id;
        if ( ! $client_id ) {
            return new \WP_Error( 'db_error', 'Failed to create account. Please try again.', [ 'status' => 500 ] );
        }

        $client    = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE id = %d", $client_id
        ) );

        $token = OtpService::create_token( $client_id );

        return new \WP_REST_Response( [
            'success' => true,
            'token'   => $token,
            'client'  => self::format_client( $client ),
        ], 201 );
    }

    /**
     * Forgot Password: send OTP to existing client.
     */
    public function forgot_password( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        $email = $request->get_param( 'email' );

        global $wpdb;
        $client = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . Schema::table( 'clients' ) . " WHERE email = %s AND is_active = 1",
            $email
        ) );

        if ( $client ) {
            $code = str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
            $expiry_minutes = (int) Schema::get_setting( 'otp_expiry_minutes', '10' );

            set_transient( 'vv_reset_' . md5( $email ), [
                'code'      => $code,
                'client_id' => (int) $client->id,
            ], $expiry_minutes * 60 );

            OtpService::send_verification_email( $email, $code );
        }

        // Always return success to avoid leaking whether email is registered
        return new \WP_REST_Response( [
            'success' => true,
            'message' => 'If this email is registered, a verification code has been sent.',
        ] );
    }

    /**
     * Verify Reset OTP: check verification code, mark transient as verified.
     */
    public function verify_reset_otp( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        $email = $request->get_param( 'email' );
        $code  = $request->get_param( 'code' );

        // Rate limit verification attempts
        $rate_key = 'vv_resetverify_' . md5( $email );
        $attempts = (int) get_transient( $rate_key );
        if ( $attempts >= 5 ) {
            return new \WP_Error( 'rate_limit', 'Too many attempts. Try again in 15 minutes.', [ 'status' => 429 ] );
        }

        $key  = 'vv_reset_' . md5( $email );
        $data = get_transient( $key );

        if ( ! $data || ! isset( $data['code'] ) || ! hash_equals( $data['code'], $code ) ) {
            set_transient( $rate_key, $attempts + 1, 900 );
            return new \WP_Error( 'invalid_code', 'Invalid or expired verification code.', [ 'status' => 401 ] );
        }

        // Mark as verified — keep transient alive for 5 more minutes for the password step
        set_transient( $key, [
            'verified'  => true,
            'client_id' => $data['client_id'],
        ], 300 );

        return new \WP_REST_Response( [
            'success' => true,
            'message' => 'Code verified. You can now set a new password.',
        ] );
    }

    /**
     * Reset Password: set new password (requires OTP already verified).
     */
    public function reset_password( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        $email    = $request->get_param( 'email' );
        $password = $request->get_param( 'password' );

        if ( strlen( $password ) < 8 ) {
            return new \WP_Error( 'weak_password', 'Password must be at least 8 characters.', [ 'status' => 400 ] );
        }

        $key  = 'vv_reset_' . md5( $email );
        $data = get_transient( $key );

        if ( ! $data || empty( $data['verified'] ) ) {
            return new \WP_Error( 'not_verified', 'Please verify your email first.', [ 'status' => 401 ] );
        }

        delete_transient( $key );

        global $wpdb;
        $table = Schema::table( 'clients' );

        $wpdb->update( $table, [
            'password_hash' => wp_hash_password( $password ),
        ], [ 'id' => $data['client_id'] ] );

        // Auto-login
        $client = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE id = %d", $data['client_id']
        ) );
        $token = OtpService::create_token( (int) $client->id );

        return new \WP_REST_Response( [
            'success' => true,
            'token'   => $token,
            'client'  => self::format_client( $client ),
        ] );
    }

    public function login( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        $email    = $request->get_param( 'email' );
        $password = $request->get_param( 'password' );

        // Rate limit: max 5 login attempts per email per 15 min
        $rate_key = 'vv_login_rate_' . md5( $email );
        $attempts = (int) get_transient( $rate_key );
        if ( $attempts >= 5 ) {
            return new \WP_Error( 'rate_limit', 'Too many login attempts. Try again in 15 minutes.', [ 'status' => 429 ] );
        }

        global $wpdb;
        $client = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . Schema::table( 'clients' ) . " WHERE email = %s AND is_active = 1",
            $email
        ) );

        if ( ! $client || empty( $client->password_hash ) || ! wp_check_password( $password, $client->password_hash ) ) {
            set_transient( $rate_key, $attempts + 1, 900 );
            return new \WP_Error( 'invalid_credentials', 'Invalid email or password.', [ 'status' => 401 ] );
        }

        // Clear rate limit on success
        delete_transient( $rate_key );

        $token = OtpService::create_token( (int) $client->id );

        return new \WP_REST_Response( [
            'success' => true,
            'token'   => $token,
            'client'  => self::format_client( $client ),
        ] );
    }

    public function request_otp( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        $email = $request->get_param( 'email' );

        global $wpdb;
        $client = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . Schema::table( 'clients' ) . " WHERE email = %s AND is_active = 1",
            $email
        ) );

        if ( ! $client ) {
            // Don't reveal if email exists — always return success
            return new \WP_REST_Response( [
                'success' => true,
                'message' => 'If your email is registered, you will receive a login code.',
            ] );
        }

        $result = OtpService::send( (int) $client->id, $email );
        if ( is_wp_error( $result ) ) {
            return $result;
        }

        return new \WP_REST_Response( [
            'success' => true,
            'message' => 'If your email is registered, you will receive a login code.',
        ] );
    }

    public function verify_otp( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        $email = $request->get_param( 'email' );
        $code  = $request->get_param( 'code' );

        // Rate limit: max 5 OTP verify attempts per email per 15 min
        $rate_key = 'vv_otp_verify_' . md5( $email );
        $attempts = (int) get_transient( $rate_key );
        if ( $attempts >= 5 ) {
            return new \WP_Error( 'rate_limit', 'Too many attempts. Try again in 15 minutes.', [ 'status' => 429 ] );
        }

        global $wpdb;
        $client = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . Schema::table( 'clients' ) . " WHERE email = %s AND is_active = 1",
            $email
        ) );

        if ( ! $client ) {
            set_transient( $rate_key, $attempts + 1, 900 );
            return new \WP_Error( 'invalid_credentials', 'Invalid email or code.', [ 'status' => 401 ] );
        }

        $valid = OtpService::verify( (int) $client->id, $code );
        if ( ! $valid ) {
            set_transient( $rate_key, $attempts + 1, 900 );
            return new \WP_Error( 'invalid_code', 'Invalid or expired code.', [ 'status' => 401 ] );
        }

        // Clear rate limit on success
        delete_transient( $rate_key );

        // Create auth token
        $token = OtpService::create_token( (int) $client->id );

        return new \WP_REST_Response( [
            'success' => true,
            'token'   => $token,
            'client'  => self::format_client( $client ),
        ] );
    }

    public function me( \WP_REST_Request $request ): \WP_REST_Response {
        $client = AuthMiddleware::get_client( $request );
        return new \WP_REST_Response( [
            'success' => true,
            'client'  => self::format_client( $client ),
        ] );
    }

    public function update_profile( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        $client = AuthMiddleware::get_client( $request );

        $name    = $request->get_param( 'name' );
        $company = $request->get_param( 'company' );
        $phone   = $request->get_param( 'phone' );

        // Password change
        $current_password = $request->get_param( 'current_password' );
        $new_password     = $request->get_param( 'new_password' );

        $update = [];
        if ( $name !== null && ! empty( trim( $name ) ) ) {
            $update['name'] = sanitize_text_field( $name );
        }
        if ( $company !== null ) {
            $update['company'] = sanitize_text_field( $company );
        }
        if ( $phone !== null ) {
            $update['phone'] = sanitize_text_field( $phone );
        }

        // Handle password change
        if ( ! empty( $new_password ) ) {
            if ( empty( $current_password ) ) {
                return new \WP_Error( 'missing_current_password', 'Current password is required to set a new password.', [ 'status' => 400 ] );
            }
            if ( strlen( $new_password ) < 8 ) {
                return new \WP_Error( 'weak_password', 'New password must be at least 8 characters.', [ 'status' => 400 ] );
            }
            // Verify current password
            if ( empty( $client->password_hash ) || ! wp_check_password( $current_password, $client->password_hash ) ) {
                return new \WP_Error( 'wrong_password', 'Current password is incorrect.', [ 'status' => 403 ] );
            }
            $update['password_hash'] = wp_hash_password( $new_password );
        }

        if ( empty( $update ) ) {
            return new \WP_Error( 'no_changes', 'No fields to update.', [ 'status' => 400 ] );
        }

        global $wpdb;
        $wpdb->update(
            Schema::table( 'clients' ),
            $update,
            [ 'id' => (int) $client->id ],
        );

        // Fetch updated client
        $updated = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . Schema::table( 'clients' ) . " WHERE id = %d",
            (int) $client->id
        ) );

        return new \WP_REST_Response( [
            'success' => true,
            'client'  => self::format_client( $updated ),
        ] );
    }

    /**
     * Upload avatar image — stores in verivault-storage/avatars/.
     */
    public function upload_avatar( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        $client = AuthMiddleware::get_client( $request );
        $files  = $request->get_file_params();

        if ( empty( $files['avatar'] ) || $files['avatar']['error'] !== UPLOAD_ERR_OK ) {
            return new \WP_Error( 'no_file', 'No avatar file uploaded.', [ 'status' => 400 ] );
        }

        $file     = $files['avatar'];
        $allowed  = [ 'image/jpeg', 'image/png', 'image/webp', 'image/gif' ];
        $finfo    = finfo_open( FILEINFO_MIME_TYPE );
        $mime     = finfo_file( $finfo, $file['tmp_name'] );
        finfo_close( $finfo );

        if ( ! in_array( $mime, $allowed, true ) ) {
            return new \WP_Error( 'invalid_type', 'Only JPEG, PNG, WebP, and GIF images are allowed.', [ 'status' => 400 ] );
        }

        // Max 2MB
        if ( $file['size'] > 2 * 1024 * 1024 ) {
            return new \WP_Error( 'too_large', 'Avatar must be under 2MB.', [ 'status' => 400 ] );
        }

        // Delete old avatar if it exists
        $this->remove_avatar_file( $client );

        // Save new avatar
        $ext     = match ( $mime ) {
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
            'image/gif'  => 'gif',
            default      => 'jpg',
        };
        $dir = VERIVAULT_STORAGE_DIR . 'avatars/';
        if ( ! file_exists( $dir ) ) {
            wp_mkdir_p( $dir );
        }

        $filename = 'avatar_' . (int) $client->id . '_' . time() . '.' . $ext;
        $path     = $dir . $filename;

        if ( ! move_uploaded_file( $file['tmp_name'], $path ) ) {
            return new \WP_Error( 'upload_failed', 'Failed to save avatar.', [ 'status' => 500 ] );
        }

        $url = VERIVAULT_STORAGE_URL . 'avatars/' . $filename;

        global $wpdb;
        $wpdb->update(
            Schema::table( 'clients' ),
            [ 'avatar_url' => $url ],
            [ 'id' => (int) $client->id ],
        );

        $updated = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . Schema::table( 'clients' ) . " WHERE id = %d",
            (int) $client->id
        ) );

        return new \WP_REST_Response( [
            'success' => true,
            'client'  => self::format_client( $updated ),
        ] );
    }

    /**
     * Delete avatar — revert to Gravatar.
     */
    public function delete_avatar( \WP_REST_Request $request ): \WP_REST_Response {
        $client = AuthMiddleware::get_client( $request );

        $this->remove_avatar_file( $client );

        global $wpdb;
        $wpdb->update(
            Schema::table( 'clients' ),
            [ 'avatar_url' => '' ],
            [ 'id' => (int) $client->id ],
        );

        $updated = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . Schema::table( 'clients' ) . " WHERE id = %d",
            (int) $client->id
        ) );

        return new \WP_REST_Response( [
            'success' => true,
            'client'  => self::format_client( $updated ),
        ] );
    }

    /**
     * Setup password — for admin-created clients who received a setup link.
     */
    public function setup_password( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        $token    = $request->get_param( 'token' );
        $password = $request->get_param( 'password' );

        if ( strlen( $password ) < 8 ) {
            return new \WP_Error( 'weak_password', 'Password must be at least 8 characters.', [ 'status' => 400 ] );
        }

        global $wpdb;
        $table  = Schema::table( 'clients' );
        $client = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE password_setup_token = %s AND password_setup_expires > %s AND is_active = 1",
            $token,
            gmdate( 'Y-m-d H:i:s' )
        ) );

        if ( ! $client ) {
            return new \WP_Error( 'invalid_token', 'Invalid or expired setup link. Contact your administrator.', [ 'status' => 401 ] );
        }

        $wpdb->update( $table, [
            'password_hash'          => wp_hash_password( $password ),
            'password_setup_token'   => '',
            'password_setup_expires' => null,
        ], [ 'id' => (int) $client->id ] );

        // Auto-login
        $auth_token = OtpService::create_token( (int) $client->id );

        return new \WP_REST_Response( [
            'success' => true,
            'token'   => $auth_token,
            'client'  => self::format_client( $client ),
        ] );
    }

    /**
     * Remove avatar file from disk.
     */
    private function remove_avatar_file( object $client ): void {
        if ( empty( $client->avatar_url ) ) return;

        $storage_url = VERIVAULT_STORAGE_URL;
        if ( strpos( $client->avatar_url, $storage_url ) === 0 ) {
            $relative = str_replace( $storage_url, '', $client->avatar_url );
            $path     = VERIVAULT_STORAGE_DIR . $relative;
            if ( file_exists( $path ) ) {
                unlink( $path );
            }
        }
    }

    public function logout( \WP_REST_Request $request ): \WP_REST_Response {
        $token = sanitize_text_field( $request->get_header( 'X-VeriVault-Token' ) ?? '' );
        if ( $token ) {
            OtpService::revoke_token( $token );
        }
        return new \WP_REST_Response( [ 'success' => true ] );
    }

    /* ─── Helpers ───────────────────────────────────────────── */

    private static function format_client( object $client ): array {
        $avatar = ! empty( $client->avatar_url ) ? $client->avatar_url : self::gravatar_url( $client->email );
        return [
            'id'         => (int) $client->id,
            'email'      => $client->email,
            'name'       => $client->name,
            'company'    => $client->company,
            'phone'      => $client->phone ?? '',
            'avatar_url' => $avatar,
        ];
    }

    /**
     * Get Gravatar URL for an email (fallback when no custom avatar).
     */
    private static function gravatar_url( string $email, int $size = 200 ): string {
        $hash = md5( strtolower( trim( $email ) ) );
        return 'https://www.gravatar.com/avatar/' . $hash . '?s=' . $size . '&d=mp';
    }
}
