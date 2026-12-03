<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Handles settings persistence, sanitization, and the settings form.
 */
trait PWSS_Settings_Trait {

  /**
   * Current settings, merged over defaults.
   *
   * @var array
   */
  public $settings = [];

  /**
   * Load settings and attach admin-side settings hooks.
   */
  protected function construct_settings_trait() {
    $this->load_settings();

    if ( ! is_admin() ) {
      return;
    }

    add_action( 'admin_post_' . PWSS::ACTION_UPDATE_SETTINGS, [ $this, 'handle_settings_update' ] );
    add_action( 'admin_notices', [ $this, 'render_settings_admin_notices' ] );
  }

  /**
   * Default settings shape. Later phases add sections here.
   *
   * @return array
   */
  protected function get_default_settings() {
    return [
      'post_types' => [
        'page' => $this->get_default_post_type_settings(),
      ],
      'menu' => $this->get_default_menu_settings(),
      'taxonomies' => [],
      'roots' => [],
      // Start post permalinks with the posts page's path (§10A).
      'posts_prefix' => false,
      'breadcrumbs' => $this->get_default_breadcrumb_settings(),
      // Featured posts per post type: `limit` 0 for none; 1 replaces the featured post.
      // `manual_order` off keeps the query's own order (date-based types).
      'featured' => [],
      // Settings tab: features that can be turned off entirely (PWSS::FEATURES).
      'features' => PWSS::FEATURES,
      // Settings tab: `on` writes the plugin's debug log (turns itself off after a week).
      'debug_logging' => 'off',
      // Settings tab: `on` also deletes editors' data (menu labels, orders) on uninstall.
      'remove_data_on_uninstall' => 'off',
    ];
  }

  /**
   * Breadcrumb defaults. Template functions, the shortcode, and the block can override
   * the display options per call.
   *
   * Per post type: `taxonomy` is the taxonomy whose term sits between the post type's
   * root and a single post ('' for none), and `term_parents` adds that term's parents.
   * Posts use categories unless set otherwise. Per taxonomy: `term_parents` shows a term
   * archive's parent terms.
   *
   * @return array
   */
  public function get_default_breadcrumb_settings() {
    return [
      'show_home' => true,
      'home_label' => '',
      'separator' => '›',
      'use_nav_labels' => true,
      'link_current' => false,
      'show_paged' => true,
      'schema' => false,
      'post_types' => [],
      'taxonomies' => [],
    ];
  }

  /**
   * Sanitize breadcrumb settings.
   *
   * @param mixed $raw Raw settings.
   *
   * @return array
   */
  protected function sanitize_breadcrumb_settings( $raw ) {
    $defaults = $this->get_default_breadcrumb_settings();
    $raw = is_array( $raw ) ? $raw : [];
    $clean = [];

    foreach ( [ 'show_home', 'use_nav_labels', 'link_current', 'show_paged', 'schema' ] as $key ) {
      $clean[ $key ] = array_key_exists( $key, $raw ) ? ! empty( $raw[ $key ] ) : $defaults[ $key ];
    }

    $clean['home_label'] = isset( $raw['home_label'] ) && is_scalar( $raw['home_label'] ) ? sanitize_text_field( (string) $raw['home_label'] ) : '';
    $clean['separator'] = isset( $raw['separator'] ) && is_scalar( $raw['separator'] ) ? sanitize_text_field( (string) $raw['separator'] ) : $defaults['separator'];
    $clean['post_types'] = [];
    $clean['taxonomies'] = [];

    foreach ( isset( $raw['post_types'] ) && is_array( $raw['post_types'] ) ? $raw['post_types'] : [] as $post_type => $row ) {
      $post_type = is_string( $post_type ) ? sanitize_key( $post_type ) : '';

      if ( '' === $post_type || ! is_array( $row ) ) {
        continue;
      }

      $clean['post_types'][ $post_type ] = [
        'taxonomy' => isset( $row['taxonomy'] ) && is_string( $row['taxonomy'] ) ? sanitize_key( $row['taxonomy'] ) : '',
        'term_parents' => ! empty( $row['term_parents'] ),
      ];
    }

    foreach ( isset( $raw['taxonomies'] ) && is_array( $raw['taxonomies'] ) ? $raw['taxonomies'] : [] as $taxonomy => $row ) {
      $taxonomy = is_string( $taxonomy ) ? sanitize_key( $taxonomy ) : '';

      if ( '' === $taxonomy || ! is_array( $row ) ) {
        continue;
      }

      $clean['taxonomies'][ $taxonomy ] = [ 'term_parents' => ! empty( $row['term_parents'] ) ];
    }

    ksort( $clean['post_types'] );
    ksort( $clean['taxonomies'] );

    return $clean;
  }

