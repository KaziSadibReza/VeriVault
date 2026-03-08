<?php
namespace VeriVault\Services;

use VeriVault\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) exit;

class OtpService {

    /**
     * Generate and send OTP to a client email.
     * Returns true on success, WP_Error on failure.
     */
    public static function send( int $client_id, string $email ): bool|\WP_Error {
        global $wpdb;
        $table = Schema::table( 'otp_codes' );

        // Invalidate previous codes
        $wpdb->update( $table, [ 'used' => 1 ], [ 'client_id' => $client_id, 'used' => 0 ] );

        // Rate limit: max 5 OTPs in 15 minutes
        $recent = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE client_id = %d AND created_at > %s",
            $client_id,
            gmdate( 'Y-m-d H:i:s', time() - 900 )
        ) );
        if ( $recent >= 5 ) {
            return new \WP_Error( 'rate_limit', 'Too many OTP requests. Try again later.', [ 'status' => 429 ] );
        }

        // Generate 6-digit OTP
        $code = str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );

        $expiry_minutes = (int) Schema::get_setting( 'otp_expiry_minutes', '10' );
        $expires_at     = gmdate( 'Y-m-d H:i:s', time() + ( $expiry_minutes * 60 ) );

        $wpdb->insert( $table, [
            'client_id'  => $client_id,
            'code'       => $code,
            'expires_at' => $expires_at,
        ] );

        // Send email
        $portal_name = Schema::get_setting( 'portal_name', 'VeriVault' ) ?: 'VeriVault';
        $subject = 'Your ' . $portal_name . ' Login Code';
        $message = self::build_email_html( $code, $expiry_minutes );
        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . $portal_name . ' <noreply@' . wp_parse_url( home_url(), PHP_URL_HOST ) . '>',
        ];

        $sent = wp_mail( $email, $subject, $message, $headers );

        if ( ! $sent ) {
            error_log( '[VeriVault] wp_mail failed for OTP to client_id=' . $client_id );
            return new \WP_Error( 'email_failed', 'Failed to send OTP email.', [ 'status' => 500 ] );
        }

        return true;
    }

    /**
     * Verify OTP code for a client.
     */
    public static function verify( int $client_id, string $code ): bool {
        global $wpdb;
        $table = Schema::table( 'otp_codes' );

        // Get the latest unused, non-expired OTP for this client
        $otp = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE client_id = %d AND used = 0 AND expires_at > %s
             ORDER BY created_at DESC LIMIT 1",
            $client_id,
            gmdate( 'Y-m-d H:i:s' )
        ) );

        if ( ! $otp || ! hash_equals( $otp->code, $code ) ) return false;

        // Mark as used
        $wpdb->update( $table, [ 'used' => 1 ], [ 'id' => $otp->id ] );

        return true;
    }

    /**
     * Generate an auth token for a client session.
     */
    public static function create_token( int $client_id ): string {
        global $wpdb;
        $table = Schema::table( 'auth_tokens' );

        // Clean expired tokens (globally) — do NOT delete active tokens for this client
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$table} WHERE expires_at < %s",
            gmdate( 'Y-m-d H:i:s' )
        ) );

        $token      = bin2hex( random_bytes( 32 ) );
        $expiry_hrs = (int) Schema::get_setting( 'token_expiry_hours', '24' );
        $expires_at = gmdate( 'Y-m-d H:i:s', time() + ( $expiry_hrs * 3600 ) );

        $wpdb->insert( $table, [
            'client_id'  => $client_id,
            'token'      => $token,
            'expires_at' => $expires_at,
        ] );

        return $token;
    }

    /**
     * Invalidate a token (logout).
     */
    public static function revoke_token( string $token ): void {
        global $wpdb;
        $wpdb->delete( Schema::table( 'auth_tokens' ), [ 'token' => $token ] );
    }

    /**
     * Send a verification code to any email (for registration, password reset, etc.).
     * Does NOT require a client_id — stores nothing in DB.
     */
    public static function send_verification_email( string $email, string $code ): bool|\WP_Error {
        $expiry_minutes = (int) Schema::get_setting( 'otp_expiry_minutes', '10' );
        $portal_name = Schema::get_setting( 'portal_name', 'VeriVault' ) ?: 'VeriVault';
        $subject = 'Your ' . $portal_name . ' Verification Code';
        $message = self::build_email_html( $code, $expiry_minutes );
        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . $portal_name . ' <noreply@' . wp_parse_url( home_url(), PHP_URL_HOST ) . '>',
        ];

        $sent = wp_mail( $email, $subject, $message, $headers );

        if ( ! $sent ) {
            error_log( '[VeriVault] wp_mail failed for verification email.' );
            return new \WP_Error( 'email_failed', 'Failed to send verification email.', [ 'status' => 500 ] );
        }

        return true;
    }

    /**
     * Build the logo header HTML for email templates.
     */
    public static function build_logo_header( string $logo_url, string $portal_name ): string {
        if ( ! empty( $logo_url ) ) {
            return '<img src="' . esc_url( $logo_url ) . '" alt="' . esc_attr( $portal_name ?: 'Logo' ) . '" style="max-height:48px;max-width:200px;margin:0 auto 20px;display:block;" />';
        }
        if ( ! empty( $portal_name ) ) {
            return '<div style="font-size:22px;font-weight:700;color:#fafafa;margin:0 0 20px;">' . esc_html( $portal_name ) . '</div>';
        }
        return '';
    }

    /**
     * HTML email template for OTP.
     */
    private static function build_email_html( string $code, int $expiry ): string {
        $portal_name = Schema::get_setting( 'portal_name', 'VeriVault' );
        $logo_url    = Schema::get_setting( 'portal_logo_url', '' );
        $logo_html   = self::build_logo_header( $logo_url, $portal_name );
        return '<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#0a0a0f;font-family:Inter,-apple-system,BlinkMacSystemFont,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#0a0a0f;padding:40px 20px;">
<tr><td align="center">
<table width="480" cellpadding="0" cellspacing="0" style="background:#18181b;border-radius:16px;border:1px solid #27272a;overflow:hidden;">
    <tr><td style="padding:40px 40px 20px;text-align:center;">
        ' . $logo_html . '
        <h1 style="color:#fafafa;font-size:22px;margin:0 0 8px;">Your Verification Code</h1>
        <p style="color:#a1a1aa;font-size:14px;margin:0;">Enter this code in the ' . esc_html( $portal_name ) . ' portal</p>
    </td></tr>
    <tr><td style="padding:20px 40px;text-align:center;">
        <div style="background:#09090b;border:2px dashed #3f3f46;border-radius:12px;padding:24px;letter-spacing:12px;font-size:36px;font-weight:700;color:#fafafa;font-family:monospace;">'
        . esc_html( $code ) .
        '</div>
    </td></tr>
    <tr><td style="padding:20px 40px 40px;text-align:center;">
        <p style="color:#71717a;font-size:13px;margin:0;">This code expires in <strong style="color:#a1a1aa;">' . $expiry . ' minutes</strong></p>
        <p style="color:#52525b;font-size:12px;margin:16px 0 0;">If you didn\'t request this code, you can safely ignore this email.</p>
    </td></tr>
    <tr><td style="padding:16px 40px;border-top:1px solid #27272a;text-align:center;">
        <p style="color:#3f3f46;font-size:11px;margin:0;">Powered by ' . esc_html( $portal_name ) . ' — Veridex Document Portal</p>
    </td></tr>
</table>
</td></tr></table>
</body></html>';
    }

    /**
     * Send a password setup email to a new client added by admin.
     */
    public static function send_password_setup_email( string $email, string $name, string $setup_url ): bool|\WP_Error {
        $portal_name = Schema::get_setting( 'portal_name', 'VeriVault' );
        $subject     = 'Welcome to ' . $portal_name . ' — Set Up Your Password';
        $message     = self::build_setup_email_html( $name, $setup_url, $portal_name );
        $headers     = [
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . $portal_name . ' <noreply@' . wp_parse_url( home_url(), PHP_URL_HOST ) . '>',
        ];

        $sent = wp_mail( $email, $subject, $message, $headers );

        if ( ! $sent ) {
            error_log( '[VeriVault] wp_mail failed for password setup to: ' . $email );
            return new \WP_Error( 'email_failed', 'Failed to send setup email.', [ 'status' => 500 ] );
        }

        return true;
    }

    /**
     * HTML email template for password setup.
     */
    private static function build_setup_email_html( string $name, string $url, string $portal_name ): string {
        $logo_url  = Schema::get_setting( 'portal_logo_url', '' );
        $logo_html = self::build_logo_header( $logo_url, $portal_name );
        return '<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#0a0a0f;font-family:Inter,-apple-system,BlinkMacSystemFont,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#0a0a0f;padding:40px 20px;">
<tr><td align="center">
<table width="480" cellpadding="0" cellspacing="0" style="background:#18181b;border-radius:16px;border:1px solid #27272a;overflow:hidden;">
    <tr><td style="padding:40px 40px 20px;text-align:center;">
        ' . $logo_html . '
        <h1 style="color:#fafafa;font-size:22px;margin:0 0 8px;">Welcome, ' . esc_html( $name ) . '!</h1>
        <p style="color:#a1a1aa;font-size:14px;margin:0;">Your ' . esc_html( $portal_name ) . ' account has been created</p>
    </td></tr>
    <tr><td style="padding:20px 40px;text-align:center;">
        <p style="color:#d4d4d8;font-size:14px;margin:0 0 24px;">Click the button below to set up your password and access the document portal.</p>
        <a href="' . esc_url( $url ) . '" style="display:inline-block;padding:14px 32px;background:linear-gradient(135deg,#0E8AC8,#3DA5D9);color:#fff;font-size:15px;font-weight:600;text-decoration:none;border-radius:10px;">Set Up Password</a>
    </td></tr>
    <tr><td style="padding:20px 40px 40px;text-align:center;">
        <p style="color:#71717a;font-size:13px;margin:0;">This link expires in <strong style="color:#a1a1aa;">72 hours</strong></p>
        <p style="color:#52525b;font-size:12px;margin:16px 0 0;">If you didn\'t expect this email, you can safely ignore it.</p>
    </td></tr>
    <tr><td style="padding:16px 40px;border-top:1px solid #27272a;text-align:center;">
        <p style="color:#3f3f46;font-size:11px;margin:0;">Powered by ' . esc_html( $portal_name ) . ' — Veridex Document Portal</p>
    </td></tr>
</table>
</td></tr></table>
</body></html>';
    }
}
