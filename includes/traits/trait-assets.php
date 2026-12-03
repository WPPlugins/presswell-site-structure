<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Enqueues admin assets on the plugin's own screens only.
 */
trait PWSS_Assets_Trait {

  /**
   * Register asset hooks.
   */
  protected function construct_assets_trait() {
    if ( ! is_admin() ) {
      return;
    }

    add_action( 'admin_enqueue_scripts', [ $this, 'admin_enqueue_resources' ] );
  }

  /**
   * Enqueue page-specific assets.
   */
  public function admin_enqueue_resources() {
    $screen = get_current_screen();

    if ( empty( $screen->id ) ) {
      return;
    }

    if ( in_array( $screen->id, [ PWSS::SETTINGS_PAGE_SCREEN_ID ], true ) ) {
      wp_enqueue_style(
        PWSS::HANDLE_SETTINGS_CSS,
        $this->get_asset_url( 'css/pwss-settings.css' ),
        [],
        PWSS::VERSION
      );

      // Confirm prompts on every tab; the root page picker on Post Types.
      wp_enqueue_script( PWSS::HANDLE_SETTINGS_JS, $this->get_asset_url( 'js/pwss-settings.js' ), [ 'wp-a11y' ], PWSS::VERSION, true );

      $tab = $this->get_active_settings_tab();

      if ( 'debug' === $tab ) {
        $this->enqueue_debug_log_assets();
      }

      if ( 'post-types' === $tab ) {
        $this->enqueue_root_page_picker_assets();
      }
    }
  }

  /**
   * Load the root page picker on the Post Types tab.
   */
  protected function enqueue_root_page_picker_assets() {
    $data = [
      'ajaxUrl' => admin_url( 'admin-ajax.php' ),
      'nonce' => wp_create_nonce( PWSS::NONCE_ROOT_PAGE_SEARCH ),
      'action' => PWSS::AJAX_ROOT_PAGE_SEARCH,
      'i18n' => [
        'noResults' => __( 'No pages found.', 'presswell-site-structure' ),
        'searchFailed' => __( 'Search failed.', 'presswell-site-structure' ),
        /* translators: %d: number of pages found. */
        'resultCount' => __( '%d pages found.', 'presswell-site-structure' ),
      ],
    ];

    wp_add_inline_script( PWSS::HANDLE_SETTINGS_JS, 'window.' . PWSS::JS_OBJECT_SETTINGS . ' = ' . wp_json_encode( $data ) . ';', 'before' );
  }

  /**
   * Load the Debug tab's log viewer, the same in every Presswell plugin.
   */
  protected function enqueue_debug_log_assets() {
    wp_enqueue_script( PWSS::HANDLE_DEBUG_LOG_JS, $this->get_asset_url( 'js/debug-log.js' ), [], PWSS::VERSION, true );

    $data = [
      'ajaxUrl' => admin_url( 'admin-ajax.php' ),
      'nonce' => wp_create_nonce( PWSS::NONCE_DEBUG ),
      'settingsUrl' => current_user_can( 'manage_options' ) ? $this->get_settings_tab_url( 'settings' ) : '',
      'actions' => [
        'readLog' => PWSS::AJAX_DEBUG_READ_LOG,
        'clearLog' => PWSS::AJAX_DEBUG_CLEAR_LOG,
      ],
      'i18n' => [
        'requestFailed' => __( 'Request failed.', 'presswell-site-structure' ),
        'openSettings' => __( 'Open settings', 'presswell-site-structure' ),
        /* translators: %s: date and time logging turns off */
        'logEnabledUntil' => __( 'Logging is on until %s.', 'presswell-site-structure' ),
        'logDisabled' => __( 'Logging is off. Turn it on in Settings.', 'presswell-site-structure' ),
        /* translators: %s: file size, e.g. 12 KB */
        'logSize' => __( 'The log is %s.', 'presswell-site-structure' ),
        'logTruncated' => __( 'Showing the most recent lines; download for the full log.', 'presswell-site-structure' ),
        'logEmpty' => __( 'The log is empty.', 'presswell-site-structure' ),
        'confirmClear' => __( "Delete the debug log? This can't be undone.", 'presswell-site-structure' ),
        /* translators: %s: size in kilobytes */
        'sizeKb' => __( '%s KB', 'presswell-site-structure' ),
        /* translators: %s: size in megabytes */
        'sizeMb' => __( '%s MB', 'presswell-site-structure' ),
      ],
    ];

    wp_add_inline_script( PWSS::HANDLE_DEBUG_LOG_JS, 'window.' . PWSS::JS_OBJECT_DEBUG_LOG . ' = ' . wp_json_encode( $data ) . ';', 'before' );
  }

  /**
   * Add a few admin CSS rules through an enqueued handle with no file.
   *
   * @param string $css CSS rules.
   */
  protected function add_admin_inline_style( $css ) {
    if ( ! wp_style_is( PWSS::HANDLE_ADMIN_INLINE_CSS, 'registered' ) ) {
      wp_register_style( PWSS::HANDLE_ADMIN_INLINE_CSS, false, [], PWSS::VERSION );
    }

    wp_enqueue_style( PWSS::HANDLE_ADMIN_INLINE_CSS );
    wp_add_inline_style( PWSS::HANDLE_ADMIN_INLINE_CSS, $css );
  }
}