  /**
   * Sanitize the feature switches: every known feature, on or off.
   *
   * @param mixed $raw Raw switches keyed by feature.
   *
   * @return array<string, bool>
   */
  protected function sanitize_features( $raw ) {
    $raw = is_array( $raw ) ? $raw : [];
    $clean = [];

    foreach ( PWSS::FEATURES as $feature => $default ) {
      $clean[ $feature ] = array_key_exists( $feature, $raw ) ? ! empty( $raw[ $feature ] ) : $default;
    }

    return $clean;
  }

  /**
   * Whether a feature is on (Settings › Features). Unknown features count as on.
   *
   * @param string $feature Feature key from PWSS::FEATURES.
   *
   * @return bool
   */
  public function is_feature_enabled( $feature ) {
    $features = $this->get_setting( 'features', PWSS::FEATURES );

    return ! isset( PWSS::FEATURES[ $feature ] ) || ! empty( $features[ $feature ] );
  }

  /**
   * Turn a feature on (importers do this for the feature they fill).
   *
   * @param string $feature Feature key.
   */
  public function enable_feature( $feature ) {
    if ( ! isset( PWSS::FEATURES[ $feature ] ) || $this->is_feature_enabled( $feature ) ) {
      return;
    }

    $this->settings['features'][ $feature ] = true;
    $this->update_settings( $this->settings );
  }

  /**
   * Sanitize featured post settings. Unregistered post types are kept.
   *
   * @param mixed $raw Raw rows keyed by post type.
   *
   * @return array<string, array{limit: int, manual_order: bool}>
   */
  protected function sanitize_featured_settings( $raw ) {
    $clean = [];

    foreach ( is_array( $raw ) ? $raw : [] as $post_type => $row ) {
      $post_type = is_string( $post_type ) ? sanitize_key( $post_type ) : '';

      if ( '' === $post_type || 'attachment' === $post_type || ! is_array( $row ) ) {
        continue;
      }

      $limit = isset( $row['limit'] ) && is_scalar( $row['limit'] ) ? absint( $row['limit'] ) : 0;
      $clean[ $post_type ] = [
        'limit' => min( $limit, 500 ),
        // Rows saved before this setting existed are arranged by hand.
        'manual_order' => ! array_key_exists( 'manual_order', $row ) || ! empty( $row['manual_order'] ),
      ];
    }

    ksort( $clean );

    return $clean;
  }

  /**
   * Menu settings before anything is saved.
   *
   * @return array
   */
  protected function get_default_menu_settings() {
    return [
      'enabled' => false,
      'menu_id' => 0,
      'source_post_type' => 'page',
      'lock' => true,
      'include_private' => false,
      'new_pages_hidden' => false,
      'editors_can_edit' => true,
      'block_target' => false,
      'navigation_id' => 0,
    ];
  }

  /**
   * Sanitize menu settings.
   *
   * @param mixed $menu Raw menu settings.
   *
   * @return array
   */
  protected function sanitize_menu_settings( $menu ) {
    $defaults = $this->get_default_menu_settings();
    $menu = is_array( $menu ) ? $menu : [];
    $clean = [];

    foreach ( [ 'enabled', 'lock', 'include_private', 'new_pages_hidden', 'editors_can_edit', 'block_target' ] as $key ) {
      $clean[ $key ] = array_key_exists( $key, $menu ) ? ! empty( $menu[ $key ] ) : $defaults[ $key ];
    }

    $clean['menu_id'] = isset( $menu['menu_id'] ) && is_scalar( $menu['menu_id'] ) ? absint( $menu['menu_id'] ) : 0;
    $clean['navigation_id'] = isset( $menu['navigation_id'] ) && is_scalar( $menu['navigation_id'] ) ? absint( $menu['navigation_id'] ) : 0;
    $clean['source_post_type'] = isset( $menu['source_post_type'] ) && is_string( $menu['source_post_type'] ) && '' !== sanitize_key( $menu['source_post_type'] ) ? sanitize_key( $menu['source_post_type'] ) : $defaults['source_post_type'];

    return $clean;
  }

