<?php
namespace VeriVault\Services;

use VeriVault\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) exit;

class StorageService {

    /**
     * Store an uploaded file securely.
     *
     * @param  array  $file       $_FILES array item
     * @param  int    $project_id
     * @param  string $category_slug
     * @param  string $client_name
     * @return array  { stored_name, file_path, file_size, mime_type }
     */
    public static function store( array $file, int $project_id, string $category_slug, string $client_name ): array|\WP_Error {
        // Validate file
        $validation = self::validate_file( $file );
        if ( is_wp_error( $validation ) ) {
            return $validation;
        }

        // Build directory: /verivault-storage/{project_id}/{client_folder}/{category}/
        $relative_dir = sprintf(
            '%d/%s/%s',
            $project_id,
            $client_name,
            sanitize_file_name( $category_slug )
        );
        $full_dir = trailingslashit( VERIVAULT_STORAGE_DIR ) . $relative_dir;

        if ( ! file_exists( $full_dir ) ) {
            wp_mkdir_p( $full_dir );
            // Add .htaccess to each sub-dir for extra safety
            if ( ! file_exists( $full_dir . '/.htaccess' ) ) {
                file_put_contents( $full_dir . '/.htaccess', "Order deny,allow\nDeny from all\n" );
            }
        }

        // Generate unique stored name (preserve extension)
        $ext         = strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) );
        $stored_name = wp_generate_uuid4() . '.' . $ext;
        $file_path   = $full_dir . '/' . $stored_name;

        // Move file
        if ( ! move_uploaded_file( $file['tmp_name'], $file_path ) ) {
            return new \WP_Error( 'upload_failed', 'Failed to move uploaded file.', [ 'status' => 500 ] );
        }

        return [
            'stored_name' => $stored_name,
            'file_path'   => $file_path,
            'file_size'   => $file['size'],
            'mime_type'    => $file['type'],
        ];
    }

    /**
     * Validate file against allowed types and size.
     */
    private static function validate_file( array $file ): true|\WP_Error {
        if ( $file['error'] !== UPLOAD_ERR_OK ) {
            return new \WP_Error( 'upload_error', 'File upload error code: ' . $file['error'], [ 'status' => 400 ] );
        }

        // Check file size
        $max_mb   = (int) Schema::get_setting( 'max_file_size_mb', '50' );
        $max_size = $max_mb * 1024 * 1024;
        if ( $file['size'] > $max_size ) {
            return new \WP_Error( 'file_too_large', "File exceeds {$max_mb}MB limit.", [ 'status' => 400 ] );
        }

        // Check file extension
        $allowed_str = Schema::get_setting( 'allowed_file_types', 'pdf,doc,docx,xls,xlsx,csv,jpg,jpeg,png,zip' );
        $allowed     = array_map( 'trim', explode( ',', $allowed_str ) );
        $ext         = strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) );

        if ( ! in_array( $ext, $allowed, true ) ) {
            return new \WP_Error( 'invalid_type', "File type .{$ext} is not allowed.", [ 'status' => 400 ] );
        }

        // Verify MIME type using WordPress
        $check = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'] );
        if ( ! $check['type'] ) {
            return new \WP_Error( 'invalid_mime', 'File type verification failed.', [ 'status' => 400 ] );
        }

        return true;
    }

    /**
     * Read a file for download (admin only).
     */
    public static function read( string $file_path ): void {
        // Path traversal protection: ensure file is within storage dir
        $real_path    = realpath( $file_path );
        $storage_real = realpath( VERIVAULT_STORAGE_DIR );

        if ( $real_path === false || $storage_real === false || strpos( $real_path, $storage_real ) !== 0 ) {
            wp_die( 'Access denied.', 403 );
        }

        if ( ! file_exists( $real_path ) ) {
            wp_die( 'File not found.', 404 );
        }

        $mime = wp_check_filetype( basename( $real_path ) );
        $type = $mime['type'] ?: 'application/octet-stream';

        header( 'Content-Type: ' . $type );
        header( 'Content-Disposition: attachment; filename="' . basename( $real_path ) . '"' );
        header( 'Content-Length: ' . filesize( $real_path ) );
        header( 'Cache-Control: no-cache, must-revalidate' );
        header( 'Pragma: no-cache' );

        readfile( $real_path );
        exit;
    }

    /**
     * Delete a stored file.
     */
    public static function delete( string $file_path ): bool {
        if ( file_exists( $file_path ) ) {
            return unlink( $file_path );
        }
        return false;
    }

    /**
     * Build a unique folder label for a client: "Name (email)".
     */
    public static function client_folder_name( string $name, string $email ): string {
        $local = strtok( $email, '@' );
        return sanitize_file_name( $name . ' (' . $local . ')' );
    }

    /**
     * Get the relative directory for OneDrive folder structure.
     * Structure: {Root}/{Project}/{ClientFolder}/{Category}/filename
     */
    public static function get_onedrive_path( string $project_name, string $client_folder, string $category_name, string $filename ): string {
        $root = Schema::get_setting( 'onedrive_root_folder', 'VeriVault' );
        return sprintf(
            '%s/%s/%s/%s/%s',
            sanitize_file_name( $root ),
            sanitize_file_name( $project_name ),
            $client_folder,
            sanitize_file_name( $category_name ),
            $filename
        );
    }

    /**
     * Store an admin-uploaded file.
     * Path: /verivault-storage/{project_id}/{client_folder}/{category}/admin/
     */
    public static function store_admin( array $file, int $project_id, string $category_slug, string $client_folder ): array|\WP_Error {
        $validation = self::validate_file( $file );
        if ( is_wp_error( $validation ) ) {
            return $validation;
        }

        $relative_dir = sprintf( '%d/%s/%s/admin', $project_id, $client_folder, sanitize_file_name( $category_slug ) );
        $full_dir     = trailingslashit( VERIVAULT_STORAGE_DIR ) . $relative_dir;

        if ( ! file_exists( $full_dir ) ) {
            wp_mkdir_p( $full_dir );
            if ( ! file_exists( $full_dir . '/.htaccess' ) ) {
                file_put_contents( $full_dir . '/.htaccess', "Order deny,allow\nDeny from all\n" );
            }
        }

        $ext         = strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) );
        $stored_name = wp_generate_uuid4() . '.' . $ext;
        $file_path   = $full_dir . '/' . $stored_name;

        if ( ! move_uploaded_file( $file['tmp_name'], $file_path ) ) {
            return new \WP_Error( 'upload_failed', 'Failed to move uploaded file.', [ 'status' => 500 ] );
        }

        return [
            'stored_name' => $stored_name,
            'file_path'   => $file_path,
            'file_size'   => $file['size'],
            'mime_type'    => $file['type'],
        ];
    }

    /**
     * OneDrive path for admin-uploaded files.
     * Structure: {Root}/{Project}/{ClientFolder}/{Category}/admin/filename
     */
    public static function get_onedrive_path_admin( string $project_name, string $client_folder, string $category_name, string $filename ): string {
        $root = Schema::get_setting( 'onedrive_root_folder', 'VeriVault' );
        return sprintf(
            '%s/%s/%s/%s/admin/%s',
            sanitize_file_name( $root ),
            sanitize_file_name( $project_name ),
            $client_folder,
            sanitize_file_name( $category_name ),
            $filename
        );
    }
}
