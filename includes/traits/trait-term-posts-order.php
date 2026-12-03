<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Order of posts within a term: an "Order posts" screen per taxonomy, its endpoints, the
 * order on the site, and keeping the order table in step with deleted posts and terms.
 */
trait PWSS_Term_Posts_Order_Trait {

  /**
   * Lazily constructed term posts query service.
   *
   * @var PWSS_Term_Posts_Query_Service|null
   */
  protected $term_posts_query_service = null;

  /**
   * Lazily constructed term posts order service.
   *
   * @var PWSS_Term_Posts_Order_Service|null
   */
  protected $term_posts_order_service = null;

  /**
   * "Order posts" screen hook suffixes, keyed by taxonomy.
   *
   * @var array<string, string>
   */
  protected $term_posts_screen_hooks = [];

  /**
   * Register hooks for post order within terms.
   */
  protected function construct_term_posts_order_trait() {
    add_filter( 'posts_clauses', [ $this, 'apply_term_posts_order_to_query' ], 10, 2 );
    add_action( 'deleted_term_relationships', [ $this, 'forget_term_relationships' ], 10, 2 );
    add_action( 'delete_term', [ $this, 'forget_deleted_term' ], 10, 2 );
    add_action( 'deleted_post', [ $this, 'forget_deleted_post' ] );

    if ( ! is_admin() ) {
      return;
    }

    add_action( 'admin_menu', [ $this, 'register_term_posts_pages' ] );
    add_filter( 'submenu_file', [ $this, 'filter_term_posts_submenu_file' ], 10, 2 );
    add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_term_posts_menu_styles' ] );
    add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_term_posts_assets' ] );
    add_action( 'admin_init', [ $this, 'register_term_posts_row_actions' ] );

    add_action( 'wp_ajax_' . PWSS::AJAX_TERM_POSTS_LOAD, [ $this, 'ajax_term_posts_load' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_TERM_POSTS_ROWS, [ $this, 'ajax_term_posts_rows' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_TERM_POSTS_MOVE, [ $this, 'ajax_term_posts_move' ] );
  }

  /**
   * Return the term posts query service.
   *
   * @return PWSS_Term_Posts_Query_Service
   */
  protected function get_term_posts_query_service() {
    if ( null === $this->term_posts_query_service ) {
      $this->term_posts_query_service = new PWSS_Term_Posts_Query_Service( $this );
    }

    return $this->term_posts_query_service;
  }

  /**
   * Return the term posts order service.
   *
   * @return PWSS_Term_Posts_Order_Service
   */
  public function get_term_posts_order_service() {
    if ( null === $this->term_posts_order_service ) {
      $this->term_posts_order_service = new PWSS_Term_Posts_Order_Service( $this, $this->get_term_posts_query_service() );
    }

    return $this->term_posts_order_service;
  }

  /**
   * Post order settings for a taxonomy, or null when ordering posts in its terms is off.
   *
   * @param string $taxonomy Taxonomy name.
   *
   * @return array{posts_front_end: bool}|null
   */
  public function get_term_posts_settings( $taxonomy ) {
    $stored = $this->get_setting( 'taxonomies', [] );

    if ( empty( $stored[ $taxonomy ]['order_posts'] ) || ! taxonomy_exists( $taxonomy ) ) {
      return null;
    }

    return [ 'posts_front_end' => ! empty( $stored[ $taxonomy ]['posts_front_end'] ) ];
  }

  /**
   * Taxonomies whose terms have a post order.
   *
   * @param array|null $settings Settings to read instead of the saved ones.
   *
   * @return string[]
   */
  public function get_term_posts_taxonomies( $settings = null ) {
    $taxonomies = null === $settings ? (array) $this->get_setting( 'taxonomies', [] ) : ( isset( $settings['taxonomies'] ) ? (array) $settings['taxonomies'] : [] );
    $enabled = [];

    foreach ( $taxonomies as $taxonomy => $row ) {
      if ( ! empty( $row['order_posts'] ) && taxonomy_exists( $taxonomy ) ) {
        $enabled[] = (string) $taxonomy;
      }
    }

    return $enabled;
  }

  /**
   * Turn on post ordering for taxonomies (the importer does this for the ones it filled).
   *
   * @param string[] $taxonomies Taxonomy names.
   */
  public function enable_term_posts_ordering( array $taxonomies ) {
    $settings = $this->settings;
    $changed = false;

    foreach ( $taxonomies as $taxonomy ) {
      $row = isset( $settings['taxonomies'][ $taxonomy ] ) ? $settings['taxonomies'][ $taxonomy ] : [ 'enabled' => false, 'replace_list' => true, 'apply_front_end' => false, 'posts_front_end' => false ];

      if ( empty( $row['order_posts'] ) ) {
        $row['order_posts'] = true;
        $settings['taxonomies'][ $taxonomy ] = $row;
        $changed = true;
      }
    }

    if ( $changed ) {
      $settings['taxonomies'] = $this->sanitize_taxonomy_settings( $settings['taxonomies'] );
      $this->update_settings( $settings );
      $this->settings = $settings;
    }
  }

  /**
   * Post types a taxonomy's post order can list.
   *
   * @param string $taxonomy Taxonomy name.
   *
   * @return WP_Post_Type[] Keyed by name.
   */
  public function get_term_posts_post_types( $taxonomy ) {
    $object = get_taxonomy( $taxonomy );
    $types = [];

    foreach ( $object ? (array) $object->object_type : [] as $post_type ) {
      $type = get_post_type_object( $post_type );

      if ( $type && $type->show_ui && 'attachment' !== $post_type ) {
        $types[ $post_type ] = $type;
      }
    }

    return $types;
  }

  /**
   * Post types of a taxonomy whose posts the current user may order.
   *
   * @param string $taxonomy Taxonomy name.
   *
   * @return WP_Post_Type[] Keyed by name.
   */
  protected function get_term_posts_orderable_types( $taxonomy ) {
    return array_filter( $this->get_term_posts_post_types( $taxonomy ), function( $type ) {
      return current_user_can( $this->get_reorder_capability( $type->name ) );
    } );
  }

  /**
   * Admin URL of a term's "Order posts" screen.
   *
   * @param WP_Term $term      Term.
   * @param string  $post_type Post type to list; empty for the taxonomy's first.
   *
   * @return string
   */
  public function get_term_posts_url( WP_Term $term, $post_type = '' ) {
    $menu_type = $this->get_term_menu_post_type( $term->taxonomy );
    $args = array_filter( [
      'post_type' => 'post' === $menu_type ? '' : $menu_type,
      'page' => PWSS::TERM_POSTS_PAGE_SLUG_PREFIX . $term->taxonomy,
      'term_id' => (int) $term->term_id,
      'object_type' => $post_type,
    ] );

    return add_query_arg( $args, admin_url( 'edit.php' ) );
  }

  /**
   * Register one "Order posts" screen per taxonomy, under the taxonomy's menu. Like the
   * term reorder screens, the submenu entry stays registered and is hidden with CSS.
   */
  public function register_term_posts_pages() {
    foreach ( $this->get_term_posts_taxonomies() as $taxonomy ) {
      $types = $this->get_term_posts_post_types( $taxonomy );

      if ( empty( $types ) ) {
        continue;
      }

      $object = get_taxonomy( $taxonomy );
      $first = reset( $types );

      /* translators: %s: taxonomy name, e.g. "Categories". */
      $title = sprintf( __( 'Order posts in %s', 'presswell-site-structure' ), $object->labels->name );

      $hook = add_submenu_page( $this->get_term_menu_parent( $taxonomy ), $title, $title, $first->cap->edit_posts, PWSS::TERM_POSTS_PAGE_SLUG_PREFIX . $taxonomy, [ $this, 'render_term_posts_page' ] );

      if ( $hook ) {
        $this->term_posts_screen_hooks[ $taxonomy ] = $hook;
      }
    }
  }

  /**
   * Hide the "Order posts" screens' own submenu entries.
   */
  public function enqueue_term_posts_menu_styles() {
    if ( empty( $this->term_posts_screen_hooks ) ) {
      return;
    }

    $this->add_admin_inline_style( '#adminmenu li:has(> a[href*="page=' . PWSS::TERM_POSTS_PAGE_SLUG_PREFIX . '"]){display:none}' );
  }

  /**
   * Taxonomy of the "Order posts" screen being shown, or an empty string.
   *
   * @return string
   */
  protected function get_current_term_posts_taxonomy() {
    global $plugin_page;

    if ( ! is_string( $plugin_page ) || 0 !== strpos( $plugin_page, PWSS::TERM_POSTS_PAGE_SLUG_PREFIX ) ) {
      return '';
    }

    $taxonomy = substr( $plugin_page, strlen( PWSS::TERM_POSTS_PAGE_SLUG_PREFIX ) );

    return in_array( $taxonomy, $this->get_term_posts_taxonomies(), true ) ? $taxonomy : '';
  }

  /**
   * Highlight the taxonomy's submenu item on its "Order posts" screen.
   *
   * @param string|null $submenu_file Submenu file.
   * @param string      $parent_file  Parent file.
   *
   * @return string|null
   */
  public function filter_term_posts_submenu_file( $submenu_file, $parent_file ) {
    $taxonomy = $this->get_current_term_posts_taxonomy();

    if ( '' === $taxonomy ) {
      return $submenu_file;
    }

    $post_type = $this->get_term_menu_post_type( $taxonomy );

    return 'edit-tags.php?taxonomy=' . $taxonomy . ( 'post' === $post_type ? '' : '&post_type=' . $post_type );
  }

  /**
   * The term and post type the "Order posts" screen was asked for.
   *
   * @param string $taxonomy Taxonomy name.
   *
   * @return array{term: WP_Term|null, post_type: string, types: WP_Post_Type[]}
   */
  protected function get_term_posts_screen_request( $taxonomy ) {
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only screen routing.
    $term_id = isset( $_GET['term_id'] ) && is_scalar( $_GET['term_id'] ) ? absint( $_GET['term_id'] ) : 0;
    $post_type = isset( $_GET['object_type'] ) && is_string( $_GET['object_type'] ) ? sanitize_key( wp_unslash( $_GET['object_type'] ) ) : '';
    // phpcs:enable
    $term = $term_id > 0 ? get_term( $term_id, $taxonomy ) : null;
    $types = $this->get_term_posts_orderable_types( $taxonomy );

    if ( ! isset( $types[ $post_type ] ) ) {
      $post_type = empty( $types ) ? '' : (string) key( $types );
    }

    return [
      'term' => $term instanceof WP_Term ? $term : null,
      'post_type' => $post_type,
      'types' => $types,
    ];
  }

  /**
   * Render an "Order posts" screen: a term picker, and the term's posts as a flat tree.
   */
  public function render_term_posts_page() {
    $taxonomy = $this->get_current_term_posts_taxonomy();
    $object = get_taxonomy( $taxonomy );

    if ( ! $object ) {
      return;
    }

    $request = $this->get_term_posts_screen_request( $taxonomy );
    $terms = get_terms( [ 'taxonomy' => $taxonomy, 'hide_empty' => false, 'orderby' => 'name', 'number' => PWSS::QUICK_EDIT_TERMS_LIMIT ] );
    $menu_type = $this->get_term_menu_post_type( $taxonomy );

    $this->render_view( 'term-posts-tree.php', [
      'taxonomy_object' => $object,
      'term' => $request['term'],
      'post_type' => $request['post_type'],
      'types' => $request['types'],
      'terms' => is_wp_error( $terms ) ? [] : $terms,
      'menu_post_type' => 'post' === $menu_type ? '' : $menu_type,
      'page_slug' => PWSS::TERM_POSTS_PAGE_SLUG_PREFIX . $taxonomy,
      'terms_url' => $this->get_term_list_url( $taxonomy ),
    ] );
  }

  /**
   * Enqueue the tree on an "Order posts" screen that has a term chosen.
   *
   * @param string $hook_suffix Current admin page.
   */
  public function enqueue_term_posts_assets( $hook_suffix ) {
    $taxonomy = array_search( $hook_suffix, $this->term_posts_screen_hooks, true );

    if ( false === $taxonomy ) {
      return;
    }

    wp_enqueue_style( PWSS::HANDLE_TREE_CSS, $this->get_asset_url( 'css/pwss-tree.css' ), [], PWSS::VERSION );

    $request = $this->get_term_posts_screen_request( $taxonomy );

    if ( ! $request['term'] || '' === $request['post_type'] ) {
      return;
    }

    $this->ensure_term_posts_schema();

    $post_type = $request['post_type'];
    $type = get_post_type_object( $post_type );

    wp_enqueue_script( PWSS::HANDLE_TREE_JS, $this->get_asset_url( 'js/pwss-tree.js' ), [ 'wp-a11y' ], PWSS::VERSION, true );

    $statuses = [];
    foreach ( $this->get_term_posts_query_service()->get_statuses( $post_type ) as $status ) {
      $status_object = get_post_status_object( $status );
      $statuses[ $status ] = $status_object ? $status_object->label : $status;
    }

    $tree_data = [
      'ajaxUrl' => admin_url( 'admin-ajax.php' ),
      'nonce' => wp_create_nonce( PWSS::NONCE_TERM_POSTS ),
      'actions' => [
        'load' => PWSS::AJAX_TERM_POSTS_LOAD,
        'rows' => PWSS::AJAX_TERM_POSTS_ROWS,
        'move' => PWSS::AJAX_TERM_POSTS_MOVE,
        'toggle' => '',
      ],
      'postType' => $post_type,
      'context' => [
        'taxonomy' => $taxonomy,
        'term_id' => (int) $request['term']->term_id,
        'object_type' => $post_type,
      ],
      'canReorder' => true,
      'nesting' => false,
      'hierarchical' => false,
      'selectable' => false,
      'thumbnails' => $this->tree_shows_thumbnails( $post_type ),
      'maxDepth' => 0,
      'expanded' => [],
      'expandAllLimit' => PWSS::EXPANDED_LIMIT,
      'rowsBatch' => PWSS::ROWS_BATCH_LIMIT,
      'editUrl' => admin_url( 'post.php?action=edit&post=' ),
      'statuses' => $statuses,
      'labels' => [
        'singular' => $type->labels->singular_name,
        'plural' => $type->labels->name,
      ],
      'flags' => [
        'password' => PWSS::TREE_FLAG_PASSWORD,
        'link' => PWSS::TREE_FLAG_LINK,
        'navHidden' => PWSS::TREE_FLAG_NAV_HIDDEN,
        'orphan' => PWSS::TREE_FLAG_ORPHAN,
        'treeHidden' => PWSS::TREE_FLAG_TREE_HIDDEN,
      ],
      'i18n' => $this->get_tree_i18n( $type->labels->not_found ),
    ];

    // JSON keeps numbers and booleans; wp_localize_script() would turn them into strings.
    wp_add_inline_script( PWSS::HANDLE_TREE_JS, 'window.' . PWSS::JS_TREE_OBJECT . ' = ' . wp_json_encode( $tree_data ) . ';', 'before' );
  }

  /**
   * Add "Order posts" to core's term table rows for taxonomies with a post order.
   */
  public function register_term_posts_row_actions() {
    foreach ( $this->get_term_posts_taxonomies() as $taxonomy ) {
      add_filter( $taxonomy . '_row_actions', [ $this, 'add_term_posts_row_action' ], 10, 2 );
    }
  }

  /**
   * Add the "Order posts" link to a term's row actions.
   *
   * @param string[] $actions Row actions.
   * @param WP_Term  $term    Term.
   *
   * @return string[]
   */
  public function add_term_posts_row_action( $actions, $term ) {
    $url = $term instanceof WP_Term ? $this->get_term_posts_action_url( $term ) : '';

    if ( '' !== $url && is_array( $actions ) ) {
      $actions['pwss_order_posts'] = sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html__( 'Order posts', 'presswell-site-structure' ) );
    }

    return $actions;
  }

  /**
   * "Order posts" URL for a term, or an empty string when the user can't order any of
   * its post types.
   *
   * @param WP_Term $term Term.
   *
   * @return string
   */
  public function get_term_posts_action_url( WP_Term $term ) {
    if ( null === $this->get_term_posts_settings( $term->taxonomy ) || empty( $this->get_term_posts_orderable_types( $term->taxonomy ) ) ) {
      return '';
    }

    return $this->get_term_posts_url( $term );
  }

  /**
   * Stop a request unless the nonce, method, term, post type, and capability check out.
   *
   * @param bool $write Whether the request changes data (POST, reorder capability).
   *
   * @return array Scope: `term_taxonomy_id`, `term_id`, `taxonomy`, `post_type`.
   */
  protected function verify_term_posts_request( $write = false ) {
    $this->verify_ajax_request( PWSS::NONCE_TERM_POSTS, $write );
    $taxonomy = $this->get_request_field( 'taxonomy' );
    $term_id = $this->get_request_field( 'term_id' );
    $post_type = $this->get_request_field( 'object_type' );

    $term = null !== $this->get_term_posts_settings( $taxonomy ) && $term_id > 0 ? get_term( $term_id, $taxonomy ) : null;
    $types = $this->get_term_posts_post_types( $taxonomy );
    $type = isset( $types[ $post_type ] ) ? $types[ $post_type ] : null;
    $capability = $type ? ( $write ? $this->get_reorder_capability( $post_type ) : $type->cap->edit_posts ) : '';

    if ( ! $term instanceof WP_Term || ! $type || ! current_user_can( $capability ) ) {
      wp_send_json_error( [ 'code' => 'pwss_forbidden', 'message' => __( 'You are not allowed to order these posts.', 'presswell-site-structure' ) ], 403 );
    }

    $this->ensure_term_posts_schema();

    return [
      'term_taxonomy_id' => (int) $term->term_taxonomy_id,
      'term_id' => (int) $term->term_id,
      'taxonomy' => $taxonomy,
      'post_type' => $post_type,
    ];
  }

  /**
   * Return a term's post list.
   */
  public function ajax_term_posts_load() {
    $scope = $this->verify_term_posts_request();
    $service = $this->get_term_posts_query_service();

    wp_send_json_success( $service->to_skeleton( $service->load_nodes( $scope ) ) );
  }

  /**
   * Return display details for rendered rows.
   */
  public function ajax_term_posts_rows() {
    $scope = $this->verify_term_posts_request();

    wp_send_json_success( [ 'rows' => $this->get_term_posts_query_service()->load_rows( $scope['post_type'], $this->get_request_field( 'ids' ) ) ] );
  }

  /**
   * Save one move in a term's post list.
   */
  public function ajax_term_posts_move() {
    $scope = $this->verify_term_posts_request( true );
    $payload = $this->get_tree_payload();

    $node_id = isset( $payload['node'] ) && is_scalar( $payload['node'] ) ? absint( $payload['node'] ) : 0;
    $siblings = isset( $payload['siblings'] ) && is_array( $payload['siblings'] ) ? array_map( 'absint', array_filter( $payload['siblings'], 'is_scalar' ) ) : [];

    $result = $this->get_term_posts_order_service()->move( $scope, $node_id, 0, $siblings, [] );

    if ( is_wp_error( $result ) ) {
      $data = $result->get_error_data();
      $this->debug_log( 'Term post order move refused', [ 'node' => $node_id, 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ] );

      wp_send_json_error( [
        'code' => $result->get_error_code(),
        'message' => $result->get_error_message(),
        'children' => isset( $data['children'] ) ? $data['children'] : null,
      ], isset( $data['status'] ) ? (int) $data['status'] : 400 );
    }

    wp_send_json_success( $result );
  }

  /**
   * The single term a query is limited to, or null.
   *
   * Matches term archives and queries with exactly one tax_query clause for one term
   * with the `IN` operator. Child terms included by a hierarchical archive have no
   * position in the parent term, so their posts sort after the ordered ones.
   *
   * @param WP_Query $query Query.
   *
   * @return WP_Term|null
   */
  protected function get_single_query_term( WP_Query $query ) {
    if ( ! $query->tax_query instanceof WP_Tax_Query ) {
      return null;
    }

    $clauses = [];

    foreach ( $query->tax_query->queries as $key => $clause ) {
      if ( 'relation' === $key ) {
        continue;
      }

      if ( ! is_array( $clause ) || ! isset( $clause['taxonomy'] ) ) {
        return null;
      }

      $clauses[] = $clause;
    }

    if ( 1 !== count( $clauses ) ) {
      return null;
    }

    $clause = $clauses[0];
    $terms = array_values( (array) $clause['terms'] );
    $operator = isset( $clause['operator'] ) ? strtoupper( (string) $clause['operator'] ) : 'IN';

    if ( 1 !== count( $terms ) || 'IN' !== $operator ) {
      return null;
    }

    $field = isset( $clause['field'] ) ? (string) $clause['field'] : 'term_id';
    $field = 'id' === $field ? 'term_id' : $field;
    $term = get_term_by( $field, $terms[0], (string) $clause['taxonomy'] );

    return $term instanceof WP_Term ? $term : null;
  }

  /**
   * Order a single-term query by the term's post order.
   *
   * Applies on the front end when the taxonomy's "use post order on site" setting is on
   * and the query has no explicit `orderby` (the flat post order counts as no order), and
   * anywhere when the query asks for `orderby => 'pwss_term_order'`.
   *
   * @param array    $clauses Query clauses.
   * @param WP_Query $query   Query.
   *
   * @return array
   */
  public function apply_term_posts_order_to_query( $clauses, $query ) {
    global $wpdb;

    if ( ! is_array( $clauses ) || ! $query instanceof WP_Query || ! $this->has_term_posts_schema() ) {
      return $clauses;
    }

    $orderby = $query->get( 'orderby' );
    $explicit = PWSS::TERM_POSTS_ORDERBY === $orderby;
    $default = ( '' === $orderby || ! empty( $query->get( PWSS::QUERY_VAR_POST_ORDER_APPLIED ) ) ) && ! is_admin() && ! $query->is_search();

    if ( ! $explicit && ! $default ) {
      return $clauses;
    }

    $term = $this->get_single_query_term( $query );

    if ( ! $term ) {
      return $clauses;
    }

    $settings = $this->get_term_posts_settings( $term->taxonomy );
    $applied = $explicit || ( null !== $settings && $settings['posts_front_end'] );

    /**
     * Filter whether a term's post order applies to a query.
     *
     * @param bool     $applied Whether it applies.
     * @param WP_Term  $term    The term the query is limited to.
     * @param WP_Query $query   Query.
     */
    if ( ! apply_filters( PWSS::FILTER_APPLY_TERM_POSTS_ORDER, $applied, $term, $query ) ) {
      return $clauses;
    }

    $table = $this->get_term_posts_table_name();

    $clauses['join'] .= $wpdb->prepare( " LEFT JOIN %i AS pwss_term_order ON ( pwss_term_order.object_id = {$wpdb->posts}.ID AND pwss_term_order.term_taxonomy_id = %d )", $table, (int) $term->term_taxonomy_id );
    $clauses['orderby'] = "pwss_term_order.position IS NULL, pwss_term_order.position ASC, {$wpdb->posts}.post_date DESC, {$wpdb->posts}.ID DESC";

    return $clauses;
  }

  /**
   * Drop positions for posts removed from terms.
   *
   * @param int   $object_id Post ID.
   * @param int[] $tt_ids    Term taxonomy IDs removed.
   */
  public function forget_term_relationships( $object_id, $tt_ids ) {
    global $wpdb;

    $tt_ids = array_filter( array_map( 'absint', (array) $tt_ids ) );

    if ( empty( $tt_ids ) || ! $this->has_term_posts_schema() ) {
      return;
    }

    $table = $this->get_term_posts_table_name();
    $placeholders = implode( ', ', array_fill( 0, count( $tt_ids ), '%d' ) );

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The %d list is built above and passed with the rest as one array.
    $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE object_id = %d AND term_taxonomy_id IN ( {$placeholders} )", array_merge( [ $table, (int) $object_id ], $tt_ids ) ) );
  }

  /**
   * Drop a deleted term's post order.
   *
   * @param int $term_id Term ID.
   * @param int $tt_id   Term taxonomy ID.
   */
  public function forget_deleted_term( $term_id, $tt_id ) {
    global $wpdb;

    if ( ! $this->has_term_posts_schema() ) {
      return;
    }

    $table = $this->get_term_posts_table_name();

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup of the plugin's own table.
    $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE term_taxonomy_id = %d', $table, (int) $tt_id ) );
  }

  /**
   * Drop a deleted post's positions.
   *
   * @param int $post_id Post ID.
   */
  public function forget_deleted_post( $post_id ) {
    global $wpdb;

    if ( ! $this->has_term_posts_schema() ) {
      return;
    }

    $table = $this->get_term_posts_table_name();

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup of the plugin's own table.
    $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE object_id = %d', $table, (int) $post_id ) );
  }
}