  /**
   * Tree settings for a post type that has no stored row.
   *
   * @return array{enabled: bool, replace_list: bool, nesting: bool, max_depth: int, apply_front_end: bool, thumbnails: bool}
   */
  protected function get_default_post_type_settings() {
    return [
      'enabled' => true,
      'replace_list' => true,
      'nesting' => true,
      'max_depth' => 0,
      'apply_front_end' => false,
      'thumbnails' => false,
    ];
  }

  /**
   * Retrieve persisted settings and apply defaults.
   */
  protected function load_settings() {
    $stored = get_option( PWSS::SETTINGS_KEY, false );

    if ( false === $stored ) {
      $this->update_settings( $this->get_default_settings() );
      $stored = get_option( PWSS::SETTINGS_KEY, [] );
    }

    $this->settings = $this->sanitize_settings( is_array( $stored ) ? $stored : [] );
  }

  /**
   * Read one top-level setting.
   *
   * @param string $key     Setting key.
   * @param mixed  $default Value when the key is missing.
   *
   * @return mixed
   */
  public function get_setting( $key, $default = null ) {
    return array_key_exists( $key, $this->settings ) ? $this->settings[ $key ] : $default;
  }

  /**
   * Persist settings to the options table.
   *
   * @param array $settings Settings payload.
   */
  protected function update_settings( $settings = [] ) {
    update_option( PWSS::SETTINGS_KEY, $settings, true );
  }

  /**
   * Replace all settings at once (used by the importer), with the side effects of a save.
   *
   * @param array $settings Settings.
   */
  public function replace_settings( array $settings ) {
    $settings = $this->sanitize_settings( $settings );
    $roots_changed = $settings['roots'] !== $this->settings['roots'];

    $this->update_settings( $settings );
    $this->settings = $settings;

    if ( $roots_changed ) {
      update_option( PWSS::OPTION_FLUSH_REWRITES, 1, false );
    }

    $this->get_post_type_roots_service()->refresh_paths();
    $this->mark_menu_dirty();
  }

  /**
   * Sanitize a full settings array to the known shape.
   *
   * @param array $settings Raw settings.
   *
   * @return array
   */
  protected function sanitize_settings( $settings ) {
    $defaults = $this->get_default_settings();
    $settings = is_array( $settings ) ? $settings : [];

    return [
      'post_types' => $this->sanitize_post_types( isset( $settings['post_types'] ) ? $settings['post_types'] : $defaults['post_types'] ),
      'menu' => $this->sanitize_menu_settings( isset( $settings['menu'] ) ? $settings['menu'] : $defaults['menu'] ),
      'taxonomies' => $this->sanitize_taxonomy_settings( isset( $settings['taxonomies'] ) ? $settings['taxonomies'] : $defaults['taxonomies'] ),
      'roots' => $this->sanitize_roots( isset( $settings['roots'] ) ? $settings['roots'] : $defaults['roots'] ),
      'posts_prefix' => ! empty( $settings['posts_prefix'] ),
      'breadcrumbs' => $this->sanitize_breadcrumb_settings( isset( $settings['breadcrumbs'] ) ? $settings['breadcrumbs'] : $defaults['breadcrumbs'] ),
      'featured' => $this->sanitize_featured_settings( isset( $settings['featured'] ) ? $settings['featured'] : $defaults['featured'] ),
      'features' => $this->sanitize_features( isset( $settings['features'] ) ? $settings['features'] : $defaults['features'] ),
      'debug_logging' => isset( $settings['debug_logging'] ) && 'on' === $settings['debug_logging'] ? 'on' : 'off',
      'remove_data_on_uninstall' => isset( $settings['remove_data_on_uninstall'] ) && 'on' === $settings['remove_data_on_uninstall'] ? 'on' : 'off',
    ];
  }

