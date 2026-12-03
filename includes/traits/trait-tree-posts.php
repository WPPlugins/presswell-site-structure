<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Quick edit, inline creation, and trash AJAX endpoints for tree rows.
 */
trait PWSS_Tree_Posts_Trait {

  /**
   * Lazily constructed post actions service.
   *
   * @var PWSS_Post_Actions_Service|null
   */
  protected $post_actions_service = null;

  /**
   * Lazily constructed clone service.
   *
   * @var PWSS_Clone_Service|null
   */
  protected $clone_service = null;

  /**
   * Register post action hooks.
   */
  protected function construct_tree_posts_trait() {
    if ( ! is_admin() ) {
      return;
    }

    add_action( 'wp_ajax_' . PWSS::AJAX_POST_GET, [ $this, 'ajax_post_get' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_POST_SAVE, [ $this, 'ajax_post_save' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_POST_CREATE, [ $this, 'ajax_post_create' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_POST_TRASH, [ $this, 'ajax_post_trash' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_POST_RESTORE, [ $this, 'ajax_post_restore' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_POST_BULK_EDIT, [ $this, 'ajax_post_bulk_edit' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_POST_BULK_TRASH, [ $this, 'ajax_post_bulk_trash' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_POST_CLONE, [ $this, 'ajax_post_clone' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_POST_TREE_HIDE, [ $this, 'ajax_post_tree_hide' ] );
  }

  /**
   * Return the clone service.
   *
   * @return PWSS_Clone_Service
   */
  protected function get_clone_service() {
    if ( null === $this->clone_service ) {
      $this->clone_service = new PWSS_Clone_Service( $this, $this->get_tree_query_service(), $this->get_order_service() );
    }

    return $this->clone_service;
  }

  /**
   * Post IDs from a payload's `ids` list.
   *
   * @param array $payload Decoded payload.
   *
   * @return int[]
   */
  protected function get_payload_ids( array $payload ) {
    $ids = isset( $payload['ids'] ) && is_array( $payload['ids'] ) ? array_filter( $payload['ids'], 'is_scalar' ) : [];

    return array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
  }

  /**
   * Return the post actions service.
   *
   * @return PWSS_Post_Actions_Service
   */
  protected function get_post_actions_service() {
    if ( null === $this->post_actions_service ) {
      $this->post_actions_service = new PWSS_Post_Actions_Service( $this, $this->get_tree_query_service(), $this->get_order_service() );
    }

    return $this->post_actions_service;
  }

  /**
   * Send a service error as JSON with its HTTP status.
   *
   * @param WP_Error $error Error.
   */
  protected function send_tree_error( WP_Error $error ) {
    $data = $error->get_error_data();

    wp_send_json_error( [
      'code' => $error->get_error_code(),
      'message' => $error->get_error_message(),
    ], isset( $data['status'] ) ? (int) $data['status'] : 400 );
  }

  /**
   * Read a post ID from the request and confirm it belongs to the tree's post type.
   *
   * @param string $post_type Post type of the tree.
   * @param array  $payload   Decoded payload; falls back to the `id` request field.
   *
   * @return int
   */
  protected function get_tree_post_id( $post_type, array $payload = [] ) {
    $raw = isset( $payload['id'] ) ? $payload['id'] : $this->get_request_field( 'id', 0 );
    $post_id = is_scalar( $raw ) ? absint( $raw ) : 0;

    if ( $post_id < 1 || get_post_type( $post_id ) !== $post_type ) {
      wp_send_json_error( [ 'code' => 'pwss_invalid_item', 'message' => __( 'That item no longer exists.', 'presswell-site-structure' ) ], 422 );
    }

    return $post_id;
  }

  /**
   * Skeleton rows and display details for posts, for the client to merge in.
   *
   * @param string $post_type Post type name.
   * @param int[]  $ids       Post IDs.
   *
   * @return array{nodes: array, details: array}
   */
  protected function get_tree_rows_payload( $post_type, array $ids ) {
    $nodes = $this->get_tree_query_service()->load_nodes( $post_type, false );
    $subset = array_intersect_key( $nodes, array_flip( $ids ) );

    return [
      'nodes' => $this->get_tree_query_service()->to_skeleton( $subset )['rows'],
      'details' => $this->get_tree_query_service()->load_rows( $post_type, $ids ),
    ];
  }

  /**
   * Return quick edit fields for one post.
   */
  public function ajax_post_get() {
    $post_type = $this->verify_tree_request( false, PWSS::NONCE_POST );
    $form = $this->get_post_actions_service()->get_edit_form( $this->get_tree_post_id( $post_type ) );

    if ( is_wp_error( $form ) ) {
      $this->send_tree_error( $form );
    }

    wp_send_json_success( $form );
  }

  /**
   * Save quick edit fields for one post.
   */
  public function ajax_post_save() {
    $post_type = $this->verify_tree_request( true, PWSS::NONCE_POST );
    $payload = $this->get_tree_payload();
    $post_id = $this->get_tree_post_id( $post_type, $payload );
    $fields = isset( $payload['fields'] ) && is_array( $payload['fields'] ) ? $payload['fields'] : [];

    $result = $this->get_post_actions_service()->save_edit_form( $post_id, $fields );

    if ( is_wp_error( $result ) ) {
      $this->send_tree_error( $result );
    }

    wp_send_json_success( $this->get_tree_rows_payload( $post_type, [ $post_id ] ) );
  }

  /**
   * Create posts as children of, before, or after a row, or at the top level.
   */
  public function ajax_post_create() {
    $post_type = $this->verify_tree_request( true, PWSS::NONCE_POST );
    $result = $this->get_post_actions_service()->create_posts( $post_type, $this->get_tree_payload() );

    if ( is_wp_error( $result ) ) {
      $this->send_tree_error( $result );
    }

    $rows = $this->get_tree_rows_payload( $post_type, $result['ids'] );
    $rows['ids'] = $result['ids'];
    $rows['children'] = $result['children'];

    wp_send_json_success( $rows );
  }

  /**
   * Trash a post, optionally with its descendants.
   */
  public function ajax_post_trash() {
    $post_type = $this->verify_tree_request( true, PWSS::NONCE_POST );
    $payload = $this->get_tree_payload();
    $post_id = $this->get_tree_post_id( $post_type, $payload );

    $result = $this->get_post_actions_service()->trash( $post_type, $post_id, ! empty( $payload['children'] ) );

    if ( is_wp_error( $result ) ) {
      $this->send_tree_error( $result );
    }

    wp_send_json_success( [ 'trashed' => $result ] );
  }

  /**
   * Apply the same changes to several posts.
   */
  public function ajax_post_bulk_edit() {
    $post_type = $this->verify_tree_request( true, PWSS::NONCE_POST );
    $payload = $this->get_tree_payload();
    $fields = isset( $payload['fields'] ) && is_array( $payload['fields'] ) ? $payload['fields'] : [];

    $result = $this->get_post_actions_service()->bulk_edit( $post_type, $this->get_payload_ids( $payload ), $fields );
    $response = $this->get_tree_rows_payload( $post_type, $result['updated'] );
    $response['updated'] = $result['updated'];
    $response['failed'] = $result['failed'];

    wp_send_json_success( $response );
  }

  /**
   * Trash several posts, optionally with their descendants.
   */
  public function ajax_post_bulk_trash() {
    $post_type = $this->verify_tree_request( true, PWSS::NONCE_POST );
    $payload = $this->get_tree_payload();

    $result = $this->get_post_actions_service()->bulk_trash( $post_type, $this->get_payload_ids( $payload ), ! empty( $payload['children'] ) );

    if ( is_wp_error( $result ) ) {
      $this->send_tree_error( $result );
    }

    wp_send_json_success( [ 'trashed' => $result ] );
  }

  /**
   * Clone a post, optionally with its descendants.
   */
  public function ajax_post_clone() {
    $post_type = $this->verify_tree_request( true, PWSS::NONCE_POST );
    $payload = $this->get_tree_payload();
    $post_id = $this->get_tree_post_id( $post_type, $payload );

    $result = $this->get_clone_service()->clone_post( $post_type, $post_id, $payload );

    if ( is_wp_error( $result ) ) {
      $this->send_tree_error( $result );
    }

    wp_send_json_success( $result );
  }

  /**
   * Hide posts in the tree, or show them again. Hiding only affects this view: the
   * posts stay published, in the menu, and in the core list.
   */
  public function ajax_post_tree_hide() {
    $post_type = $this->verify_tree_request( true, PWSS::NONCE_POST );
    $payload = $this->get_tree_payload();
    $hidden = ! empty( $payload['hidden'] );
    $ids = array_values( array_filter( $this->get_payload_ids( $payload ), static function( $id ) use ( $post_type ) {
      return get_post_type( $id ) === $post_type;
    } ) );

    if ( empty( $ids ) ) {
      wp_send_json_error( [ 'code' => 'pwss_invalid_item', 'message' => __( 'That item no longer exists.', 'presswell-site-structure' ) ], 422 );
    }

    foreach ( $ids as $id ) {
      if ( ! current_user_can( 'edit_post', $id ) ) {
        wp_send_json_error( [ 'code' => 'pwss_forbidden', 'message' => __( 'You are not allowed to edit this item.', 'presswell-site-structure' ) ], 403 );
      }
    }

    foreach ( $ids as $id ) {
      if ( $hidden ) {
        update_post_meta( $id, PWSS::META_TREE_HIDDEN, '1' );
      } else {
        delete_post_meta( $id, PWSS::META_TREE_HIDDEN );
      }
    }

    wp_cache_set_posts_last_changed();

    wp_send_json_success( $this->get_tree_rows_payload( $post_type, $ids ) );
  }

  /**
   * Restore posts trashed from the tree (Undo).
   */
  public function ajax_post_restore() {
    $this->verify_tree_request( true, PWSS::NONCE_POST );
    $payload = $this->get_tree_payload();
    $ids = isset( $payload['ids'] ) && is_array( $payload['ids'] ) ? array_filter( $payload['ids'], 'is_scalar' ) : [];

    $result = $this->get_post_actions_service()->restore( $ids );

    if ( is_wp_error( $result ) ) {
      $this->send_tree_error( $result );
    }

    wp_send_json_success( [ 'restored' => $result ] );
  }
}
