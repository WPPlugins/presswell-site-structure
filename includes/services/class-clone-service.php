<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Clone_Service' ) ) {
  /**
   * Copies posts in the tree: content, terms, and meta, optionally with descendants.
   */
  class PWSS_Clone_Service {

    /**
     * Most posts one clone request may create, so a large branch can't time out.
     */
    const MAX_POSTS = 200;

    /**
     * Meta that describes a post's editing history rather than its content.
     */
    const SKIPPED_META = [ '_edit_lock', '_edit_last', '_wp_old_slug', '_wp_old_date', '_wp_trash_meta_status', '_wp_trash_meta_time', '_wp_desired_post_slug', '_encloseme', '_pingme', PWSS::META_IMPORTED_ITEM ];

    /**
     * Plugin instance.
     *
     * @var Presswell_Site_Structure
     */
    protected $plugin;

    /**
     * Tree query service.
     *
     * @var PWSS_Tree_Query_Service
     */
    protected $tree_query;

    /**
     * Order service.
     *
     * @var PWSS_Order_Service
     */
    protected $order;

    /**
     * Create the service.
     *
     * @param Presswell_Site_Structure $plugin     Plugin instance.
     * @param PWSS_Tree_Query_Service  $tree_query Tree query service.
     * @param PWSS_Order_Service       $order      Order service.
     */
    public function __construct( $plugin, $tree_query, $order ) {
      $this->plugin = $plugin;
      $this->tree_query = $tree_query;
      $this->order = $order;
    }

    /**
     * Clone a post one or more times, placing the copies right after it.
     *
     * @param string $post_type     Post type name.
     * @param int    $post_id       Source post.
     * @param array  $args          `count` (1–10), `children` (bool), `status`.
     *
     * @return array|WP_Error `ids` (top-level copies), `total`, and `children` (parent => IDs).
     */
    public function clone_post( $post_type, $post_id, array $args ) {
      $object = get_post_type_object( $post_type );
      $nodes = $this->tree_query->load_nodes( $post_type, false );
      $post_id = (int) $post_id;

      if ( ! $object || ! isset( $nodes[ $post_id ] ) || ( $nodes[ $post_id ]['flags'] & PWSS::TREE_FLAG_LINK ) ) {
        return $this->error( 'pwss_invalid_item', __( 'That item no longer exists.', 'presswell-site-structure' ), 422 );
      }

      if ( ! current_user_can( $object->cap->create_posts ) || ! current_user_can( 'edit_post', $post_id ) ) {
        return $this->error( 'pwss_forbidden', __( 'You are not allowed to copy this item.', 'presswell-site-structure' ), 403 );
      }

      $count = isset( $args['count'] ) && is_scalar( $args['count'] ) ? max( 1, min( 10, absint( $args['count'] ) ) ) : 1;
      $children_map = $this->tree_query->get_children_map( $nodes );
      $with_children = ! empty( $args['children'] );
      $branch = $with_children ? $this->get_branch( $children_map, $nodes, $post_id ) : [ $post_id ];

      if ( count( $branch ) * $count > self::MAX_POSTS ) {
        /* translators: %d: maximum number of posts. */
        return $this->error( 'pwss_too_many', sprintf( __( 'That would create more than %d items. Copy fewer at a time.', 'presswell-site-structure' ), self::MAX_POSTS ), 422 );
      }

      $status = $this->resolve_status( $post_type, isset( $args['status'] ) && is_scalar( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : 'draft' );
      $parent = $nodes[ $post_id ]['parent'];
      $copies = [];
      $total = 0;

      for ( $i = 0; $i < $count; $i++ ) {
        $map = [];

        foreach ( $branch as $source_id ) {
          $source_parent = $source_id === $post_id ? $parent : ( isset( $map[ $nodes[ $source_id ]['parent'] ] ) ? $map[ $nodes[ $source_id ]['parent'] ] : $parent );
          $copy = $this->copy_post( $source_id, $source_parent, $status );

          if ( is_wp_error( $copy ) ) {
            return $copy;
          }

          $map[ $source_id ] = $copy;
          $total++;
        }

        $copies[] = $map[ $post_id ];
      }

      // Place the copies right after the original; without reorder rights, at the end.
      $siblings = isset( $children_map[ $parent ] ) ? $children_map[ $parent ] : [];

      if ( current_user_can( $this->plugin->get_reorder_capability( $post_type ) ) ) {
        $position = array_search( $post_id, $siblings, true );
        array_splice( $siblings, (int) $position + 1, 0, $copies );
      } else {
        $siblings = array_merge( $siblings, $copies );
      }

      $updates = [];
      $link_updates = [];
      foreach ( array_values( $siblings ) as $index => $id ) {
        if ( isset( $nodes[ $id ] ) && $nodes[ $id ]['flags'] & PWSS::TREE_FLAG_LINK ) {
          $link_updates[ $id ] = $index;
        } elseif ( ! isset( $nodes[ $id ] ) || $nodes[ $id ]['order'] !== $index ) {
          $updates[ $id ] = $index;
        }
      }

      $this->order->write_orders( $updates );
      $this->order->write_link_orders( $link_updates );

      return [
        'ids' => $copies,
        'total' => $total,
        'children' => [ (string) $parent => array_values( array_map( 'intval', $siblings ) ) ],
      ];
    }

    /**
     * A post and its page descendants, parents before children.
     *
     * @param array $children Children map.
     * @param array $nodes    Nodes keyed by ID.
     * @param int   $post_id  Root of the branch.
     *
     * @return int[]
     */
    protected function get_branch( array $children, array $nodes, $post_id ) {
      $branch = [];
      $queue = [ $post_id ];

      while ( ! empty( $queue ) ) {
        $current = array_shift( $queue );
        $branch[] = $current;

        foreach ( isset( $children[ $current ] ) ? $children[ $current ] : [] as $child ) {
          if ( ! ( $nodes[ $child ]['flags'] & PWSS::TREE_FLAG_LINK ) ) {
            $queue[] = $child;
          }
        }
      }

      return $branch;
    }

    /**
     * Status for the copies: drafts unless the user can publish.
     *
     * @param string $post_type Post type name.
     * @param string $status    Requested status.
     *
     * @return string
     */
    protected function resolve_status( $post_type, $status ) {
      $object = get_post_type_object( $post_type );
      $allowed = [ 'draft', 'pending' ];

      if ( $object && current_user_can( $object->cap->publish_posts ) ) {
        $allowed[] = 'publish';
        $allowed[] = 'private';
      }

      return in_array( $status, $allowed, true ) ? $status : 'draft';
    }

    /**
     * Copy one post with its terms and meta.
     *
     * @param int    $source_id Source post.
     * @param int    $parent    Parent for the copy.
     * @param string $status    Status for the copy.
     *
     * @return int|WP_Error
     */
    protected function copy_post( $source_id, $parent, $status ) {
      $source = get_post( $source_id );
      $object = get_post_type_object( $source->post_type );
      $author = current_user_can( $object->cap->edit_others_posts ) ? (int) $source->post_author : get_current_user_id();

      $copy = wp_insert_post( wp_slash( [
        'post_type' => $source->post_type,
        'post_title' => $source->post_title,
        'post_content' => $source->post_content,
        'post_excerpt' => $source->post_excerpt,
        'post_status' => $status,
        'post_author' => $author,
        'post_parent' => (int) $parent,
        'menu_order' => (int) $source->menu_order,
        'post_password' => 'private' === $status ? '' : $source->post_password,
        'comment_status' => $source->comment_status,
        'ping_status' => $source->ping_status,
      ] ), true );

      if ( is_wp_error( $copy ) ) {
        return $this->error( 'pwss_save_failed', $copy->get_error_message(), 500 );
      }

      foreach ( get_object_taxonomies( $source->post_type ) as $taxonomy ) {
        $terms = wp_get_object_terms( $source->ID, $taxonomy, [ 'fields' => 'ids' ] );

        if ( is_array( $terms ) && ! empty( $terms ) ) {
          wp_set_object_terms( $copy, array_map( 'intval', $terms ), $taxonomy );
        }
      }

      foreach ( get_post_meta( $source->ID ) as $key => $values ) {
        if ( in_array( $key, self::SKIPPED_META, true ) ) {
          continue;
        }

        foreach ( $values as $value ) {
          add_post_meta( $copy, $key, wp_slash( maybe_unserialize( $value ) ) );
        }
      }

      return (int) $copy;
    }

    /**
     * Build an error with an HTTP status.
     *
     * @param string $code    Error code.
     * @param string $message Message.
     * @param int    $status  HTTP status.
     *
     * @return WP_Error
     */
    protected function error( $code, $message, $status ) {
      return new WP_Error( $code, $message, [ 'status' => (int) $status ] );
    }
  }
}