  /**
   * Sanitize per post type tree settings.
   *
   * Unregistered post types are kept so a temporarily disabled plugin doesn't lose them.
   *
   * @param mixed $post_types Raw rows keyed by post type.
   *
   * @return array<string, array{enabled: bool, replace_list: bool, nesting: bool, max_depth: int}>
   */
  protected function sanitize_post_types( $post_types ) {
    $clean = [];

    if ( ! is_array( $post_types ) ) {
      return $clean;
    }

    foreach ( $post_types as $post_type => $row ) {
      $post_type = is_string( $post_type ) ? sanitize_key( $post_type ) : '';

      if ( '' === $post_type || 'attachment' === $post_type || ! is_array( $row ) ) {
        continue;
      }

      $max_depth = isset( $row['max_depth'] ) && is_scalar( $row['max_depth'] ) ? absint( $row['max_depth'] ) : 0;

      $clean[ $post_type ] = [
        'enabled' => ! empty( $row['enabled'] ),
        'replace_list' => ! empty( $row['replace_list'] ),
        'nesting' => ! empty( $row['nesting'] ),
        'max_depth' => min( $max_depth, 50 ),
        'apply_front_end' => ! empty( $row['apply_front_end'] ),
        'thumbnails' => ! empty( $row['thumbnails'] ),
      ];
    }

    ksort( $clean );

    return $clean;
  }

  /**
   * Sanitize per taxonomy ordering settings.
   *
   * @param mixed $taxonomies Raw rows keyed by taxonomy.
   *
   * @return array<string, array{enabled: bool, replace_list: bool, apply_front_end: bool, order_posts: bool, posts_front_end: bool}>
   */
  protected function sanitize_taxonomy_settings( $taxonomies ) {
    $clean = [];

    if ( ! is_array( $taxonomies ) ) {
      return $clean;
    }

    foreach ( $taxonomies as $taxonomy => $row ) {
      $taxonomy = is_string( $taxonomy ) ? sanitize_key( $taxonomy ) : '';

      if ( '' === $taxonomy || ! is_array( $row ) ) {
        continue;
      }

      $clean[ $taxonomy ] = [
        'enabled' => ! empty( $row['enabled'] ),
        // On unless turned off, including for rows saved before the setting existed.
        'replace_list' => array_key_exists( 'replace_list', $row ) ? ! empty( $row['replace_list'] ) : true,
        'apply_front_end' => ! empty( $row['apply_front_end'] ),
        'order_posts' => ! empty( $row['order_posts'] ),
        'posts_front_end' => ! empty( $row['posts_front_end'] ),
      ];
    }

    ksort( $clean );

    return $clean;
  }

  /**
   * Tree settings for one post type, or null when the tree is off for it.
   *
   * Flat (non-hierarchical) post types get the tree for ordering only: nesting is off.
   *
   * @param string $post_type Post type name.
   *
   * @return array{enabled: bool, replace_list: bool, nesting: bool, max_depth: int, apply_front_end: bool}|null
   */
  public function get_tree_settings( $post_type ) {
    $post_types = $this->get_setting( 'post_types', [] );

    if ( empty( $post_types[ $post_type ]['enabled'] ) || ! post_type_exists( $post_type ) ) {
      return null;
    }

    $settings = $post_types[ $post_type ];

    if ( ! is_post_type_hierarchical( $post_type ) ) {
      $settings['nesting'] = false;
      $settings['max_depth'] = 0;
    }

    return $settings;
  }

