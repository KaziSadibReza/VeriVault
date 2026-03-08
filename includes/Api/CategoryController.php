<?php
namespace VeriVault\Api;

use VeriVault\Database\Schema;
use VeriVault\Middleware\AuthMiddleware;

if ( ! defined( 'ABSPATH' ) ) exit;

class CategoryController {

    private string $ns = 'verivault/v1';

    public function register_routes(): void {

        register_rest_route( $this->ns, '/admin/categories', [
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'list_categories' ],
                'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
            ],
            [
                'methods'             => 'POST',
                'callback'            => [ $this, 'create' ],
                'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
            ],
        ] );

        register_rest_route( $this->ns, '/admin/categories/(?P<id>\d+)', [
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

        register_rest_route( $this->ns, '/admin/categories/reorder', [
            'methods'             => 'POST',
            'callback'            => [ $this, 'reorder' ],
            'permission_callback' => [ AuthMiddleware::class, 'admin_permission' ],
        ] );
    }

    public function list_categories(): \WP_REST_Response {
        global $wpdb;
        $table = Schema::table( 'categories' );
        $docs  = Schema::table( 'documents' );

        $cats = $wpdb->get_results(
            "SELECT c.*, (SELECT COUNT(*) FROM {$docs} WHERE category_id = c.id) AS doc_count
             FROM {$table} c ORDER BY c.sort_order ASC"
        );

        return new \WP_REST_Response( array_map( function ( $c ) {
            return [
                'id'         => (int) $c->id,
                'name'       => $c->name,
                'slug'       => $c->slug,
                'sort_order' => (int) $c->sort_order,
                'is_default' => (bool) $c->is_default,
                'doc_count'  => (int) $c->doc_count,
            ];
        }, $cats ) );
    }

    public function create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $name = sanitize_text_field( $request->get_param( 'name' ) ?? '' );

        if ( empty( $name ) ) {
            return new \WP_Error( 'missing_name', 'Category name is required.', [ 'status' => 400 ] );
        }

        $slug = sanitize_title( $name );

        // Ensure unique slug
        $existing = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . Schema::table( 'categories' ) . " WHERE slug = %s", $slug
        ) );
        if ( $existing ) {
            $slug .= '-' . time();
        }

        $max_order = (int) $wpdb->get_var( "SELECT MAX(sort_order) FROM " . Schema::table( 'categories' ) );

        $wpdb->insert( Schema::table( 'categories' ), [
            'name'       => $name,
            'slug'       => $slug,
            'sort_order' => $max_order + 1,
            'is_default' => 0,
        ] );

        return new \WP_REST_Response( [
            'success' => true,
            'id'      => $wpdb->insert_id,
        ], 201 );
    }

    public function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $id   = (int) $request['id'];
        $name = sanitize_text_field( $request->get_param( 'name' ) ?? '' );

        if ( empty( $name ) ) {
            return new \WP_Error( 'missing_name', 'Category name is required.', [ 'status' => 400 ] );
        }

        $slug = sanitize_title( $name );

        // Ensure unique slug (exclude self)
        $existing = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM " . Schema::table( 'categories' ) . " WHERE slug = %s AND id != %d", $slug, $id
        ) );
        if ( $existing ) {
            $slug .= '-' . time();
        }

        $wpdb->update( Schema::table( 'categories' ), [
            'name' => $name,
            'slug' => $slug,
        ], [ 'id' => $id ] );

        return new \WP_REST_Response( [ 'success' => true ] );
    }

    public function delete( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $id = (int) $request['id'];

        // Check if category has documents
        $doc_count = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM " . Schema::table( 'documents' ) . " WHERE category_id = %d", $id
        ) );

        if ( $doc_count > 0 ) {
            return new \WP_Error( 'has_documents', "Cannot delete category — it has {$doc_count} document(s).", [ 'status' => 409 ] );
        }

        $wpdb->delete( Schema::table( 'categories' ), [ 'id' => $id ] );

        return new \WP_REST_Response( [ 'success' => true ] );
    }

    public function reorder( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
        global $wpdb;
        $order = $request->get_param( 'order' ); // array of { id, sort_order }

        if ( ! is_array( $order ) ) {
            return new \WP_Error( 'invalid_data', 'Order array is required.', [ 'status' => 400 ] );
        }

        foreach ( $order as $item ) {
            if ( isset( $item['id'], $item['sort_order'] ) ) {
                $wpdb->update(
                    Schema::table( 'categories' ),
                    [ 'sort_order' => (int) $item['sort_order'] ],
                    [ 'id' => (int) $item['id'] ]
                );
            }
        }

        return new \WP_REST_Response( [ 'success' => true ] );
    }
}
