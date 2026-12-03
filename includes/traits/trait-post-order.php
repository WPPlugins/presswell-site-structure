<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Makes the tree's order count outside the tree: front-end queries that don't choose an
 * order, and new posts of flat post types (added at the end, not the top).
 */
trait PWSS_Post_Order_Trait {

  /**
   * Register order hooks.
   */
  protected function construct_post_order_trait() {
    add_filter( 'wp_insert_post_data', [ $this, 'append_new_flat_post' ], 10, 2 );

    if ( is_admin() ) {
      return;
    }

    add_action( 'pre_get_posts', [ $this, 'apply_tree_order_to_query' ] );
  }

  /**
   * Whether a post type's tree order applies to front-end queries.
   *
   * @param string $post_type Post type name.
   *
   * @return bool
   */
  public function is_tree_order_applied( $post_type ) {
    $settings = $this->get_tree_settings( (string) $post_type );
    $applied = null !== $settings && ! empty( $settings['apply_front_end'] );

    /**
     * Filter whether a post type's tree order applies to front-end queries.
     *
     * @param bool   $applied   Whether it applies.
     * @param string $post_type Post type name.
     */
    return (bool) apply_filters( PWSS::FILTER_APPLY_POST_ORDER, $applied, $post_type );
  }

  /**
   * Order a front-end query by the tree when it doesn't ask for another order.
   *
   * get_posts() always passes an order (date by default), so listings built with it
   * should ask for `'orderby' => 'menu_order'`.
   *
   * @param WP_Query $query Query.
   */
  public function apply_tree_order_to_query( $query ) {
    // `orderby` can be a string or an array; any value means the query chose its order.
    if ( ! $query instanceof WP_Query || ! empty( $query->get( 'orderby' ) ) || $query->is_singular() || $query->is_search() ) {
      return;
    }

    $post_type = $query->get( 'post_type' );

    if ( empty( $post_type ) && $query->is_main_query() && $query->is_post_type_archive() ) {
      $post_type = get_query_var( 'post_type' );
    }

    if ( empty( $post_type ) && ( $query->is_home() || $query->is_category() || $query->is_tag() || $query->is_date() || $query->is_author() ) ) {
      $post_type = 'post';
    }

    $post_types = array_values( array_filter( (array) $post_type ) );

    if ( 1 !== count( $post_types ) || ! $this->is_tree_order_applied( $post_types[0] ) ) {
      return;
    }

    $query->set( 'orderby', [ 'menu_order' => 'ASC', 'date' => 'DESC' ] );
    // Marks the order as a default, so a term's own post order can still replace it.
    $query->set( PWSS::QUERY_VAR_POST_ORDER_APPLIED, 1 );
  }

  /**
   * Put new posts of a flat post type with a tree at the end of its order.
   *
   * Core gives every new post menu_order 0, which would sort it first.
   *
   * @param array $data    Slashed post data.
   * @param array $postarr Raw post array.
   *
   * @return array
   */
  public function append_new_flat_post( $data, $postarr ) {
    global $wpdb;

    $post_type = isset( $data['post_type'] ) ? (string) $data['post_type'] : '';

    // The editor creates an auto-draft first, then saves it as an update: that save is still new.
    $is_new = empty( $postarr['ID'] ) || 'auto-draft' === get_post_status( (int) $postarr['ID'] );

    if (
      ! $is_new ||
      ! empty( $data['menu_order'] ) ||
      'auto-draft' === ( isset( $data['post_status'] ) ? $data['post_status'] : '' ) ||
      '' === $post_type ||
      is_post_type_hierarchical( $post_type ) ||
      null === $this->get_tree_settings( $post_type )
    ) {
      return $data;
    }

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed MAX() per new post of an ordered type.
    $max = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(menu_order) FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ( 'trash', 'auto-draft' )", $post_type ) );
    $data['menu_order'] = $max + 1;

    return $data;
  }
}
