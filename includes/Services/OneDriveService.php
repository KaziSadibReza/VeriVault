<?php
namespace VeriVault\Services;

use VeriVault\Database\Schema;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Microsoft Graph API integration for OneDrive file sync.
 *
 * Supports two modes:
 *   - "hybrid"   → Files stored locally first, then synced to OneDrive in background.
 *   - "onedrive" → Files uploaded directly to OneDrive (local copy optional).
 */
class OneDriveService {

    private const GRAPH_URL = 'https://graph.microsoft.com/v1.0';
    private const AUTH_URL  = 'https://login.microsoftonline.com';

    /* ─── OAuth ─────────────────────────────────────────────── */

    /**
     * Build the Microsoft OAuth authorize URL.
     */
    public static function get_auth_url( string $redirect_uri ): string {
        $tenant    = Schema::get_setting( 'onedrive_tenant_id', 'common' );
        $client_id = Schema::get_setting( 'onedrive_client_id' );

        // Generate a random state token and store it in the DB
        $state = wp_generate_password( 40, false );
        Schema::set_setting( 'onedrive_oauth_state', $state );

        return self::AUTH_URL . "/{$tenant}/oauth2/v2.0/authorize?" . http_build_query( [
            'client_id'     => $client_id,
            'response_type' => 'code',
            'redirect_uri'  => $redirect_uri,
            'scope'         => 'User.Read Files.ReadWrite.All offline_access',
            'response_mode' => 'query',
            'state'         => $state,
        ] );
    }

    /**
     * Exchange authorization code for tokens.
     */
    public static function exchange_code( string $code, string $redirect_uri ): array|\WP_Error {
        $tenant        = Schema::get_setting( 'onedrive_tenant_id', 'common' );
        $client_id     = Schema::get_setting( 'onedrive_client_id' );
        $client_secret = Schema::get_setting( 'onedrive_client_secret' );

        $response = wp_remote_post( self::AUTH_URL . "/{$tenant}/oauth2/v2.0/token", [
            'body' => [
                'client_id'     => $client_id,
                'client_secret' => $client_secret,
                'code'          => $code,
                'redirect_uri'  => $redirect_uri,
                'grant_type'    => 'authorization_code',
                'scope'         => 'User.Read Files.ReadWrite.All offline_access',
            ],
            'timeout' => 30,
        ] );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $body = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( isset( $body['error'] ) ) {
            return new \WP_Error( 'oauth_error', $body['error_description'] ?? 'OAuth failed.', [ 'status' => 400 ] );
        }

        // Store tokens
        Schema::set_setting( 'onedrive_access_token',  $body['access_token'] );
        Schema::set_setting( 'onedrive_refresh_token',  $body['refresh_token'] ?? '' );
        Schema::set_setting( 'onedrive_token_expires', (string)( time() + (int)$body['expires_in'] ) );

        // Fetch and store account display name
        $profile = wp_remote_get( self::GRAPH_URL . '/me', [
            'headers' => [ 'Authorization' => 'Bearer ' . $body['access_token'] ],
            'timeout' => 15,
        ] );
        if ( ! is_wp_error( $profile ) ) {
            $me = json_decode( wp_remote_retrieve_body( $profile ), true );
            if ( ! empty( $me['displayName'] ) ) {
                Schema::set_setting( 'onedrive_account_name', sanitize_text_field( $me['displayName'] ) );
            } elseif ( ! empty( $me['userPrincipalName'] ) ) {
                Schema::set_setting( 'onedrive_account_name', sanitize_text_field( $me['userPrincipalName'] ) );
            }
        }

        return $body;
    }

