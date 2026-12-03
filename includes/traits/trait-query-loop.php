<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Query Loop options: an "Order" choice for the tree order and a term's post order, and
 * the panel that also holds the featured posts choice.
 *
 * The Query Loop always sends an order (date by default), so the tree order of a post
 * type and the post order within a term never apply to it on their own. The choice is
 * stored as `query.pwssOrder` ('tree' or 'term'); the front end reads it from the block,
 * and the editor preview sends it to the REST API, which can't take these orders in its
 * own `orderby`.
 */
trait PWSS_Query_Loop_Trait {

  /**
   * Register Query Loop hooks.
   */
  protected function construct_query_loop_trait() {
    // Before the featured filter, whose "only featured" order wins.
    add_filter( 'query_loop_block_query_vars', [ $this, 'filter_query_loop_order_vars' ], 9, 2 );
    add_action( 'rest_api_init', [ $this, 'register_query_loop_rest_order' ] );
    add_action( 'enqueue_block_editor_assets', [ $this, 'enqueue_query_loop_assets' ] );
  }

  /**
   * Post types a Query Loop can show in tree order.
   *
   * @return string[]
   */
  public function get_query_loop_tree_types() {
    return array_values( array_filter( $this->get_tree_post_types(), static function( $post_type ) {
      $object = get_post_type_object( $post_type );

      return $object && $object->show_in_rest;
    } ) );
  }

  /**
   * Taxonomies whose terms have a post order, with the post types they list.
   *
   * @return array<string, string[]>
   */
  public function get_query_loop_term_taxonomies() {
    $taxonomies = [];

    foreach ( $this->get_term_posts_taxonomies() as $taxonomy ) {
      $object = get_taxonomy( $taxonomy );

      if ( $object && $object->show_in_rest ) {
        $taxonomies[ $taxonomy ] = array_keys( $this->get_term_posts_post_types( $taxonomy ) );
      }
    }

    return $taxonomies;
  }

  /**
   * Query arguments for an order choice: 'tree' is the tree's order (`menu_order`, then
   * newest), 'term' the post order of the one term the query is limited to. A query
   * that isn't limited to one term keeps WP_Query's default order.
   *
   * @param array  $args  Query arguments.
   * @param string $order 'tree' or 'term'.
   *
   * @return array
   */
  protected function add_query_loop_order_args( array $args, $order ) {
    if ( 'tree' === $order ) {
      $args['orderby'] = [ 'menu_order' => 'ASC', 'date' => 'DESC' ];
      unset( $args['order'] );
    } elseif ( 'term' === $order ) {
      $args['orderby'] = PWSS::TERM_POSTS_ORDERBY;
      unset( $args['order'] );
    }

    return $args;
  }

  /**
   * Front end: `query.pwssOrder` on a Query Loop.
   *
   * @param array    $query Query vars.
   * @param WP_Block $block Post Template block.
   *
   * @return array
   */
  public function filter_query_loop_order_vars( $query, $block ) {
    $context = isset( $block->context['query'] ) && is_array( $block->context['query'] ) ? $block->context['query'] : [];

    if ( ! empty( $context['inherit'] ) || empty( $context[ PWSS::REST_ORDER_PARAM ] ) || ! is_string( $context[ PWSS::REST_ORDER_PARAM ] ) ) {
      return $query;
    }

    return $this->add_query_loop_order_args( (array) $query, $context[ PWSS::REST_ORDER_PARAM ] );
  }

  /**
   * REST collections: `pwssOrder=tree|term`, for the editor preview, on each post type a
   * Query Loop could order.
   */
  public function register_query_loop_rest_order() {
    $post_types = $this->get_query_loop_tree_types();

    foreach ( $this->get_query_loop_term_taxonomies() as $types ) {
      $post_types = array_merge( $post_types, $types );
    }

    foreach ( array_unique( $post_types ) as $post_type ) {
      // Before the featured filter, as on the front end.
      add_filter( 'rest_' . $post_type . '_query', [ $this, 'filter_query_loop_rest_order' ], 9, 2 );
    }
  }

  /**
   * REST: apply `pwssOrder`.
   *
   * @param array           $args    Query arguments.
   * @param WP_REST_Request $request Request.
   *
   * @return array
   */
  public function filter_query_loop_rest_order( $args, $request ) {
    $order = $request->get_param( PWSS::REST_ORDER_PARAM );

    return is_string( $order ) && '' !== $order ? $this->add_query_loop_order_args( (array) $args, $order ) : $args;
  }

  /**
   * The Query Loop panel, wherever blocks are edited.
   */
  public function enqueue_query_loop_assets() {
    $tree_types = $this->get_query_loop_tree_types();
    $term_taxonomies = $this->get_query_loop_term_taxonomies();
    $featured_types = $this->get_featured_service()->get_post_types();

    if ( empty( $tree_types ) && empty( $term_taxonomies ) && empty( $featured_types ) ) {
      return;
    }

    wp_enqueue_script( PWSS::HANDLE_QUERY_LOOP_JS, $this->get_asset_url( 'js/pwss-query-loop.js' ), [ 'wp-block-editor', 'wp-components', 'wp-compose', 'wp-element', 'wp-hooks' ], PWSS::VERSION, true );

    $data = [
      'orderParam' => PWSS::REST_ORDER_PARAM,
      'featuredParam' => PWSS::REST_FEATURED_PARAM,
      'treeTypes' => $tree_types,
      'termTaxonomies' => (object) $term_taxonomies,
      'featuredTypes' => $featured_types,
      'i18n' => [
        'panel' => __( 'Site Structure', 'presswell-site-structure' ),
        'order' => __( 'Order', 'presswell-site-structure' ),
        'orderDefault' => __( 'As set in Order by', 'presswell-site-structure' ),
        'orderTree' => __( 'Tree order', 'presswell-site-structure' ),
        'orderTerm' => __( 'Order within the term', 'presswell-site-structure' ),
        'orderTreeHelp' => __( 'The order set by dragging in the tree. Replaces “Order by”.', 'presswell-site-structure' ),
        'orderTermHelp' => __( 'The order set with “Order posts” for the chosen term. Replaces “Order by”.', 'presswell-site-structure' ),
        'orderTermNeedsTerm' => __( 'Choose exactly one term in the filters to use its post order.', 'presswell-site-structure' ),
        'featured' => __( 'Featured posts', 'presswell-site-structure' ),
        'include' => __( 'Include', 'presswell-site-structure' ),
        'only' => __( 'Only featured posts', 'presswell-site-structure' ),
        'leaveOut' => __( 'Leave out featured posts', 'presswell-site-structure' ),
        'onlyHelp' => __( 'Shown in their featured order.', 'presswell-site-structure' ),
      ],
    ];

    wp_add_inline_script( PWSS::HANDLE_QUERY_LOOP_JS, 'window.' . PWSS::JS_QUERY_LOOP_OBJECT . ' = ' . wp_json_encode( $data ) . ';', 'before' );
  }
}