  /**
   * Sanitize post type root assignments.
   *
   * Rows without a page are dropped, and each page can be the root of one post type.
   * Unregistered post types are kept so a temporarily disabled plugin doesn't lose them.
   *
   * @param mixed $roots Raw roots keyed by post type.
   *
   * @return array<string, array{page_id: int, rewrite: bool, archive: bool}>
   */
  protected function sanitize_roots( $roots ) {
    $clean = [];
    $used_pages = [];

    if ( ! is_array( $roots ) ) {
      return $clean;
    }

    foreach ( $roots as $post_type => $row ) {
      $post_type = is_string( $post_type ) ? sanitize_key( $post_type ) : '';

      if ( '' === $post_type || in_array( $post_type, [ 'post', 'page', 'attachment' ], true ) || ! is_array( $row ) ) {
        continue;
      }

      $page_id = isset( $row['page_id'] ) && is_scalar( $row['page_id'] ) ? absint( $row['page_id'] ) : 0;

      if ( $page_id < 1 || isset( $used_pages[ $page_id ] ) ) {
        continue;
      }

      $used_pages[ $page_id ] = true;

      $clean[ $post_type ] = [
        'page_id' => $page_id,
        'rewrite' => ! empty( $row['rewrite'] ),
        'archive' => ! empty( $row['archive'] ),
      ];
    }

    ksort( $clean );

    return $clean;
  }

  /**
   * Handle the settings form and redirect back (Post/Redirect/Get).
   */
  public function handle_settings_update() {
    $this->verify_settings_request( PWSS::NONCE_UPDATE_SETTINGS );

    $tab = $this->get_request_field( 'tab' );
    $settings = $this->settings;

    // Each tab saves only its own section, so saving one never resets another.
    switch ( $tab ) {
      case 'settings':
        $settings['debug_logging'] = $this->get_request_field( 'debug_logging' ) ? 'on' : 'off';
        $settings['remove_data_on_uninstall'] = $this->get_request_field( 'remove_data_on_uninstall' ) ? 'on' : 'off';
        // Unchecked boxes aren't posted, so every known feature is read.
        $raw_features = (array) $this->get_request_field( 'features' );
        $settings['features'] = $this->sanitize_features( array_intersect_key( $raw_features + array_fill_keys( array_keys( PWSS::FEATURES ), false ), PWSS::FEATURES ) );

        // Logging runs for a week from when it's turned on.
        if ( 'on' === $settings['debug_logging'] && 'on' !== $this->settings['debug_logging'] ) {
          update_option( PWSS::OPTION_DEBUG_LOG_ENABLED_AT, time(), false );
        } elseif ( 'off' === $settings['debug_logging'] ) {
          delete_option( PWSS::OPTION_DEBUG_LOG_ENABLED_AT );
        }
        break;

      case 'post-types':
        $settings['post_types'] = array_merge( $settings['post_types'], $this->sanitize_post_types( (array) $this->get_request_field( 'post_types' ) ) );
        $settings['roots'] = $this->sanitize_roots( (array) $this->get_request_field( 'roots' ) );

        if ( null !== $this->get_request_field( 'posts_prefix' ) ) {
          $settings['posts_prefix'] = $this->get_request_field( 'posts_prefix' );
        }
        break;

      case 'taxonomies':
        if ( null !== $this->get_request_field( 'taxonomies' ) ) {
          $settings['taxonomies'] = array_merge( $settings['taxonomies'], $this->sanitize_taxonomy_settings( $this->get_request_field( 'taxonomies' ) ) );
        }
        break;

      case 'menu':
        if ( null !== $this->get_request_field( 'menu' ) ) {
          $settings['menu'] = $this->prepare_menu_settings_from_request( $this->get_request_field( 'menu' ), $settings['menu'] );
        }
        break;

      case 'breadcrumbs':
        if ( null !== $this->get_request_field( 'breadcrumbs' ) ) {
          $settings['breadcrumbs'] = $this->sanitize_breadcrumb_settings( $this->get_request_field( 'breadcrumbs' ) );
        }
        break;

      case 'featured':
        // Only checked post types are posted; their rows replace the saved ones.
        $raw_featured = (array) $this->get_request_field( 'featured' );
        $settings['featured'] = $this->sanitize_featured_settings( array_filter( $raw_featured, static function( $row ) {
          return is_array( $row ) && ! empty( $row['enabled'] );
        } ) );
        break;

      default:
        wp_die( esc_html__( 'Unknown settings section.', 'presswell-site-structure' ), '', [ 'response' => 400 ] );
    }

    /**
     * Filter settings before they're saved from a settings tab. They're sanitized again
     * afterwards, so only the known shape is kept.
     *
     * @param array  $settings All settings, with the tab's section updated.
     * @param string $tab      The tab being saved: settings, post-types, taxonomies, menu,
     *                         breadcrumbs, or featured.
     */
    $filtered = apply_filters( PWSS::FILTER_SETTINGS, $settings, $tab );
    $settings = is_array( $filtered ) ? $this->sanitize_settings( $filtered ) : $settings;

    $menu_changed = $settings['menu'] !== $this->settings['menu'];
    $roots_changed = $settings['roots'] !== $this->settings['roots'] || $settings['posts_prefix'] !== $this->settings['posts_prefix'];

    $this->update_settings( $settings );
    $this->settings = $settings;

    if ( ! empty( $this->get_term_posts_taxonomies( $settings ) ) ) {
      $this->ensure_term_posts_schema();
    }

    // Toggling rewrite or archive changes the rules even when no path changed.
    if ( $roots_changed ) {
      update_option( PWSS::OPTION_FLUSH_REWRITES, 1, false );
    }

    $this->get_post_type_roots_service()->refresh_paths();

    if ( $menu_changed ) {
      $this->mark_menu_dirty();
    }

    $this->add_settings_flash_notice( PWSS::NOTICE_SETTINGS_UPDATED, __( 'Settings saved.', 'presswell-site-structure' ), 'updated' );

    wp_safe_redirect( $this->get_settings_tab_url( $tab ), 303 );
    exit;
  }

