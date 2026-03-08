<?php
namespace VeriVault\Api;

use VeriVault\Database\Schema;
use VeriVault\Middleware\AuthMiddleware;
use VeriVault\Services\StorageService;
use VeriVault\Services\OneDriveService;
use VeriVault\Services\NotificationService;

if ( ! defined( 'ABSPATH' ) ) exit;

class DocumentController {

    private string $ns = 'verivault/v1';

    public function register_routes(): void {

        // ── Admin: List all documents ──
        register_rest_route( $this->ns, '/admin/documents', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'admin_list' ],
            'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
        ] );

        // ── Admin: Update document status ──
        register_rest_route( $this->ns, '/admin/documents/(?P<id>\d+)/status', [
            'methods'             => 'PUT',
            'callback'            => [ $this, 'update_status' ],
            'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
        ] );

        // ── Admin: Download file ──
        register_rest_route( $this->ns, '/admin/documents/(?P<id>\d+)/download', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'download' ],
            'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
        ] );

        // ── Admin: Delete document ──
        register_rest_route( $this->ns, '/admin/documents/(?P<id>\d+)', [
            'methods'             => 'DELETE',
            'callback'            => [ $this, 'admin_delete' ],
            'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
        ] );

        // ── Admin: Stats ──
        register_rest_route( $this->ns, '/admin/stats', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'admin_stats' ],
            'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
        ] );

        // ── Admin: Activity log ──
        register_rest_route( $this->ns, '/admin/activity', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'admin_activity' ],
            'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
        ] );

        // ── Portal: List documents for a project ──
        register_rest_route( $this->ns, '/portal/projects/(?P<project_id>\d+)/documents', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'portal_list' ],
            'permission_callback' => [ AuthMiddleware::class, 'portal_permission' ],
        ] );

        // ── Portal: Upload document ──
        register_rest_route( $this->ns, '/portal/projects/(?P<project_id>\d+)/upload', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'portal_upload' ],
            'permission_callback' => [ AuthMiddleware::class, 'portal_permission' ],
        ] );
    }

    /* ─── Admin Handlers ────────────────────────────────────── */

    public function admin_list( \WP_REST_Request $request ): \WP_REST_Response {
        global $wpdb;

        $page       = max( 1, (int) $request->get_param( 'page' ) );
        $limit      = min( 100, max( 1, (int) ( $request->get_param( 'per_page' ) ?? 20 ) ) );
        $offset     = ( $page - 1 ) * $limit;
        $project_id = (int) ( $request->get_param( 'project_id' ) ?? 0 );
        $client_id  = (int) ( $request->get_param( 'client_id' ) ?? 0 );
        $status     = sanitize_text_field( $request->get_param( 'status' ) ?? '' );
        $category   = (int) ( $request->get_param( 'category_id' ) ?? 0 );
        $search     = sanitize_text_field( $request->get_param( 'search' ) ?? '' );

        $where = '1=1';
        $args  = [];

        if ( $project_id ) {
            $where .= ' AND d.project_id = %d';
            $args[] = $project_id;
        }
        if ( $client_id ) {
            $where .= ' AND d.client_id = %d';
            $args[] = $client_id;
        }
        if ( $status && in_array( $status, [ 'received', 'under_review', 'completed' ], true ) ) {
            $where .= ' AND d.status = %s';
            $args[] = $status;
        }
        if ( $category ) {
            $where .= ' AND d.category_id = %d';
            $args[] = $category;
        }
        if ( $search ) {
            $where .= ' AND d.original_name LIKE %s';
            $args[] = '%' . $wpdb->esc_like( $search ) . '%';
        }

        $d    = Schema::table( 'documents' );
        $p    = Schema::table( 'projects' );
        $c    = Schema::table( 'clients' );
        $cat  = Schema::table( 'categories' );

        $total = (int) $wpdb->get_var(
            $args
                ? $wpdb->prepare( "SELECT COUNT(*) FROM {$d} d WHERE {$where}", ...$args )
                : "SELECT COUNT(*) FROM {$d} d WHERE {$where}"
        );

        $query_args = array_merge( $args, [ $limit, $offset ] );
        $docs = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT d.*, p.name AS project_name, c.name AS client_name, c.email AS client_email, cat.name AS category_name
                 FROM {$d} d
                 LEFT JOIN {$p} p ON p.id = d.project_id
                 LEFT JOIN {$c} c ON c.id = d.client_id
                 LEFT JOIN {$cat} cat ON cat.id = d.category_id
                 WHERE {$where}
                 ORDER BY d.created_at DESC
                 LIMIT %d OFFSET %d",
                ...$query_args
            )
        );

        return new \WP_REST_Response( [
            'items'    => array_map( [ $this, 'format_document_admin' ], $docs ),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $limit,
            'pages'       => (int) ceil( $total / $limit ),
            'total_pages' => (int) ceil( $total / $limit ),
        ] );
    }

    public function update_status( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $id     = (int) $request['id'];
        $status = sanitize_text_field( $request->get_param( 'status' ) ?? '' );

        if ( ! in_array( $status, [ 'received', 'under_review', 'completed' ], true ) ) {
            return new \WP_Error( 'invalid_status', 'Status must be received, under_review, or completed.', [ 'status' => 400 ] );
        }

        $updated = $wpdb->update(
            Schema::table( 'documents' ),
            [ 'status' => $status ],
            [ 'id' => $id ]
        );

        if ( $updated === false ) {
            return new \WP_Error( 'update_failed', 'Failed to update status.', [ 'status' => 500 ] );
        }

        NotificationService::log_activity( 'admin', get_current_user_id(), 'status_changed', 'document', $id, [ 'status' => $status ] );

        return new \WP_REST_Response( [ 'success' => true, 'status' => $status ] );
    }

    public function download( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $id = (int) $request['id'];

        $doc = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . Schema::table( 'documents' ) . " WHERE id = %d", $id
        ) );

        if ( ! $doc ) {
            return new \WP_Error( 'not_found', 'Document not found.', [ 'status' => 404 ] );
        }

        NotificationService::log_activity( 'admin', get_current_user_id(), 'file_downloaded', 'document', $id );

        // Try local file first
        if ( ! empty( $doc->file_path ) && file_exists( $doc->file_path ) ) {
            StorageService::read( $doc->file_path );
            exit;
        }

        // Fall back to OneDrive download
        if ( ! empty( $doc->onedrive_id ) || ! empty( $doc->onedrive_path ) ) {
            if ( ! OneDriveService::is_connected() ) {
                return new \WP_Error( 'onedrive_disconnected', 'OneDrive is not connected. Cannot download cloud-only file.', [ 'status' => 503 ] );
            }
            $result = OneDriveService::download_file(
                $doc->onedrive_id ?? '',
                $doc->onedrive_path ?? '',
                $doc->original_name
            );
            if ( is_wp_error( $result ) ) return $result;
            exit; // download_file exits on success
        }

        return new \WP_Error( 'file_missing', 'File not found on disk or OneDrive.', [ 'status' => 404 ] );
    }

    public function admin_delete( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $id             = (int) $request['id'];
        $delete_cloud   = (bool) $request->get_param( 'delete_onedrive' );

        $doc = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . Schema::table( 'documents' ) . " WHERE id = %d", $id
        ) );

        if ( ! $doc ) {
            return new \WP_Error( 'not_found', 'Document not found.', [ 'status' => 404 ] );
        }

        $storage_mode = Schema::get_setting( 'storage_mode', 'local' );

        // Delete local file (always, when exists)
        if ( ! empty( $doc->file_path ) ) {
            StorageService::delete( $doc->file_path );
        }

        // Delete from OneDrive when requested (onedrive-only mode) or hybrid won't delete cloud
        if ( $delete_cloud && ( ! empty( $doc->onedrive_id ) || ! empty( $doc->onedrive_path ) ) ) {
            if ( OneDriveService::is_connected() ) {
                $result = OneDriveService::delete_file( $doc->onedrive_id ?? '', $doc->onedrive_path ?? '' );
                if ( is_wp_error( $result ) ) {
                    return $result;
                }
            }
        }

        // Delete DB record
        $wpdb->delete( Schema::table( 'documents' ), [ 'id' => $id ] );

        NotificationService::log_activity( 'admin', get_current_user_id(), 'file_deleted', 'document', $id );

        return new \WP_REST_Response( [ 'success' => true, 'cloud_deleted' => $delete_cloud ] );
    }

    public function admin_stats( \WP_REST_Request $request ): \WP_REST_Response {
        global $wpdb;

        $projects_total  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . Schema::table( 'projects' ) );
        $projects_active = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . Schema::table( 'projects' ) . " WHERE status = 'active'" );
        $clients_total   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . Schema::table( 'clients' ) );
        $docs_total      = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . Schema::table( 'documents' ) );
        $docs_received   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . Schema::table( 'documents' ) . " WHERE status = 'received'" );
        $docs_review     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . Schema::table( 'documents' ) . " WHERE status = 'under_review'" );
        $docs_completed  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . Schema::table( 'documents' ) . " WHERE status = 'completed'" );
        $total_size      = (int) $wpdb->get_var( "SELECT COALESCE(SUM(file_size), 0) FROM " . Schema::table( 'documents' ) );
        $synced          = (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . Schema::table( 'documents' ) . " WHERE onedrive_synced = 1" );

        // Recent uploads (last 7 days)
        $recent = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM " . Schema::table( 'documents' ) . " WHERE created_at > %s",
            gmdate( 'Y-m-d H:i:s', time() - 7 * 86400 )
        ) );

        return new \WP_REST_Response( [
            'projects'        => [ 'total' => $projects_total, 'active' => $projects_active ],
            'clients'         => $clients_total,
            'documents'       => [
                'total'        => $docs_total,
                'received'     => $docs_received,
                'under_review' => $docs_review,
                'completed'    => $docs_completed,
                'recent_7d'    => $recent,
            ],
            'storage'         => [
                'total_bytes'  => $total_size,
                'total_human'  => size_format( $total_size ),
            ],
            'onedrive_synced' => $synced,
        ] );
    }

    public function admin_activity( \WP_REST_Request $request ): \WP_REST_Response {
        global $wpdb;
        $limit = min( 50, max( 1, (int) ( $request->get_param( 'limit' ) ?? 20 ) ) );

        $logs = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM " . Schema::table( 'activity_log' ) . " ORDER BY created_at DESC LIMIT %d",
            $limit
        ) );

        return new \WP_REST_Response( array_map( function ( $log ) {
            return [
                'id'          => (int) $log->id,
                'actor_type'  => $log->actor_type,
                'actor_id'    => (int) $log->actor_id,
                'action'      => $log->action,
                'entity_type' => $log->entity_type,
                'entity_id'   => (int) $log->entity_id,
                'meta'        => $log->meta ? json_decode( $log->meta, true ) : null,
                'ip_address'  => $log->ip_address,
                'created_at'  => $log->created_at,
            ];
        }, $logs ) );
    }

    /* ─── Portal Handlers ───────────────────────────────────── */

    public function portal_list( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $client     = AuthMiddleware::get_client( $request );
        $project_id = (int) $request['project_id'];
        $category   = (int) ( $request->get_param( 'category_id' ) ?? 0 );

        // Verify access
        $access = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . Schema::table( 'project_clients' ) . " WHERE project_id = %d AND client_id = %d",
            $project_id, $client->id
        ) );

        if ( ! $access ) {
            return new \WP_Error( 'no_access', 'Access denied.', [ 'status' => 403 ] );
        }

        $where = 'd.project_id = %d AND d.client_id = %d';
        $args  = [ $project_id, $client->id ];

        if ( $category ) {
            $where .= ' AND d.category_id = %d';
            $args[] = $category;
        }

        $docs = $wpdb->get_results( $wpdb->prepare(
            "SELECT d.id, d.original_name, d.status, d.created_at, cat.name AS category_name
             FROM " . Schema::table( 'documents' ) . " d
             LEFT JOIN " . Schema::table( 'categories' ) . " cat ON cat.id = d.category_id
             WHERE {$where}
             ORDER BY d.created_at DESC",
            ...$args
        ) );

        // Customers can only see metadata, NOT download
        return new \WP_REST_Response( array_map( function ( $d ) {
            return [
                'id'            => (int) $d->id,
                'file_name'     => $d->original_name,
                'category'      => $d->category_name,
                'status'        => $d->status,
                'upload_date'   => $d->created_at,
            ];
        }, $docs ) );
    }

    public function portal_upload( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $client     = AuthMiddleware::get_client( $request );
        $project_id = (int) $request['project_id'];
        $cat_id     = (int) $request->get_param( 'category_id' );

        // Verify access
        $access = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . Schema::table( 'project_clients' ) . " WHERE project_id = %d AND client_id = %d",
            $project_id, $client->id
        ) );

        if ( ! $access ) {
            return new \WP_Error( 'no_access', 'Access denied.', [ 'status' => 403 ] );
        }

        // Verify category exists
        $category = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . Schema::table( 'categories' ) . " WHERE id = %d", $cat_id
        ) );
        if ( ! $category ) {
            return new \WP_Error( 'invalid_category', 'Invalid document category.', [ 'status' => 400 ] );
        }

        // Get project name for folder structure
        $project = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . Schema::table( 'projects' ) . " WHERE id = %d", $project_id
        ) );

        // Handle file upload
        $files = $request->get_file_params();
        if ( empty( $files['file'] ) ) {
            return new \WP_Error( 'no_file', 'No file provided.', [ 'status' => 400 ] );
        }

        $file = $files['file'];

        // Determine storage mode
        $storage_mode = Schema::get_setting( 'storage_mode', 'local' );

        $client_folder = StorageService::client_folder_name( $client->name, $client->email );

        if ( $storage_mode === 'onedrive' && OneDriveService::is_connected() ) {
            // Direct upload to OneDrive (no local storage)
            $onedrive_path = StorageService::get_onedrive_path(
                $project->name, $client_folder, $category->name, $file['name']
            );

            $result = OneDriveService::upload_file( $file['tmp_name'], $onedrive_path );
            if ( $result instanceof \WP_Error ) {
                return new \WP_Error( 'upload_failed', $result->get_error_message(), [ 'status' => 500 ] );
            }

            $wpdb->insert( Schema::table( 'documents' ), [
                'project_id'      => $project_id,
                'category_id'     => $cat_id,
                'client_id'       => $client->id,
                'original_name'   => sanitize_file_name( $file['name'] ),
                'stored_name'     => '',
                'file_path'       => '',
                'file_size'       => $file['size'],
                'mime_type'       => $file['type'],
                'status'          => 'received',
                'upload_ip'       => NotificationService::get_client_ip(),
                'onedrive_synced' => 1,
                'onedrive_path'   => $onedrive_path,
                'onedrive_id'     => $result['id'] ?? '',
            ] );

            $doc_id = $wpdb->insert_id;
        } else {
            // Local storage (with optional OneDrive sync)
            $stored = StorageService::store( $file, $project_id, $category->slug, $client_folder );
            if ( $stored instanceof \WP_Error ) {
                return new \WP_Error( 'upload_failed', $stored->get_error_message(), [ 'status' => 500 ] );
            }

            $wpdb->insert( Schema::table( 'documents' ), [
                'project_id'    => $project_id,
                'category_id'   => $cat_id,
                'client_id'     => $client->id,
                'original_name' => sanitize_file_name( $file['name'] ),
                'stored_name'   => $stored['stored_name'],
                'file_path'     => $stored['file_path'],
                'file_size'     => $stored['file_size'],
                'mime_type'     => $stored['mime_type'],
                'status'        => 'received',
                'upload_ip'     => NotificationService::get_client_ip(),
            ] );

            // Capture insert_id BEFORE sync_document(), which calls $wpdb->update() and resets insert_id
            $doc_id = $wpdb->insert_id;

            // Hybrid mode: sync to OneDrive in background
            if ( $storage_mode === 'hybrid' && OneDriveService::is_connected() ) {
                $doc_obj = $wpdb->get_row( $wpdb->prepare(
                    "SELECT * FROM " . Schema::table( 'documents' ) . " WHERE id = %d", $doc_id
                ) );
                if ( $doc_obj ) {
                    OneDriveService::sync_document( $doc_obj, $project->name, $client_folder, $category->name );
                }
            }
        }

        // Log activity
        NotificationService::log_activity( 'client', $client->id, 'file_uploaded', 'document', $doc_id, [
            'project' => $project->name,
            'category' => $category->name,
            'filename' => $file['name'],
        ] );

        // Send notification email
        NotificationService::on_upload( [
            'project_name'  => $project->name,
            'category_name' => $category->name,
            'original_name' => $file['name'],
            'upload_date'   => gmdate( 'Y-m-d H:i:s' ),
            'client_name'   => $client->name,
            'client_email'  => $client->email,
            'ip_address'    => NotificationService::get_client_ip(),
        ] );

        return new \WP_REST_Response( [
            'success' => true,
            'message' => 'Document uploaded successfully.',
            'document' => [
                'id'          => $doc_id,
                'file_name'   => sanitize_file_name( $file['name'] ),
                'category'    => $category->name,
                'status'      => 'received',
                'upload_date' => gmdate( 'Y-m-d H:i:s' ),
            ],
        ], 201 );
    }

    /* ─── Helpers ───────────────────────────────────────────── */

    private function format_document_admin( object $d ): array {
        return [
            'id'              => (int) $d->id,
            'project_id'      => (int) $d->project_id,
            'project_name'    => $d->project_name ?? '',
            'category_id'     => (int) $d->category_id,
            'category_name'   => $d->category_name ?? '',
            'client_id'       => (int) $d->client_id,
            'client_name'     => $d->client_name ?? '',
            'client_email'    => $d->client_email ?? '',
            'original_name'   => $d->original_name,
            'file_size'       => (int) $d->file_size,
            'file_size_human' => size_format( (int) $d->file_size ),
            'mime_type'       => $d->mime_type,
            'status'          => $d->status,
            'upload_ip'       => $d->upload_ip,
            'onedrive_synced' => (bool) $d->onedrive_synced,
            'created_at'      => $d->created_at,
            'updated_at'      => $d->updated_at,
        ];
    }
}