    /**
     * Refresh the access token.
     */
    public static function refresh_token(): string|\WP_Error {
        $tenant        = Schema::get_setting( 'onedrive_tenant_id', 'common' );
        $client_id     = Schema::get_setting( 'onedrive_client_id' );
        $client_secret = Schema::get_setting( 'onedrive_client_secret' );
        $refresh_token = Schema::get_setting( 'onedrive_refresh_token' );

        if ( empty( $refresh_token ) ) {
            return new \WP_Error( 'no_refresh_token', 'No refresh token available. Please reconnect OneDrive.', [ 'status' => 401 ] );
        }

        $response = wp_remote_post( self::AUTH_URL . "/{$tenant}/oauth2/v2.0/token", [
            'body' => [
                'client_id'     => $client_id,
                'client_secret' => $client_secret,
                'refresh_token' => $refresh_token,
                'grant_type'    => 'refresh_token',
                'scope'         => 'User.Read Files.ReadWrite.All offline_access',
            ],
            'timeout' => 30,
        ] );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $body = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( isset( $body['error'] ) ) {
            return new \WP_Error( 'refresh_failed', $body['error_description'] ?? 'Token refresh failed.', [ 'status' => 401 ] );
        }

        Schema::set_setting( 'onedrive_access_token', $body['access_token'] );
        if ( ! empty( $body['refresh_token'] ) ) {
            Schema::set_setting( 'onedrive_refresh_token', $body['refresh_token'] );
        }
        Schema::set_setting( 'onedrive_token_expires', (string)( time() + (int)$body['expires_in'] ) );

        return $body['access_token'];
    }

    /**
     * Get a valid access token, refreshing if needed.
     */
    public static function get_access_token(): string|\WP_Error {
        $token   = Schema::get_setting( 'onedrive_access_token' );
        $expires = (int) Schema::get_setting( 'onedrive_token_expires', '0' );

        if ( ! empty( $token ) && $expires > time() + 60 ) {
            return $token;
        }

        return self::refresh_token();
    }

    /**
     * Check if OneDrive is connected.
     */
    public static function is_connected(): bool {
        $token   = Schema::get_setting( 'onedrive_access_token' );
        $refresh = Schema::get_setting( 'onedrive_refresh_token' );
        return ! empty( $token ) && ! empty( $refresh );
    }

    /* ─── File Operations ───────────────────────────────────── */

    /**
     * Upload a file to OneDrive.
     *
     * @param  string $local_path    Full local file path
     * @param  string $onedrive_path Target path on OneDrive (e.g., VeriVault/Project/Client/Category/file.pdf)
     * @return array  OneDrive item metadata or WP_Error
     */
    public static function upload_file( string $local_path, string $onedrive_path ): array|\WP_Error {
        $token = self::get_access_token();
        if ( is_wp_error( $token ) ) return $token;

        if ( ! file_exists( $local_path ) ) {
            return new \WP_Error( 'file_not_found', 'Local file not found.', [ 'status' => 404 ] );
        }

        // Deduplicate: if a file already exists at this path, append -1, -2, etc.
        $onedrive_path = self::deduplicate_path( $token, $onedrive_path );

        $file_size = filesize( $local_path );

        // For files < 4MB, use simple upload
        if ( $file_size < 4 * 1024 * 1024 ) {
            return self::simple_upload( $token, $local_path, $onedrive_path );
        }

        // For larger files, use upload session
        return self::session_upload( $token, $local_path, $onedrive_path );
    }

    /**
     * Check if a file exists at the given OneDrive path.
     * If it does, append -1, -2, etc. to the filename until a free name is found.
     */
    private static function deduplicate_path( string $token, string $onedrive_path ): string {
        $ext  = '';
        $base = $onedrive_path;

        // Split extension from the path
        $dot_pos = strrpos( $onedrive_path, '.' );
        $slash_pos = strrpos( $onedrive_path, '/' );
        if ( $dot_pos !== false && $dot_pos > $slash_pos ) {
            $base = substr( $onedrive_path, 0, $dot_pos );
            $ext  = substr( $onedrive_path, $dot_pos ); // includes the dot
        }

        $candidate = $onedrive_path;
        $counter   = 0;

        while ( self::file_exists_on_onedrive( $token, $candidate ) ) {
            $counter++;
            $candidate = $base . '-' . $counter . $ext;
        }

        return $candidate;
    }

    /**
     * Check whether a file exists at the given OneDrive path.
     */
    private static function file_exists_on_onedrive( string $token, string $path ): bool {
        $encoded = implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
        $url     = self::GRAPH_URL . "/me/drive/root:/{$encoded}";

        $response = wp_remote_get( $url, [
            'headers' => [ 'Authorization' => 'Bearer ' . $token ],
            'timeout' => 10,
        ] );

        if ( is_wp_error( $response ) ) return false;

        return wp_remote_retrieve_response_code( $response ) === 200;
    }

