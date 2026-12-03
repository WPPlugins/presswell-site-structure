<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Term_Posts_Order_Service' ) ) {
  /**
   * Saves moves in a term's post list. Positions go to the term order table; the posts
   * themselves are never written. Validation and stale-view checks come from the post
   * order service.
   */
  class PWSS_Term_Posts_Order_Service extends PWSS_Order_Service {

    /**
     * Scope of the move being saved: `term_taxonomy_id`, `term_id`, `taxonomy`, `post_type`.
     *
     * @var array
     */
    protected $scope = [];

    /**
     * Move a post within a term and renumber the list.
     *
     * @param array $scope    `term_taxonomy_id`, `term_id`, `taxonomy`, `post_type`.
     * @param int   $node_id  Post being moved.
     * @param int   $parent_id Always 0: term lists are flat.
     * @param int[] $siblings The term's complete new post order.
     * @param array $config   Ignored; nesting is always off.
     *
     * @return array|WP_Error
     */
    public function move( $scope, $node_id, $parent_id, array $siblings, array $config ) {
      $this->scope = (array) $scope;

      return parent::move( $this->scope, $node_id, 0, $siblings, [ 'nesting' => false, 'max_depth' => 0 ] );
    }

    /**
     * Save the moved post's position.
     *
     * @param array $node      Tree node.
     * @param int   $parent_id Unused.
     * @param int   $order     New position.
     *
     * @return true
     */
    protected function write_moved_node( array $node, $parent_id, $order ) {
      $this->write_positions( [ (int) $node['id'] => (int) $order ] );

      return true;
    }

    /**
     * Save sibling positions.
     *
     * @param array           $nodes   Nodes keyed by ID.
     * @param array<int, int> $updates Post ID => new position.
     *
     * @return int[]
     */
    protected function write_sibling_orders( array $nodes, array $updates ) {
      $this->write_positions( $updates );

      return array_keys( $updates );
    }

    /**
     * Upsert positions for the current term, in batches.
     *
     * @param array<int, int> $positions Post ID => position.
     */
    public function write_positions( array $positions ) {
      global $wpdb;

      $tt_id = isset( $this->scope['term_taxonomy_id'] ) ? (int) $this->scope['term_taxonomy_id'] : 0;

      if ( $tt_id < 1 || empty( $positions ) ) {
        return;
      }

      $table = $this->plugin->get_term_posts_table_name();

      foreach ( array_chunk( $positions, PWSS::ORDER_BATCH_SIZE, true ) as $chunk ) {
        $values = [];

        foreach ( $chunk as $post_id => $position ) {
          $values[] = $wpdb->prepare( '(%d, %d, %d)', $tt_id, (int) $post_id, max( 0, (int) $position ) );
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- The table is an identifier placeholder and each value tuple is prepared above.
        $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (term_taxonomy_id, object_id, position) VALUES ', $table ) . implode( ', ', $values ) . ' ON DUPLICATE KEY UPDATE position = VALUES(position)' );
      }

      // Front-end queries that use the order are cached against posts' last_changed.
      wp_cache_set_posts_last_changed();
    }

    /**
     * Set the scope for direct writes (the importer).
     *
     * @param array $scope `term_taxonomy_id`, and optionally `term_id`, `taxonomy`, `post_type`.
     */
    public function set_scope( array $scope ) {
      $this->scope = $scope;
    }

    /**
     * Announce a saved move.
     *
     * @param array $move    Scope (as post_type), node, parent, old parent.
     * @param int[] $changed Post IDs whose position was written.
     */
    protected function fire_moved( array $move, array $changed ) {
      $move = array_merge( $this->scope, [ 'node' => $move['node'] ] );

      /**
       * Fires after a post is moved within a term's post order.
       *
       * @param array $move    `term_taxonomy_id`, `term_id`, `taxonomy`, `post_type`, `node`.
       * @param int[] $changed Post IDs whose position was written.
       */
      do_action( PWSS::HOOK_TERM_POSTS_MOVED, $move, $changed );
    }
  }
}
