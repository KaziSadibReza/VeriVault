<?php
namespace VeriVault\Services;

use VeriVault\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) exit;

class NotificationService {

    /**
     * Send notification when a new document is uploaded.
     */
    public static function on_upload( array $document_data ): void {
        $to = Schema::get_setting( 'notification_email', '' );
        if ( empty( $to ) ) return;

        $portal_name = Schema::get_setting( 'portal_name', 'VeriVault' ) ?: 'VeriVault';

        $subject = sprintf(
            '[%s] New document uploaded — %s',
            $portal_name,
            $document_data['project_name']
        );

        $html = self::build_upload_notification( $document_data );

        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . $portal_name . ' <noreply@' . wp_parse_url( home_url(), PHP_URL_HOST ) . '>',
        ];

        wp_mail( $to, $subject, $html, $headers );
    }

    /**
     * Send notification when a client requests to join a project.
     */
    public static function on_join_request( array $data ): void {
        $to = Schema::get_setting( 'notification_email', '' );
        if ( empty( $to ) ) return;

        $portal_name = Schema::get_setting( 'portal_name', 'VeriVault' ) ?: 'VeriVault';

        if ( ! empty( $data['project_name'] ) ) {
            $subject = sprintf(
                '[%s] New join request — %s wants to join %s',
                $portal_name,
                $data['client_name'],
                $data['project_name']
            );
        } else {
            $subject = sprintf(
                '[%s] New join request — %s wants to join',
                $portal_name,
                $data['client_name']
            );
        }

        $html = self::build_join_request_notification( $data );

        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . $portal_name . ' <noreply@' . wp_parse_url( home_url(), PHP_URL_HOST ) . '>',
        ];

        wp_mail( $to, $subject, $html, $headers );
    }

    /**
     * Build HTML email for join request notification.
     */
    private static function build_join_request_notification( array $data ): string {
        $portal_name = Schema::get_setting( 'portal_name', 'VeriVault' ) ?: 'VeriVault';
        $logo_url    = Schema::get_setting( 'portal_logo_url', '' );
        $logo_html   = OtpService::build_logo_header( $logo_url, $portal_name );

        $rows = [
            'Client'  => esc_html( $data['client_name'] ?? '—' ),
            'Email'   => esc_html( $data['client_email'] ?? '—' ),
        ];
        if ( ! empty( $data['project_name'] ) ) {
            $rows['Project'] = esc_html( $data['project_name'] );
        }
        if ( ! empty( $data['message'] ) ) {
            $rows['Message'] = esc_html( $data['message'] );
        }

        $rows_html = '';
        foreach ( $rows as $label => $value ) {
            $rows_html .= '<tr>
                <td style="padding:12px 16px;border-bottom:1px solid #27272a;color:#a1a1aa;font-size:13px;width:120px;">' . $label . '</td>
                <td style="padding:12px 16px;border-bottom:1px solid #27272a;color:#fafafa;font-size:13px;font-weight:500;">' . $value . '</td>
            </tr>';
        }

        return '<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#0a0a0f;font-family:Inter,-apple-system,BlinkMacSystemFont,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#0a0a0f;padding:40px 20px;">
<tr><td align="center">
<table width="560" cellpadding="0" cellspacing="0" style="background:#18181b;border-radius:16px;border:1px solid #27272a;overflow:hidden;">
    <tr><td style="padding:32px 32px 16px;text-align:center;">
        ' . $logo_html . '
        <div style="display:inline-block;background:linear-gradient(135deg,#0E8AC8,#3DA5D9);padding:8px 16px;border-radius:8px;font-size:13px;font-weight:600;color:#fff;margin-bottom:16px;">Join Request</div>
        <h1 style="color:#fafafa;font-size:20px;margin:12px 0 4px;">New Project Join Request</h1>
        <p style="color:#71717a;font-size:14px;margin:0;">A client wants to join a project on ' . esc_html( $portal_name ) . '.</p>
    </td></tr>
    <tr><td style="padding:8px 32px 24px;">
        <table width="100%" cellpadding="0" cellspacing="0" style="background:#09090b;border-radius:12px;border:1px solid #27272a;overflow:hidden;">
            ' . $rows_html . '
        </table>
    </td></tr>
    <tr><td style="padding:16px 32px;border-top:1px solid #27272a;text-align:center;">
        <a href="' . esc_url( admin_url( 'admin.php?page=verivault' ) ) . '" style="display:inline-block;background:linear-gradient(135deg,#0E8AC8,#3DA5D9);color:#fff;padding:10px 24px;border-radius:8px;font-size:13px;font-weight:600;text-decoration:none;">Review in Dashboard</a>
    </td></tr>
    <tr><td style="padding:16px 32px;border-top:1px solid #1e1e22;text-align:center;">
        <p style="color:#3f3f46;font-size:11px;margin:0;">Powered by ' . esc_html( $portal_name ) . ' — Veridex Document Portal</p>
    </td></tr>
</table>
</td></tr></table>
</body></html>';
    }

    /**
     * Build HTML email for upload notification.
     */
    private static function build_upload_notification( array $data ): string {
        $portal_name = Schema::get_setting( 'portal_name', 'VeriVault' ) ?: 'VeriVault';
        $logo_url    = Schema::get_setting( 'portal_logo_url', '' );
        $logo_html   = OtpService::build_logo_header( $logo_url, $portal_name );

        $rows = [
            'Project'           => esc_html( $data['project_name'] ?? '—' ),
            'Document Category' => esc_html( $data['category_name'] ?? '—' ),
            'File Name'         => esc_html( $data['original_name'] ?? '—' ),
            'Upload Date'       => esc_html( $data['upload_date'] ?? gmdate( 'Y-m-d H:i:s' ) ),
            'Uploaded By'       => esc_html( $data['client_name'] ?? '—' ),
            'Client Email'      => esc_html( $data['client_email'] ?? '—' ),
            'IP Address'        => esc_html( $data['ip_address'] ?? '—' ),
        ];

        $rows_html = '';
        $is_first  = true;
        foreach ( $rows as $label => $value ) {
            $border_top = $is_first ? '' : 'border-top:1px solid #27272a;';
            $rows_html .= '<tr>
                <td style="padding:12px 16px;' . $border_top . 'color:#a1a1aa;font-size:13px;width:160px;vertical-align:top;">' . $label . '</td>
                <td style="padding:12px 16px;' . $border_top . 'color:#fafafa;font-size:13px;font-weight:500;">' . $value . '</td>
            </tr>';
            $is_first = false;
        }

        return '<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#0a0a0f;font-family:Inter,-apple-system,BlinkMacSystemFont,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#0a0a0f;padding:40px 20px;">
<tr><td align="center">
<table width="560" cellpadding="0" cellspacing="0" style="background:#18181b;border-radius:16px;border:1px solid #27272a;overflow:hidden;">
    <tr><td style="padding:32px 32px 16px;text-align:center;">
        ' . $logo_html . '
        <div style="display:inline-block;background:linear-gradient(135deg,#0E8AC8,#3DA5D9);padding:6px 14px;border-radius:6px;font-size:12px;font-weight:600;color:#fff;letter-spacing:0.5px;text-transform:uppercase;">New Upload</div>
    </td></tr>
    <tr><td style="padding:12px 32px 4px;text-align:center;">
        <h1 style="color:#fafafa;font-size:20px;font-weight:700;margin:0 0 6px;">Document Received</h1>
        <p style="color:#71717a;font-size:14px;margin:0 0 16px;">A new file has been uploaded to the ' . esc_html( $portal_name ) . ' portal.</p>
    </td></tr>
    <tr><td style="padding:0 32px 24px;">
        <table width="100%" cellpadding="0" cellspacing="0" style="background:#09090b;border-radius:12px;border:1px solid #27272a;overflow:hidden;">
            ' . $rows_html . '
        </table>
    </td></tr>
    <tr><td style="padding:0 32px 24px;text-align:center;">
        <a href="' . esc_url( admin_url( 'admin.php?page=verivault' ) ) . '" style="display:inline-block;background:linear-gradient(135deg,#0E8AC8,#3DA5D9);color:#fff;padding:12px 28px;border-radius:8px;font-size:14px;font-weight:600;text-decoration:none;">View in Dashboard</a>
    </td></tr>
    <tr><td style="padding:16px 32px;border-top:1px solid #27272a;text-align:center;">
        <p style="color:#3f3f46;font-size:11px;margin:0;">Powered by ' . esc_html( $portal_name ) . '</p>
    </td></tr>
</table>
</td></tr></table>
</body></html>';
    }

    /**
     * Log an activity.
     */
    public static function log_activity(
        string $actor_type,
        int    $actor_id,
        string $action,
        string $entity_type = '',
        ?int   $entity_id   = null,
        array  $meta        = []
    ): void {
        global $wpdb;
        $wpdb->insert( Schema::table( 'activity_log' ), [
            'actor_type'  => $actor_type,
            'actor_id'    => $actor_id,
            'action'      => $action,
            'entity_type' => $entity_type,
            'entity_id'   => $entity_id,
            'meta'        => ! empty( $meta ) ? wp_json_encode( $meta ) : null,
            'ip_address'  => self::get_client_ip(),
        ] );
    }

    /**
     * Get client IP address.
     */
    public static function get_client_ip(): string {
        $headers = [
            'HTTP_CF_CONNECTING_IP',
            'HTTP_X_REAL_IP',
            'HTTP_X_FORWARDED_FOR',
            'REMOTE_ADDR',
        ];

        foreach ( $headers as $header ) {
            if ( ! empty( $_SERVER[ $header ] ) ) {
                $ip = explode( ',', sanitize_text_field( $_SERVER[ $header ] ) )[0];
                if ( filter_var( trim( $ip ), FILTER_VALIDATE_IP ) ) {
                    return trim( $ip );
                }
            }
        }
        return '';
    }

    /**
     * Send notification to client when admin uploads a document for them.
     */
    public static function on_admin_upload( array $data ): void {
        $to = $data['client_email'] ?? '';
        if ( empty( $to ) ) return;

        $portal_name = Schema::get_setting( 'portal_name', 'VeriVault' ) ?: 'VeriVault';

        $subject = sprintf(
            '[%s] A new document has been uploaded for you — %s',
            $portal_name,
            $data['project_name']
        );

        $html = self::build_admin_upload_notification( $data );

        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . $portal_name . ' <noreply@' . wp_parse_url( home_url(), PHP_URL_HOST ) . '>',
        ];

        wp_mail( $to, $subject, $html, $headers );
    }

    /**
     * Build HTML email for admin upload notification (sent to client).
     */
    private static function build_admin_upload_notification( array $data ): string {
        $portal_name = Schema::get_setting( 'portal_name', 'VeriVault' ) ?: 'VeriVault';
        $logo_url    = Schema::get_setting( 'portal_logo_url', '' );
        $logo_html   = OtpService::build_logo_header( $logo_url, $portal_name );

        $rows = [
            'Project'           => esc_html( $data['project_name'] ?? '—' ),
            'Document Category' => esc_html( $data['category_name'] ?? '—' ),
            'File Name'         => esc_html( $data['original_name'] ?? '—' ),
            'Upload Date'       => esc_html( $data['upload_date'] ?? gmdate( 'Y-m-d H:i:s' ) ),
        ];

        $rows_html = '';
        $is_first  = true;
        foreach ( $rows as $label => $value ) {
            $border_top = $is_first ? '' : 'border-top:1px solid #27272a;';
            $rows_html .= '<tr>
                <td style="padding:12px 16px;' . $border_top . 'color:#a1a1aa;font-size:13px;width:160px;vertical-align:top;">' . $label . '</td>
                <td style="padding:12px 16px;' . $border_top . 'color:#fafafa;font-size:13px;font-weight:500;">' . $value . '</td>
            </tr>';
            $is_first = false;
        }

        $portal_url = home_url( '/portal/' );

        return '<!DOCTYPE html>
<html>
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#0a0a0f;font-family:Inter,-apple-system,BlinkMacSystemFont,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#0a0a0f;padding:40px 20px;">
<tr><td align="center">
<table width="560" cellpadding="0" cellspacing="0" style="background:#18181b;border-radius:16px;border:1px solid #27272a;overflow:hidden;">
    <tr><td style="padding:32px 32px 16px;text-align:center;">
        ' . $logo_html . '
        <div style="display:inline-block;background:linear-gradient(135deg,#0E8AC8,#3DA5D9);padding:6px 14px;border-radius:6px;font-size:12px;font-weight:600;color:#fff;letter-spacing:0.5px;text-transform:uppercase;">New Document</div>
    </td></tr>
    <tr><td style="padding:12px 32px 4px;text-align:center;">
        <h1 style="color:#fafafa;font-size:20px;font-weight:700;margin:0 0 6px;">Document Available</h1>
        <p style="color:#71717a;font-size:14px;margin:0 0 16px;">Hi ' . esc_html( $data['client_name'] ?? '' ) . ', a new document has been uploaded to your project on ' . esc_html( $portal_name ) . '.</p>
    </td></tr>
    <tr><td style="padding:0 32px 24px;">
        <table width="100%" cellpadding="0" cellspacing="0" style="background:#09090b;border-radius:12px;border:1px solid #27272a;overflow:hidden;">
            ' . $rows_html . '
        </table>
    </td></tr>
    <tr><td style="padding:0 32px 24px;text-align:center;">
        <a href="' . esc_url( $portal_url ) . '" style="display:inline-block;background:linear-gradient(135deg,#0E8AC8,#3DA5D9);color:#fff;padding:12px 28px;border-radius:8px;font-size:14px;font-weight:600;text-decoration:none;">View in Portal</a>
    </td></tr>
    <tr><td style="padding:16px 32px;border-top:1px solid #27272a;text-align:center;">
        <p style="color:#3f3f46;font-size:11px;margin:0;">Powered by ' . esc_html( $portal_name ) . '</p>
    </td></tr>
</table>
</td></tr></table>
</body></html>';
    }
}
