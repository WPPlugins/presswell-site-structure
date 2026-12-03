<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Featured_Order_Service' ) ) {
  /**
   * Saves moves in a featured list. Positions go to each post's `_pwss_featured` meta;
   * validation and stale-view checks come from the post order service.
   */
  class PWSS_Featured_Order_Service extends PWSS_Order_Service {

    /**
     * Move a featured post and renumber the list.
     *
     * @param string $post_type Post type name.
     * @param int    $node_id   Post being moved.
     * @param int    $parent_id Always 0: featured lists are flat.
     * @param int[]  $siblings  The complete new order.
     * @param array  $config    Ignored; nesting is always off.
     *
     * @return array|WP_Error
     */
    public function move( $post_type, $node_id, $parent_id, array $siblings, array $config ) {
      // Stored positions can have gaps (posts unfeatured, or appended after them); close
      // them first, keeping the order, so only the posts whose place changes are written.
      $gaps = [];

      foreach ( $this->tree_query->load_nodes( $post_type, false ) as $id => $node ) {
        if ( (int) $node['stored_order'] !== (int) $node['order'] ) {
          $gaps[ $id ] = (int) $node['order'];
        }
      }

      $this->plugin->get_featured_service()->write_positions( $gaps );

      return parent::move( $post_type, $node_id, 0, $siblings, [ 'nesting' => false, 'max_depth' => 0 ] );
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
      $this->plugin->get_featured_service()->write_positions( [ (int) $node['id'] => (int) $order ] );

      return true;
    }

    /**
     * Save the other posts' positions.
     *
     * @param array           $nodes   Nodes keyed by ID.
     * @param array<int, int> $updates Post ID => new position.
     *
     * @return int[]
     */
    protected function write_sibling_orders( array $nodes, array $updates ) {
      $this->plugin->get_featured_service()->write_positions( $updates );

      return array_keys( $updates );
    }

    /**
     * Announce a saved move. Not a tree move, so the menu sync doesn't react to it.
     *
     * @param array $move    Post type, node, parent, old parent.
     * @param int[] $changed Post IDs whose position was written.
     */
    protected function fire_moved( array $move, array $changed ) {
      /**
       * Fires after a featured list is rearranged.
       *
       * @param string $post_type Post type name.
       * @param int[]  $changed   Post IDs whose position was written.
       */
      do_action( PWSS::HOOK_FEATURED_MOVED, $move['post_type'], $changed );
    }
  }
}