    /**
     * Simple upload for files < 4MB.
     */
    private static function simple_upload( string $token, string $local_path, string $onedrive_path ): array|\WP_Error {
        $encoded_path = implode( '/', array_map( 'rawurlencode', explode( '/', $onedrive_path ) ) );
        $url          = self::GRAPH_URL . "/me/drive/root:/{$encoded_path}:/content";

        $response = wp_remote_request( $url, [
            'method'  => 'PUT',
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => mime_content_type( $local_path ),
            ],
            'body'    => file_get_contents( $local_path ),
            'timeout' => 60,
        ] );

        if ( is_wp_error( $response ) ) return $response;

        $code = wp_remote_retrieve_response_code( $response );
        $body = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( $code >= 400 ) {
            return new \WP_Error( 'upload_failed', $body['error']['message'] ?? 'Upload failed.', [ 'status' => $code ] );
        }

        return $body;
    }

    /**
     * Resumable upload session for large files.
     */
    private static function session_upload( string $token, string $local_path, string $onedrive_path ): array|\WP_Error {
        $encoded_path = implode( '/', array_map( 'rawurlencode', explode( '/', $onedrive_path ) ) );
        $url          = self::GRAPH_URL . "/me/drive/root:/{$encoded_path}:/createUploadSession";

        // Create upload session
        $session_response = wp_remote_post( $url, [
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type'  => 'application/json',
            ],
            'body'    => wp_json_encode( [
                'item' => [ '@microsoft.graph.conflictBehavior' => 'rename' ],
            ] ),
            'timeout' => 30,
        ] );

        if ( is_wp_error( $session_response ) ) return $session_response;

        $session = json_decode( wp_remote_retrieve_body( $session_response ), true );

        if ( empty( $session['uploadUrl'] ) ) {
            return new \WP_Error( 'session_failed', 'Failed to create upload session.', [ 'status' => 500 ] );
        }

        // Upload in chunks (5MB)
        $upload_url  = $session['uploadUrl'];
        $file_size   = filesize( $local_path );
        $chunk_size  = 5 * 1024 * 1024;
        $handle      = fopen( $local_path, 'rb' );
        $offset      = 0;

        while ( $offset < $file_size ) {
            $length = min( $chunk_size, $file_size - $offset );
            $chunk  = fread( $handle, $length );
            $end    = $offset + $length - 1;

            $chunk_response = wp_remote_request( $upload_url, [
                'method'  => 'PUT',
                'headers' => [
                    'Content-Length' => (string) $length,
                    'Content-Range'  => "bytes {$offset}-{$end}/{$file_size}",
                ],
                'body'    => $chunk,
                'timeout' => 120,
            ] );

            if ( is_wp_error( $chunk_response ) ) {
                fclose( $handle );
                return $chunk_response;
            }

            $code = wp_remote_retrieve_response_code( $chunk_response );
            if ( $code >= 400 ) {
                fclose( $handle );
                return new \WP_Error( 'chunk_failed', 'Chunk upload failed.', [ 'status' => $code ] );
            }

            $offset += $length;
        }

        fclose( $handle );

        // The last chunk response contains the item metadata
        return json_decode( wp_remote_retrieve_body( $chunk_response ), true );
    }

    /**
     * Ensure a folder exists on OneDrive, creating it if necessary.
     */
    public static function ensure_folder( string $folder_path ): array|\WP_Error {
        $token = self::get_access_token();
        if ( is_wp_error( $token ) ) return $token;

        $parts   = array_filter( explode( '/', $folder_path ) );
        $current = '';

        foreach ( $parts as $folder_name ) {
            $parent = $current === '' ? '/me/drive/root' : "/me/drive/root:/{$current}:";

            $response = wp_remote_post( self::GRAPH_URL . $parent . '/children', [
                'headers' => [
                    'Authorization' => 'Bearer ' . $token,
                    'Content-Type'  => 'application/json',
                ],
                'body'    => wp_json_encode( [
                    'name'                              => $folder_name,
                    'folder'                            => new \stdClass(),
                    '@microsoft.graph.conflictBehavior' => 'fail',
                ] ),
                'timeout' => 15,
            ] );

            // 409 Conflict means folder already exists — that's fine
            $current = $current === '' ? $folder_name : $current . '/' . $folder_name;
        }

        return [ 'path' => $folder_path ];
    }

    /**
     * Disconnect OneDrive — clear stored credentials.
     */
    public static function disconnect(): void {
        $keys = [ 'onedrive_access_token', 'onedrive_refresh_token', 'onedrive_token_expires', 'onedrive_account_name', 'onedrive_oauth_state' ];
        foreach ( $keys as $key ) {
            Schema::set_setting( $key, '' );
        }
    }

    /**
     * Delete a file from OneDrive by item ID or path.
     *
     * @param  string $onedrive_id   The item ID (preferred)
     * @param  string $onedrive_path Fallback path
     * @return true|\WP_Error
     */
    public static function delete_file( string $onedrive_id, string $onedrive_path = '' ): true|\WP_Error {
        $token = self::get_access_token();
        if ( is_wp_error( $token ) ) return $token;

        if ( ! empty( $onedrive_id ) ) {
            $url = self::GRAPH_URL . "/me/drive/items/{$onedrive_id}";
        } elseif ( ! empty( $onedrive_path ) ) {
            $encoded = implode( '/', array_map( 'rawurlencode', explode( '/', $onedrive_path ) ) );
            $url = self::GRAPH_URL . "/me/drive/root:/{$encoded}";
        } else {
            return new \WP_Error( 'no_onedrive_ref', 'No OneDrive reference for this document.', [ 'status' => 404 ] );
        }

        $response = wp_remote_request( $url, [
            'method'  => 'DELETE',
            'headers' => [ 'Authorization' => 'Bearer ' . $token ],
            'timeout' => 30,
        ] );

        if ( is_wp_error( $response ) ) return $response;

        $code = wp_remote_retrieve_response_code( $response );

        // 204 No Content = success, 404 = already gone (still success)
        if ( $code === 204 || $code === 404 ) {
            return true;
        }

        $body = json_decode( wp_remote_retrieve_body( $response ), true );
        return new \WP_Error( 'delete_failed', $body['error']['message'] ?? 'Failed to delete from OneDrive.', [ 'status' => $code ] );
    }

    /**
     * Download a file from OneDrive and stream it to the browser.
     *
     * @param  string $onedrive_id   The OneDrive item ID
     * @param  string $onedrive_path Fallback path if ID is empty
     * @param  string $filename      Original filename for Content-Disposition
     */
    public static function download_file( string $onedrive_id, string $onedrive_path, string $filename ): \WP_Error|null {
        $token = self::get_access_token();
        if ( is_wp_error( $token ) ) return $token;

        // Build the download URL — prefer item ID, fall back to path
        if ( ! empty( $onedrive_id ) ) {
            $url = self::GRAPH_URL . "/me/drive/items/{$onedrive_id}/content";
        } elseif ( ! empty( $onedrive_path ) ) {
            $encoded = implode( '/', array_map( 'rawurlencode', explode( '/', $onedrive_path ) ) );
            $url = self::GRAPH_URL . "/me/drive/root:/{$encoded}:/content";
        } else {
            return new \WP_Error( 'no_onedrive_ref', 'No OneDrive reference for this document.', [ 'status' => 404 ] );
        }

        // Graph API returns 302 redirect to the actual download URL
        $response = wp_remote_get( $url, [
            'headers'     => [ 'Authorization' => 'Bearer ' . $token ],
            'timeout'     => 30,
            'redirection' => 0, // Don't follow — we need the Location header
        ] );

        if ( is_wp_error( $response ) ) return $response;

        $code = wp_remote_retrieve_response_code( $response );

        // 302 redirect — get the actual download URL from Location header
        if ( $code === 302 ) {
            $download_url = wp_remote_retrieve_header( $response, 'location' );
            if ( empty( $download_url ) ) {
                return new \WP_Error( 'no_download_url', 'Failed to get download URL from OneDrive.', [ 'status' => 500 ] );
            }

            // Stream the file from the download URL
            $file_response = wp_remote_get( $download_url, [ 'timeout' => 120, 'stream' => false ] );
            if ( is_wp_error( $file_response ) ) return $file_response;

            $body = wp_remote_retrieve_body( $file_response );
            $mime = wp_remote_retrieve_header( $file_response, 'content-type' ) ?: 'application/octet-stream';

            $safe_name = sanitize_file_name( $filename );
            header( 'Content-Type: ' . $mime );
            header( 'Content-Disposition: attachment; filename="' . $safe_name . '"' );
            header( 'Content-Length: ' . strlen( $body ) );
            header( 'Cache-Control: no-cache, must-revalidate' );
            header( 'Pragma: no-cache' );
            echo $body;
            exit;
        }

        // 200 means the content was returned directly (small files sometimes)
        if ( $code === 200 ) {
            $body = wp_remote_retrieve_body( $response );
            $mime = wp_remote_retrieve_header( $response, 'content-type' ) ?: 'application/octet-stream';

            $safe_name = sanitize_file_name( $filename );
            header( 'Content-Type: ' . $mime );
            header( 'Content-Disposition: attachment; filename="' . $safe_name . '"' );
            header( 'Content-Length: ' . strlen( $body ) );
            header( 'Cache-Control: no-cache, must-revalidate' );
            header( 'Pragma: no-cache' );
            echo $body;
            exit;
        }

        return new \WP_Error( 'download_failed', 'Failed to download file from OneDrive.', [ 'status' => $code ] );
    }

    /**
     * Sync a locally stored document to OneDrive.
     * Updates document record with OneDrive metadata.
     */
    public static function sync_document( object $document, string $project_name, string $client_name, string $category_name ): bool|\WP_Error {
        $onedrive_path = StorageService::get_onedrive_path(
            $project_name,
            $client_name,
            $category_name,
            $document->original_name
        );

        // Ensure folder structure exists
        $folder_path = dirname( $onedrive_path );
        $folder      = self::ensure_folder( $folder_path );
        if ( is_wp_error( $folder ) ) return $folder;

        // Upload file
        $upload_result = self::upload_file( $document->file_path, $onedrive_path );
        if ( $upload_result instanceof \WP_Error ) {
            return $upload_result;
        }

        // Use the actual path from OneDrive (may differ if deduplicated)
        $actual_path = $onedrive_path;
        if ( ! empty( $upload_result['parentReference']['path'] ) && ! empty( $upload_result['name'] ) ) {
            // parentReference.path looks like "/drive/root:/VeriVault/Project/Client/Category"
            $parent = preg_replace( '#^/drive/root:/?#', '', $upload_result['parentReference']['path'] );
            $actual_path = $parent . '/' . $upload_result['name'];
        }

        // Update document record
        global $wpdb;
        $wpdb->update(
            Schema::table( 'documents' ),
            [
                'onedrive_synced' => 1,
                'onedrive_path'   => $actual_path,
                'onedrive_id'     => $upload_result['id'] ?? '',
            ],
            [ 'id' => $document->id ]
        );

        return true;
    }

    /**
     * Sync an admin-uploaded document to OneDrive.
     * Uses the admin subfolder path: {Root}/{Project}/admin/{Category}/
     */
    public static function sync_document_admin( object $document, string $project_name, string $client_folder, string $category_name ): bool|\WP_Error {
        $onedrive_path = StorageService::get_onedrive_path_admin(
            $project_name,
            $client_folder,
            $category_name,
            $document->original_name
        );

        $folder_path = dirname( $onedrive_path );
        $folder      = self::ensure_folder( $folder_path );
        if ( is_wp_error( $folder ) ) return $folder;

        $upload_result = self::upload_file( $document->file_path, $onedrive_path );
        if ( $upload_result instanceof \WP_Error ) {
            return $upload_result;
        }

        $actual_path = $onedrive_path;
        if ( ! empty( $upload_result['parentReference']['path'] ) && ! empty( $upload_result['name'] ) ) {
            $parent      = preg_replace( '#^/drive/root:/?#', '', $upload_result['parentReference']['path'] );
            $actual_path = $parent . '/' . $upload_result['name'];
        }

        global $wpdb;
        $wpdb->update(
            Schema::table( 'documents' ),
            [
                'onedrive_synced' => 1,
                'onedrive_path'   => $actual_path,
                'onedrive_id'     => $upload_result['id'] ?? '',
            ],
            [ 'id' => $document->id ]
        );

        return true;
    }
}
