<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * The page tree screen: registration, admin menu wiring, and its AJAX endpoints.
 */
trait PWSS_Tree_Trait {

  /**
   * Lazily constructed tree query service.
   *
   * @var PWSS_Tree_Query_Service|null
   */
  protected $tree_query_service = null;

  /**
   * Lazily constructed order service.
   *
   * @var PWSS_Order_Service|null
   */
  protected $order_service = null;

  /**
   * Tree screen hook suffixes, keyed by post type.
   *
   * @var array<string, string>
   */
  protected $tree_screen_hooks = [];

  /**
   * Register tree hooks.
   */
  protected function construct_tree_trait() {
    if ( ! is_admin() ) {
      return;
    }

    add_action( 'admin_menu', [ $this, 'register_tree_pages' ] );
    // After core and other plugins have built the Pages submenu.
    add_action( 'admin_menu', [ $this, 'rewire_tree_menu_links' ], 999 );
    add_filter( 'submenu_file', [ $this, 'filter_tree_submenu_file' ], 10, 2 );
    add_action( 'load-edit.php', [ $this, 'maybe_redirect_list_to_tree' ] );
    add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_tree_assets' ] );

    add_action( 'admin_init', [ $this, 'register_tree_view_links' ] );

    add_action( 'wp_ajax_' . PWSS::AJAX_TREE_LOAD, [ $this, 'ajax_tree_load' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_TREE_ROWS, [ $this, 'ajax_tree_rows' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_TREE_MOVE, [ $this, 'ajax_tree_move' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_TREE_TOGGLE, [ $this, 'ajax_tree_toggle' ] );
  }

  /**
   * Return the tree query service.
   *
   * @return PWSS_Tree_Query_Service
   */
  protected function get_tree_query_service() {
    if ( null === $this->tree_query_service ) {
      $this->tree_query_service = new PWSS_Tree_Query_Service( $this );
    }

    return $this->tree_query_service;
  }

  /**
   * Return the order service.
   *
   * @return PWSS_Order_Service
   */
  protected function get_order_service() {
    if ( null === $this->order_service ) {
      $this->order_service = new PWSS_Order_Service( $this, $this->get_tree_query_service() );
    }

    return $this->order_service;
  }

  /**
   * Post types with the tree turned on.
   *
   * @return string[]
   */
  public function get_tree_post_types() {
    $post_types = [];

    foreach ( array_keys( (array) $this->get_setting( 'post_types', [] ) ) as $post_type ) {
      if ( null !== $this->get_tree_settings( $post_type ) && post_type_exists( $post_type ) ) {
        $post_types[] = $post_type;
      }
    }

    return $post_types;
  }

  /**
   * Admin menu parent for a post type's screens.
   *
   * @param string $post_type Post type name.
   *
   * @return string
   */
  protected function get_tree_parent_slug( $post_type ) {
    return 'post' === $post_type ? 'edit.php' : 'edit.php?post_type=' . $post_type;
  }

  /**
   * Admin URL of a post type's tree screen.
   *
   * @param string $post_type Post type name.
   *
   * @return string
   */
  public function get_tree_url( $post_type ) {
    // Posts live under plain edit.php, without a post_type argument.
    $args = 'post' === $post_type ? [] : [ 'post_type' => $post_type ];

    return add_query_arg( array_merge( $args, [ 'page' => PWSS::TREE_PAGE_SLUG_PREFIX . $post_type ] ), admin_url( 'edit.php' ) );
  }

  /**
   * Admin URL of a post type's core list table, which stays reachable from the tree.
   *
   * @param string $post_type Post type name.
   *
   * @return string
   */
  public function get_list_url( $post_type ) {
    $args = 'post' === $post_type ? [] : [ 'post_type' => $post_type ];

    return add_query_arg( array_merge( $args, [ PWSS::LIST_VIEW_QUERY_ARG => 1 ] ), admin_url( 'edit.php' ) );
  }

  /**
   * Capability needed to reorder a post type.
   *
   * @param string $post_type Post type name.
   *
   * @return string
   */
  public function get_reorder_capability( $post_type ) {
    $object = get_post_type_object( $post_type );
    $capability = $object ? $object->cap->edit_others_posts : 'edit_others_pages';

    /**
     * Filter the capability needed to reorder a post type's tree.
     *
     * @param string $capability Capability.
     * @param string $post_type  Post type name.
     */
    $filtered = apply_filters( PWSS::FILTER_REORDER_CAPABILITY, $capability, $post_type );

    return is_string( $filtered ) && '' !== $filtered ? $filtered : $capability;
  }

  /**
   * Register a tree screen for each enabled post type.
   */
  public function register_tree_pages() {
    foreach ( $this->get_tree_post_types() as $post_type ) {
      $object = get_post_type_object( $post_type );

      if ( ! $object || ! $object->show_ui ) {
        continue;
      }

      $settings = $this->get_tree_settings( $post_type );

      $hook = add_submenu_page(
        $this->get_tree_parent_slug( $post_type ),
        $object->labels->name,
        ! empty( $settings['replace_list'] ) ? $object->labels->all_items : ( $object->hierarchical ? __( 'Tree View', 'presswell-site-structure' ) : __( 'Reorder', 'presswell-site-structure' ) ),
        $object->cap->edit_posts,
        PWSS::TREE_PAGE_SLUG_PREFIX . $post_type,
        [ $this, 'render_tree_page' ]
      );

      if ( $hook ) {
        $this->tree_screen_hooks[ $post_type ] = $hook;
        add_action( 'load-' . $hook, [ $this, 'canonicalize_tree_url' ] );
      }
    }
  }

  /**
   * Put the tree in the "All" submenu position and remove core's list entry.
   *
   * The tree's own entry stays registered in the submenu: core finds a plugin page's
   * parent, and so its access check, through that entry. The top-level item links to its
   * first submenu item, so it opens the tree. The core list stays reachable by URL.
   */
  public function rewire_tree_menu_links() {
    global $submenu;

    foreach ( $this->get_tree_post_types() as $post_type ) {
      $settings = $this->get_tree_settings( $post_type );
      $parent = $this->get_tree_parent_slug( $post_type );
      $tree_slug = PWSS::TREE_PAGE_SLUG_PREFIX . $post_type;

      if ( empty( $settings['replace_list'] ) || empty( $this->tree_screen_hooks[ $post_type ] ) || empty( $submenu[ $parent ] ) || ! is_array( $submenu[ $parent ] ) ) {
        continue;
      }

      $tree_item = null;
      $list_position = null;

      foreach ( $submenu[ $parent ] as $position => $item ) {
        if ( isset( $item[2] ) && $tree_slug === $item[2] ) {
          $tree_item = $item;
          unset( $submenu[ $parent ][ $position ] );
        } elseif ( isset( $item[2] ) && $parent === $item[2] && null === $list_position ) {
          $list_position = $position;
        }
      }

      if ( null === $tree_item || null === $list_position ) {
        continue;
      }

      $submenu[ $parent ][ $list_position ] = $tree_item;
      ksort( $submenu[ $parent ] );
    }
  }

  /**
   * Send `admin.php?page=pwss-tree-{type}` to the tree's canonical URL.
   *
   * Core links the top-level menu item that way when its first submenu item is a plugin
   * page; the canonical URL keeps the screen's post type set.
   */
  public function canonicalize_tree_url() {
    global $pagenow;

    if ( 'admin.php' !== $pagenow ) {
      return;
    }

    $post_type = $this->get_current_tree_post_type();

    if ( '' !== $post_type ) {
      wp_safe_redirect( $this->get_tree_url( $post_type ) );
      exit;
    }
  }

  /**
   * Highlight the "All" submenu item on the tree and the core list.
   *
   * @param string|null $submenu_file Current submenu file.
   * @param string      $parent_file  Current parent file.
   *
   * @return string|null
   */
  public function filter_tree_submenu_file( $submenu_file, $parent_file ) {
    global $plugin_page, $pagenow, $typenow;

    $post_type = '';

    if ( is_string( $plugin_page ) && 0 === strpos( $plugin_page, PWSS::TREE_PAGE_SLUG_PREFIX ) ) {
      $post_type = substr( $plugin_page, strlen( PWSS::TREE_PAGE_SLUG_PREFIX ) );
    } elseif ( 'edit.php' === $pagenow && is_string( $typenow ) ) {
      $post_type = $typenow;
    }

    if ( '' === $post_type || ! in_array( $post_type, $this->get_tree_post_types(), true ) ) {
      return $submenu_file;
    }

    $settings = $this->get_tree_settings( $post_type );

    if ( empty( $settings['replace_list'] ) ) {
      return $submenu_file;
    }

    // Submenu items of plugin pages are matched by their page slug.
    return PWSS::TREE_PAGE_SLUG_PREFIX . $post_type;
  }

  /**
   * Send a plain list request to the tree, as core links after trash and restore do.
   *
   * Requests with any other query argument keep the core list, so filtered links and
   * bookmarks still work.
   */
  public function maybe_redirect_list_to_tree() {
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only routing on query argument names.
    $post_type = isset( $_GET['post_type'] ) && is_string( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : 'post';
    $query_keys = array_keys( $_GET );
    // phpcs:enable

    if ( ! in_array( $post_type, $this->get_tree_post_types(), true ) ) {
      return;
    }

    $settings = $this->get_tree_settings( $post_type );

    $plain = 'post' === $post_type ? [] : [ 'post_type' ];

    if ( empty( $settings['replace_list'] ) || $plain !== $query_keys ) {
      return;
    }

    wp_safe_redirect( $this->get_tree_url( $post_type ) );
    exit;
  }

  /**
   * Add the "Tree view" link to each enabled post type's list table, once post types exist.
   */
  public function register_tree_view_links() {
    foreach ( $this->get_tree_post_types() as $post_type ) {
      add_filter( 'views_edit-' . $post_type, [ $this, 'add_tree_view_link' ] );
    }
  }

  /**
   * Post types that can have a tree: those with their own admin menu.
   *
   * Plugins' internal types (ACF field groups, form entries) have an admin UI but no menu
   * of their own, and are left out.
   *
   * @param bool $hierarchical_only Only hierarchical types.
   *
   * @return WP_Post_Type[] Keyed by name.
   */
  public function get_tree_eligible_post_types( $hierarchical_only = false ) {
    $eligible = [];

    foreach ( get_post_types( [ 'show_ui' => true ], 'objects' ) as $post_type => $object ) {
      if ( 'attachment' === $post_type || 0 === strpos( $post_type, 'wp_' ) || false === $object->show_in_menu ) {
        continue;
      }

      if ( $hierarchical_only && ! $object->hierarchical ) {
        continue;
      }

      $eligible[ $post_type ] = $object;
    }

    return $eligible;
  }

  /**
   * Whether a post type's tree rows show featured images.
   *
   * @param string $post_type Post type name.
   *
   * @return bool
   */
  public function tree_shows_thumbnails( $post_type ) {
    $settings = $this->get_tree_settings( $post_type );

    return null !== $settings && ! empty( $settings['thumbnails'] ) && post_type_supports( $post_type, 'thumbnail' );
  }

  /**
   * Rows for the settings screen.
   *
   * @return array[]
   */
  public function get_tree_settings_rows() {
    $stored = (array) $this->get_setting( 'post_types', [] );
    $rows = [];

    foreach ( $this->get_tree_eligible_post_types() as $post_type => $object ) {
      $defaults = array_merge( $this->get_default_post_type_settings(), [
        'enabled' => false,
        'replace_list' => (bool) $object->hierarchical,
        'nesting' => (bool) $object->hierarchical,
      ] );
      $settings = isset( $stored[ $post_type ] ) ? array_merge( $defaults, $stored[ $post_type ] ) : $defaults;

      $rows[] = array_merge( $settings, [
        'post_type' => (string) $post_type,
        'label' => $object->labels->name,
        'hierarchical' => (bool) $object->hierarchical,
        'supports_thumbnails' => post_type_supports( $post_type, 'thumbnail' ),
        'tree_url' => ! empty( $settings['enabled'] ) ? $this->get_tree_url( $post_type ) : '',
      ] );
    }

    return $rows;
  }

  /**
   * Add a "Tree" view link above the core list table.
   *
   * @param string[] $views View links.
   *
   * @return string[]
   */
  public function add_tree_view_link( $views ) {
    $screen = get_current_screen();

    if ( ! $screen || empty( $screen->post_type ) || ! in_array( $screen->post_type, $this->get_tree_post_types(), true ) ) {
      return $views;
    }

    $views = is_array( $views ) ? $views : [];
    $views['pwss_tree'] = sprintf(
      '<a href="%s">%s</a>',
      esc_url( $this->get_tree_url( $screen->post_type ) ),
      esc_html__( 'Tree view', 'presswell-site-structure' )
    );

    return $views;
  }

  /**
   * Render the tree screen shell; the tree itself is built by pwss-tree.js.
   */
  public function render_tree_page() {
    $post_type = $this->get_current_tree_post_type();
    $object = get_post_type_object( $post_type );

    if ( ! $object ) {
      return;
    }

    $this->render_view( 'tree.php', [
      'menu_enabled' => $this->get_tree_menu_id( $post_type ) > 0 && current_user_can( $this->get_menu_capability() ),
      'menu_sync' => $this->get_menu_sync_summary(),
      'post_type_object' => $object,
      'add_new_url' => current_user_can( $object->cap->create_posts ) ? admin_url( 'post-new.php?post_type=' . $post_type ) : '',
      'list_url' => $this->get_list_url( $post_type ),
      'trash_url' => add_query_arg( 'post_status', 'trash', $this->get_list_url( $post_type ) ),
      'trash_count' => current_user_can( $object->cap->delete_posts ) ? (int) wp_count_posts( $post_type )->trash : 0,
    ] );
  }

  /**
   * Post type of the tree screen being shown.
   *
   * @return string
   */
  protected function get_current_tree_post_type() {
    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

    foreach ( $this->tree_screen_hooks as $post_type => $hook ) {
      if ( $screen && $hook === $screen->id ) {
        return $post_type;
      }
    }

    return '';
  }

  /**
   * Enqueue the tree assets on tree screens only.
   *
   * @param string $hook_suffix Current admin page hook.
   */
  public function enqueue_tree_assets( $hook_suffix ) {
    $post_type = array_search( $hook_suffix, $this->tree_screen_hooks, true );

    if ( false === $post_type ) {
      return;
    }

    $object = get_post_type_object( $post_type );
    $settings = $this->get_tree_settings( $post_type );

    if ( ! $object || null === $settings ) {
      return;
    }

    wp_enqueue_style( PWSS::HANDLE_TREE_CSS, $this->get_asset_url( 'css/pwss-tree.css' ), [], PWSS::VERSION );
    wp_enqueue_script( PWSS::HANDLE_TREE_JS, $this->get_asset_url( 'js/pwss-tree.js' ), [ 'wp-a11y' ], PWSS::VERSION, true );
    wp_enqueue_script( PWSS::HANDLE_TREE_POSTS_JS, $this->get_asset_url( 'js/pwss-tree-posts.js' ), [ PWSS::HANDLE_TREE_JS ], PWSS::VERSION, true );

    // Pairs keep the name order; numeric keys would be re-sorted by ID in JavaScript.
    $author_pairs = [];
    if ( current_user_can( $object->cap->edit_others_posts ) ) {
      foreach ( $this->get_post_actions_service()->get_author_choices( $post_type, 0 ) as $author_id => $author_name ) {
        $author_pairs[] = [ $author_id, $author_name ];
      }
    }

    $menu_enabled = $this->get_tree_menu_id( $post_type ) > 0;
    $can_edit_menu = $menu_enabled && current_user_can( $this->get_menu_capability() );

    if ( $menu_enabled ) {
      wp_enqueue_script( PWSS::HANDLE_TREE_LINKS_JS, $this->get_asset_url( 'js/pwss-tree-links.js' ), [ PWSS::HANDLE_TREE_JS ], PWSS::VERSION, true );
    }

    $statuses = [];
    foreach ( $this->get_tree_query_service()->get_statuses( $post_type ) as $status ) {
      $status_object = get_post_status_object( $status );
      $statuses[ $status ] = $status_object ? $status_object->label : $status;
    }

    $tree_data = [
      'ajaxUrl' => admin_url( 'admin-ajax.php' ),
      'nonce' => wp_create_nonce( PWSS::NONCE_TREE ),
      'postNonce' => wp_create_nonce( PWSS::NONCE_POST ),
      'menuNonce' => $can_edit_menu ? wp_create_nonce( PWSS::NONCE_MENU ) : '',
      'menu' => [
        'enabled' => $menu_enabled,
        'canEdit' => $can_edit_menu,
        'sync' => $this->get_menu_sync_summary(),
      ],
      'flags' => [
        'password' => PWSS::TREE_FLAG_PASSWORD,
        'link' => PWSS::TREE_FLAG_LINK,
        'navHidden' => PWSS::TREE_FLAG_NAV_HIDDEN,
        'orphan' => PWSS::TREE_FLAG_ORPHAN,
        'treeHidden' => PWSS::TREE_FLAG_TREE_HIDDEN,
      ],
      'actions' => [
        'load' => PWSS::AJAX_TREE_LOAD,
        'rows' => PWSS::AJAX_TREE_ROWS,
        'move' => PWSS::AJAX_TREE_MOVE,
        'toggle' => PWSS::AJAX_TREE_TOGGLE,
        'postGet' => PWSS::AJAX_POST_GET,
        'postSave' => PWSS::AJAX_POST_SAVE,
        'postCreate' => PWSS::AJAX_POST_CREATE,
        'postTrash' => PWSS::AJAX_POST_TRASH,
        'postRestore' => PWSS::AJAX_POST_RESTORE,
        'postBulkEdit' => PWSS::AJAX_POST_BULK_EDIT,
        'postBulkTrash' => PWSS::AJAX_POST_BULK_TRASH,
        'postClone' => PWSS::AJAX_POST_CLONE,
        'postTreeHide' => PWSS::AJAX_POST_TREE_HIDE,
        'linkSave' => PWSS::AJAX_LINK_SAVE,
        'linkDelete' => PWSS::AJAX_LINK_DELETE,
        'linkSearch' => PWSS::AJAX_LINK_SEARCH,
        'navSave' => PWSS::AJAX_NAV_SAVE,
        'menuSync' => PWSS::AJAX_MENU_SYNC,
      ],
      'canCreate' => current_user_can( $object->cap->create_posts ),
      'createStatuses' => $this->get_post_actions_service()->get_allowed_statuses( $post_type, 'draft' ),
      'templates' => $this->get_post_actions_service()->get_template_choices( $post_type, null ),
      'authors' => $author_pairs,
      'bulkStatuses' => $this->get_post_actions_service()->get_allowed_statuses( $post_type, '' ),
      'labels' => [
        'singular' => $object->labels->singular_name,
        'plural' => $object->labels->name,
        'addNew' => $object->labels->add_new_item,
      ],
      'postType' => $post_type,
      'canReorder' => current_user_can( $this->get_reorder_capability( $post_type ) ),
      'nesting' => ! empty( $settings['nesting'] ),
      'hierarchical' => is_post_type_hierarchical( $post_type ),
      'thumbnails' => $this->tree_shows_thumbnails( $post_type ),
      'maxDepth' => (int) $settings['max_depth'],
      'expanded' => $this->get_expanded_ids( $post_type ),
      'expandAllLimit' => PWSS::EXPANDED_LIMIT,
      'rowsBatch' => PWSS::ROWS_BATCH_LIMIT,
      'editUrl' => admin_url( 'post.php?action=edit&post=' ),
      'statuses' => $statuses,
      'i18n' => $this->get_tree_i18n( $object->labels->not_found ),
    ];

    // JSON keeps numbers and booleans; wp_localize_script() would turn them into strings.
    wp_add_inline_script( PWSS::HANDLE_TREE_JS, 'window.' . PWSS::JS_TREE_OBJECT . ' = ' . wp_json_encode( $tree_data ) . ';', 'before' );

    /**
     * Fires after a post tree's scripts are enqueued, so other plugins can add their own:
     * depend on the tree script's handle and use `window.pwssTree` (row actions, row
     * buttons, refresh). Data a script needs per row can be added with `pwss_tree_node`.
     *
     * @param string $post_type Post type of the tree.
     * @param string $handle    The tree script's handle.
     */
    do_action( PWSS::HOOK_TREE_ENQUEUE_SCRIPTS, $post_type, PWSS::HANDLE_TREE_JS );
  }

  /**
   * Interface strings for the tree script, shared by the post and term trees.
   *
   * @param string $not_found Message for an empty tree.
   *
   * @return array<string, string>
   */
  protected function get_tree_i18n( $not_found ) {
    return [
      'noTitle' => __( '(no title)', 'presswell-site-structure' ),
      'loading' => __( 'Loading…', 'presswell-site-structure' ),
      'loadFailed' => __( 'The tree could not be loaded.', 'presswell-site-structure' ),
      'empty' => $not_found,
      'noMatches' => __( 'No matching items.', 'presswell-site-structure' ),
      'saving' => __( 'Saving…', 'presswell-site-structure' ),
      'saved' => __( 'Saved.', 'presswell-site-structure' ),
      'saveFailed' => __( 'The move could not be saved and was undone.', 'presswell-site-structure' ),
      'expand' => __( 'Expand', 'presswell-site-structure' ),
      'collapse' => __( 'Collapse', 'presswell-site-structure' ),
      'dragHandle' => __( 'Drag to move', 'presswell-site-structure' ),
      'actions' => __( 'Actions', 'presswell-site-structure' ),
      'edit' => __( 'Edit', 'presswell-site-structure' ),
      'moveTo' => __( 'Move to…', 'presswell-site-structure' ),
      'moveUp' => __( 'Move up', 'presswell-site-structure' ),
      'moveDown' => __( 'Move down', 'presswell-site-structure' ),
      'moveTop' => __( 'Move to top', 'presswell-site-structure' ),
      'moveBottom' => __( 'Move to bottom', 'presswell-site-structure' ),
      'indent' => __( 'Make child of previous item', 'presswell-site-structure' ),
      'outdent' => __( 'Move out one level', 'presswell-site-structure' ),
      'topLevel' => __( 'Top level', 'presswell-site-structure' ),
      'firstChild' => __( 'First item', 'presswell-site-structure' ),
      'lastChild' => __( 'Last item', 'presswell-site-structure' ),
      'move' => __( 'Move', 'presswell-site-structure' ),
      'cancel' => __( 'Cancel', 'presswell-site-structure' ),
      'searchParent' => __( 'Search for a new parent', 'presswell-site-structure' ),
      'position' => __( 'Position', 'presswell-site-structure' ),
      /* translators: %s: item title. */
      'moveToTitle' => __( 'Move “%s”', 'presswell-site-structure' ),
      /* translators: %d: number of rows. */
      'expandAllConfirm' => __( 'Expanding everything will show %d rows and may be slow. Continue?', 'presswell-site-structure' ),
      /* translators: 1: item title, 2: parent title. */
      'movedUnder' => __( '%1$s moved under %2$s.', 'presswell-site-structure' ),
      /* translators: %s: item title. */
      'movedTop' => __( '%s moved to the top level.', 'presswell-site-structure' ),
      /* translators: 1: position, 2: number of siblings. */
      'position_of' => __( 'Position %1$d of %2$d.', 'presswell-site-structure' ),
      /* translators: %s: user display name. */
      'lockedBy' => __( '%s is editing', 'presswell-site-structure' ),
      'password' => __( 'Password protected', 'presswell-site-structure' ),
      'maxDepth' => __( 'This would exceed the maximum depth.', 'presswell-site-structure' ),
      'quickEdit' => __( 'Quick edit', 'presswell-site-structure' ),
      'addChild' => __( 'Add children', 'presswell-site-structure' ),
      'insertBefore' => __( 'Insert before', 'presswell-site-structure' ),
      'insertAfter' => __( 'Insert after', 'presswell-site-structure' ),
      'trash' => __( 'Move to Trash', 'presswell-site-structure' ),
      /* translators: %s: item title. */
      'quickEditTitle' => __( 'Quick edit “%s”', 'presswell-site-structure' ),
      'termSeparatorHint' => __( 'Separate with commas', 'presswell-site-structure' ),
      'termsTruncated' => __( 'Only the first 1,000 terms are listed. Use the editor for the rest.', 'presswell-site-structure' ),
      'noChoice' => __( '— Select —', 'presswell-site-structure' ),
      'addTopTitle' => __( 'Add to the top level', 'presswell-site-structure' ),
      /* translators: %s: item title. */
      'addChildTitle' => __( 'Add under “%s”', 'presswell-site-structure' ),
      /* translators: %s: item title. */
      'insertBeforeTitle' => __( 'Insert before “%s”', 'presswell-site-structure' ),
      /* translators: %s: item title. */
      'insertAfterTitle' => __( 'Insert after “%s”', 'presswell-site-structure' ),
      'titleLabel' => __( 'Title', 'presswell-site-structure' ),
      'enterTitle' => __( 'Enter at least one title.', 'presswell-site-structure' ),
      /* translators: %d: number of items added. */
      'added' => __( 'Added %d.', 'presswell-site-structure' ),
      /* translators: %d: number of items trashed. */
      'trashed' => __( 'Moved %d to the Trash.', 'presswell-site-structure' ),
      'undo' => __( 'Undo', 'presswell-site-structure' ),
      'restored' => __( 'Restored.', 'presswell-site-structure' ),
      /* translators: %s: item title. */
      'trashTitle' => __( 'Move “%s” to the Trash', 'presswell-site-structure' ),
      /* translators: %d: number of descendants. */
      'trashOnly' => __( 'Only this item. Its %d descendants move to the top level until it is restored.', 'presswell-site-structure' ),
      /* translators: %d: number of descendants. */
      'trashWithChildren' => __( 'This item and its %d descendants.', 'presswell-site-structure' ),
      'navHidden' => __( 'Hidden in menu', 'presswell-site-structure' ),
      'orphan' => __( 'Parent in Trash', 'presswell-site-structure' ),
      'treeHidden' => __( 'Hidden in tree', 'presswell-site-structure' ),
      'hideInTree' => __( 'Hide in tree', 'presswell-site-structure' ),
      'showInTree' => __( 'Show in tree', 'presswell-site-structure' ),
      /* translators: %s: page title. */
      'treeHiddenNotice' => __( '“%s” is hidden in the tree. It is still published and in the menu; use “Show hidden” to see it.', 'presswell-site-structure' ),
      /* translators: %d: number of hidden items. */
      'showHidden' => __( 'Show hidden (%d)', 'presswell-site-structure' ),
      'link' => __( 'Link', 'presswell-site-structure' ),
      'hideInMenu' => __( 'Hide in menu', 'presswell-site-structure' ),
      'showInMenu' => __( 'Show in menu', 'presswell-site-structure' ),
      'addLink' => __( 'Add link here', 'presswell-site-structure' ),
      'editLink' => __( 'Edit link', 'presswell-site-structure' ),
      'deleteLink' => __( 'Delete link', 'presswell-site-structure' ),
      'addLinkTitle' => __( 'Add a link', 'presswell-site-structure' ),
      /* translators: %s: parent title. */
      'addLinkUnderTitle' => __( 'Add a link under “%s”', 'presswell-site-structure' ),
      /* translators: %s: link label. */
      'editLinkTitle' => __( 'Edit link “%s”', 'presswell-site-structure' ),
      /* translators: %s: link label. */
      'deleteLinkConfirm' => __( 'Delete the link “%s”? Links under it move up a level.', 'presswell-site-structure' ),
      'linkDeleted' => __( 'Link deleted.', 'presswell-site-structure' ),
      'linkSaved' => __( 'Link saved.', 'presswell-site-structure' ),
      'chooseTarget' => __( 'Choose what the link points to.', 'presswell-site-structure' ),
      'noResults' => __( 'Nothing found.', 'presswell-site-structure' ),
      'syncing' => __( 'Syncing…', 'presswell-site-structure' ),
      'pageUnderLink' => __( 'Pages cannot be placed under a link.', 'presswell-site-structure' ),
      /* translators: %s: item title. */
      'select' => __( 'Select %s', 'presswell-site-structure' ),
      /* translators: %d: number of selected items. */
      'selectedCount' => __( '%d Selected', 'presswell-site-structure' ),
      /* translators: 1: number of items, 2: post type name, e.g. "Pages". */
      'itemCount' => __( '%1$d %2$s', 'presswell-site-structure' ),
      /* translators: 1: number of matching items, 2: total number of items, 3: post type name. */
      'itemCountFiltered' => __( '%1$d of %2$d %3$s', 'presswell-site-structure' ),
      'noChange' => __( '— No change —', 'presswell-site-structure' ),
      /* translators: %d: number of items. */
      'bulkEditTitle' => __( 'Edit %d items', 'presswell-site-structure' ),
      /* translators: %d: number of items. */
      'bulkUpdated' => __( 'Updated %d.', 'presswell-site-structure' ),
      /* translators: 1: number of items, 2: first error message. */
      'bulkFailed' => __( '%1$d could not be changed: %2$s', 'presswell-site-structure' ),
      /* translators: %d: number of items. */
      'bulkTrashTitle' => __( 'Move %d items to the Trash', 'presswell-site-structure' ),
      /* translators: %d: number of descendants. */
      'bulkTrashOnly' => __( 'Only the selected items. Their %d other descendants move to the top level until restored.', 'presswell-site-structure' ),
      /* translators: %d: number of descendants. */
      'bulkTrashWithChildren' => __( 'The selected items and their %d other descendants.', 'presswell-site-structure' ),
      'clone' => __( 'Clone…', 'presswell-site-structure' ),
      /* translators: %s: item title. */
      'cloneTitle' => __( 'Clone “%s”', 'presswell-site-structure' ),
      /* translators: %d: number of descendants. */
      'cloneChildren' => __( 'Include its %d descendants', 'presswell-site-structure' ),
      /* translators: %d: number of items created. */
      'cloned' => __( 'Created %d.', 'presswell-site-structure' ),
    ];
  }

  /**
   * Expanded parent IDs saved for the current user.
   *
   * @param string $post_type Post type name.
   *
   * @return int[]
   */
  public function get_expanded_ids( $post_type ) {
    $stored = get_user_meta( get_current_user_id(), PWSS::META_USER_EXPANDED, true );

    if ( ! is_array( $stored ) || empty( $stored[ $post_type ] ) || ! is_array( $stored[ $post_type ] ) ) {
      return [];
    }

    return array_values( array_slice( array_filter( array_map( 'absint', $stored[ $post_type ] ) ), 0, PWSS::EXPANDED_LIMIT ) );
  }

  /**
   * Stop a tree AJAX request unless the nonce, method, post type, and capability check out.
   *
   * @param bool   $write        Whether the request changes data (POST only).
   * @param string $nonce_action Nonce action for the area the handler belongs to.
   *
   * @return string Post type.
   */
  protected function verify_tree_request( $write = false, $nonce_action = PWSS::NONCE_TREE ) {
    $this->verify_ajax_request( $nonce_action, $write );
    $post_type = $this->get_request_field( 'post_type' );
    $object = get_post_type_object( $post_type );

    if ( ! $object || null === $this->get_tree_settings( $post_type ) || ! current_user_can( $object->cap->edit_posts ) ) {
      wp_send_json_error( [ 'code' => 'pwss_forbidden', 'message' => __( 'You are not allowed to view this tree.', 'presswell-site-structure' ) ], 403 );
    }

    return $post_type;
  }

  /**
   * Decode the JSON `payload` field of a write request.
   *
   * @return array
   */
  protected function get_tree_payload() {
    return $this->get_request_field( 'payload', [] );
  }

  /**
   * Return the whole tree skeleton.
   */
  public function ajax_tree_load() {
    $post_type = $this->verify_tree_request();
    $nodes = $this->get_tree_query_service()->load_nodes( $post_type );

    wp_send_json_success( $this->get_tree_query_service()->to_skeleton( $nodes ) );
  }

  /**
   * Return display details for rendered rows.
   */
  public function ajax_tree_rows() {
    $post_type = $this->verify_tree_request();

    wp_send_json_success( [ 'rows' => $this->get_tree_query_service()->load_rows( $post_type, $this->get_request_field( 'ids' ) ) ] );
  }

  /**
   * Save one move.
   */
  public function ajax_tree_move() {
    $post_type = $this->verify_tree_request( true );
    $payload = $this->get_tree_payload();

    $node_id = isset( $payload['node'] ) && is_scalar( $payload['node'] ) ? absint( $payload['node'] ) : 0;
    $parent_id = isset( $payload['parent'] ) && is_scalar( $payload['parent'] ) ? absint( $payload['parent'] ) : 0;
    $siblings = isset( $payload['siblings'] ) && is_array( $payload['siblings'] ) ? array_map( 'absint', array_filter( $payload['siblings'], 'is_scalar' ) ) : [];

    if ( ! current_user_can( $this->get_reorder_capability( $post_type ) ) || $node_id < 1 || ! $this->can_move_tree_node( $post_type, $node_id ) ) {
      wp_send_json_error( [ 'code' => 'pwss_forbidden', 'message' => __( 'You are not allowed to reorder this item.', 'presswell-site-structure' ) ], 403 );
    }

    $result = $this->get_order_service()->move( $post_type, $node_id, $parent_id, $siblings, $this->get_tree_settings( $post_type ) );

    if ( is_wp_error( $result ) ) {
      $data = $result->get_error_data();
      $status = isset( $data['status'] ) ? (int) $data['status'] : 400;
      $this->debug_log( 'Tree move refused', [ 'post_type' => $post_type, 'node' => $node_id, 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ] );

      wp_send_json_error( [
        'code' => $result->get_error_code(),
        'message' => $result->get_error_message(),
        'children' => isset( $data['children'] ) ? $data['children'] : null,
      ], $status );
    }

    wp_send_json_success( $result );
  }

  /**
   * Whether the current user may move one node of a tree.
   *
   * Links are menu items of the managed menu, which the lock denies edit_post on for
   * everyone; moving them is governed by the navigation capability instead.
   *
   * @param string $post_type Tree post type.
   * @param int    $node_id   Post or menu item ID.
   *
   * @return bool
   */
  protected function can_move_tree_node( $post_type, $node_id ) {
    if ( 'nav_menu_item' !== get_post_type( $node_id ) ) {
      return current_user_can( 'edit_post', $node_id );
    }

    $menu_id = $this->get_tree_menu_id( $post_type );

    return $menu_id > 0
      && ! is_wp_error( $this->get_link_service()->get_link_item( $menu_id, $node_id ) )
      && current_user_can( $this->get_menu_capability() );
  }

  /**
   * Save the current user's expanded parents.
   */
  public function ajax_tree_toggle() {
    $post_type = $this->verify_tree_request( true );
    $payload = $this->get_tree_payload();
    $ids = isset( $payload['expanded'] ) && is_array( $payload['expanded'] ) ? $payload['expanded'] : [];
    $ids = array_filter( array_map( 'intval', array_filter( $ids, 'is_scalar' ) ), static function( $id ) {
      return $id > 0;
    } );
    $ids = array_values( array_slice( array_unique( $ids ), 0, PWSS::EXPANDED_LIMIT ) );

    $user_id = get_current_user_id();
    $stored = get_user_meta( $user_id, PWSS::META_USER_EXPANDED, true );
    $stored = is_array( $stored ) ? $stored : [];
    $stored[ $post_type ] = $ids;

    update_user_meta( $user_id, PWSS::META_USER_EXPANDED, $stored );

    wp_send_json_success( [ 'count' => count( $ids ) ] );
  }
}