  /**
   * Stop a settings form request unless it is a POST with a valid nonce from an administrator.
   *
   * @param string $nonce_action Nonce action to verify.
   */
  protected function verify_settings_request( $nonce_action ) {
    $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
    if ( 'POST' !== $method ) {
      wp_die( esc_html__( 'Invalid request method.', 'presswell-site-structure' ), '', [ 'response' => 405 ] );
    }

    $nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
    if ( ! wp_verify_nonce( $nonce, $nonce_action ) ) {
      wp_die( esc_html__( 'Nonce verification failed', 'presswell-site-structure' ), '', [ 'response' => 403 ] );
    }

    if ( ! current_user_can( 'manage_options' ) ) {
      wp_die( esc_html__( 'You are not allowed to manage these settings.', 'presswell-site-structure' ), '', [ 'response' => 403 ] );
    }

    // The fields the plugin's forms post, read now the request is verified. Handlers read
    // them with get_request_field(), never from the superglobals.
    $this->request = [
      'tab' => isset( $_POST['pwss_tab'] ) && is_string( $_POST['pwss_tab'] ) ? sanitize_key( wp_unslash( $_POST['pwss_tab'] ) ) : '',
      'tool' => isset( $_POST['tool'] ) && is_string( $_POST['tool'] ) ? sanitize_key( wp_unslash( $_POST['tool'] ) ) : '',
      'check' => isset( $_POST['check'] ) && is_string( $_POST['check'] ) ? sanitize_text_field( wp_unslash( $_POST['check'] ) ) : '',
      'run' => isset( $_POST['run'] ) && is_string( $_POST['run'] ) && '1' === sanitize_key( wp_unslash( $_POST['run'] ) ),
      'debug_logging' => ! empty( $_POST['pwss_debug_logging'] ),
      'remove_data_on_uninstall' => ! empty( $_POST['pwss_remove_data_on_uninstall'] ),
      'posts_prefix' => isset( $_POST['pwss_posts_prefix'] ) && is_string( $_POST['pwss_posts_prefix'] ) ? '1' === sanitize_key( wp_unslash( $_POST['pwss_posts_prefix'] ) ) : null,
      'settings_file' => null,
    ];

    // Settings sections, unslashed. Each goes straight to its section's sanitizer, which
    // keeps only known fields. A section that wasn't posted is null.
    foreach ( [ 'features', 'post_types', 'roots', 'taxonomies', 'menu', 'breadcrumbs', 'featured' ] as $section ) {
      $key = 'pwss_' . $section;
      // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by the section's sanitizer.
      $this->request[ $section ] = isset( $_POST[ $key ] ) && is_array( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : null;
    }

    if ( isset( $_FILES['pwss_settings_file']['tmp_name'], $_FILES['pwss_settings_file']['name'], $_FILES['pwss_settings_file']['error'], $_FILES['pwss_settings_file']['size'] ) ) {
      $this->request['settings_file'] = [
        'tmp_name' => sanitize_text_field( wp_unslash( $_FILES['pwss_settings_file']['tmp_name'] ) ),
        'name' => sanitize_file_name( wp_unslash( $_FILES['pwss_settings_file']['name'] ) ),
        'error' => absint( $_FILES['pwss_settings_file']['error'] ),
        'size' => absint( $_FILES['pwss_settings_file']['size'] ),
      ];
    }
  }

  /**
   * Transient key for the current user's flash notices.
   *
   * @return string
   */
  protected function get_settings_flash_key() {
    return PWSS::KEY . '_notices_' . get_current_user_id();
  }

  /**
   * Queue a notice to show once on a screen after a redirect.
   *
   * @param string $code      Notice code.
   * @param string $message   Message (may contain trusted markup).
   * @param string $type      updated, success, error, warning, or info.
   * @param string $screen_id Screen the notice belongs to.
   */
  protected function add_settings_flash_notice( $code, $message, $type = 'updated', $screen_id = PWSS::SETTINGS_PAGE_SCREEN_ID ) {
    $key = $this->get_settings_flash_key();
    $notices = get_transient( $key );

    if ( ! is_array( $notices ) ) {
      $notices = [];
    }

    $notice = [
      'code' => sanitize_key( $code ),
      'message' => (string) $message,
      'type' => in_array( $type, [ 'error', 'updated', 'success', 'warning', 'info' ], true ) ? $type : 'updated',
      'screen_id' => sanitize_key( $screen_id ),
    ];

    if ( ! in_array( $notice, $notices, true ) ) {
      $notices[] = $notice;
    }

    set_transient( $key, $notices, MINUTE_IN_SECONDS * 5 );
  }

  /**
   * Remove and return the queued notices for a screen.
   *
   * @param string $screen_id Screen ID.
   *
   * @return array[]
   */
  protected function pop_settings_flash_notices_for_screen( $screen_id ) {
    $key = $this->get_settings_flash_key();
    $notices = get_transient( $key );

    if ( ! is_array( $notices ) || empty( $notices ) ) {
      delete_transient( $key );

      return [];
    }

    $current = [];
    $remaining = [];

    foreach ( $notices as $notice ) {
      if ( isset( $notice['screen_id'] ) && $notice['screen_id'] === $screen_id ) {
        $current[] = $notice;
      } else {
        $remaining[] = $notice;
      }
    }

    if ( empty( $remaining ) ) {
      delete_transient( $key );
    } else {
      set_transient( $key, $remaining, MINUTE_IN_SECONDS * 5 );
    }

    return $current;
  }

  /**
   * Show queued notices on the plugin's screens.
   */
  public function render_settings_admin_notices() {
    if ( ! function_exists( 'get_current_screen' ) ) {
      return;
    }

    $screen = get_current_screen();

    if ( empty( $screen->id ) || ! in_array( $screen->id, [ PWSS::SETTINGS_PAGE_SCREEN_ID ], true ) ) {
      return;
    }

    foreach ( $this->pop_settings_flash_notices_for_screen( $screen->id ) as $notice ) {
      if ( empty( $notice['message'] ) ) {
        continue;
      }

      $type = isset( $notice['type'] ) ? $notice['type'] : 'updated';
      $class = 'notice-success';

      if ( 'error' === $type ) {
        $class = 'notice-error';
      } elseif ( 'warning' === $type ) {
        $class = 'notice-warning';
      } elseif ( 'info' === $type ) {
        $class = 'notice-info';
      }
      ?>
      <div class="notice <?php echo esc_attr( $class ); ?> is-dismissible">
        <p><?php echo wp_kses_post( $notice['message'] ); ?></p>
      </div>
      <?php
    }
  }
}
