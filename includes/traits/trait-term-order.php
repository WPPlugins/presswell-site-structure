<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Term ordering: a reorder tree per taxonomy, its endpoints, and the order on the site.
 */
trait PWSS_Term_Order_Trait {

  /**
   * Lazily constructed term tree query service.
   *
   * @var PWSS_Term_Tree_Query_Service|null
   */
  protected $term_tree_query_service = null;

  /**
   * Lazily constructed term order service.
   *
   * @var PWSS_Term_Order_Service|null
   */
  protected $term_order_service = null;

  /**
   * Term reorder screen hook suffixes, keyed by taxonomy.
   *
   * @var array<string, string>
   */
  protected $term_screen_hooks = [];

  /**
   * Taxonomy whose core term screen shows the tree this request, or an empty string.
   *
   * @var string
   */
  protected $term_list_takeover = '';

  /**
   * Register term ordering hooks.
   */
  protected function construct_term_order_trait() {
    add_action( 'created_term', [ $this, 'append_new_term' ], 10, 3 );
    add_filter( 'terms_clauses', [ $this, 'apply_term_order_to_query' ], 10, 3 );
    add_filter( 'get_terms_args', [ $this, 'mark_term_order_query' ], 10, 2 );
    add_filter( 'get_the_terms', [ $this, 'sort_post_terms' ], 10, 3 );

    if ( ! is_admin() ) {
      return;
    }

    add_action( 'admin_menu', [ $this, 'register_term_pages' ] );
    add_filter( 'submenu_file', [ $this, 'filter_term_submenu_file' ], 10, 2 );
    add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_term_menu_styles' ] );
    add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_term_tree_assets' ] );
    add_action( 'admin_footer-edit-tags.php', [ $this, 'print_term_reorder_button' ] );
    add_action( 'load-edit-tags.php', [ $this, 'maybe_take_over_term_list' ] );

    add_action( 'wp_ajax_' . PWSS::AJAX_TERMS_LOAD, [ $this, 'ajax_terms_load' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_TERMS_ROWS, [ $this, 'ajax_terms_rows' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_TERMS_MOVE, [ $this, 'ajax_terms_move' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_TERMS_TOGGLE, [ $this, 'ajax_terms_toggle' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_TERMS_GET, [ $this, 'ajax_terms_get' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_TERMS_SAVE, [ $this, 'ajax_terms_save' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_TERMS_DELETE, [ $this, 'ajax_terms_delete' ] );
  }

  /**
   * Return the term tree query service.
   *
   * @return PWSS_Term_Tree_Query_Service
   */
  protected function get_term_tree_query_service() {
    if ( null === $this->term_tree_query_service ) {
      $this->term_tree_query_service = new PWSS_Term_Tree_Query_Service( $this );
    }

    return $this->term_tree_query_service;
  }

  /**
   * Return the term order service.
   *
   * @return PWSS_Term_Order_Service
   */
  protected function get_term_order_service() {
    if ( null === $this->term_order_service ) {
      $this->term_order_service = new PWSS_Term_Order_Service( $this, $this->get_term_tree_query_service() );
    }

    return $this->term_order_service;
  }

  /**
   * Taxonomies that can be reordered: those with their own admin screen, minus core's
   * internal ones.
   *
   * @return WP_Taxonomy[] Keyed by name.
   */
  public function get_term_eligible_taxonomies() {
    $eligible = [];

    foreach ( get_taxonomies( [ 'show_ui' => true ], 'objects' ) as $taxonomy => $object ) {
      if ( in_array( $taxonomy, [ 'nav_menu', 'link_category', 'post_format' ], true ) || 0 === strpos( $taxonomy, 'wp_' ) || false === $object->show_in_menu ) {
        continue;
      }

      $eligible[ $taxonomy ] = $object;
    }

    return $eligible;
  }

  /**
   * Term ordering settings for a taxonomy, or null when it's off.
   *
   * @param string $taxonomy Taxonomy name.
   *
   * @return array{enabled: bool, apply_front_end: bool, nesting: bool}|null
   */
  public function get_term_settings( $taxonomy ) {
    $stored = $this->get_setting( 'taxonomies', [] );

    if ( empty( $stored[ $taxonomy ]['enabled'] ) || ! taxonomy_exists( $taxonomy ) ) {
      return null;
    }

    return array_merge( [ 'replace_list' => true ], $stored[ $taxonomy ], [
      'nesting' => is_taxonomy_hierarchical( $taxonomy ),
      'max_depth' => 0,
    ] );
  }

  /**
   * Taxonomies with ordering on.
   *
   * @return string[]
   */
  public function get_term_tree_taxonomies() {
    return array_values( array_filter( array_keys( (array) $this->get_setting( 'taxonomies', [] ) ), function( $taxonomy ) {
      return null !== $this->get_term_settings( $taxonomy );
    } ) );
  }

  /**
   * Rows for the settings screen.
   *
   * @return array[]
   */
  public function get_term_settings_rows() {
    $stored = (array) $this->get_setting( 'taxonomies', [] );
    $rows = [];

    foreach ( $this->get_term_eligible_taxonomies() as $taxonomy => $object ) {
      $settings = array_merge( [ 'enabled' => false, 'replace_list' => true, 'apply_front_end' => false, 'order_posts' => false, 'posts_front_end' => false ], isset( $stored[ $taxonomy ] ) ? $stored[ $taxonomy ] : [] );

      $rows[] = array_merge( $settings, [
        'taxonomy' => (string) $taxonomy,
        'label' => $object->labels->name,
        'hierarchical' => (bool) $object->hierarchical,
        'tree_url' => ! empty( $settings['enabled'] ) ? $this->get_term_tree_url( $taxonomy ) : '',
      ] );
    }

    return $rows;
  }

  /**
   * Admin URL of a taxonomy's reorder screen.
   *
   * @param string $taxonomy Taxonomy name.
   *
   * @return string
   */
  public function get_term_tree_url( $taxonomy ) {
    $post_type = $this->get_term_menu_post_type( $taxonomy );
    $args = 'post' === $post_type ? [] : [ 'post_type' => $post_type ];

    return add_query_arg( array_merge( $args, [ 'page' => PWSS::TERM_PAGE_SLUG_PREFIX . $taxonomy ] ), admin_url( 'edit.php' ) );
  }

  /**
   * Admin menu parent a taxonomy's screens sit under.
   *
   * @param string $taxonomy Taxonomy name.
   *
   * @return string
   */
  protected function get_term_menu_parent( $taxonomy ) {
    $post_type = $this->get_term_menu_post_type( $taxonomy );

    return 'post' === $post_type ? 'edit.php' : 'edit.php?post_type=' . $post_type;
  }

  /**
   * Post type whose admin menu a taxonomy's screens sit under.
   *
   * @param string $taxonomy Taxonomy name.
   *
   * @return string
   */
  protected function get_term_menu_post_type( $taxonomy ) {
    $object = get_taxonomy( $taxonomy );
    $types = $object ? (array) $object->object_type : [];

    return empty( $types ) ? 'post' : (string) reset( $types );
  }

  /**
   * Register one reorder screen per enabled taxonomy, under the taxonomy's own menu.
   *
   * Core works out a plugin page's parent from its submenu entry (and recomputes it
   * after the parent_file filter), so the entry stays registered and is hidden with CSS
   * instead; the screens are reached from the term list's "Reorder" button.
   */
  public function register_term_pages() {
    foreach ( $this->get_term_tree_taxonomies() as $taxonomy ) {
      $object = get_taxonomy( $taxonomy );

      /* translators: %s: taxonomy name, e.g. "Categories". */
      $title = sprintf( __( 'Reorder %s', 'presswell-site-structure' ), $object->labels->name );

      $hook = add_submenu_page( $this->get_term_menu_parent( $taxonomy ), $title, $title, $object->cap->manage_terms, PWSS::TERM_PAGE_SLUG_PREFIX . $taxonomy, [ $this, 'render_term_tree_page' ] );

      if ( $hook ) {
        $this->term_screen_hooks[ $taxonomy ] = $hook;
      }
    }
  }

  /**
   * Taxonomy of the reorder screen being shown, or an empty string.
   *
   * @return string
   */
  protected function get_current_term_taxonomy() {
    global $plugin_page;

    if ( ! is_string( $plugin_page ) || 0 !== strpos( $plugin_page, PWSS::TERM_PAGE_SLUG_PREFIX ) ) {
      return '';
    }

    $taxonomy = substr( $plugin_page, strlen( PWSS::TERM_PAGE_SLUG_PREFIX ) );

    return in_array( $taxonomy, $this->get_term_tree_taxonomies(), true ) ? $taxonomy : '';
  }

  /**
   * Hide the reorder screens' own submenu entries; the screens are reached from the
   * term list.
   */
  public function enqueue_term_menu_styles() {
    if ( empty( $this->term_screen_hooks ) ) {
      return;
    }

    $this->add_admin_inline_style( '#adminmenu li:has(> a[href*="page=' . PWSS::TERM_PAGE_SLUG_PREFIX . '"]){display:none}' );
  }

  /**
   * Highlight the taxonomy's submenu item on its reorder screen.
   *
   * @param string|null $submenu_file Submenu file.
   * @param string      $parent_file  Parent file.
   *
   * @return string|null
   */
  public function filter_term_submenu_file( $submenu_file, $parent_file ) {
    $taxonomy = $this->get_current_term_taxonomy();

    if ( '' === $taxonomy ) {
      return $submenu_file;
    }

    $post_type = $this->get_term_menu_post_type( $taxonomy );

    return 'edit-tags.php?taxonomy=' . $taxonomy . ( 'post' === $post_type ? '' : '&post_type=' . $post_type );
  }

  /**
   * Render a reorder screen.
   */
  public function render_term_tree_page() {
    $taxonomy = $this->get_current_term_taxonomy();
    $object = get_taxonomy( $taxonomy );

    if ( ! $object ) {
      return;
    }

    $post_type = $this->get_term_menu_post_type( $taxonomy );

    $this->render_view( 'terms-tree.php', [
      'taxonomy_object' => $object,
      'list_url' => add_query_arg( array_filter( [ 'taxonomy' => $taxonomy, 'post_type' => 'post' === $post_type ? '' : $post_type ] ), admin_url( 'edit-tags.php' ) ),
    ] );
  }

  /**
   * Enqueue the tree on reorder screens, configured for terms.
   *
   * @param string $hook_suffix Current admin page.
   */
  public function enqueue_term_tree_assets( $hook_suffix ) {
    $taxonomy = array_search( $hook_suffix, $this->term_screen_hooks, true );

    if ( false !== $taxonomy ) {
      $this->enqueue_term_tree( $taxonomy, false );
    } elseif ( '' !== $this->term_list_takeover && 'edit-tags.php' === $hook_suffix ) {
      $this->enqueue_term_tree( $this->term_list_takeover, true );
    }
  }

  /**
   * Enqueue the tree script and its data for a taxonomy.
   *
   * @param string $taxonomy   Taxonomy name.
   * @param bool   $selectable Whether rows can be selected (the term screen has bulk delete).
   */
  protected function enqueue_term_tree( $taxonomy, $selectable ) {
    $object = get_taxonomy( $taxonomy );

    wp_enqueue_style( PWSS::HANDLE_TREE_CSS, $this->get_asset_url( 'css/pwss-tree.css' ), [], PWSS::VERSION );
    wp_enqueue_script( PWSS::HANDLE_TREE_JS, $this->get_asset_url( 'js/pwss-tree.js' ), [ 'wp-a11y' ], PWSS::VERSION, true );
    wp_enqueue_script( PWSS::HANDLE_TREE_TERMS_JS, $this->get_asset_url( 'js/pwss-tree-terms.js' ), [ PWSS::HANDLE_TREE_JS, 'jquery' ], PWSS::VERSION, true );

    $i18n = array_merge( $this->get_tree_i18n( $object->labels->not_found ), [
      'deleteTerm' => __( 'Delete', 'presswell-site-structure' ),
      'orderPosts' => __( 'Order posts', 'presswell-site-structure' ),
      /* translators: %s: term name. */
      'deleteTermConfirm' => __( 'Delete “%s”? Its posts stay; child terms move up a level.', 'presswell-site-structure' ),
      /* translators: %d: number of terms. */
      'deleteTermsConfirm' => __( 'Delete %d terms? Their posts stay; child terms move up a level.', 'presswell-site-structure' ),
      /* translators: %d: number of terms. */
      'termsDeleted' => __( 'Deleted %d.', 'presswell-site-structure' ),
      /* translators: 1: number of terms, 2: first error message. */
      'termsDeleteFailed' => __( '%1$d could not be deleted: %2$s', 'presswell-site-structure' ),
    ] );

    $tree_data = [
      'ajaxUrl' => admin_url( 'admin-ajax.php' ),
      'nonce' => wp_create_nonce( PWSS::NONCE_TERMS ),
      'actions' => [
        'load' => PWSS::AJAX_TERMS_LOAD,
        'rows' => PWSS::AJAX_TERMS_ROWS,
        'move' => PWSS::AJAX_TERMS_MOVE,
        'toggle' => PWSS::AJAX_TERMS_TOGGLE,
        'termGet' => PWSS::AJAX_TERMS_GET,
        'termSave' => PWSS::AJAX_TERMS_SAVE,
        'termDelete' => PWSS::AJAX_TERMS_DELETE,
      ],
      'postType' => $taxonomy,
      'context' => [ 'taxonomy' => $taxonomy ],
      'canReorder' => current_user_can( $object->cap->manage_terms ),
      'nesting' => (bool) $object->hierarchical,
      'hierarchical' => (bool) $object->hierarchical,
      'selectable' => (bool) $selectable,
      'maxDepth' => 0,
      'expanded' => $this->get_expanded_ids( PWSS::EXPANDED_TAXONOMY_PREFIX . $taxonomy ),
      'expandAllLimit' => PWSS::EXPANDED_LIMIT,
      'rowsBatch' => PWSS::ROWS_BATCH_LIMIT,
      'editUrl' => admin_url( 'term.php?taxonomy=' . $taxonomy . '&tag_ID=' ),
      'statuses' => [],
      'labels' => [
        'singular' => $object->labels->singular_name,
        'plural' => $object->labels->name,
      ],
      'flags' => [
        'password' => PWSS::TREE_FLAG_PASSWORD,
        'link' => PWSS::TREE_FLAG_LINK,
        'navHidden' => PWSS::TREE_FLAG_NAV_HIDDEN,
        'orphan' => PWSS::TREE_FLAG_ORPHAN,
        'treeHidden' => PWSS::TREE_FLAG_TREE_HIDDEN,
      ],
      'i18n' => $i18n,
    ];

    // JSON keeps numbers and booleans; wp_localize_script() would turn them into strings.
    wp_add_inline_script( PWSS::HANDLE_TREE_JS, 'window.' . PWSS::JS_TREE_OBJECT . ' = ' . wp_json_encode( $tree_data ) . ';', 'before' );
  }

  /**
   * Show the tree in place of the term list table, unless the list was asked for.
   */
  public function maybe_take_over_term_list() {
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only routing.
    $taxonomy = isset( $_GET['taxonomy'] ) && is_string( $_GET['taxonomy'] ) ? sanitize_key( wp_unslash( $_GET['taxonomy'] ) ) : 'post_tag';
    $list_view = isset( $_GET[ PWSS::LIST_VIEW_QUERY_ARG ] );
    // phpcs:enable
    $settings = $this->get_term_settings( $taxonomy );
    $object = get_taxonomy( $taxonomy );

    if ( null === $settings || empty( $settings['replace_list'] ) || $list_view || ! $object || ! current_user_can( $object->cap->manage_terms ) ) {
      return;
    }

    $this->term_list_takeover = $taxonomy;

    add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_term_list_takeover_styles' ] );
    add_action( 'after-' . $taxonomy . '-table', [ $this, 'render_term_list_tree' ] );
  }

  /**
   * Hide core's term table and its search form; the tree has its own.
   */
  public function enqueue_term_list_takeover_styles() {
    $this->add_admin_inline_style( '#col-right #posts-filter,.wrap > form.search-form{display:none}' );
  }

  /**
   * Render the tree where core's term table was.
   *
   * @param string $taxonomy Taxonomy name.
   */
  public function render_term_list_tree( $taxonomy ) {
    $object = get_taxonomy( $taxonomy );

    if ( ! $object || $taxonomy !== $this->term_list_takeover ) {
      return;
    }

    $this->render_view( 'terms-tree-embed.php', [
      'taxonomy_object' => $object,
      'can_delete' => current_user_can( $object->cap->delete_terms ),
    ] );
  }

  /**
   * URL of a taxonomy's core term screen.
   *
   * @param string $taxonomy Taxonomy name.
   * @param bool   $list     Whether to ask for core's table instead of the tree.
   *
   * @return string
   */
  protected function get_term_list_url( $taxonomy, $list = false ) {
    $post_type = $this->get_term_menu_post_type( $taxonomy );
    $args = array_filter( [
      'taxonomy' => $taxonomy,
      'post_type' => 'post' === $post_type ? '' : $post_type,
      PWSS::LIST_VIEW_QUERY_ARG => $list ? 1 : '',
    ] );

    return add_query_arg( $args, admin_url( 'edit-tags.php' ) );
  }

  /**
   * Add a heading link on an ordered taxonomy's term screen: "List view" or "Tree view"
   * when the tree replaces the table, otherwise "Reorder".
   *
   * The term screen has no hook for heading actions, so the link is placed by script.
   */
  public function print_term_reorder_button() {
    $screen = get_current_screen();
    $taxonomy = $screen && ! empty( $screen->taxonomy ) ? $screen->taxonomy : '';
    $object = get_taxonomy( $taxonomy );
    $settings = $this->get_term_settings( $taxonomy );

    if ( ! $object || null === $settings || ! current_user_can( $object->cap->manage_terms ) ) {
      return;
    }

    if ( empty( $settings['replace_list'] ) ) {
      $url = $this->get_term_tree_url( $taxonomy );
      $label = __( 'Reorder', 'presswell-site-structure' );
    } elseif ( '' !== $this->term_list_takeover ) {
      $url = $this->get_term_list_url( $taxonomy, true );
      $label = __( 'List view', 'presswell-site-structure' );
    } else {
      $url = $this->get_term_list_url( $taxonomy );
      $label = __( 'Tree view', 'presswell-site-structure' );
    }

    $script = sprintf(
      '(function(){var h=document.querySelector(".wrap h1.wp-heading-inline");if(!h){return;}var a=document.createElement("a");a.className="page-title-action pwss-term-view-link";a.href=%1$s;a.textContent=%2$s;h.insertAdjacentElement("afterend",a);})();',
      wp_json_encode( $url ),
      wp_json_encode( $label )
    );

    wp_print_inline_script_tag( $script );
  }

  /**
   * Stop a term AJAX request unless the nonce, method, taxonomy, and capability check out.
   *
   * @param bool $write Whether the request changes data (POST only).
   *
   * @return string Taxonomy.
   */
  protected function verify_terms_request( $write = false ) {
    $this->verify_ajax_request( PWSS::NONCE_TERMS, $write );
    $taxonomy = $this->get_request_field( 'taxonomy' );
    $object = get_taxonomy( $taxonomy );

    if ( ! $object || null === $this->get_term_settings( $taxonomy ) || ! current_user_can( $object->cap->manage_terms ) ) {
      wp_send_json_error( [ 'code' => 'pwss_forbidden', 'message' => __( 'You are not allowed to reorder these terms.', 'presswell-site-structure' ) ], 403 );
    }

    return $taxonomy;
  }

  /**
   * Return a taxonomy's skeleton.
   */
  public function ajax_terms_load() {
    $taxonomy = $this->verify_terms_request();
    $nodes = $this->get_term_tree_query_service()->load_nodes( $taxonomy );

    wp_send_json_success( $this->get_term_tree_query_service()->to_skeleton( $nodes ) );
  }

  /**
   * Return display details for rendered term rows.
   */
  public function ajax_terms_rows() {
    $taxonomy = $this->verify_terms_request();

    wp_send_json_success( [ 'rows' => $this->get_term_tree_query_service()->load_rows( $taxonomy, $this->get_request_field( 'ids' ) ) ] );
  }

  /**
   * Save one term move.
   */
  public function ajax_terms_move() {
    $taxonomy = $this->verify_terms_request( true );
    $payload = $this->get_tree_payload();

    $node_id = isset( $payload['node'] ) && is_scalar( $payload['node'] ) ? absint( $payload['node'] ) : 0;
    $parent_id = isset( $payload['parent'] ) && is_scalar( $payload['parent'] ) ? absint( $payload['parent'] ) : 0;
    $siblings = isset( $payload['siblings'] ) && is_array( $payload['siblings'] ) ? array_map( 'absint', array_filter( $payload['siblings'], 'is_scalar' ) ) : [];

    if ( $node_id < 1 || ! current_user_can( 'edit_term', $node_id ) ) {
      wp_send_json_error( [ 'code' => 'pwss_forbidden', 'message' => __( 'You are not allowed to reorder this term.', 'presswell-site-structure' ) ], 403 );
    }

    $result = $this->get_term_order_service()->move( $taxonomy, $node_id, $parent_id, $siblings, $this->get_term_settings( $taxonomy ) );

    if ( is_wp_error( $result ) ) {
      $data = $result->get_error_data();
      $this->debug_log( 'Term move refused', [ 'node' => $node_id, 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ] );

      wp_send_json_error( [
        'code' => $result->get_error_code(),
        'message' => $result->get_error_message(),
        'children' => isset( $data['children'] ) ? $data['children'] : null,
      ], isset( $data['status'] ) ? (int) $data['status'] : 400 );
    }

    wp_send_json_success( $result );
  }

  /**
   * Save the current user's expanded terms.
   */
  public function ajax_terms_toggle() {
    $taxonomy = $this->verify_terms_request( true );
    $payload = $this->get_tree_payload();
    $ids = isset( $payload['expanded'] ) && is_array( $payload['expanded'] ) ? $payload['expanded'] : [];
    $ids = array_filter( array_map( 'intval', array_filter( $ids, 'is_scalar' ) ), static function( $id ) {
      return $id > 0;
    } );
    $ids = array_values( array_slice( array_unique( $ids ), 0, PWSS::EXPANDED_LIMIT ) );

    $user_id = get_current_user_id();
    $stored = get_user_meta( $user_id, PWSS::META_USER_EXPANDED, true );
    $stored = is_array( $stored ) ? $stored : [];
    $stored[ PWSS::EXPANDED_TAXONOMY_PREFIX . $taxonomy ] = $ids;

    update_user_meta( $user_id, PWSS::META_USER_EXPANDED, $stored );

    wp_send_json_success( [ 'count' => count( $ids ) ] );
  }

  /**
   * A term ID from the request that belongs to the taxonomy.
   *
   * @param string $taxonomy Taxonomy name.
   * @param array  $payload  Decoded payload; falls back to the `id` request field.
   *
   * @return int
   */
  protected function get_request_term_id( $taxonomy, array $payload = [] ) {
    $raw = isset( $payload['id'] ) ? $payload['id'] : $this->get_request_field( 'id', 0 );
    $term = is_scalar( $raw ) ? get_term( absint( $raw ), $taxonomy ) : null;

    if ( ! $term instanceof WP_Term ) {
      wp_send_json_error( [ 'code' => 'pwss_invalid_item', 'message' => __( 'That term no longer exists.', 'presswell-site-structure' ) ], 422 );
    }

    return (int) $term->term_id;
  }

  /**
   * Return quick edit fields for one term.
   */
  public function ajax_terms_get() {
    $taxonomy = $this->verify_terms_request();
    $term_id = $this->get_request_term_id( $taxonomy );

    if ( ! current_user_can( 'edit_term', $term_id ) ) {
      wp_send_json_error( [ 'code' => 'pwss_forbidden', 'message' => __( 'You are not allowed to edit this term.', 'presswell-site-structure' ) ], 403 );
    }

    $term = get_term( $term_id, $taxonomy );

    wp_send_json_success( [
      'id' => $term_id,
      'fields' => [
        // Plain text in the field; WordPress encodes term names again when they're saved.
        'name' => html_entity_decode( $term->name, ENT_QUOTES, get_bloginfo( 'charset' ) ),
        'slug' => $term->slug,
        'description' => $term->description,
      ],
    ] );
  }

  /**
   * Save quick edit fields for one term. Only given fields change.
   */
  public function ajax_terms_save() {
    $taxonomy = $this->verify_terms_request( true );
    $payload = $this->get_tree_payload();
    $term_id = $this->get_request_term_id( $taxonomy, $payload );
    $fields = isset( $payload['fields'] ) && is_array( $payload['fields'] ) ? $payload['fields'] : [];

    if ( ! current_user_can( 'edit_term', $term_id ) ) {
      wp_send_json_error( [ 'code' => 'pwss_forbidden', 'message' => __( 'You are not allowed to edit this term.', 'presswell-site-structure' ) ], 403 );
    }

    $args = [];

    if ( isset( $fields['name'] ) && is_scalar( $fields['name'] ) ) {
      $args['name'] = sanitize_text_field( (string) $fields['name'] );

      if ( '' === trim( $args['name'] ) ) {
        wp_send_json_error( [ 'code' => 'pwss_invalid_name', 'message' => __( 'A name is required.', 'presswell-site-structure' ) ], 422 );
      }
    }

    if ( isset( $fields['slug'] ) && is_scalar( $fields['slug'] ) ) {
      $args['slug'] = sanitize_title( (string) $fields['slug'] );
    }

    if ( isset( $fields['description'] ) && is_scalar( $fields['description'] ) ) {
      $args['description'] = wp_kses_post( (string) $fields['description'] );
    }

    if ( ! empty( $args ) ) {
      $result = wp_update_term( $term_id, $taxonomy, wp_slash( $args ) );

      if ( is_wp_error( $result ) ) {
        wp_send_json_error( [ 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ], 422 );
      }
    }

    $query = $this->get_term_tree_query_service();
    $nodes = array_intersect_key( $query->load_nodes( $taxonomy, false ), [ $term_id => true ] );

    wp_send_json_success( [
      'nodes' => $query->to_skeleton( $nodes )['rows'],
      'details' => $query->load_rows( $taxonomy, [ $term_id ] ),
    ] );
  }

  /**
   * Delete one or more terms. Each is checked on its own; core's default term (such as
   * "Uncategorized") can't be deleted and is reported.
   */
  public function ajax_terms_delete() {
    $taxonomy = $this->verify_terms_request( true );
    $payload = $this->get_tree_payload();
    $ids = isset( $payload['ids'] ) && is_array( $payload['ids'] ) ? array_filter( $payload['ids'], 'is_scalar' ) : [];
    $ids = array_slice( array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) ), 0, 500 );
    $deleted = [];
    $failed = [];

    foreach ( $ids as $term_id ) {
      $term = get_term( $term_id, $taxonomy );

      if ( ! $term instanceof WP_Term ) {
        $failed[ $term_id ] = __( 'That term no longer exists.', 'presswell-site-structure' );
        continue;
      }

      if ( ! current_user_can( 'delete_term', $term_id ) ) {
        /* translators: %s: term name. */
        $failed[ $term_id ] = sprintf( __( '“%s” can’t be deleted.', 'presswell-site-structure' ), $term->name );
        continue;
      }

      $result = wp_delete_term( $term_id, $taxonomy );

      if ( true === $result ) {
        $deleted[] = $term_id;
      } else {
        /* translators: %s: term name. */
        $failed[ $term_id ] = is_wp_error( $result ) ? $result->get_error_message() : sprintf( __( '“%s” can’t be deleted.', 'presswell-site-structure' ), $term->name );
      }
    }

    wp_send_json_success( [ 'deleted' => $deleted, 'failed' => $failed ] );
  }

  /**
   * Put a new term at the end of its siblings in an ordered taxonomy.
   *
   * @param int    $term_id  Term ID.
   * @param int    $tt_id    Term taxonomy ID.
   * @param string $taxonomy Taxonomy name.
   */
  public function append_new_term( $term_id, $tt_id, $taxonomy ) {
    global $wpdb;

    if ( null === $this->get_term_settings( (string) $taxonomy ) ) {
      return;
    }

    $parent = (int) $wpdb->get_var( $wpdb->prepare( "SELECT parent FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", $tt_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One read per new term.

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed MAX() per new term of an ordered taxonomy.
    $max = $wpdb->get_var(
      $wpdb->prepare(
        "SELECT MAX( CAST( tm.meta_value AS UNSIGNED ) ) FROM {$wpdb->termmeta} tm INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id WHERE tm.meta_key = %s AND tt.taxonomy = %s AND tt.parent = %d AND tt.term_id <> %d",
        PWSS::META_TERM_ORDER,
        $taxonomy,
        $parent,
        $term_id
      )
    );

    update_term_meta( $term_id, PWSS::META_TERM_ORDER, null === $max ? 0 : (int) $max + 1 );
  }

  /**
   * Add a marker argument to term queries the tree order applies to.
   *
   * Core caches term query results by their arguments; the marker keeps results cached
   * before ordering was turned on from being served after.
   *
   * @param array    $args       Query arguments.
   * @param string[] $taxonomies Taxonomies queried.
   *
   * @return array
   */
  public function mark_term_order_query( $args, $taxonomies ) {
    $taxonomies = (array) $taxonomies;

    if ( 1 === count( $taxonomies ) ) {
      $settings = $this->get_term_settings( (string) reset( $taxonomies ) );

      if ( null !== $settings && ! empty( $settings['apply_front_end'] ) ) {
        $args['pwss_order_applied'] = 1;
      }
    }

    return $args;
  }

  /**
   * Sort a post's terms (get_the_terms(), get_the_term_list()) in the taxonomy's order.
   *
   * They come from the object term cache, which WordPress fills with one query across
   * taxonomies sorted by name, so the query clause above never sees them.
   *
   * @param WP_Term[]|false|WP_Error $terms    Terms.
   * @param int                      $post_id  Post ID.
   * @param string                   $taxonomy Taxonomy name.
   *
   * @return WP_Term[]|false|WP_Error
   */
  public function sort_post_terms( $terms, $post_id, $taxonomy ) {
    if ( ! is_array( $terms ) || count( $terms ) < 2 ) {
      return $terms;
    }

    $settings = $this->get_term_settings( (string) $taxonomy );

    /** This filter is documented in apply_term_order_to_query(). */
    if ( null === $settings || ! apply_filters( PWSS::FILTER_APPLY_TERM_ORDER, ! empty( $settings['apply_front_end'] ), (string) $taxonomy, [] ) ) {
      return $terms;
    }

    $position = static function( $term ) {
      $order = get_term_meta( $term->term_id, PWSS::META_TERM_ORDER, true );

      return '' === $order ? PWSS_Term_Tree_Query_Service::UNORDERED : (int) $order;
    };

    usort( $terms, static function( $a, $b ) use ( $position ) {
      $by_order = $position( $a ) <=> $position( $b );

      return 0 !== $by_order ? $by_order : strcasecmp( $a->name, $b->name );
    } );

    return $terms;
  }

  /**
   * Order term queries by the tree when that's turned on for the taxonomy.
   *
   * Applies when a query uses the default name order or asks for `pwss_order`. A query
   * that explicitly asks for `name` can't be told apart from the default.
   *
   * @param array    $clauses    Query clauses.
   * @param string[] $taxonomies Taxonomies queried.
   * @param array    $args       Query arguments.
   *
   * @return array
   */
  public function apply_term_order_to_query( $clauses, $taxonomies, $args ) {
    global $wpdb;

    $orderby = isset( $args['orderby'] ) ? $args['orderby'] : 'name';

    // Themes built for other ordering plugins ask for their order as `menu_order` (not a
    // term field, so core sorts by name) or `term_order` (core's only for a post's terms).
    if ( 'menu_order' === $orderby || ( 'term_order' === $orderby && empty( $args['object_ids'] ) ) ) {
      $orderby = 'name';
    }

    if ( ! is_array( $clauses ) || empty( $clauses['orderby'] ) || ! in_array( $orderby, [ 'name', 'pwss_order' ], true ) || 1 !== count( (array) $taxonomies ) ) {
      return $clauses;
    }

    $taxonomy = (string) reset( $taxonomies );
    $settings = $this->get_term_settings( $taxonomy );
    $applied = null !== $settings && ( ! empty( $settings['apply_front_end'] ) || 'pwss_order' === $orderby );

    /**
     * Filter whether a taxonomy's tree order applies to a term query.
     *
     * @param bool   $applied  Whether it applies.
     * @param string $taxonomy Taxonomy name.
     * @param array  $args     Query arguments.
     */
    if ( ! apply_filters( PWSS::FILTER_APPLY_TERM_ORDER, $applied, $taxonomy, $args ) ) {
      return $clauses;
    }

    // Terms never ordered sort after ordered ones, by name.
    $clauses['join'] .= $wpdb->prepare( " LEFT JOIN {$wpdb->termmeta} AS pwss_order ON ( pwss_order.term_id = t.term_id AND pwss_order.meta_key = %s )", PWSS::META_TERM_ORDER );
    $clauses['orderby'] = 'ORDER BY COALESCE( CAST( pwss_order.meta_value AS UNSIGNED ), ' . PWSS_Term_Tree_Query_Service::UNORDERED . ' ) ASC, t.name';

    return $clauses;
  }
}
