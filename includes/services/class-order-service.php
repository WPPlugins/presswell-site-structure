<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Order_Service' ) ) {
  /**
   * Validates and saves tree moves: one node changes parent or position, and only the
   * affected sibling lists are renumbered.
   */
  class PWSS_Order_Service {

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
     * Post whose modified date is being preserved during wp_update_post(), and its dates.
     *
     * @var array|null
     */
    protected $preserve_modified = null;

    /**
     * Create the service.
     *
     * @param Presswell_Site_Structure $plugin     Plugin instance.
     * @param PWSS_Tree_Query_Service  $tree_query Tree query service.
     */
    public function __construct( $plugin, $tree_query ) {
      $this->plugin = $plugin;
      $this->tree_query = $tree_query;
    }

    /**
     * Move a node and renumber the sibling lists it left and joined.
     *
     * @param string $post_type Post type name.
     * @param int    $node_id   Post being moved.
     * @param int    $parent_id New parent, or 0 for the top level.
     * @param int[]  $siblings  The new parent's complete child order as the client sees it,
     *                          including the moved node.
     * @param array  $config    Tree settings (`nesting`, `max_depth`).
     *
     * @return array|WP_Error On success: `changed` (IDs written) and `children` (parent => IDs).
     *   Errors carry `status` 422 (invalid move) or 409 (stale view) with fresh `children`.
     */
    public function move( $post_type, $node_id, $parent_id, array $siblings, array $config ) {
      $nodes = $this->tree_query->load_nodes( $post_type, false );
      $children = $this->tree_query->get_children_map( $nodes );
      $node_id = (int) $node_id;
      $parent_id = (int) $parent_id;
      $siblings = array_values( array_map( 'intval', $siblings ) );

      $invalid = $this->validate_move( $nodes, $children, $node_id, $parent_id, $siblings, $config );
      if ( is_wp_error( $invalid ) ) {
        return $invalid;
      }

      $old_parent = $nodes[ $node_id ]['parent'];

      // Someone else changed this branch: the client's sibling list must match what's stored.
      $current = $this->without( isset( $children[ $parent_id ] ) ? $children[ $parent_id ] : [], $node_id );
      $expected = $this->without( $siblings, $node_id );
      $sorted_current = $current;
      $sorted_expected = $expected;
      sort( $sorted_current );
      sort( $sorted_expected );

      if ( $sorted_current !== $sorted_expected ) {
        return new WP_Error( 'pwss_stale_tree', __( 'This section was changed by someone else, so your move was not saved. The tree has been refreshed.', 'presswell-site-structure' ), [
          'status' => 409,
          'children' => $this->children_payload( $children, [ $parent_id, $old_parent ] ),
        ] );
      }

      $orders = [];
      foreach ( $siblings as $index => $id ) {
        $orders[ $id ] = $index;
      }

      if ( $old_parent !== $parent_id ) {
        $remaining = $this->without( isset( $children[ $old_parent ] ) ? $children[ $old_parent ] : [], $node_id );

        foreach ( $remaining as $index => $id ) {
          $orders[ $id ] = $index;
        }
      }

      $changed = [];

      $node = $nodes[ $node_id ];
      if ( $node['raw_parent'] !== $parent_id || $node['order'] !== $orders[ $node_id ] ) {
        $result = $this->write_moved_node( $node, $parent_id, $orders[ $node_id ] );

        if ( is_wp_error( $result ) ) {
          return $result;
        }

        $changed[] = $node_id;
      }

      unset( $orders[ $node_id ] );

      $updates = [];
      foreach ( $orders as $id => $order ) {
        if ( isset( $nodes[ $id ] ) && $nodes[ $id ]['order'] !== $order ) {
          $updates[ $id ] = $order;
        }
      }

      $changed = array_merge( $changed, $this->write_sibling_orders( $nodes, $updates ) );

      $children[ $parent_id ] = $siblings;
      if ( $old_parent !== $parent_id ) {
        $children[ $old_parent ] = $this->without( isset( $children[ $old_parent ] ) ? $children[ $old_parent ] : [], $node_id );
      }

      $move = [
        'post_type' => $post_type,
        'node' => $node_id,
        'parent' => $parent_id,
        'old_parent' => $old_parent,
      ];

      $this->fire_moved( $move, $changed );

      return [
        'changed' => $changed,
        'children' => $this->children_payload( $children, [ $parent_id, $old_parent ] ),
      ];
    }

    /**
     * Check that a move keeps the tree valid and respects the post type's settings.
     *
     * @param array $nodes     Nodes keyed by ID.
     * @param array $children  Children map.
     * @param int   $node_id   Node being moved.
     * @param int   $parent_id New parent.
     * @param int[] $siblings  New sibling order.
     * @param array $config    Tree settings.
     *
     * @return true|WP_Error
     */
    protected function validate_move( array $nodes, array $children, $node_id, $parent_id, array $siblings, array $config ) {
      $error = static function( $message ) {
        return new WP_Error( 'pwss_invalid_move', $message, [ 'status' => 422 ] );
      };

      if ( ! isset( $nodes[ $node_id ] ) ) {
        return $error( __( 'That item no longer exists.', 'presswell-site-structure' ) );
      }

      if ( 0 !== $parent_id && ! isset( $nodes[ $parent_id ] ) ) {
        return $error( __( 'The new parent no longer exists.', 'presswell-site-structure' ) );
      }

      if ( 1 !== count( array_keys( $siblings, $node_id, true ) ) || count( $siblings ) !== count( array_unique( $siblings ) ) ) {
        return $error( __( 'The new order is not valid.', 'presswell-site-structure' ) );
      }

      for ( $ancestor = $parent_id; $ancestor > 0; $ancestor = $nodes[ $ancestor ]['parent'] ) {
        if ( $ancestor === $node_id ) {
          return $error( __( 'An item cannot be moved inside itself.', 'presswell-site-structure' ) );
        }
      }

      if ( 0 !== $parent_id && ! $this->is_link( $nodes[ $node_id ] ) && $this->is_link( $nodes[ $parent_id ] ) ) {
        return $error( __( 'Pages cannot be placed under a link.', 'presswell-site-structure' ) );
      }

      if ( 0 !== $parent_id && empty( $config['nesting'] ) ) {
        return $error( __( 'Nesting is turned off for this post type.', 'presswell-site-structure' ) );
      }

      $max_depth = isset( $config['max_depth'] ) ? (int) $config['max_depth'] : 0;

      if ( $max_depth > 0 ) {
        $depth = $this->get_depth( $nodes, $parent_id ) + $this->get_subtree_height( $children, $node_id );

        if ( $depth > $max_depth ) {
          /* translators: %d: maximum number of levels. */
          return $error( sprintf( __( 'This post type allows at most %d levels.', 'presswell-site-structure' ), $max_depth ) );
        }
      }

      return true;
    }

    /**
     * Number of levels above and including a node; the top level is 0.
     *
     * @param array $nodes Nodes keyed by ID.
     * @param int   $id    Node ID, or 0.
     *
     * @return int
     */
    protected function get_depth( array $nodes, $id ) {
      $depth = 0;

      for ( $current = (int) $id; $current > 0; $current = $nodes[ $current ]['parent'] ) {
        $depth++;
      }

      return $depth;
    }

    /**
     * Number of levels in a node's subtree, counting the node itself.
     *
     * @param array $children Children map.
     * @param int   $id       Node ID.
     *
     * @return int
     */
    protected function get_subtree_height( array $children, $id ) {
      $height = 0;
      $level = [ (int) $id ];

      while ( ! empty( $level ) ) {
        $height++;
        $next = [];

        foreach ( $level as $current ) {
          if ( ! empty( $children[ $current ] ) ) {
            $next = array_merge( $next, $children[ $current ] );
          }
        }

        $level = $next;
      }

      return $height;
    }

    /**
     * Save the moved node's new parent and order.
     *
     * @param array $node      Tree node.
     * @param int   $parent_id New parent.
     * @param int   $order     New order.
     *
     * @return true|WP_Error
     */
    protected function write_moved_node( array $node, $parent_id, $order ) {
      return $this->is_link( $node ) ? $this->update_moved_link( $node['id'], $parent_id, $order ) : $this->update_moved_post( $node['id'], $parent_id, $order );
    }

    /**
     * Save the new order of the moved node's siblings.
     *
     * @param array           $nodes   Nodes keyed by ID.
     * @param array<int, int> $updates ID => new order.
     *
     * @return int[] IDs written.
     */
    protected function write_sibling_orders( array $nodes, array $updates ) {
      $link_updates = [];

      foreach ( $updates as $id => $order ) {
        if ( $this->is_link( $nodes[ $id ] ) ) {
          $link_updates[ $id ] = $order;
          unset( $updates[ $id ] );
        }
      }

      $this->write_orders( $updates );
      $this->write_link_orders( $link_updates );

      return array_merge( array_keys( $updates ), array_keys( $link_updates ) );
    }

    /**
     * Announce a saved move.
     *
     * @param array $move    Post type, node, parent, and old parent.
     * @param int[] $changed IDs whose parent or order was written.
     */
    protected function fire_moved( array $move, array $changed ) {
      /**
       * Fires after a tree move is saved.
       *
       * @param array $move    Post type, node, parent, and old parent.
       * @param int[] $changed Post IDs whose parent or order was written.
       */
      do_action( PWSS::HOOK_TREE_MOVED, $move, $changed );
    }

    /**
     * Whether a tree node is a link (a menu item) rather than a post.
     *
     * @param array $node Tree node.
     *
     * @return bool
     */
    protected function is_link( array $node ) {
      return (bool) ( $node['flags'] & PWSS::TREE_FLAG_LINK );
    }

    /**
     * Save a moved link's tree position, which is plugin meta on its menu item.
     *
     * @param int $item_id   Menu item ID.
     * @param int $parent_id New parent node.
     * @param int $order     New order.
     *
     * @return true
     */
    protected function update_moved_link( $item_id, $parent_id, $order ) {
      update_post_meta( $item_id, PWSS::META_ITEM_PARENT, (int) $parent_id );
      update_post_meta( $item_id, PWSS::META_ITEM_ORDER, (int) $order );
      wp_cache_set_posts_last_changed();

      return true;
    }

    /**
     * Write link orders, which share the numbering of the pages beside them.
     *
     * @param array<int, int> $orders Item ID => order.
     */
    public function write_link_orders( array $orders ) {
      if ( empty( $orders ) ) {
        return;
      }

      foreach ( $orders as $id => $order ) {
        update_post_meta( (int) $id, PWSS::META_ITEM_ORDER, (int) $order );
      }

      wp_cache_set_posts_last_changed();
    }

    /**
     * Save the moved post through core, so slugs stay unique under the new parent and
     * redirect and SEO plugins see the change. The modified date is kept.
     *
     * @param int $post_id   Post ID.
     * @param int $parent_id New parent.
     * @param int $order     New menu order.
     *
     * @return true|WP_Error
     */
    protected function update_moved_post( $post_id, $parent_id, $order ) {
      $post = get_post( $post_id );

      if ( ! $post instanceof WP_Post ) {
        return new WP_Error( 'pwss_invalid_move', __( 'That item no longer exists.', 'presswell-site-structure' ), [ 'status' => 422 ] );
      }

      $this->preserve_modified = [
        'ID' => (int) $post->ID,
        'post_modified' => $post->post_modified,
        'post_modified_gmt' => $post->post_modified_gmt,
      ];

      add_filter( 'wp_insert_post_data', [ $this, 'filter_preserve_modified' ], 99, 2 );

      $result = wp_update_post( [
        'ID' => (int) $post->ID,
        'post_parent' => (int) $parent_id,
        'menu_order' => (int) $order,
      ], true );

      remove_filter( 'wp_insert_post_data', [ $this, 'filter_preserve_modified' ], 99 );
      $this->preserve_modified = null;

      if ( is_wp_error( $result ) ) {
        return new WP_Error( 'pwss_save_failed', $result->get_error_message(), [ 'status' => 500 ] );
      }

      return true;
    }

    /**
     * Keep the moved post's modified date: a move doesn't change its content.
     *
     * @param array $data    Slashed post data to save.
     * @param array $postarr Raw post array.
     *
     * @return array
     */
    public function filter_preserve_modified( $data, $postarr ) {
      if ( null === $this->preserve_modified || empty( $postarr['ID'] ) || (int) $postarr['ID'] !== $this->preserve_modified['ID'] ) {
        return $data;
      }

      $data['post_modified'] = $this->preserve_modified['post_modified'];
      $data['post_modified_gmt'] = $this->preserve_modified['post_modified_gmt'];

      return $data;
    }

    /**
     * Write menu_order for siblings in batched CASE updates and invalidate their caches.
     *
     * Siblings only change position, so core's save hooks aren't needed for them.
     *
     * @param array<int, int> $orders Post ID => menu order.
     */
    public function write_orders( array $orders ) {
      global $wpdb;

      if ( empty( $orders ) ) {
        return;
      }

      foreach ( array_chunk( $orders, PWSS::ORDER_BATCH_SIZE, true ) as $chunk ) {
        $cases = [];
        $values = [];

        foreach ( $chunk as $id => $order ) {
          $cases[] = 'WHEN %d THEN %d';
          $values[] = (int) $id;
          $values[] = (int) $order;
        }

        $id_placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
        $values = array_merge( $values, array_map( 'intval', array_keys( $chunk ) ) );

        // Batched order writes (caches are invalidated below). The CASE and IN lists are %d
        // placeholders built from the chunk size, so the query is prepared as a whole.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $wpdb->query(
          $wpdb->prepare(
            "UPDATE {$wpdb->posts} SET menu_order = CASE ID " . implode( ' ', $cases ) . " END WHERE ID IN ( {$id_placeholders} )",
            $values
          )
        );
        // phpcs:enable

        foreach ( array_keys( $chunk ) as $id ) {
          wp_cache_delete( (int) $id, 'posts' );
        }
      }

      wp_cache_set_posts_last_changed();
    }

    /**
     * Return a list without one ID, reindexed.
     *
     * @param int[] $ids List.
     * @param int   $id  ID to remove.
     *
     * @return int[]
     */
    protected function without( array $ids, $id ) {
      return array_values( array_filter( $ids, static function( $value ) use ( $id ) {
        return (int) $value !== (int) $id;
      } ) );
    }

    /**
     * Children lists for the given parents, for the client to apply.
     *
     * @param array $children Children map.
     * @param int[] $parents  Parent IDs.
     *
     * @return array<string, int[]> Parent ID (as a string key) => child IDs.
     */
    protected function children_payload( array $children, array $parents ) {
      $payload = [];

      foreach ( array_unique( array_map( 'intval', $parents ) ) as $parent ) {
        $payload[ (string) $parent ] = isset( $children[ $parent ] ) ? array_values( array_map( 'intval', $children[ $parent ] ) ) : [];
      }

      return $payload;
    }
  }
}
