<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Term_Order_Service' ) ) {
  /**
   * Saves term tree moves: the moved term's parent through core, and every position as
   * term meta. Validation and stale-view checks come from the post order service.
   */
  class PWSS_Term_Order_Service extends PWSS_Order_Service {

    /**
     * Taxonomy of the move being saved.
     *
     * @var string
     */
    protected $taxonomy = '';

    /**
     * Move a term and renumber the sibling lists it left and joined.
     *
     * @param string $taxonomy  Taxonomy name.
     * @param int    $node_id   Term being moved.
     * @param int    $parent_id New parent term, or 0.
     * @param int[]  $siblings  The new parent's complete child order, including the term.
     * @param array  $config    `nesting`, `max_depth`.
     *
     * @return array|WP_Error
     */
    public function move( $taxonomy, $node_id, $parent_id, array $siblings, array $config ) {
      $this->taxonomy = (string) $taxonomy;

      return parent::move( $taxonomy, $node_id, $parent_id, $siblings, $config );
    }

    /**
     * Save the moved term: parent through wp_update_term() so core's hooks and caches
     * follow, and its order as meta.
     *
     * @param array $node      Tree node.
     * @param int   $parent_id New parent.
     * @param int   $order     New order.
     *
     * @return true|WP_Error
     */
    protected function write_moved_node( array $node, $parent_id, $order ) {
      if ( $node['raw_parent'] !== (int) $parent_id ) {
        $result = wp_update_term( (int) $node['id'], $this->taxonomy, [ 'parent' => (int) $parent_id ] );

        if ( is_wp_error( $result ) ) {
          return new WP_Error( 'pwss_save_failed', $result->get_error_message(), [ 'status' => 500 ] );
        }
      }

      update_term_meta( (int) $node['id'], PWSS::META_TERM_ORDER, (int) $order );
      wp_cache_set_terms_last_changed();

      return true;
    }

    /**
     * Save sibling positions as term meta.
     *
     * @param array           $nodes   Nodes keyed by ID.
     * @param array<int, int> $updates Term ID => new order.
     *
     * @return int[]
     */
    protected function write_sibling_orders( array $nodes, array $updates ) {
      foreach ( $updates as $id => $order ) {
        update_term_meta( (int) $id, PWSS::META_TERM_ORDER, (int) $order );
      }

      if ( ! empty( $updates ) ) {
        wp_cache_set_terms_last_changed();
      }

      return array_keys( $updates );
    }

    /**
     * Announce a saved term move. Term moves don't touch the menu, so they don't use the
     * post tree's action.
     *
     * @param array $move    Taxonomy (as post_type), node, parent, old parent.
     * @param int[] $changed Term IDs written.
     */
    protected function fire_moved( array $move, array $changed ) {
      $move['taxonomy'] = $move['post_type'];
      unset( $move['post_type'] );

      /**
       * Fires after a term tree move is saved.
       *
       * @param array $move    Taxonomy, node, parent, and old parent.
       * @param int[] $changed Term IDs whose parent or order was written.
       */
      do_action( PWSS::HOOK_TERMS_MOVED, $move, $changed );
    }
  }
}
