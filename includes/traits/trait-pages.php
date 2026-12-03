<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Registers plugin admin pages and plugin-list action links.
 */
trait PWSS_Pages_Trait {

  /**
   * Register admin page hooks.
   */
  protected function construct_pages_trait() {
    if ( ! is_admin() ) {
      return;
    }

    add_action( 'admin_menu', [ $this, 'register_admin_pages' ] );
    add_filter( 'plugin_action_links_' . plugin_basename( Presswell_Site_Structure::PLUGIN_FILE ), [ $this, 'add_settings_action_links' ] );
    add_filter( 'admin_footer_text', [ $this, 'filter_presswell_admin_footer_text' ], 20 );
    add_filter( 'update_footer', [ $this, 'filter_presswell_admin_version_text' ], 20 );
  }

  /**
   * Whether the current screen is one of the plugin's own.
   *
   * @return bool
   */
  protected function is_presswell_admin_screen() {
    if ( ! function_exists( 'get_current_screen' ) ) {
      return false;
    }

    $screen = get_current_screen();

    return $screen && ! empty( $screen->id ) && in_array( $screen->id, [ PWSS::SETTINGS_PAGE_SCREEN_ID ], true );
  }

  /**
   * Replace the admin footer text on plugin screens.
   *
   * @param string $footer_text Footer text.
   *
   * @return string
   */
  public function filter_presswell_admin_footer_text( $footer_text ) {
    if ( ! $this->is_presswell_admin_screen() ) {
      return $footer_text;
    }

    return sprintf(
      '<a href="%1$s" target="_blank" rel="noopener">%2$s</a> &bull; %3$s',
      esc_url( 'https://presswell.co' ),
      esc_html( 'Presswell Supply Co.' ),
      esc_html__( 'Quality Digital Goods', 'presswell-site-structure' )
    );
  }

  /**
   * Replace the admin footer version text on plugin screens.
   *
   * @param string $version_text Version text.
   *
   * @return string
   */
  public function filter_presswell_admin_version_text( $version_text ) {
    if ( ! $this->is_presswell_admin_screen() ) {
      return $version_text;
    }

    /* translators: %s: plugin version number */
    return esc_html( sprintf( __( 'Site Structure v%s', 'presswell-site-structure' ), PWSS::VERSION ) );
  }

  /**
   * Add a Settings link to the plugin's row on the Plugins screen.
   *
   * @param string[] $links Action links.
   *
   * @return string[]
   */
  public function add_settings_action_links( $links ) {
    $settings_link = sprintf(
      '<a href="%s">%s</a>',
      esc_url( admin_url( PWSS::SETTINGS_PAGE_URL ) ),
      esc_html__( 'Settings', 'presswell-site-structure' )
    );

    array_unshift( $links, $settings_link );

    return $links;
  }

  /**
   * Register the settings page.
   */
  public function register_admin_pages() {
    add_submenu_page(
      'options-general.php',
      __( 'Site Structure', 'presswell-site-structure' ),
      __( 'Site Structure', 'presswell-site-structure' ),
      'manage_options',
      PWSS::SETTINGS_PAGE_SLUG,
      [ $this, 'render_settings_menu_page' ]
    );
  }

  /**
   * Settings tabs and their labels. A feature that's turned off has no tab.
   *
   * @return array<string, string>
   */
  public function get_settings_tabs() {
    $tabs = [
      'settings' => __( 'Settings', 'presswell-site-structure' ),
      'post-types' => __( 'Post Types', 'presswell-site-structure' ),
      'taxonomies' => __( 'Taxonomies', 'presswell-site-structure' ),
      'menu' => __( 'Menu', 'presswell-site-structure' ),
      'breadcrumbs' => __( 'Breadcrumbs', 'presswell-site-structure' ),
      'featured' => __( 'Featured', 'presswell-site-structure' ),
      'tools' => __( 'Tools', 'presswell-site-structure' ),
      'debug' => __( 'Debug', 'presswell-site-structure' ),
    ];

    foreach ( PWSS::FEATURE_TABS as $feature => $tab ) {
      if ( ! $this->is_feature_enabled( $feature ) ) {
        unset( $tabs[ $tab ] );
      }
    }

    return $tabs;
  }

