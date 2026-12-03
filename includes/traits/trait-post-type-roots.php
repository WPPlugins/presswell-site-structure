<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Post type root pages: rewrite slugs, routing, menu highlighting, and archive helpers.
 */
trait PWSS_Post_Type_Roots_Trait {

  /**
   * Lazily constructed roots service.
   *
   * @var PWSS_Post_Type_Roots_Service|null
   */
  protected $post_type_roots_service = null;

  /**
   * Whether a page changed during this request, so root paths may be stale.
   *
   * @var bool
   */
  protected $root_paths_dirty = false;

  /**
   * Rewrite slugs as registered, before root pages replaced them.
   *
   * @var array<string, string>
   */
  protected $registered_rewrite_slugs = [];

  /**
   * Root page context for the current front-end request; false until computed.
   *
   * @var array|null|false
   */
  protected $root_menu_context = false;

  /**
   * Register root page hooks.
   */
  protected function construct_post_type_roots_trait() {
    add_filter( 'register_post_type_args', [ $this, 'filter_root_post_type_args' ], PWSS::ROOT_ARGS_PRIORITY, 2 );
    add_action( 'init', [ $this, 'maybe_prime_root_paths' ], 1 );
    add_action( 'wp_loaded', [ $this, 'maybe_flush_root_rewrites' ] );
    add_action( 'clean_post_cache', [ $this, 'mark_root_paths_dirty' ], 10, 2 );
    add_action( 'shutdown', [ $this, 'maybe_refresh_root_paths' ] );
    add_filter( 'display_post_states', [ $this, 'filter_root_post_states' ], 10, 2 );
    add_filter( 'pre_post_link', [ $this, 'filter_post_link_prefix' ], 10, 2 );
    add_filter( 'post_rewrite_rules', [ $this, 'filter_post_rewrite_prefix' ] );
    add_action( 'update_option_page_for_posts', [ $this, 'refresh_root_paths_now' ] );
    add_action( 'update_option_show_on_front', [ $this, 'refresh_root_paths_now' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_ROOT_PAGE_SEARCH, [ $this, 'ajax_root_page_search' ] );

    if ( is_admin() ) {
      return;
    }

    add_filter( 'request', [ $this, 'filter_root_request' ] );
    add_action( 'template_redirect', [ $this, 'redirect_unprefixed_post_url' ], 0 );
    add_filter( 'nav_menu_css_class', [ $this, 'filter_root_menu_classes' ], 10, 2 );
    add_filter( 'render_block_core/navigation-link', [ $this, 'filter_root_navigation_block' ], 10, 2 );
    add_filter( 'render_block_core/navigation-submenu', [ $this, 'filter_root_navigation_block' ], 10, 2 );
    add_filter( 'post_type_archive_title', [ $this, 'filter_root_archive_title' ], 10, 2 );
    add_action( 'admin_bar_menu', [ $this, 'add_root_admin_bar_edit_link' ], 81 );
  }

  /**
   * Return the roots service.
   *
   * @return PWSS_Post_Type_Roots_Service
   */
  protected function get_post_type_roots_service() {
    if ( null === $this->post_type_roots_service ) {
      $this->post_type_roots_service = new PWSS_Post_Type_Roots_Service( $this );
    }

    return $this->post_type_roots_service;
  }

  /**
   * Replace a post type's rewrite slug with its root page path.
   *
   * @param array  $args      Registration arguments.
   * @param string $post_type Post type name.
   *
   * @return array
   */
  public function filter_root_post_type_args( $args, $post_type ) {
    if ( is_array( $args ) ) {
      $this->registered_rewrite_slugs[ $post_type ] = ( isset( $args['rewrite']['slug'] ) && is_string( $args['rewrite']['slug'] ) ) ? $args['rewrite']['slug'] : $post_type;
    }

    return $this->get_post_type_roots_service()->filter_post_type_args( $args, $post_type );
  }

  /**
   * Compute root paths once when they have never been stored, before post types register.
   */
  public function maybe_prime_root_paths() {
    if ( false !== get_option( PWSS::OPTION_ROOT_PATHS, false ) ) {
      return;
    }

    $this->get_post_type_roots_service()->refresh_paths();
  }

  /**
   * Flush rewrite rules once after a root path changed.
   */
  public function maybe_flush_root_rewrites() {
    if ( ! get_option( PWSS::OPTION_FLUSH_REWRITES ) ) {
      return;
    }

    delete_option( PWSS::OPTION_FLUSH_REWRITES );
    // Soft flush: the rules are internal to WordPress and don't need .htaccess changes.
    flush_rewrite_rules( false );
  }

  /**
   * Note that a page changed, so root paths are recomputed at the end of the request.
   *
   * Moving, renaming, publishing, trashing, or deleting a page all clean its cache.
   *
   * @param int     $post_id Post ID.
   * @param WP_Post $post    Post object.
   */
  public function mark_root_paths_dirty( $post_id, $post = null ) {
    if ( $this->root_paths_dirty || ! $post instanceof WP_Post || 'page' !== $post->post_type ) {
      return;
    }

    if ( empty( $this->get_post_type_roots_service()->get_configured_roots() ) && ! $this->get_setting( 'posts_prefix', false ) ) {
      return;
    }

    $this->root_paths_dirty = true;
  }

  /**
   * Root paths as they'd be computed now, without storing them.
   *
   * @return array<string, string>
   */
  public function compute_root_paths() {
    return $this->get_post_type_roots_service()->compute_paths();
  }

  /**
   * Recompute root paths right away (the Reading settings changed).
   */
  public function refresh_root_paths_now() {
    $this->get_post_type_roots_service()->refresh_paths();
  }

  /**
   * Start a post's permalink with the posts page path, when that setting is on.
   *
   * Only posts change: category, tag, and date archives, and other post types keep
   * their URLs, because the permalink structure option itself is never changed.
   *
   * @param string  $permalink Permalink structure for this post.
   * @param WP_Post $post      Post.
   *
   * @return string
   */
  public function filter_post_link_prefix( $permalink, $post ) {
    $paths = $this->get_post_type_roots_service()->get_stored_paths();

    if ( ! $post instanceof WP_Post || 'post' !== $post->post_type || empty( $paths['post'] ) ) {
      return $permalink;
    }

    return $this->get_post_type_roots_service()->prefix_structure( $permalink, $paths['post'] );
  }

  /**
   * The prefixed URL for a post requested at its old, unprefixed address, or ''.
   *
   * Turning the prefix on (or renaming the posts page) moves every post URL. The old
   * rules stay in place behind the prefixed ones, so old links still find the post and
   * get a permanent redirect, and unknown URLs are still 404s.
   *
   * @param string $request Request path, as `$wp->request`.
   * @param int    $post_id Post the request resolved to.
   *
   * @return string
   */
  public function get_unprefixed_post_redirect( $request, $post_id ) {
    $paths = $this->get_post_type_roots_service()->get_stored_paths();
    $request = trim( (string) $request, '/' );

    if ( empty( $paths['post'] ) || '' === $request || 0 === strpos( $request . '/', $paths['post'] . '/' ) || 'post' !== get_post_type( $post_id ) ) {
      return '';
    }

    return (string) get_permalink( $post_id );
  }

  /**
   * Send posts requested at their old address to the prefixed one.
   */
  public function redirect_unprefixed_post_url() {
    global $wp;

    if ( ! $wp instanceof WP || ! is_singular( 'post' ) ) {
      return;
    }

    $url = $this->get_unprefixed_post_redirect( $wp->request, get_queried_object_id() );

    if ( '' === $url ) {
      return;
    }

    // Sanitized as a URL, so encoded values survive.
    $query = isset( $_SERVER['QUERY_STRING'] ) && '' !== $_SERVER['QUERY_STRING'] ? sanitize_url( '?' . wp_unslash( $_SERVER['QUERY_STRING'] ) ) : '';

    if ( wp_safe_redirect( $url . $query, 301, 'Presswell Site Structure' ) ) {
      exit;
    }
  }

  /**
   * Add post rewrite rules for the prefixed structure, ahead of the usual ones.
   *
   * @param array $rules Post rewrite rules.
   *
   * @return array
   */
  public function filter_post_rewrite_prefix( $rules ) {
    global $wp_rewrite;

    $paths = $this->get_post_type_roots_service()->get_stored_paths();

    if ( empty( $paths['post'] ) || ! $wp_rewrite instanceof WP_Rewrite || '' === (string) $wp_rewrite->permalink_structure ) {
      return $rules;
    }

    $prefixed = $wp_rewrite->generate_rewrite_rules( $this->get_post_type_roots_service()->prefix_structure( $wp_rewrite->permalink_structure, $paths['post'] ), EP_PERMALINK );

    // The unprefixed rules stay behind them: old links redirect (above), and unknown
    // URLs still match the post rule and 404 rather than falling through to the home page.
    return array_merge( $prefixed, is_array( $rules ) ? $rules : [] );
  }

  /**
   * Recompute root paths when a page changed during this request.
   *
   * @return bool Whether any path changed.
   */
  public function maybe_refresh_root_paths() {
    if ( ! $this->root_paths_dirty ) {
      return false;
    }

    $this->root_paths_dirty = false;

    return $this->get_post_type_roots_service()->refresh_paths();
  }

  /**
   * Return the root page assigned to a post type.
   *
   * @param string $post_type Post type name.
   *
   * @return int
   */
  public function get_post_type_root( $post_type ) {
    if ( 'post' === $post_type ) {
      return (int) get_option( 'page_for_posts' );
    }

    $config = $this->get_post_type_roots_service()->get_root_config( (string) $post_type );

    if ( null === $config ) {
      return 0;
    }

    $page = get_post( (int) $config['page_id'] );

    if ( ! $page instanceof WP_Post || 'page' !== $page->post_type || 'trash' === $page->post_status ) {
      return 0;
    }

    return (int) $page->ID;
  }

  /**
   * Return the post type a page is the root page for.
   *
   * @param int $page_id Page ID.
   *
   * @return string
   */
  public function get_root_post_type( $page_id ) {
    $page_id = (int) $page_id;

    if ( $page_id < 1 ) {
      return '';
    }

    foreach ( $this->get_post_type_roots_service()->get_configured_roots() as $post_type => $config ) {
      if ( (int) $config['page_id'] === $page_id ) {
        return (string) $post_type;
      }
    }

    if ( (int) get_option( 'page_for_posts' ) === $page_id ) {
      return 'post';
    }

    return '';
  }

  /**
   * Return the root page for the current post type archive or blog home.
   *
   * @return int
   */
  public function get_archive_page() {
    if ( is_home() ) {
      return (int) get_option( 'page_for_posts' );
    }

    if ( ! is_post_type_archive() ) {
      return 0;
    }

    $post_type = get_query_var( 'post_type' );

    if ( is_array( $post_type ) ) {
      $post_type = reset( $post_type );
    }

    return is_string( $post_type ) ? $this->get_post_type_root( $post_type ) : 0;
  }

  /**
   * Return the registered rewrite slug a root page path replaced.
   *
   * @param string $post_type Post type name.
   *
   * @return string
   */
  public function get_registered_rewrite_slug( $post_type ) {
    return isset( $this->registered_rewrite_slugs[ $post_type ] ) ? $this->registered_rewrite_slugs[ $post_type ] : (string) $post_type;
  }

  /**
   * Route requests for child pages of a root page to the page instead of the post type.
   *
   * @param array $query_vars Parsed query vars.
   *
   * @return array
   */
  public function filter_root_request( $query_vars ) {
    global $wp;

    if ( ! is_array( $query_vars ) || isset( $query_vars['pagename'] ) || ! $wp instanceof WP ) {
      return $query_vars;
    }

    $paths = $this->get_post_type_roots_service()->get_stored_paths();

    if ( empty( $paths ) ) {
      return $query_vars;
    }

    $resolved = $this->get_post_type_roots_service()->resolve_request_page( (string) $wp->request, $paths );

    if ( null === $resolved ) {
      return $query_vars;
    }

    $page_vars = [ 'pagename' => $resolved['pagename'] ];

    if ( '' !== $resolved['page'] ) {
      $page_vars['page'] = $resolved['page'];
    }

    return $page_vars;
  }

  /**
   * Work out which root page the current request belongs to.
   *
   * @return array{post_type: string, root: int, ancestors: int[], archive: bool}|null
   */
  protected function get_root_menu_context() {
    if ( false !== $this->root_menu_context ) {
      return $this->root_menu_context;
    }

    $this->root_menu_context = null;

    foreach ( $this->get_post_type_roots_service()->get_configured_roots() as $post_type => $config ) {
      $is_archive = is_post_type_archive( $post_type );

      if ( ! $is_archive && ! is_singular( $post_type ) ) {
        continue;
      }

      $root = $this->get_post_type_root( $post_type );

      if ( $root < 1 ) {
        continue;
      }

      $this->root_menu_context = [
        'post_type' => (string) $post_type,
        'root' => $root,
        'ancestors' => array_map( 'intval', get_post_ancestors( $root ) ),
        'archive' => $is_archive,
      ];

      break;
    }

    return $this->root_menu_context;
  }

  /**
   * Mark the root page's menu item as current on its post type's archive and posts.
   *
   * Core does this only for the posts page.
   *
   * @param string[] $classes Menu item classes.
   * @param WP_Post  $item    Menu item.
   *
   * @return string[]
   */
  public function filter_root_menu_classes( $classes, $item ) {
    if ( ! is_array( $classes ) || ! is_object( $item ) || ! isset( $item->type, $item->object, $item->object_id ) ) {
      return $classes;
    }

    if ( 'post_type' !== $item->type || 'page' !== $item->object ) {
      return $classes;
    }

    $added = $this->get_root_menu_classes( (int) $item->object_id, $item );

    return empty( $added ) ? $classes : array_values( array_unique( array_merge( $classes, $added ) ) );
  }

  /**
   * Classes for a menu entry linking to a page, in the current root page context.
   *
   * @param int    $page_id Page the entry links to.
   * @param object $item    Menu item, or the navigation block (as an object) for block menus.
   *
   * @return string[]
   */
  protected function get_root_menu_classes( $page_id, $item ) {
    $context = $this->get_root_menu_context();

    if ( null === $context ) {
      return [];
    }

    $added = [];

    if ( $page_id === $context['root'] ) {
      $added = $context['archive'] ? [ 'current-menu-item', 'current_page_item' ] : [ 'current-menu-ancestor', 'current_page_parent', 'current_page_ancestor' ];
    } elseif ( in_array( $page_id, $context['ancestors'], true ) ) {
      $added = [ 'current-menu-ancestor', 'current_page_ancestor' ];
    }

    /**
     * Filter the classes added to a menu item for the current root page context.
     *
     * @param string[] $added   Classes to add.
     * @param object   $item    Menu item (classic menus) or block (Navigation blocks).
     * @param array    $context Root page context.
     */
    $added = apply_filters( PWSS::FILTER_ROOT_MENU_CLASSES, $added, $item, $context );

    return is_array( $added ) ? array_values( array_map( 'strval', $added ) ) : [];
  }

  /**
   * Mark the root page's link in Navigation blocks, as classic menus are marked.
   *
   * @param string $content Rendered block.
   * @param array  $block   Parsed block.
   *
   * @return string
   */
  public function filter_root_navigation_block( $content, $block ) {
    $attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : [];

    if ( '' === (string) $content || empty( $attrs['id'] ) || ( isset( $attrs['kind'] ) && 'post-type' !== $attrs['kind'] ) || ( isset( $attrs['type'] ) && 'page' !== $attrs['type'] ) ) {
      return $content;
    }

    $added = $this->get_root_menu_classes( (int) $attrs['id'], (object) $block );

    if ( empty( $added ) ) {
      return $content;
    }

    $tags = new WP_HTML_Tag_Processor( (string) $content );

    if ( ! $tags->next_tag( 'li' ) ) {
      return $content;
    }

    foreach ( $added as $class ) {
      $tags->add_class( $class );
    }

    // On the archive, the root page's link is the current page.
    if ( in_array( 'current-menu-item', $added, true ) && $tags->next_tag( 'a' ) ) {
      $tags->set_attribute( 'aria-current', 'page' );
    }

    return $tags->get_updated_html();
  }

  /**
   * Label root pages in page lists, like core's "Posts Page".
   *
   * @param string[] $states Post states.
   * @param WP_Post  $post   Post object.
   *
   * @return string[]
   */
  public function filter_root_post_states( $states, $post ) {
    if ( ! is_array( $states ) || ! $post instanceof WP_Post || 'page' !== $post->post_type ) {
      return $states;
    }

    $post_type = $this->get_root_post_type( $post->ID );

    // Core already labels the posts page.
    if ( '' === $post_type || 'post' === $post_type ) {
      return $states;
    }

    $object = get_post_type_object( $post_type );

    if ( ! $object ) {
      return $states;
    }

    /* translators: %s: post type plural name, e.g. "People". */
    $states[ 'pwss_root_' . $post_type ] = sprintf( __( '%s Page', 'presswell-site-structure' ), $object->labels->name );

    return $states;
  }

  /**
   * Use the root page's title for its post type archive.
   *
   * @param string $name      Archive title.
   * @param string $post_type Post type name.
   *
   * @return string
   */
  public function filter_root_archive_title( $name, $post_type = '' ) {
    $config = $this->get_post_type_roots_service()->get_root_config( (string) $post_type );

    if ( null === $config || empty( $config['archive'] ) ) {
      return $name;
    }

    $root = $this->get_post_type_root( (string) $post_type );

    return $root > 0 ? get_the_title( $root ) : $name;
  }

  /**
   * Add an "Edit Page" admin bar link to an archive served at its root page URL.
   *
   * @param WP_Admin_Bar $wp_admin_bar Admin bar.
   */
  public function add_root_admin_bar_edit_link( $wp_admin_bar ) {
    if ( ! $wp_admin_bar instanceof WP_Admin_Bar || $wp_admin_bar->get_node( 'edit' ) ) {
      return;
    }

    $root = $this->get_archive_page();

    if ( $root < 1 || ! current_user_can( 'edit_post', $root ) ) {
      return;
    }

    $wp_admin_bar->add_node( [
      'id' => 'edit',
      'title' => __( 'Edit Page', 'presswell-site-structure' ),
      'href' => get_edit_post_link( $root ),
    ] );
  }

  /**
   * Return the post types that can have a root page.
   *
   * Only types with front-end URLs qualify: a root page shapes URLs, the archive, and
   * menu highlighting, none of which apply to internal types such as ACF field groups
   * or form entries.
   *
   * @return string[]
   */
  public function get_root_eligible_post_types() {
    $eligible = [];

    foreach ( get_post_types( [ 'show_ui' => true, '_builtin' => false ], 'objects' ) as $post_type => $object ) {
      if ( 0 === strpos( $post_type, 'wp_' ) || empty( $object->publicly_queryable ) ) {
        continue;
      }

      $eligible[] = (string) $post_type;
    }

    /**
     * Filter the post types offered a root page on the settings screen.
     *
     * @param string[] $eligible Post type names.
     */
    $filtered = apply_filters( PWSS::FILTER_ROOT_POST_TYPES, $eligible );

    if ( ! is_array( $filtered ) ) {
      return $eligible;
    }

    return array_values( array_filter( array_map( 'strval', $filtered ), 'post_type_exists' ) );
  }

  /**
   * Return a row per post type that can have a root page, for the settings screen.
   *
   * @return array[]
   */
  public function get_root_settings_rows() {
    $roots = $this->get_post_type_roots_service()->get_configured_roots();
    $paths = $this->get_post_type_roots_service()->get_stored_paths();
    $rows = [];

    foreach ( $this->get_root_eligible_post_types() as $post_type ) {
      $object = get_post_type_object( $post_type );
      $config = isset( $roots[ $post_type ] ) ? $roots[ $post_type ] : [ 'page_id' => 0, 'rewrite' => true, 'archive' => true ];
      $page_id = (int) $config['page_id'];

      $rows[] = [
        'post_type' => $post_type,
        'label' => $object->labels->name,
        'page_id' => $page_id,
        'page' => $page_id > 0 ? $this->get_root_page_choice( $page_id ) : null,
        'rewrite' => ! empty( $config['rewrite'] ),
        'archive' => ! empty( $config['archive'] ),
        'path' => isset( $paths[ $post_type ] ) ? $paths[ $post_type ] : '',
        'registered_slug' => $this->get_registered_rewrite_slug( $post_type ),
        'has_urls' => false !== $object->rewrite,
        'suspended' => $page_id > 0 && ! $this->get_post_type_roots_service()->is_active_root_page( $page_id ),
      ];
    }

    return $rows;
  }

  /**
   * A page as the root page picker shows it: plain-text title, path, and status.
   *
   * @param int|WP_Post $page Page.
   *
   * @return array{id: int, title: string, path: string, status: string}|null
   */
  public function get_root_page_choice( $page ) {
    $page = get_post( $page );

    if ( ! $page instanceof WP_Post || 'page' !== $page->post_type ) {
      return null;
    }

    $status = get_post_status_object( $page->post_status );
    $title = html_entity_decode( get_the_title( $page ), ENT_QUOTES, get_bloginfo( 'charset' ) );

    return [
      'id' => (int) $page->ID,
      'title' => '' !== trim( $title ) ? $title : __( '(no title)', 'presswell-site-structure' ),
      'path' => '/' . get_page_uri( $page ) . '/',
      'status' => 'publish' === $page->post_status || ! $status ? '' : $status->label,
    ];
  }

  /**
   * Search pages by title for the root page picker. A number also finds that page ID.
   * Root pages are usually section pages, so exact title matches come first, then pages
   * higher in the tree: "Events" finds the top Events page before each community's.
   */
  public function ajax_root_page_search() {
    if ( ! check_ajax_referer( PWSS::NONCE_ROOT_PAGE_SEARCH, 'nonce', false ) || ! current_user_can( 'manage_options' ) ) {
      wp_send_json_error( [ 'message' => __( 'You are not allowed to do that.', 'presswell-site-structure' ) ], 403 );
    }

    $search = isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : '';
    $ids = [];

    if ( ctype_digit( $search ) ) {
      $ids[] = (int) $search;
    }

    if ( '' !== $search ) {
      $matches = get_posts( [
        'post_type' => 'page',
        'post_status' => [ 'publish', 'private', 'draft' ],
        's' => $search,
        'search_columns' => [ 'post_title' ],
        'posts_per_page' => PWSS::ROOT_PAGE_SEARCH_CANDIDATES,
        'no_found_rows' => true,
        'update_post_meta_cache' => false,
        'update_post_term_cache' => false,
      ] );

      $needle = strtolower( $search );
      $ranked = [];

      foreach ( $matches as $page ) {
        $title = strtolower( trim( html_entity_decode( get_the_title( $page ), ENT_QUOTES, get_bloginfo( 'charset' ) ) ) );
        $ranked[ $page->ID ] = [ $title === $needle ? 0 : 1, count( get_post_ancestors( $page ) ), $title ];
      }

      asort( $ranked );
      $ids = array_merge( $ids, array_keys( $ranked ) );
    }

    $results = [];

    foreach ( array_unique( $ids ) as $id ) {
      $choice = $this->get_root_page_choice( $id );

      if ( $choice && in_array( get_post_status( $id ), [ 'publish', 'private', 'draft' ], true ) ) {
        $results[] = $choice;
      }

      if ( count( $results ) >= PWSS::ROOT_PAGE_SEARCH_LIMIT ) {
        break;
      }
    }

    wp_send_json_success( [ 'results' => $results ] );
  }

  /**
   * Recompute root paths for WP-CLI and report them.
   *
   * @param array $assoc_args CLI arguments (`flush`).
   *
   * @return array{ok: bool, changed: bool, roots: array[]}
   */
  public function run_roots_cli( $assoc_args = [] ) {
    $changed = $this->get_post_type_roots_service()->refresh_paths();
    $flush = ! isset( $assoc_args['flush'] ) || ! in_array( strtolower( (string) $assoc_args['flush'] ), [ '0', 'false', 'no' ], true );

    if ( $changed && $flush ) {
      $this->maybe_flush_root_rewrites();
    }

    $paths = $this->get_post_type_roots_service()->get_stored_paths();
    $rows = [];

    foreach ( $this->get_post_type_roots_service()->get_configured_roots() as $post_type => $config ) {
      $rows[] = [
        'post_type' => (string) $post_type,
        'page_id' => (int) $config['page_id'],
        'path' => isset( $paths[ $post_type ] ) ? $paths[ $post_type ] : '',
        'status' => isset( $paths[ $post_type ] ) ? 'active' : 'suspended',
      ];
    }

    return [
      'ok' => true,
      'changed' => $changed,
      'roots' => $rows,
    ];
  }
}
