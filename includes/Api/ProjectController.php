<?php
namespace VeriVault\Api;

use VeriVault\Database\Schema;
use VeriVault\Middleware\AuthMiddleware;
use VeriVault\Services\StorageService;
use VeriVault\Services\NotificationService;

if ( ! defined( 'ABSPATH' ) ) exit;

class ProjectController {

    private string $ns = 'verivault/v1';

    public function register_routes(): void {

        // ── Admin: List / Create ──
        register_rest_route( $this->ns, '/admin/projects', [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'admin_list' ],
                'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'admin_create' ],
                'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
            ],
        ] );

        // ── Admin: Get / Update / Delete ──
        register_rest_route( $this->ns, '/admin/projects/(?P<id>\d+)', [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'admin_get' ],
                'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ $this, 'admin_update' ],
                'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [ $this, 'admin_delete' ],
                'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
            ],
        ] );

        // ── Admin: Assign / Remove client from project ──
        register_rest_route( $this->ns, '/admin/projects/(?P<id>\d+)/clients', [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'get_project_clients' ],
                'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'assign_client' ],
                'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
            ],
        ] );

        register_rest_route( $this->ns, '/admin/projects/(?P<id>\d+)/clients/(?P<client_id>\d+)', [
            'methods'             => 'DELETE',
            'callback'            => [ $this, 'remove_client' ],
            'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
        ] );

        // ── Portal: Client's projects ──
        register_rest_route( $this->ns, '/portal/projects', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'portal_list' ],
            'permission_callback' => [ AuthMiddleware::class, 'portal_permission' ],
        ] );

        register_rest_route( $this->ns, '/portal/projects/(?P<id>\d+)', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'portal_get' ],
            'permission_callback' => [ AuthMiddleware::class, 'portal_permission' ],
        ] );

        // ── Portal: Browse all active projects ──
        register_rest_route( $this->ns, '/portal/browse-projects', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'portal_browse' ],
            'permission_callback' => [ AuthMiddleware::class, 'portal_permission' ],
        ] );

        // ── Portal: Request to join a project ──
        register_rest_route( $this->ns, '/portal/projects/(?P<id>\d+)/join', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'portal_join_request' ],
            'permission_callback' => [ AuthMiddleware::class, 'portal_permission' ],
        ] );

        // ── Portal: General join request (no specific project) ──
        register_rest_route( $this->ns, '/portal/join-request', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'portal_general_join_request' ],
            'permission_callback' => [ AuthMiddleware::class, 'portal_permission' ],
        ] );

        // ── Admin: Join requests ──
        register_rest_route( $this->ns, '/admin/join-requests', [
            'methods'             => 'GET',
            'callback'            => [ $this, 'admin_list_join_requests' ],
            'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
        ] );

        register_rest_route( $this->ns, '/admin/join-requests/(?P<id>\d+)/approve', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'admin_approve_join' ],
            'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
        ] );

        register_rest_route( $this->ns, '/admin/join-requests/(?P<id>\d+)/reject', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'admin_reject_join' ],
            'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
        ] );

        register_rest_route( $this->ns, '/admin/join-requests/(?P<id>\d+)', [
            'methods'             => 'DELETE',
            'callback'            => [ $this, 'admin_delete_join' ],
            'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
        ] );
    }

    /* ─── Admin Handlers ────────────────────────────────────── */

    public function admin_list( \WP_REST_Request $request ): \WP_REST_Response {
        global $wpdb;
        $table = Schema::table( 'projects' );
        $pc    = Schema::table( 'project_clients' );
        $docs  = Schema::table( 'documents' );

        $search = sanitize_text_field( $request->get_param( 'search' ) ?? '' );
        $status = sanitize_text_field( $request->get_param( 'status' ) ?? '' );
        $page   = max( 1, (int) $request->get_param( 'page' ) );
        $limit  = min( 50, max( 1, (int) ( $request->get_param( 'per_page' ) ?? 20 ) ) );
        $offset = ( $page - 1 ) * $limit;

        $where = '1=1';
        $args  = [];

        if ( $search ) {
            $where .= ' AND p.name LIKE %s';
            $args[] = '%' . $wpdb->esc_like( $search ) . '%';
        }
        if ( $status && in_array( $status, [ 'active', 'archived', 'completed' ], true ) ) {
            $where .= ' AND p.status = %s';
            $args[] = $status;
        }

        $total = (int) $wpdb->get_var(
            $args
                ? $wpdb->prepare( "SELECT COUNT(*) FROM {$table} p WHERE {$where}", ...$args )
                : "SELECT COUNT(*) FROM {$table} p WHERE {$where}"
        );

        $query_args   = array_merge( $args, [ $limit, $offset ] );
        $projects = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.*,
                    (SELECT COUNT(*) FROM {$pc} WHERE project_id = p.id) AS client_count,
                    (SELECT COUNT(*) FROM {$docs} WHERE project_id = p.id) AS document_count
                 FROM {$table} p
                 WHERE {$where}
                 ORDER BY p.created_at DESC
                 LIMIT %d OFFSET %d",
                ...$query_args
            )
        );

        return new \WP_REST_Response( [
            'items'    => array_map( [ $this, 'format_project' ], $projects ),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $limit,
            'pages'       => (int) ceil( $total / $limit ),
            'total_pages' => (int) ceil( $total / $limit ),
        ] );
    }

    public function admin_create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;

        $name = sanitize_text_field( $request->get_param( 'name' ) ?? '' );
        if ( empty( $name ) ) {
            return new \WP_Error( 'missing_name', 'Project name is required.', [ 'status' => 400 ] );
        }

        $wpdb->insert( Schema::table( 'projects' ), [
            'name'        => $name,
            'description' => sanitize_textarea_field( $request->get_param( 'description' ) ?? '' ),
            'status'      => 'active',
            'created_by'  => get_current_user_id(),
        ] );

        $id      = $wpdb->insert_id;
        $project = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . Schema::table( 'projects' ) . " WHERE id = %d", $id
        ) );

        // Assign clients if provided
        $client_ids = $request->get_param( 'client_ids' );
        if ( is_array( $client_ids ) ) {
            $pc = Schema::table( 'project_clients' );
            foreach ( $client_ids as $cid ) {
                $wpdb->insert( $pc, [ 'project_id' => $id, 'client_id' => (int) $cid ] );
            }
        }

        // Assign categories if provided
        $category_ids = $request->get_param( 'category_ids' );
        if ( is_array( $category_ids ) ) {
            $pcat = Schema::table( 'project_categories' );
            foreach ( $category_ids as $cat_id ) {
                $wpdb->insert( $pcat, [ 'project_id' => $id, 'category_id' => (int) $cat_id ] );
            }
        }

        return new \WP_REST_Response( [
            'success' => true,
            'project' => $this->format_project( $project ),
        ], 201 );
    }

    public function admin_get( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        $project = $this->get_project( (int) $request['id'] );
        if ( ! $project ) {
            return new \WP_Error( 'not_found', 'Project not found.', [ 'status' => 404 ] );
        }

        return new \WP_REST_Response( $this->format_project_detail( $project ) );
    }

    public function admin_update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $id = (int) $request['id'];

        $project = $this->get_project( $id );
        if ( ! $project ) {
            return new \WP_Error( 'not_found', 'Project not found.', [ 'status' => 404 ] );
        }

        $data = [];
        $name = $request->get_param( 'name' );
        if ( $name !== null ) $data['name'] = sanitize_text_field( $name );

        $desc = $request->get_param( 'description' );
        if ( $desc !== null ) $data['description'] = sanitize_textarea_field( $desc );

        $status = $request->get_param( 'status' );
        if ( $status && in_array( $status, [ 'active', 'archived', 'completed' ], true ) ) {
            $data['status'] = $status;
        }

        if ( ! empty( $data ) ) {
            $wpdb->update( Schema::table( 'projects' ), $data, [ 'id' => $id ] );
        }

        // Update assigned categories if provided
        $category_ids = $request->get_param( 'category_ids' );
        if ( is_array( $category_ids ) ) {
            $pcat = Schema::table( 'project_categories' );
            $wpdb->delete( $pcat, [ 'project_id' => $id ] );
            foreach ( $category_ids as $cat_id ) {
                $wpdb->insert( $pcat, [ 'project_id' => $id, 'category_id' => (int) $cat_id ] );
            }
        }

        $project = $this->get_project( $id );
        return new \WP_REST_Response( [
            'success' => true,
            'project' => $this->format_project( $project ),
        ] );
    }

    public function admin_delete( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $id = (int) $request['id'];

        $project = $this->get_project( $id );
        if ( ! $project ) {
            return new \WP_Error( 'not_found', 'Project not found.', [ 'status' => 404 ] );
        }

        // Delete physical files for all documents in this project
        $documents = $wpdb->get_results( $wpdb->prepare(
            "SELECT file_path FROM " . Schema::table( 'documents' ) . " WHERE project_id = %d AND file_path != ''",
            $id
        ) );
        foreach ( $documents as $doc ) {
            StorageService::delete( $doc->file_path );
        }

        // Delete assignments, documents, then project
        $wpdb->delete( Schema::table( 'project_clients' ), [ 'project_id' => $id ] );
        $wpdb->delete( Schema::table( 'documents' ), [ 'project_id' => $id ] );
        $wpdb->delete( Schema::table( 'projects' ), [ 'id' => $id ] );

        return new \WP_REST_Response( [ 'success' => true ] );
    }

    /* ─── Client Assignment ─────────────────────────────────── */

    public function get_project_clients( \WP_REST_Request $request ): \WP_REST_Response {
        global $wpdb;
        $id = (int) $request['id'];

        $clients = $wpdb->get_results( $wpdb->prepare(
            "SELECT c.*, pc.assigned_at
             FROM " . Schema::table( 'clients' ) . " c
             INNER JOIN " . Schema::table( 'project_clients' ) . " pc ON pc.client_id = c.id
             WHERE pc.project_id = %d
             ORDER BY c.name ASC",
            $id
        ) );

        return new \WP_REST_Response( array_map( function ( $c ) {
            return [
                'id'          => (int) $c->id,
                'name'        => $c->name,
                'email'       => $c->email,
                'company'     => $c->company,
                'assigned_at' => $c->assigned_at,
            ];
        }, $clients ) );
    }

    public function assign_client( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $project_id = (int) $request['id'];
        $client_id  = (int) $request->get_param( 'client_id' );

        if ( ! $client_id ) {
            return new \WP_Error( 'missing_client', 'Client ID is required.', [ 'status' => 400 ] );
        }

        // Check for existing assignment
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . Schema::table( 'project_clients' ) . " WHERE project_id = %d AND client_id = %d",
            $project_id, $client_id
        ) );

        if ( $exists ) {
            return new \WP_Error( 'already_assigned', 'Client is already assigned to this project.', [ 'status' => 409 ] );
        }

        $wpdb->insert( Schema::table( 'project_clients' ), [
            'project_id' => $project_id,
            'client_id'  => $client_id,
        ] );

        return new \WP_REST_Response( [ 'success' => true ], 201 );
    }

    public function remove_client( \WP_REST_Request $request ): \WP_REST_Response {
        global $wpdb;
        $wpdb->delete( Schema::table( 'project_clients' ), [
            'project_id' => (int) $request['id'],
            'client_id'  => (int) $request['client_id'],
        ] );

        return new \WP_REST_Response( [ 'success' => true ] );
    }

    /* ─── Portal Handlers ───────────────────────────────────── */

    public function portal_list( \WP_REST_Request $request ): \WP_REST_Response {
        global $wpdb;
        $client = AuthMiddleware::get_client( $request );

        $projects = $wpdb->get_results( $wpdb->prepare(
            "SELECT p.*,
                (SELECT COUNT(*) FROM " . Schema::table( 'documents' ) . " WHERE project_id = p.id AND client_id = %d) AS my_documents
             FROM " . Schema::table( 'projects' ) . " p
             INNER JOIN " . Schema::table( 'project_clients' ) . " pc ON pc.project_id = p.id
             WHERE pc.client_id = %d AND p.status = 'active'
             ORDER BY p.name ASC",
            $client->id, $client->id
        ) );

        return new \WP_REST_Response( array_map( function ( $p ) {
            return [
                'id'           => (int) $p->id,
                'name'         => $p->name,
                'description'  => $p->description,
                'my_documents' => (int) $p->my_documents,
                'created_at'   => $p->created_at,
            ];
        }, $projects ) );
    }

    public function portal_get( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $client     = AuthMiddleware::get_client( $request );
        $project_id = (int) $request['id'];

        // Ensure client has access
        $assigned = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . Schema::table( 'project_clients' ) .
            " WHERE project_id = %d AND client_id = %d",
            $project_id, $client->id
        ) );

        if ( ! $assigned ) {
            return new \WP_Error( 'no_access', 'You do not have access to this project.', [ 'status' => 403 ] );
        }

        $project = $this->get_project( $project_id );
        if ( ! $project ) {
            return new \WP_Error( 'not_found', 'Project not found.', [ 'status' => 404 ] );
        }

        // Get assigned category IDs for this project
        $assigned_cat_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT category_id FROM " . Schema::table( 'project_categories' ) . " WHERE project_id = %d",
            $project_id
        ) );

        // Get categories with document counts for this client (only assigned, or all if none assigned)
        if ( ! empty( $assigned_cat_ids ) ) {
            $placeholders = implode( ',', array_fill( 0, count( $assigned_cat_ids ), '%d' ) );
            $categories = $wpdb->get_results( $wpdb->prepare(
                "SELECT cat.*,
                    (SELECT COUNT(*) FROM " . Schema::table( 'documents' ) . "
                     WHERE project_id = %d AND category_id = cat.id AND client_id = %d) AS doc_count
                 FROM " . Schema::table( 'categories' ) . " cat
                 WHERE cat.id IN ({$placeholders})
                 ORDER BY cat.sort_order ASC",
                $project_id, $client->id, ...$assigned_cat_ids
            ) );
        } else {
            $categories = $wpdb->get_results( $wpdb->prepare(
                "SELECT cat.*,
                    (SELECT COUNT(*) FROM " . Schema::table( 'documents' ) . "
                     WHERE project_id = %d AND category_id = cat.id AND client_id = %d) AS doc_count
                 FROM " . Schema::table( 'categories' ) . " cat
                 ORDER BY cat.sort_order ASC",
                $project_id, $client->id
            ) );
        }

        return new \WP_REST_Response( [
            'id'          => (int) $project->id,
            'name'        => $project->name,
            'description' => $project->description,
            'categories'  => array_map( function ( $c ) {
                return [
                    'id'        => (int) $c->id,
                    'name'      => $c->name,
                    'slug'      => $c->slug,
                    'doc_count' => (int) $c->doc_count,
                ];
            }, $categories ),
        ] );
    }

    /* ─── Portal: Browse All Projects ───────────────────────── */

    public function portal_browse( \WP_REST_Request $request ): \WP_REST_Response {
        global $wpdb;
        $client = AuthMiddleware::get_client( $request );
        $search = sanitize_text_field( $request->get_param( 'search' ) ?? '' );

        $pc = Schema::table( 'project_clients' );
        $jr = Schema::table( 'join_requests' );

        $where = "p.status = 'active'";
        $args  = [ $client->id, $client->id ];

        if ( $search ) {
            $where .= ' AND p.name LIKE %s';
            $args[] = '%' . $wpdb->esc_like( $search ) . '%';
        }

        $projects = $wpdb->get_results( $wpdb->prepare(
            "SELECT p.*,
                EXISTS(SELECT 1 FROM {$pc} WHERE project_id = p.id AND client_id = %d) AS is_member,
                (SELECT status FROM {$jr} WHERE project_id = p.id AND client_id = %d ORDER BY created_at DESC LIMIT 1) AS request_status
             FROM " . Schema::table( 'projects' ) . " p
             WHERE {$where}
             ORDER BY p.name ASC",
            ...$args
        ) );

        return new \WP_REST_Response( array_map( function ( $p ) {
            return [
                'id'             => (int) $p->id,
                'name'           => $p->name,
                'description'    => $p->description,
                'is_member'      => (bool) $p->is_member,
                'request_status' => $p->request_status, // null, 'pending', 'approved', 'rejected'
            ];
        }, $projects ) );
    }

    /* ─── Portal: Request to Join Project ────────────────────── */

    public function portal_join_request( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $client     = AuthMiddleware::get_client( $request );
        $project_id = (int) $request['id'];

        // Check project exists and is active
        $project = $this->get_project( $project_id );
        if ( ! $project || $project->status !== 'active' ) {
            return new \WP_Error( 'not_found', 'Project not found.', [ 'status' => 404 ] );
        }

        // Already a member?
        $is_member = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . Schema::table( 'project_clients' ) . " WHERE project_id = %d AND client_id = %d",
            $project_id, $client->id
        ) );
        if ( $is_member ) {
            return new \WP_Error( 'already_member', 'You are already a member of this project.', [ 'status' => 409 ] );
        }

        // Already have a pending request?
        $pending = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . Schema::table( 'join_requests' ) . " WHERE project_id = %d AND client_id = %d AND status = 'pending'",
            $project_id, $client->id
        ) );
        if ( $pending ) {
            return new \WP_Error( 'already_requested', 'You already have a pending request for this project.', [ 'status' => 409 ] );
        }

        $message = sanitize_textarea_field( $request->get_param( 'message' ) ?? '' );

        $wpdb->insert( Schema::table( 'join_requests' ), [
            'project_id' => $project_id,
            'client_id'  => (int) $client->id,
            'message'    => $message ?: null,
            'status'     => 'pending',
        ] );

        // Notify admin about the new join request
        NotificationService::on_join_request( [
            'client_name'  => $client->name,
            'client_email' => $client->email,
            'project_name' => $project->name,
            'message'      => $message,
        ] );

        return new \WP_REST_Response( [ 'success' => true, 'message' => 'Join request sent.' ], 201 );
    }

    /* ─── Portal: General Join Request (no project) ────────── */

    public function portal_general_join_request( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $client = AuthMiddleware::get_client( $request );

        // Already have a pending general request?
        $pending = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . Schema::table( 'join_requests' ) . " WHERE project_id = 0 AND client_id = %d AND status = 'pending'",
            $client->id
        ) );
        if ( $pending ) {
            return new \WP_Error( 'already_requested', 'You already have a pending request. Please wait for admin review.', [ 'status' => 409 ] );
        }

        $message = sanitize_textarea_field( $request->get_param( 'message' ) ?? '' );

        $wpdb->insert( Schema::table( 'join_requests' ), [
            'project_id' => 0,
            'client_id'  => (int) $client->id,
            'message'    => $message ?: null,
            'status'     => 'pending',
        ] );

        // Notify admin
        NotificationService::on_join_request( [
            'client_name'  => $client->name,
            'client_email' => $client->email,
            'project_name' => null,
            'message'      => $message,
        ] );

        return new \WP_REST_Response( [ 'success' => true, 'message' => 'Join request sent.' ], 201 );
    }

    /* ─── Admin: List Join Requests ──────────────────────────── */

    public function admin_list_join_requests( \WP_REST_Request $request ): \WP_REST_Response {
        global $wpdb;
        $jr = Schema::table( 'join_requests' );
        $status = sanitize_text_field( $request->get_param( 'status' ) ?? 'pending' );

        $where = '1=1';
        $args  = [];
        if ( in_array( $status, [ 'pending', 'approved', 'rejected' ], true ) ) {
            $where .= ' AND jr.status = %s';
            $args[] = $status;
        }

        $query = "SELECT jr.*, c.name AS client_name, c.email AS client_email, c.company AS client_company,
                         COALESCE(p.name, '') AS project_name
                  FROM {$jr} jr
                  INNER JOIN " . Schema::table( 'clients' ) . " c ON c.id = jr.client_id
                  LEFT JOIN " . Schema::table( 'projects' ) . " p ON p.id = jr.project_id
                  WHERE {$where}
                  ORDER BY jr.created_at DESC";

        $rows = $args
            ? $wpdb->get_results( $wpdb->prepare( $query, ...$args ) )
            : $wpdb->get_results( $query );

        return new \WP_REST_Response( array_map( function ( $r ) {
            return [
                'id'             => (int) $r->id,
                'project_id'     => (int) $r->project_id,
                'project_name'   => $r->project_name,
                'client_id'      => (int) $r->client_id,
                'client_name'    => $r->client_name,
                'client_email'   => $r->client_email,
                'client_company' => $r->client_company,
                'message'        => $r->message,
                'status'         => $r->status,
                'created_at'     => $r->created_at,
                'reviewed_at'    => $r->reviewed_at,
            ];
        }, $rows ) );
    }

    /* ─── Admin: Approve Join Request ────────────────────────── */

    public function admin_approve_join( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $jr_table = Schema::table( 'join_requests' );
        $id = (int) $request['id'];

        $jr = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$jr_table} WHERE id = %d", $id ) );
        if ( ! $jr ) {
            return new \WP_Error( 'not_found', 'Request not found.', [ 'status' => 404 ] );
        }
        if ( $jr->status !== 'pending' ) {
            return new \WP_Error( 'already_processed', 'This request has already been processed.', [ 'status' => 409 ] );
        }

        // Determine project: from request body (general request) or from the original join request
        $assign_project_id = (int) $request->get_param( 'project_id' );
        if ( ! $assign_project_id ) {
            $assign_project_id = (int) $jr->project_id;
        }

        if ( ! $assign_project_id ) {
            return new \WP_Error( 'missing_project', 'Please select a project to assign.', [ 'status' => 400 ] );
        }

        // Verify project exists
        $project = $this->get_project( $assign_project_id );
        if ( ! $project ) {
            return new \WP_Error( 'invalid_project', 'Selected project does not exist.', [ 'status' => 400 ] );
        }

        // Check not already assigned
        $already = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . Schema::table( 'project_clients' ) . " WHERE project_id = %d AND client_id = %d",
            $assign_project_id, $jr->client_id
        ) );

        if ( $already ) {
            return new \WP_Error( 'already_assigned', 'This client is already assigned to the selected project. Please choose a different project.', [ 'status' => 409 ] );
        }

        $wpdb->insert( Schema::table( 'project_clients' ), [
            'project_id' => $assign_project_id,
            'client_id'  => (int) $jr->client_id,
        ] );

        // Update request status and assigned project
        $wpdb->update( $jr_table, [
            'status'      => 'approved',
            'project_id'  => $assign_project_id,
            'reviewed_at' => gmdate( 'Y-m-d H:i:s' ),
        ], [ 'id' => $id ] );

        return new \WP_REST_Response( [ 'success' => true, 'message' => 'Request approved. Client has been assigned to the project.' ] );
    }

    /* ─── Admin: Reject Join Request ─────────────────────────── */

    public function admin_reject_join( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $jr_table = Schema::table( 'join_requests' );
        $id = (int) $request['id'];

        $jr = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$jr_table} WHERE id = %d", $id ) );
        if ( ! $jr ) {
            return new \WP_Error( 'not_found', 'Request not found.', [ 'status' => 404 ] );
        }
        if ( $jr->status !== 'pending' ) {
            return new \WP_Error( 'already_processed', 'This request has already been processed.', [ 'status' => 409 ] );
        }

        $wpdb->update( $jr_table, [
            'status'      => 'rejected',
            'reviewed_at' => gmdate( 'Y-m-d H:i:s' ),
        ], [ 'id' => $id ] );

        return new \WP_REST_Response( [ 'success' => true, 'message' => 'Request rejected.' ] );
    }

    public function admin_delete_join( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $jr_table = Schema::table( 'join_requests' );
        $id = (int) $request['id'];

        $jr = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$jr_table} WHERE id = %d", $id ) );
        if ( ! $jr ) {
            return new \WP_Error( 'not_found', 'Request not found.', [ 'status' => 404 ] );
        }

        $wpdb->delete( $jr_table, [ 'id' => $id ], [ '%d' ] );

        return new \WP_REST_Response( [ 'success' => true, 'message' => 'Join request deleted.' ] );
    }

    /* ─── Helpers ───────────────────────────────────────────── */

    private function get_project( int $id ): ?object {
        global $wpdb;
        return $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . Schema::table( 'projects' ) . " WHERE id = %d", $id
        ) );
    }

    private function format_project( object $p ): array {
        return [
            'id'             => (int) $p->id,
            'name'           => $p->name,
            'description'    => $p->description ?? '',
            'status'         => $p->status,
            'client_count'   => (int) ( $p->client_count ?? 0 ),
            'document_count' => (int) ( $p->document_count ?? 0 ),
            'created_at'     => $p->created_at,
            'updated_at'     => $p->updated_at,
        ];
    }

    private function format_project_detail( object $p ): array {
        global $wpdb;
        $data = $this->format_project( $p );

        // Get assigned clients
        $data['clients'] = $wpdb->get_results( $wpdb->prepare(
            "SELECT c.id, c.name, c.email, c.company, pc.assigned_at
             FROM " . Schema::table( 'clients' ) . " c
             INNER JOIN " . Schema::table( 'project_clients' ) . " pc ON pc.client_id = c.id
             WHERE pc.project_id = %d",
            $p->id
        ) );

        // Get assigned category IDs for this project
        $assigned_cat_ids = $wpdb->get_col( $wpdb->prepare(
            "SELECT category_id FROM " . Schema::table( 'project_categories' ) . " WHERE project_id = %d",
            $p->id
        ) );

        // Get document counts per category (only assigned categories, or all if none assigned)
        if ( ! empty( $assigned_cat_ids ) ) {
            $placeholders = implode( ',', array_fill( 0, count( $assigned_cat_ids ), '%d' ) );
            $data['category_stats'] = $wpdb->get_results( $wpdb->prepare(
                "SELECT cat.id, cat.name, cat.slug,
                        COUNT(d.id) AS doc_count
                 FROM " . Schema::table( 'categories' ) . " cat
                 LEFT JOIN " . Schema::table( 'documents' ) . " d ON d.category_id = cat.id AND d.project_id = %d
                 WHERE cat.id IN ({$placeholders})
                 GROUP BY cat.id
                 ORDER BY cat.sort_order ASC",
                $p->id, ...$assigned_cat_ids
            ) );
        } else {
            $data['category_stats'] = $wpdb->get_results( $wpdb->prepare(
                "SELECT cat.id, cat.name, cat.slug,
                        COUNT(d.id) AS doc_count
                 FROM " . Schema::table( 'categories' ) . " cat
                 LEFT JOIN " . Schema::table( 'documents' ) . " d ON d.category_id = cat.id AND d.project_id = %d
                 GROUP BY cat.id
                 ORDER BY cat.sort_order ASC",
                $p->id
            ) );
        }

        // Include assigned category IDs
        $data['category_ids'] = array_map( 'intval', $assigned_cat_ids );

        return $data;
    }
}
