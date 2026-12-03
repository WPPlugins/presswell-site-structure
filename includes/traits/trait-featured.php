<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Featured posts: the star in post lists and trees, the editor checkbox, the "Featured"
 * screen that arranges them, and the `pwss_featured` query argument behind the Featured
 * Posts block (a Query Loop variation).
 */
trait PWSS_Featured_Trait {

  /**
   * Lazily constructed featured service.
   *
   * @var PWSS_Featured_Service|null
   */
  protected $featured_service = null;

  /**
   * Lazily constructed featured list query service.
   *
   * @var PWSS_Featured_Query_Service|null
   */
  protected $featured_query_service = null;

  /**
   * "Featured" screen hook suffixes, keyed by post type.
   *
   * @var array<string, string>
   */
  protected $featured_screen_hooks = [];

  /**
   * Register featured post hooks, only while the feature is on.
   */
  protected function construct_featured_trait() {
    if ( ! $this->is_feature_enabled( 'featured' ) ) {
      return;
    }

    add_action( 'pre_get_posts', [ $this, 'apply_featured_to_query' ], 5 );
    add_filter( 'query_loop_block_query_vars', [ $this, 'filter_featured_query_loop_vars' ], 10, 2 );
    add_action( 'rest_api_init', [ $this, 'register_featured_rest' ] );
    add_action( 'enqueue_block_editor_assets', [ $this, 'enqueue_featured_editor_assets' ] );

    if ( ! is_admin() ) {
      return;
    }

    add_action( 'admin_menu', [ $this, 'register_featured_pages' ] );
    add_action( 'admin_init', [ $this, 'register_featured_list_hooks' ] );
    add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_featured_assets' ], 20 );
    add_action( 'admin_notices', [ $this, 'render_featured_notice' ] );
    add_action( 'post_submitbox_misc_actions', [ $this, 'render_featured_classic_field' ] );
    add_action( 'save_post', [ $this, 'save_featured_classic_field' ], 10, 2 );
    add_filter( PWSS::FILTER_TREE_NODE, [ $this, 'add_featured_tree_details' ], 10, 2 );

    add_action( 'wp_ajax_' . PWSS::AJAX_FEATURED_TOGGLE, [ $this, 'ajax_featured_toggle' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_FEATURED_BULK, [ $this, 'ajax_featured_bulk' ] );
    add_filter( 'removable_query_args', [ $this, 'add_featured_removable_query_args' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_FEATURED_LOAD, [ $this, 'ajax_featured_load' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_FEATURED_ROWS, [ $this, 'ajax_featured_rows' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_FEATURED_MOVE, [ $this, 'ajax_featured_move' ] );
  }

  /**
   * Return the featured service.
   *
   * @return PWSS_Featured_Service
   */
  public function get_featured_service() {
    if ( null === $this->featured_service ) {
      $this->featured_service = new PWSS_Featured_Service( $this );
    }

    return $this->featured_service;
  }

  /**
   * Return the featured list query service.
   *
   * @return PWSS_Featured_Query_Service
   */
  protected function get_featured_query_service() {
    if ( null === $this->featured_query_service ) {
      $this->featured_query_service = new PWSS_Featured_Query_Service( $this );
    }

    return $this->featured_query_service;
  }

  /**
   * Rows for the Featured tab: every post type with an admin screen.
   *
   * @return array[]
   */
  public function get_featured_settings_rows() {
    $settings = (array) $this->get_setting( 'featured', [] );
    $rows = [];

    foreach ( get_post_types( [ 'show_ui' => true ], 'objects' ) as $post_type => $object ) {
      if ( in_array( $post_type, [ 'attachment', 'wp_block', 'wp_navigation', 'wp_template', 'wp_template_part' ], true ) ) {
        continue;
      }

      $enabled = isset( $settings[ $post_type ] );

      $rows[] = [
        'post_type' => (string) $post_type,
        'label' => $object->labels->name,
        'enabled' => $enabled,
        'limit' => $enabled ? (int) $settings[ $post_type ]['limit'] : 0,
        'manual_order' => ! $enabled || $this->get_featured_service()->is_manually_ordered( $post_type ),
        'count' => $enabled && $this->is_feature_enabled( 'featured' ) ? count( $this->get_featured_service()->get_ids( $post_type ) ) : 0,
        'screen_url' => $enabled ? $this->get_featured_screen_url( $post_type ) : '',
      ];
    }

    return $rows;
  }

  /**
   * Admin URL of a post type's "Featured" screen.
   *
   * @param string $post_type Post type name.
   *
   * @return string
   */
  public function get_featured_screen_url( $post_type ) {
    $args = 'post' === $post_type ? [] : [ 'post_type' => $post_type ];

    return add_query_arg( array_merge( $args, [ 'page' => PWSS::FEATURED_PAGE_SLUG_PREFIX . $post_type ] ), admin_url( 'edit.php' ) );
  }

  /**
   * Whether a value asks for featured posts only.
   *
   * @param mixed $value Query value.
   *
   * @return string `only`, `exclude`, or ''.
   */
  protected function get_featured_query_mode( $value ) {
    if ( 'exclude' === $value ) {
      return 'exclude';
    }

    if ( true === $value || 1 === $value || in_array( $value, [ '1', 'true', 'yes', 'only' ], true ) ) {
      return 'only';
    }

    return '';
  }

  /**
   * Apply `pwss_featured` to a query: `true` (or 'only') for featured posts only, in
   * their featured order unless the query sets another; 'exclude' to leave them out.
   * `'orderby' => 'pwss_featured'` also limits a query to featured posts.
   *
   * @param WP_Query $query Query.
   */
  public function apply_featured_to_query( $query ) {
    if ( ! $query instanceof WP_Query ) {
      return;
    }

    $this->maybe_apply_featured_list_view( $query );

    $orderby = $query->get( 'orderby' );
    $by_featured = PWSS::FEATURED_ORDERBY === $orderby;
    $mode = $by_featured ? 'only' : $this->get_featured_query_mode( $query->get( PWSS::QUERY_VAR_FEATURED ) );

    if ( '' === $mode ) {
      return;
    }

    $clause = 'only' === $mode
      ? [ 'key' => PWSS::META_FEATURED, 'compare' => 'EXISTS', 'type' => 'SIGNED' ]
      : [ 'key' => PWSS::META_FEATURED, 'compare' => 'NOT EXISTS' ];

    $meta_query = $query->get( 'meta_query' );
    $meta_query = is_array( $meta_query ) && ! empty( $meta_query ) ? [ 'relation' => 'AND', $meta_query, PWSS::FEATURED_ORDERBY => $clause ] : [ PWSS::FEATURED_ORDERBY => $clause ];
    $query->set( 'meta_query', $meta_query );

    if ( 'only' !== $mode ) {
      return;
    }

    // Sticky posts would otherwise be put in front of the featured order.
    $query->set( 'ignore_sticky_posts', true );

    if ( ! $this->uses_featured_order( $query->get( 'post_type' ) ) ) {
      // Types without a hand-set order: asking for it gives the type's own order (the
      // tree order when it applies on the site, otherwise newest first).
      if ( $by_featured ) {
        $query->set( 'orderby', '' );
      }

      return;
    }

    if ( empty( $orderby ) || $by_featured ) {
      $query->set( 'orderby', [ PWSS::FEATURED_ORDERBY => 'ASC', 'date' => 'DESC' ] );
    }
  }

  /**
   * Whether a query's post types use the featured order: any of them arranged by hand.
   *
   * @param string|string[] $post_type Query post type; empty means posts.
   *
   * @return bool
   */
  protected function uses_featured_order( $post_type ) {
    $post_types = array_filter( (array) $post_type );

    if ( empty( $post_types ) ) {
      $post_types = [ 'post' ];
    }

    if ( in_array( 'any', $post_types, true ) ) {
      return true;
    }

    foreach ( $post_types as $type ) {
      if ( $this->get_featured_service()->is_manually_ordered( (string) $type ) ) {
        return true;
      }
    }

    return false;
  }

  /**
   * The list table's "Featured" view: `&pwss_featured=1` on edit.php shows the featured
   * posts, in their order unless a column sort is chosen.
   *
   * @param WP_Query $query Query.
   */
  protected function maybe_apply_featured_list_view( WP_Query $query ) {
    global $pagenow;

    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list filter.
    if ( ! is_admin() || 'edit.php' !== $pagenow || ! $query->is_main_query() || empty( $_GET[ PWSS::FEATURED_LIST_ARG ] ) ) {
      return;
    }

    $post_type = (string) $query->get( 'post_type' );

    if ( ! $this->get_featured_service()->is_enabled_for( '' === $post_type ? 'post' : $post_type ) ) {
      return;
    }

    $query->set( PWSS::QUERY_VAR_FEATURED, 1 );

    if ( empty( $_GET['orderby'] ) ) {
      $query->set( 'orderby', PWSS::FEATURED_ORDERBY );
    }
    // phpcs:enable
  }

  /**
   * Front end of the Featured Posts block: a Query Loop with `query.pwssFeatured`.
   *
   * @param array    $query Query vars.
   * @param WP_Block $block Post Template block.
   *
   * @return array
   */
  public function filter_featured_query_loop_vars( $query, $block ) {
    $context = isset( $block->context['query'] ) && is_array( $block->context['query'] ) ? $block->context['query'] : [];

    if ( ! empty( $context['inherit'] ) || empty( $context[ PWSS::REST_FEATURED_PARAM ] ) ) {
      return $query;
    }

    return $this->add_featured_query_args( (array) $query, $context[ PWSS::REST_FEATURED_PARAM ] );
  }

  /**
   * Add featured arguments to a query: 'only' orders by the featured order, which is the
   * point of a featured list. A type that isn't arranged by hand uses its tree order when
   * that applies on the site, otherwise the block's own order. 'exclude' leaves the
   * featured posts out.
   *
   * @param array  $args  Query arguments.
   * @param string $value 'only' or 'exclude'.
   *
   * @return array
   */
  protected function add_featured_query_args( array $args, $value ) {
    $mode = $this->get_featured_query_mode( $value );

    if ( 'only' === $mode ) {
      $args[ PWSS::QUERY_VAR_FEATURED ] = 1;

      $post_type = isset( $args['post_type'] ) ? $args['post_type'] : 'post';

      if ( $this->uses_featured_order( $post_type ) ) {
        $args['orderby'] = PWSS::FEATURED_ORDERBY;
      } elseif ( is_string( $post_type ) && $this->is_tree_order_applied( $post_type ) ) {
        $args = $this->add_query_loop_order_args( $args, 'tree' );
      }
    } elseif ( 'exclude' === $mode ) {
      $args[ PWSS::QUERY_VAR_FEATURED ] = 'exclude';
    }

    return $args;
  }

  /**
   * REST: the `pwss_featured` field (editor checkbox) and the `pwssFeatured` collection
   * parameter (editor previews of the Featured Posts block), per enabled post type.
   */
  public function register_featured_rest() {
    foreach ( $this->get_featured_service()->get_post_types() as $post_type ) {
      register_rest_field( $post_type, PWSS::REST_FEATURED_FIELD, [
        'get_callback' => [ $this, 'get_featured_rest_field' ],
        'update_callback' => [ $this, 'update_featured_rest_field' ],
        'schema' => [
          'description' => __( 'Whether the post is featured. Null for users who cannot feature it.', 'presswell-site-structure' ),
          'type' => [ 'boolean', 'null' ],
          'context' => [ 'edit' ],
        ],
      ] );

      add_filter( 'rest_' . $post_type . '_query', [ $this, 'filter_featured_rest_query' ], 10, 2 );
    }
  }

  /**
   * REST read: featured or not, or null when the user can't change it.
   *
   * @param array $object Prepared post data.
   *
   * @return bool|null
   */
  public function get_featured_rest_field( $object ) {
    $post_id = isset( $object['id'] ) ? (int) $object['id'] : 0;

    return $post_id > 0 && $this->get_featured_service()->can_feature( $post_id ) ? $this->get_featured_service()->is_featured( $post_id ) : null;
  }

  /**
   * REST write: feature or unfeature the post.
   *
   * @param bool|null $value Submitted value.
   * @param WP_Post   $post  Post being saved.
   *
   * @return true|WP_Error|null
   */
  public function update_featured_rest_field( $value, $post ) {
    if ( null === $value || ! $post instanceof WP_Post ) {
      return null;
    }

    $service = $this->get_featured_service();

    if ( (bool) $value === $service->is_featured( $post->ID ) ) {
      return true;
    }

    if ( ! $service->can_feature( $post ) ) {
      return new WP_Error( 'pwss_forbidden', __( 'You are not allowed to feature this post.', 'presswell-site-structure' ), [ 'status' => 403 ] );
    }

    $result = $service->set( $post->ID, (bool) $value );

    return is_wp_error( $result ) ? $result : true;
  }

  /**
   * REST collections: `pwssFeatured=only|exclude` (sent by the Query Loop editor preview).
   *
   * @param array           $args    Query arguments.
   * @param WP_REST_Request $request Request.
   *
   * @return array
   */
  public function filter_featured_rest_query( $args, $request ) {
    $value = $request->get_param( PWSS::REST_FEATURED_PARAM );

    return is_string( $value ) && '' !== $value ? $this->add_featured_query_args( (array) $args, $value ) : $args;
  }

  /**
   * Admin menu parent for a post type's screens, or '' when it has no menu of its own.
   *
   * @param string $post_type Post type name.
   *
   * @return string
   */
  protected function get_featured_menu_parent( $post_type ) {
    $object = get_post_type_object( $post_type );

    if ( ! $object || ! $object->show_ui || ! $object->show_in_menu ) {
      return '';
    }

    if ( is_string( $object->show_in_menu ) ) {
      return $object->show_in_menu;
    }

    return 'post' === $post_type ? 'edit.php' : 'edit.php?post_type=' . $post_type;
  }

  /**
   * Register a "Featured" screen under each enabled post type's menu.
   */
  public function register_featured_pages() {
    $service = $this->get_featured_service();

    foreach ( $service->get_post_types() as $post_type ) {
      $parent = $this->get_featured_menu_parent( $post_type );
      $object = get_post_type_object( $post_type );

      if ( '' === $parent || ! $object ) {
        continue;
      }

      /* translators: %s: post type name, e.g. "Posts". */
      $title = sprintf( __( 'Featured %s', 'presswell-site-structure' ), $object->labels->name );
      $hook = add_submenu_page( $parent, $title, __( 'Featured', 'presswell-site-structure' ), $service->get_capability( $post_type ), PWSS::FEATURED_PAGE_SLUG_PREFIX . $post_type, [ $this, 'render_featured_page' ] );

      if ( $hook ) {
        $this->featured_screen_hooks[ $post_type ] = $hook;
      }
    }
  }

  /**
   * Post type of the "Featured" screen being shown, or ''.
   *
   * @return string
   */
  protected function get_current_featured_post_type() {
    global $plugin_page;

    if ( ! is_string( $plugin_page ) || 0 !== strpos( $plugin_page, PWSS::FEATURED_PAGE_SLUG_PREFIX ) ) {
      return '';
    }

    $post_type = substr( $plugin_page, strlen( PWSS::FEATURED_PAGE_SLUG_PREFIX ) );

    return $this->get_featured_service()->is_enabled_for( $post_type ) ? $post_type : '';
  }

  /**
   * Render a "Featured" screen: the featured posts as a flat tree to arrange.
   */
  public function render_featured_page() {
    $post_type = $this->get_current_featured_post_type();
    $object = get_post_type_object( $post_type );

    if ( ! $object ) {
      return;
    }

    $service = $this->get_featured_service();

    $this->render_view( 'featured-tree.php', [
      'post_type_object' => $object,
      'count' => count( $service->get_ids( $post_type ) ),
      'limit' => $service->get_limit( $post_type ),
      'manual_order' => $service->is_manually_ordered( $post_type ),
      'tree_order' => $this->is_tree_order_applied( $post_type ),
      'list_url' => $this->get_list_url( $post_type ),
      'can_settings' => current_user_can( 'manage_options' ),
    ] );
  }

  /**
   * Hooks for each enabled post type's list table: the star column and the "Featured" view.
   */
  public function register_featured_list_hooks() {
    foreach ( $this->get_featured_service()->get_post_types() as $post_type ) {
      // Late, so themes that rebuild the column list don't drop the star.
      add_filter( 'manage_' . $post_type . '_posts_columns', [ $this, 'add_featured_column' ], PHP_INT_MAX );
      add_action( 'manage_' . $post_type . '_posts_custom_column', [ $this, 'render_featured_column' ], 10, 2 );
      add_filter( 'views_edit-' . $post_type, [ $this, 'add_featured_view_link' ] );
      add_filter( 'bulk_actions-edit-' . $post_type, [ $this, 'add_featured_bulk_actions' ] );
      add_filter( 'handle_bulk_actions-edit-' . $post_type, [ $this, 'handle_featured_bulk_action' ], 10, 3 );
    }
  }

  /**
   * Add "Feature" and "Remove from featured" to the list table's bulk actions.
   *
   * @param string[] $actions Bulk actions.
   *
   * @return string[]
   */
  public function add_featured_bulk_actions( $actions ) {
    $screen = get_current_screen();

    if ( ! $screen || empty( $screen->post_type ) || ! current_user_can( $this->get_featured_service()->get_capability( $screen->post_type ) ) ) {
      return $actions;
    }

    $actions = is_array( $actions ) ? $actions : [];
    $actions[ PWSS::BULK_FEATURE ] = __( 'Feature', 'presswell-site-structure' );
    $actions[ PWSS::BULK_UNFEATURE ] = __( 'Remove from featured', 'presswell-site-structure' );

    return $actions;
  }

  /**
   * Run a featured bulk action from the list table (core checked the nonce), and carry
   * its notice to the next screen.
   *
   * @param string $redirect Redirect URL.
   * @param string $action   Bulk action.
   * @param int[]  $post_ids Selected posts.
   *
   * @return string
   */
  public function handle_featured_bulk_action( $redirect, $action, $post_ids ) {
    if ( ! in_array( $action, [ PWSS::BULK_FEATURE, PWSS::BULK_UNFEATURE ], true ) ) {
      return $redirect;
    }

    $result = $this->get_featured_service()->set_many( (array) $post_ids, PWSS::BULK_FEATURE === $action );
    set_transient( PWSS::KEY . '_featured_bulk_' . get_current_user_id(), [ 'message' => $result['message'], 'warning' => ! empty( $result['refused'] ) ], MINUTE_IN_SECONDS * 5 );

    return add_query_arg( PWSS::FEATURED_BULK_NOTICE_ARG, 1, $redirect );
  }

  /**
   * Keep the bulk notice argument out of the address bar after it's shown.
   *
   * @param string[] $args Removable query arguments.
   *
   * @return string[]
   */
  public function add_featured_removable_query_args( $args ) {
    $args[] = PWSS::FEATURED_BULK_NOTICE_ARG;

    return $args;
  }

  /**
   * Add the star column after the title.
   *
   * @param string[] $columns Columns.
   *
   * @return string[]
   */
  public function add_featured_column( $columns ) {
    $columns = is_array( $columns ) ? $columns : [];
    $label = '<span class="dashicons dashicons-star-filled" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( 'Featured', 'presswell-site-structure' ) . '</span>';
    $result = [];

    foreach ( $columns as $key => $value ) {
      $result[ $key ] = $value;

      if ( 'title' === $key ) {
        $result['pwss_featured'] = $label;
      }
    }

    if ( ! isset( $result['pwss_featured'] ) ) {
      $result['pwss_featured'] = $label;
    }

    return $result;
  }

  /**
   * Print a row's star: a toggle for users who can feature the post.
   *
   * @param string $column  Column key.
   * @param int    $post_id Post ID.
   */
  public function render_featured_column( $column, $post_id ) {
    if ( 'pwss_featured' !== $column ) {
      return;
    }

    $service = $this->get_featured_service();
    $featured = $service->is_featured( $post_id );
    $icon = $featured ? 'dashicons-star-filled' : 'dashicons-star-empty';

    if ( ! $service->can_feature( $post_id ) ) {
      if ( $featured ) {
        printf( '<span class="dashicons %1$s" title="%2$s"></span><span class="screen-reader-text">%2$s</span>', esc_attr( $icon ), esc_attr__( 'Featured', 'presswell-site-structure' ) );
      }

      return;
    }

    printf(
      '<button type="button" class="button-link pwss-featured-toggle" data-id="%1$d" aria-pressed="%2$s" aria-label="%3$s"><span class="dashicons %4$s" aria-hidden="true"></span></button>',
      (int) $post_id,
      $featured ? 'true' : 'false',
      /* translators: %s: post title. */
      esc_attr( sprintf( __( 'Featured: %s', 'presswell-site-structure' ), wp_strip_all_tags( get_the_title( $post_id ) ) ) ),
      esc_attr( $icon )
    );
  }

  /**
   * Add "Featured (n)" to the list table's views.
   *
   * @param string[] $views Views.
   *
   * @return string[]
   */
  public function add_featured_view_link( $views ) {
    $screen = get_current_screen();

    if ( ! $screen || empty( $screen->post_type ) ) {
      return $views;
    }

    $count = count( $this->get_featured_service()->get_ids( $screen->post_type ) );
    $args = 'post' === $screen->post_type ? [] : [ 'post_type' => $screen->post_type ];
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view state.
    $current = ! empty( $_GET[ PWSS::FEATURED_LIST_ARG ] );

    $views = is_array( $views ) ? $views : [];
    $views['pwss_featured'] = sprintf(
      '<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
      esc_url( add_query_arg( array_merge( $args, [ PWSS::FEATURED_LIST_ARG => 1 ] ), admin_url( 'edit.php' ) ) ),
      $current ? ' class="current" aria-current="page"' : '',
      esc_html__( 'Featured', 'presswell-site-structure' ),
      esc_html( number_format_i18n( $count ) )
    );

    return $views;
  }

  /**
   * Add featured details to tree rows of enabled post types.
   *
   * @param array   $row  Row details.
   * @param WP_Post $post Post.
   *
   * @return array
   */
  public function add_featured_tree_details( $row, $post ) {
    if ( ! is_array( $row ) || ! $post instanceof WP_Post || ! $this->get_featured_service()->is_enabled_for( $post->post_type ) ) {
      return $row;
    }

    $featured = $this->get_featured_service()->is_featured( $post->ID );
    $row['featured'] = $featured;
    $row['can_feature'] = $this->get_featured_service()->can_feature( $post );

    // A star toggle beside the actions menu, as in the list; a plain star for others.
    if ( $row['can_feature'] ) {
      $row['buttons'] = array_merge( isset( $row['buttons'] ) ? (array) $row['buttons'] : [], [ [
        'key' => 'featured',
        'icon' => $featured ? 'star-filled' : 'star-empty',
        'label' => $featured ? __( 'Remove from featured', 'presswell-site-structure' ) : __( 'Feature', 'presswell-site-structure' ),
        'pressed' => $featured,
      ] ] );
    } elseif ( $featured ) {
      $row['icons'] = array_merge( isset( $row['icons'] ) ? (array) $row['icons'] : [], [ [ 'icon' => 'star-filled', 'label' => __( 'Featured', 'presswell-site-structure' ) ] ] );
    }

    return $row;
  }

  /**
   * Load the star script on list tables, trees, and the "Featured" screen of enabled types.
   *
   * @param string $hook_suffix Current admin page.
   */
  public function enqueue_featured_assets( $hook_suffix ) {
    $service = $this->get_featured_service();
    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    $featured_type = array_search( $hook_suffix, $this->featured_screen_hooks, true );
    $tree_type = array_search( $hook_suffix, isset( $this->tree_screen_hooks ) ? (array) $this->tree_screen_hooks : [], true );
    $mode = '';
    $post_type = '';

    if ( false !== $featured_type ) {
      $mode = 'featured';
      $post_type = $featured_type;
    } elseif ( false !== $tree_type && $service->is_enabled_for( $tree_type ) ) {
      $mode = 'tree';
      $post_type = $tree_type;
    } elseif ( 'edit.php' === $hook_suffix && $screen && $service->is_enabled_for( $screen->post_type ) ) {
      $mode = 'list';
      $post_type = $screen->post_type;
    }

    if ( '' === $mode ) {
      return;
    }

    wp_enqueue_style( PWSS::HANDLE_FEATURED_CSS, $this->get_asset_url( 'css/pwss-featured.css' ), [], PWSS::VERSION );

    if ( 'featured' === $mode ) {
      $this->enqueue_featured_tree( $post_type );
    }

    $deps = 'list' === $mode ? [ 'wp-a11y' ] : [ PWSS::HANDLE_TREE_JS ];
    wp_enqueue_script( PWSS::HANDLE_FEATURED_JS, $this->get_asset_url( 'js/pwss-featured.js' ), $deps, PWSS::VERSION, true );

    $data = [
      'mode' => $mode,
      'ajaxUrl' => admin_url( 'admin-ajax.php' ),
      'nonce' => wp_create_nonce( PWSS::NONCE_FEATURED ),
      'action' => PWSS::AJAX_FEATURED_TOGGLE,
      'bulkAction' => PWSS::AJAX_FEATURED_BULK,
      'postType' => $post_type,
      'i18n' => [
        'feature' => __( 'Feature', 'presswell-site-structure' ),
        'unfeature' => __( 'Remove from featured', 'presswell-site-structure' ),
        'featured' => __( 'Featured', 'presswell-site-structure' ),
        /* translators: %s: post title. */
        'nowFeatured' => __( '“%s” is featured.', 'presswell-site-structure' ),
        /* translators: %s: post title. */
        'noLongerFeatured' => __( '“%s” is no longer featured.', 'presswell-site-structure' ),
        'failed' => __( 'The change was not saved. Try again.', 'presswell-site-structure' ),
        'bulkFeature' => __( 'Feature', 'presswell-site-structure' ),
        'bulkUnfeature' => __( 'Remove from featured', 'presswell-site-structure' ),
      ],
    ];

    wp_add_inline_script( PWSS::HANDLE_FEATURED_JS, 'window.' . PWSS::JS_FEATURED_OBJECT . ' = ' . wp_json_encode( $data ) . ';', 'before' );
  }

  /**
   * The tree on a "Featured" screen: a flat, sortable list of the featured posts.
   *
   * @param string $post_type Post type name.
   */
  protected function enqueue_featured_tree( $post_type ) {
    $type = get_post_type_object( $post_type );

    if ( ! $type ) {
      return;
    }

    wp_enqueue_style( PWSS::HANDLE_TREE_CSS, $this->get_asset_url( 'css/pwss-tree.css' ), [], PWSS::VERSION );
    wp_enqueue_script( PWSS::HANDLE_TREE_JS, $this->get_asset_url( 'js/pwss-tree.js' ), [ 'wp-a11y' ], PWSS::VERSION, true );

    $statuses = [];
    foreach ( $this->get_featured_query_service()->get_statuses( $post_type ) as $status ) {
      $status_object = get_post_status_object( $status );
      $statuses[ $status ] = $status_object ? $status_object->label : $status;
    }

    $tree_data = [
      'ajaxUrl' => admin_url( 'admin-ajax.php' ),
      'nonce' => wp_create_nonce( PWSS::NONCE_FEATURED ),
      'actions' => [
        'load' => PWSS::AJAX_FEATURED_LOAD,
        'rows' => PWSS::AJAX_FEATURED_ROWS,
        'move' => PWSS::AJAX_FEATURED_MOVE,
        'toggle' => '',
      ],
      'postType' => $post_type,
      'canReorder' => $this->get_featured_service()->is_manually_ordered( $post_type ),
      'nesting' => false,
      'hierarchical' => false,
      'selectable' => false,
      'thumbnails' => $this->tree_shows_thumbnails( $post_type ) || post_type_supports( $post_type, 'thumbnail' ),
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
      /* translators: %s: post type name, e.g. "Posts". */
      'i18n' => $this->get_tree_i18n( sprintf( __( 'No featured %s yet.', 'presswell-site-structure' ), $type->labels->name ) ),
    ];

    wp_add_inline_script( PWSS::HANDLE_TREE_JS, 'window.' . PWSS::JS_TREE_OBJECT . ' = ' . wp_json_encode( $tree_data ) . ';', 'before' );
  }

  /**
   * Stop an AJAX request unless the nonce, method, post type, and capability check out.
   *
   * @param bool $write Whether the request changes data.
   *
   * @return string Post type.
   */
  protected function verify_featured_request( $write = false ) {
    $this->verify_ajax_request( PWSS::NONCE_FEATURED, $write );
    $post_type = $this->get_request_field( 'post_type' );
    $service = $this->get_featured_service();

    if ( ! $service->is_enabled_for( $post_type ) || ! current_user_can( $service->get_capability( $post_type ) ) ) {
      wp_send_json_error( [ 'code' => 'pwss_forbidden', 'message' => __( 'You are not allowed to arrange these posts.', 'presswell-site-structure' ) ], 403 );
    }

    return $post_type;
  }

  /**
   * Feature or unfeature one post (list star, tree action, arrange screen).
   */
  public function ajax_featured_toggle() {
    if ( ! check_ajax_referer( PWSS::NONCE_FEATURED, 'nonce', false ) ) {
      wp_send_json_error( [ 'code' => 'pwss_bad_nonce', 'message' => __( 'Your session expired. Reload the page and try again.', 'presswell-site-structure' ) ], 403 );
    }

    $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

    if ( 'POST' !== $method ) {
      wp_send_json_error( [ 'code' => 'pwss_bad_method', 'message' => __( 'Invalid request method.', 'presswell-site-structure' ) ], 405 );
    }

    // phpcs:disable WordPress.Security.NonceVerification.Missing -- check_ajax_referer() ran above.
    $post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
    $featured = isset( $_POST['featured'] ) && '1' === sanitize_key( wp_unslash( $_POST['featured'] ) );
    // phpcs:enable

    $service = $this->get_featured_service();

    if ( ! $service->can_feature( $post_id ) ) {
      wp_send_json_error( [ 'code' => 'pwss_forbidden', 'message' => __( 'You are not allowed to feature this post.', 'presswell-site-structure' ) ], 403 );
    }

    $result = $service->set( $post_id, $featured );

    if ( is_wp_error( $result ) ) {
      $data = $result->get_error_data();
      wp_send_json_error( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ], isset( $data['status'] ) ? (int) $data['status'] : 400 );
    }

    $post_type = get_post_type( $post_id );

    wp_send_json_success( array_merge( $result, [
      'count' => count( $service->get_ids( $post_type ) ),
      'limit' => $service->get_limit( $post_type ),
    ] ) );
  }

  /**
   * Feature or unfeature the posts selected in a tree.
   */
  public function ajax_featured_bulk() {
    if ( ! check_ajax_referer( PWSS::NONCE_FEATURED, 'nonce', false ) ) {
      wp_send_json_error( [ 'code' => 'pwss_bad_nonce', 'message' => __( 'Your session expired. Reload the page and try again.', 'presswell-site-structure' ) ], 403 );
    }

    $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

    if ( 'POST' !== $method ) {
      wp_send_json_error( [ 'code' => 'pwss_bad_method', 'message' => __( 'Invalid request method.', 'presswell-site-structure' ) ], 405 );
    }

    // phpcs:disable WordPress.Security.NonceVerification.Missing -- check_ajax_referer() ran above.
    $raw_ids = isset( $_POST['ids'] ) ? sanitize_text_field( wp_unslash( $_POST['ids'] ) ) : '';
    $featured = isset( $_POST['featured'] ) && '1' === sanitize_key( wp_unslash( $_POST['featured'] ) );
    // phpcs:enable

    $ids = array_slice( array_filter( array_map( 'absint', explode( ',', $raw_ids ) ) ), 0, PWSS::ROWS_BATCH_LIMIT * 5 );

    if ( empty( $ids ) ) {
      wp_send_json_error( [ 'code' => 'pwss_empty', 'message' => __( 'Nothing was selected.', 'presswell-site-structure' ) ], 400 );
    }

    wp_send_json_success( $this->get_featured_service()->set_many( $ids, $featured ) );
  }

  /**
   * Return a featured list.
   */
  public function ajax_featured_load() {
    $post_type = $this->verify_featured_request();
    $service = $this->get_featured_query_service();

    wp_send_json_success( $service->to_skeleton( $service->load_nodes( $post_type ) ) );
  }

  /**
   * Return display details for rendered rows.
   */
  public function ajax_featured_rows() {
    $post_type = $this->verify_featured_request();

    wp_send_json_success( [ 'rows' => $this->get_featured_query_service()->load_rows( $post_type, $this->get_request_field( 'ids' ) ) ] );
  }

  /**
   * Save one move in a featured list.
   */
  public function ajax_featured_move() {
    $post_type = $this->verify_featured_request( true );

    if ( ! $this->get_featured_service()->is_manually_ordered( $post_type ) ) {
      wp_send_json_error( [ 'code' => 'pwss_featured_unordered', 'message' => __( 'These featured posts are shown by date.', 'presswell-site-structure' ) ], 400 );
    }

    $payload = $this->get_tree_payload();

    $node_id = isset( $payload['node'] ) && is_scalar( $payload['node'] ) ? absint( $payload['node'] ) : 0;
    $siblings = isset( $payload['siblings'] ) && is_array( $payload['siblings'] ) ? array_map( 'absint', array_filter( $payload['siblings'], 'is_scalar' ) ) : [];

    $result = ( new PWSS_Featured_Order_Service( $this, $this->get_featured_query_service() ) )->move( $post_type, $node_id, 0, $siblings, [] );

    if ( is_wp_error( $result ) ) {
      $data = $result->get_error_data();
      $this->debug_log( 'Featured move refused', [ 'node' => $node_id, 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ] );

      wp_send_json_error( [
        'code' => $result->get_error_code(),
        'message' => $result->get_error_message(),
        'children' => isset( $data['children'] ) ? $data['children'] : null,
      ], isset( $data['status'] ) ? (int) $data['status'] : 400 );
    }

    wp_send_json_success( $result );
  }

  /**
   * Block editor: the Featured Posts variation everywhere, and the "Featured" checkbox
   * when editing a post the user can feature. The Query Loop choice is in the Query Loop
   * panel (PWSS_Query_Loop_Trait).
   */
  public function enqueue_featured_editor_assets() {
    $service = $this->get_featured_service();
    $types = $service->get_post_types();

    if ( empty( $types ) ) {
      return;
    }

    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    $post_type = $screen && ! empty( $screen->post_type ) ? $screen->post_type : '';

    wp_enqueue_script( PWSS::HANDLE_FEATURED_EDITOR_JS, $this->get_asset_url( 'js/pwss-featured-editor.js' ), [ 'wp-blocks', 'wp-components', 'wp-data', 'wp-element', 'wp-plugins' ], PWSS::VERSION, true );

    $choices = [];
    foreach ( $types as $type ) {
      $object = get_post_type_object( $type );
      $choices[] = [ 'name' => $type, 'label' => $object ? $object->labels->name : $type ];
    }

    $data = [
      'field' => PWSS::REST_FEATURED_FIELD,
      'param' => PWSS::REST_FEATURED_PARAM,
      'postTypes' => $choices,
      'editing' => in_array( $post_type, $types, true ) && current_user_can( $service->get_capability( $post_type ) ),
      'limit' => '' !== $post_type ? $service->get_limit( $post_type ) : 0,
      'i18n' => [
        'variationTitle' => __( 'Featured Posts', 'presswell-site-structure' ),
        'variationDescription' => __( 'Show featured posts in the order set on their Featured screen.', 'presswell-site-structure' ),
        'noResults' => __( 'No featured posts.', 'presswell-site-structure' ),
        'checkbox' => __( 'Featured', 'presswell-site-structure' ),
        'replaceHelp' => __( 'Featuring this replaces the featured post.', 'presswell-site-structure' ),
      ],
    ];

    wp_add_inline_script( PWSS::HANDLE_FEATURED_EDITOR_JS, 'window.' . PWSS::JS_FEATURED_EDITOR_OBJECT . ' = ' . wp_json_encode( $data ) . ';', 'before' );
  }

  /**
   * Classic editor: a "Featured" checkbox in the Publish box.
   *
   * @param WP_Post $post Post being edited.
   */
  public function render_featured_classic_field( $post ) {
    if ( ! $post instanceof WP_Post || ! $this->get_featured_service()->can_feature( $post ) ) {
      return;
    }
    ?>
    <div class="misc-pub-section pwss-featured-classic">
      <?php wp_nonce_field( PWSS::NONCE_FEATURED_CLASSIC, 'pwss_featured_nonce' ); ?>
      <input type="hidden" name="pwss_featured_present" value="1">
      <label>
        <input type="checkbox" name="pwss_featured" value="1" <?php checked( $this->get_featured_service()->is_featured( $post->ID ) ); ?>>
        <span class="dashicons dashicons-star-filled" aria-hidden="true"></span>
        <?php echo esc_html__( 'Featured', 'presswell-site-structure' ); ?>
      </label>
    </div>
    <?php
  }

  /**
   * Save the classic editor's checkbox. A refusal (the limit) shows on the next screen.
   *
   * @param int     $post_id Post ID.
   * @param WP_Post $post    Post.
   */
  public function save_featured_classic_field( $post_id, $post ) {
    // phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified below.
    if ( empty( $_POST['pwss_featured_present'] ) || ! isset( $_POST['pwss_featured_nonce'] ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
      return;
    }

    if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['pwss_featured_nonce'] ) ), PWSS::NONCE_FEATURED_CLASSIC ) || ! $this->get_featured_service()->can_feature( $post ) ) {
      return;
    }

    $featured = ! empty( $_POST['pwss_featured'] );
    // phpcs:enable

    if ( $featured === $this->get_featured_service()->is_featured( $post_id ) ) {
      return;
    }

    $result = $this->get_featured_service()->set( $post_id, $featured );

    if ( is_wp_error( $result ) ) {
      set_transient( PWSS::KEY . '_featured_notice_' . get_current_user_id(), $result->get_error_message(), MINUTE_IN_SECONDS * 5 );
    }
  }

  /**
   * Show a refused classic editor change, or a list table bulk action's result, once.
   */
  public function render_featured_notice() {
    $bulk_key = PWSS::KEY . '_featured_bulk_' . get_current_user_id();
    $bulk = get_transient( $bulk_key );

    if ( is_array( $bulk ) && ! empty( $bulk['message'] ) ) {
      delete_transient( $bulk_key );
      printf( '<div class="notice %1$s is-dismissible"><p>%2$s</p></div>', ! empty( $bulk['warning'] ) ? 'notice-warning' : 'notice-success', esc_html( $bulk['message'] ) );
    }

    $key = PWSS::KEY . '_featured_notice_' . get_current_user_id();
    $message = get_transient( $key );

    if ( ! is_string( $message ) || '' === $message ) {
      return;
    }

    delete_transient( $key );
    printf( '<div class="notice notice-warning is-dismissible"><p>%s</p></div>', esc_html( $message ) );
  }
}