  /**
   * URL of a settings tab.
   *
   * @param string $tab  Tab slug.
   * @param string $hash Optional anchor, without `#`.
   *
   * @return string
   */
  public function get_settings_tab_url( $tab, $hash = '' ) {
    $tab = in_array( $tab, PWSS::SETTINGS_TABS, true ) ? $tab : PWSS::SETTINGS_TABS[0];

    return admin_url( PWSS::SETTINGS_PAGE_URL . '&tab=' . $tab ) . ( '' !== $hash ? '#' . $hash : '' );
  }

  /**
   * The tab being shown.
   *
   * @return string
   */
  protected function get_active_settings_tab() {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen routing.
    $tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

    return isset( $this->get_settings_tabs()[ $tab ] ) ? $tab : PWSS::SETTINGS_TABS[0];
  }

  /**
   * Render the settings page: the tab bar and the active tab, with only that tab's data.
   */
  public function render_settings_menu_page() {
    $tab = $this->get_active_settings_tab();
    $context = [
      'tabs' => $this->get_settings_tabs(),
      'active_tab' => $tab,
    ];

    switch ( $tab ) {
      case 'settings':
        $enabled_at = (int) get_option( PWSS::OPTION_DEBUG_LOG_ENABLED_AT );
        $context += [
          'debug_logging' => 'on' === $this->get_setting( 'debug_logging', 'off' ),
          'logging_until' => $enabled_at ? $enabled_at + PWSS::DEBUG_LOG_TTL : 0,
          'remove_data' => 'on' === $this->get_setting( 'remove_data_on_uninstall', 'off' ),
          'features' => $this->get_setting( 'features', PWSS::FEATURES ),
        ];
        break;
      case 'post-types':
        $context += [
          'tree_rows' => $this->get_tree_settings_rows(),
          'root_rows' => $this->get_root_settings_rows(),
          'posts_page_id' => (int) get_option( 'page_for_posts' ),
          'posts_prefix' => (bool) $this->get_setting( 'posts_prefix', false ),
          'posts_prefix_path' => $this->get_post_type_roots_service()->get_posts_prefix_path(),
          // The structure with its tags as an example post: `/%year%/%postname%/` → `/2026/sample-post/`.
          'posts_structure_example' => str_replace( [ '%year%', '%monthnum%', '%day%', '%hour%', '%minute%', '%second%', '%postname%', '%post_id%', '%category%', '%author%' ], [ gmdate( 'Y' ), gmdate( 'm' ), gmdate( 'd' ), '10', '30', '00', 'sample-post', '123', 'uncategorized', 'admin' ], (string) get_option( 'permalink_structure' ) ),
        ];
        break;
      case 'taxonomies':
        $context['term_rows'] = $this->get_term_settings_rows();
        break;
      case 'menu':
        $context += [
          'menu_settings' => $this->get_menu_settings(),
          'menus' => wp_get_nav_menus(),
          'menu_sync' => $this->get_menu_sync_summary(),
          'menu_source_types' => $this->get_tree_eligible_post_types( true ),
        ];
        break;
      case 'breadcrumbs':
        $breadcrumb_rows = $this->get_breadcrumb_settings_rows();
        $context += [
          'breadcrumb_settings' => $this->get_breadcrumbs_service()->get_settings(),
          'breadcrumb_type_rows' => $breadcrumb_rows['types'],
          'breadcrumb_taxonomy_rows' => $breadcrumb_rows['taxonomies'],
        ];
        break;
      case 'featured':
        $context['featured_rows'] = $this->get_featured_settings_rows();
        break;
      case 'tools':
        $context += $this->get_import_tab_context();
        $context['menu_enabled'] = $this->get_managed_menu_id() > 0;
        break;
      case 'debug':
        $context += $this->get_debug_tab_context();
        break;
    }

    $this->render_view( 'settings.php', $context );
  }
}
