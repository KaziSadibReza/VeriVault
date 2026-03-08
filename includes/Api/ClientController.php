<?php
namespace VeriVault\Api;

use VeriVault\Database\Schema;
use VeriVault\Middleware\AuthMiddleware;
use VeriVault\Services\OtpService;

if ( ! defined( 'ABSPATH' ) ) exit;

class ClientController {

    private string $ns = 'verivault/v1';

    public function register_routes(): void {

        register_rest_route( $this->ns, '/admin/clients', [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'list_clients' ],
                'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'create' ],
                'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
            ],
        ] );

        register_rest_route( $this->ns, '/admin/clients/(?P<id>\d+)', [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'get' ],
                'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
            ],
            [
                'methods'             => 'PUT',
                'callback'            => [ $this, 'update' ],
                'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [ $this, 'delete' ],
                'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
            ],
        ] );
    }

    public function list_clients( \WP_REST_Request $request ): \WP_REST_Response {
        global $wpdb;
        $table = Schema::table( 'clients' );
        $pc    = Schema::table( 'project_clients' );
        $docs  = Schema::table( 'documents' );

        $search = sanitize_text_field( $request->get_param( 'search' ) ?? '' );
        $page   = max( 1, (int) $request->get_param( 'page' ) );
        $limit  = min( 50, max( 1, (int) ( $request->get_param( 'per_page' ) ?? 20 ) ) );
        $offset = ( $page - 1 ) * $limit;

        $where = '1=1';
        $args  = [];

        if ( $search ) {
            $where .= ' AND (c.name LIKE %s OR c.email LIKE %s OR c.company LIKE %s)';
            $like   = '%' . $wpdb->esc_like( $search ) . '%';
            $args[] = $like;
            $args[] = $like;
            $args[] = $like;
        }

        $total = (int) $wpdb->get_var(
            $args
                ? $wpdb->prepare( "SELECT COUNT(*) FROM {$table} c WHERE {$where}", ...$args )
                : "SELECT COUNT(*) FROM {$table} c WHERE {$where}"
        );

        $query_args = array_merge( $args, [ $limit, $offset ] );
        $clients = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT c.*,
                    (SELECT COUNT(*) FROM {$pc} WHERE client_id = c.id) AS project_count,
                    (SELECT COUNT(*) FROM {$docs} WHERE client_id = c.id) AS document_count
                 FROM {$table} c
                 WHERE {$where}
                 ORDER BY c.created_at DESC
                 LIMIT %d OFFSET %d",
                ...$query_args
            )
        );

        return new \WP_REST_Response( [
            'items'    => array_map( [ $this, 'format' ], $clients ),
            'total'    => $total,
            'page'     => $page,
            'per_page' => $limit,
            'pages'       => (int) ceil( $total / $limit ),
            'total_pages' => (int) ceil( $total / $limit ),
        ] );
    }

    public function get( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $id = (int) $request['id'];

        $client = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . Schema::table( 'clients' ) . " WHERE id = %d", $id
        ) );

        if ( ! $client ) {
            return new \WP_Error( 'not_found', 'Client not found.', [ 'status' => 404 ] );
        }

        $data = $this->format( $client );

        // Get assigned projects with document counts per project
        $projects_table = Schema::table( 'projects' );
        $pc_table       = Schema::table( 'project_clients' );
        $docs_table     = Schema::table( 'documents' );

        $data['projects'] = $wpdb->get_results( $wpdb->prepare(
            "SELECT p.id, p.name, p.status, pc.assigned_at,
                    (SELECT COUNT(*) FROM {$docs_table} d WHERE d.project_id = p.id AND d.client_id = %d) AS doc_count
             FROM {$projects_table} p
             INNER JOIN {$pc_table} pc ON pc.project_id = p.id
             WHERE pc.client_id = %d
             ORDER BY p.name ASC",
            $id, $id
        ) );

        // Cast numeric fields
        foreach ( $data['projects'] as &$proj ) {
            $proj->id        = (int) $proj->id;
            $proj->doc_count = (int) $proj->doc_count;
        }

        // Get recent documents uploaded by this client
        $cats_table = Schema::table( 'categories' );
        $data['documents'] = array_map( function ( $doc ) {
            return [
                'id'             => (int) $doc->id,
                'project_id'     => (int) $doc->project_id,
                'project_name'   => $doc->project_name ?? '',
                'category_name'  => $doc->category_name ?? '',
                'original_name'  => $doc->original_name,
                'file_size'      => (int) $doc->file_size,
                'file_size_human'=> size_format( (int) $doc->file_size ),
                'status'         => $doc->status,
                'created_at'     => $doc->created_at,
            ];
        }, $wpdb->get_results( $wpdb->prepare(
            "SELECT d.*, p.name AS project_name, cat.name AS category_name
             FROM {$docs_table} d
             LEFT JOIN {$projects_table} p ON p.id = d.project_id
             LEFT JOIN {$cats_table} cat ON cat.id = d.category_id
             WHERE d.client_id = %d
             ORDER BY d.created_at DESC
             LIMIT 100",
            $id
        ) ) );

        return new \WP_REST_Response( $data );
    }

    public function create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;

        $email = sanitize_email( $request->get_param( 'email' ) ?? '' );
        $name  = sanitize_text_field( $request->get_param( 'name' ) ?? '' );

        if ( empty( $email ) || ! is_email( $email ) ) {
            return new \WP_Error( 'invalid_email', 'Valid email is required.', [ 'status' => 400 ] );
        }
        if ( empty( $name ) ) {
            return new \WP_Error( 'missing_name', 'Client name is required.', [ 'status' => 400 ] );
        }

        // Check uniqueness
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . Schema::table( 'clients' ) . " WHERE email = %s", $email
        ) );
        if ( $exists ) {
            return new \WP_Error( 'duplicate_email', 'A client with this email already exists.', [ 'status' => 409 ] );
        }

        $wpdb->insert( Schema::table( 'clients' ), [
            'email'   => $email,
            'name'    => $name,
            'company' => sanitize_text_field( $request->get_param( 'company' ) ?? '' ),
            'phone'   => sanitize_text_field( $request->get_param( 'phone' ) ?? '' ),
        ] );

        $id     = $wpdb->insert_id;

        // Generate a password setup token and send welcome email
        $setup_token   = bin2hex( random_bytes( 32 ) );
        $setup_expires = gmdate( 'Y-m-d H:i:s', time() + ( 72 * 3600 ) ); // 72 hours

        $wpdb->update( Schema::table( 'clients' ), [
            'password_setup_token'   => $setup_token,
            'password_setup_expires' => $setup_expires,
        ], [ 'id' => $id ] );

        // Send the password setup email
        $portal_url = site_url( '/portal/setup-password?token=' . $setup_token );
        OtpService::send_password_setup_email( $email, $name, $portal_url );

        $client = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . Schema::table( 'clients' ) . " WHERE id = %d", $id
        ) );

        return new \WP_REST_Response( [
            'success' => true,
            'client'  => $this->format( $client ),
        ], 201 );
    }

    public function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $id = (int) $request['id'];

        $data = [];

        $name = $request->get_param( 'name' );
        if ( $name !== null ) $data['name'] = sanitize_text_field( $name );

        $email = $request->get_param( 'email' );
        if ( $email !== null ) {
            $email = sanitize_email( $email );
            if ( ! is_email( $email ) ) {
                return new \WP_Error( 'invalid_email', 'Valid email required.', [ 'status' => 400 ] );
            }
            // Check uniqueness (exclude self)
            $exists = $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM " . Schema::table( 'clients' ) . " WHERE email = %s AND id != %d",
                $email, $id
            ) );
            if ( $exists ) {
                return new \WP_Error( 'duplicate_email', 'Email already in use.', [ 'status' => 409 ] );
            }
            $data['email'] = $email;
        }

        $company = $request->get_param( 'company' );
        if ( $company !== null ) $data['company'] = sanitize_text_field( $company );

        $phone = $request->get_param( 'phone' );
        if ( $phone !== null ) $data['phone'] = sanitize_text_field( $phone );

        $is_active = $request->get_param( 'is_active' );
        if ( $is_active !== null ) $data['is_active'] = (int) $is_active;

        if ( ! empty( $data ) ) {
            $wpdb->update( Schema::table( 'clients' ), $data, [ 'id' => $id ] );
        }

        $client = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM " . Schema::table( 'clients' ) . " WHERE id = %d", $id
        ) );

        return new \WP_REST_Response( [
            'success' => true,
            'client'  => $this->format( $client ),
        ] );
    }

    public function delete( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $id = (int) $request['id'];

        // Check for documents
        $doc_count = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM " . Schema::table( 'documents' ) . " WHERE client_id = %d", $id
        ) );

        if ( $doc_count > 0 ) {
            return new \WP_Error( 'has_documents', "Cannot delete — client has {$doc_count} document(s). Deactivate instead.", [ 'status' => 409 ] );
        }

        $wpdb->delete( Schema::table( 'project_clients' ), [ 'client_id' => $id ] );
        $wpdb->delete( Schema::table( 'auth_tokens' ), [ 'client_id' => $id ] );
        $wpdb->delete( Schema::table( 'otp_codes' ), [ 'client_id' => $id ] );
        $wpdb->delete( Schema::table( 'clients' ), [ 'id' => $id ] );

        return new \WP_REST_Response( [ 'success' => true ] );
    }

    private function format( object $c ): array {
        $avatar = ! empty( $c->avatar_url ) ? $c->avatar_url : self::gravatar_url( $c->email );
        return [
            'id'             => (int) $c->id,
            'email'          => $c->email,
            'name'           => $c->name,
            'company'        => $c->company,
            'phone'          => $c->phone ?? '',
            'avatar_url'     => $avatar,
            'is_active'      => (bool) $c->is_active,
            'project_count'  => (int) ( $c->project_count ?? 0 ),
            'document_count' => (int) ( $c->document_count ?? 0 ),
            'created_at'     => $c->created_at,
        ];
    }

    private static function gravatar_url( string $email, int $size = 200 ): string {
        $hash = md5( strtolower( trim( $email ) ) );
        return 'https://www.gravatar.com/avatar/' . $hash . '?s=' . $size . '&d=mp';
    }
}
