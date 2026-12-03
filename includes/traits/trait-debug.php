<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * The Debug tab (status, integrity checks and fixes, the debug log) and the Tools tab's
 * maintenance tools and settings export and import.
 */
trait PWSS_Debug_Trait {

  /**
   * Lazily constructed debug service.
   *
   * @var PWSS_Debug_Service|null
   */
  protected $debug_service = null;

  /**
   * Register debug hooks.
   */
  protected function construct_debug_trait() {
    if ( ! is_admin() ) {
      return;
    }

    add_action( 'admin_init', [ $this, 'maybe_expire_debug_logging' ] );
    add_action( 'admin_post_' . PWSS::ACTION_DEBUG_TOOL, [ $this, 'handle_debug_tool' ] );
    add_action( 'admin_post_' . PWSS::ACTION_DEBUG_FIX, [ $this, 'handle_debug_fix' ] );
    add_action( 'admin_post_' . PWSS::ACTION_DEBUG_DOWNLOAD_LOG, [ $this, 'handle_debug_log_download' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_DEBUG_READ_LOG, [ $this, 'ajax_debug_read_log' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_DEBUG_CLEAR_LOG, [ $this, 'ajax_debug_clear_log' ] );
  }

  /**
   * Return the debug service.
   *
   * @return PWSS_Debug_Service
   */
  protected function get_debug_service() {
    if ( null === $this->debug_service ) {
      $this->debug_service = new PWSS_Debug_Service( $this, $this->get_tree_query_service() );
    }

    return $this->debug_service;
  }

  /**
   * Data for the Debug tab.
   *
   * @return array
   */
  public function get_debug_tab_context() {
    $enabled_at = (int) get_option( PWSS::OPTION_DEBUG_LOG_ENABLED_AT );

    return [
      'status_rows' => $this->get_debug_service()->get_status_rows(),
      'checks' => $this->get_debug_service()->get_checks(),
      'logging' => 'on' === $this->get_setting( 'debug_logging', 'off' ),
      'logging_until' => $enabled_at ? $enabled_at + PWSS::DEBUG_LOG_TTL : 0,
    ];
  }

  // ---------------------------------------------------------------------------
  // Handlers

  /**
   * Stop unless this is a POST from an administrator with the debug nonce.
   */
  protected function verify_debug_admin_request() {
    $this->verify_settings_request( PWSS::NONCE_DEBUG );
  }

  /**
   * Run a tool from the Tools tab.
   */
  public function handle_debug_tool() {
    $this->verify_debug_admin_request();

    $tool = $this->get_request_field( 'tool', '' );
    $message = '';
    $type = 'updated';

    switch ( $tool ) {
      case 'sync_menu':
        $result = $this->run_menu_sync();
        $message = is_wp_error( $result ) ? $result->get_error_message() : __( 'Menu synced.', 'presswell-site-structure' );
        $type = is_wp_error( $result ) ? 'error' : 'updated';
        break;

      case 'refresh_roots':
        $this->refresh_root_paths_now();
        update_option( PWSS::OPTION_FLUSH_REWRITES, 1, false );
        $message = __( 'Root paths updated. Rewrite rules flush on the next page load.', 'presswell-site-structure' );
        break;

      case 'clear_caches':
        wp_cache_set_posts_last_changed();
        wp_cache_set_terms_last_changed();
        $message = __( 'Tree caches cleared.', 'presswell-site-structure' );
        break;

      case 'reset_expanded':
        delete_metadata( 'user', 0, PWSS::META_USER_EXPANDED, '', true );
        $message = __( 'Every user\'s expanded rows were reset.', 'presswell-site-structure' );
        break;

      case 'export_settings':
        $this->send_settings_export();
        return;

      case 'import_settings':
        $result = $this->import_settings_json( $this->read_uploaded_settings_file() );
        $message = is_wp_error( $result ) ? $result->get_error_message() : $result;
        $type = is_wp_error( $result ) ? 'error' : 'updated';
        break;

      default:
        $message = __( 'Unknown tool.', 'presswell-site-structure' );
        $type = 'error';
    }

    $this->debug_log( 'Tool: ' . $tool, [ 'result' => $message ] );
    $this->add_settings_flash_notice( 'tools', $message, $type );
    wp_safe_redirect( $this->get_settings_tab_url( 'tools' ), 303 );
    exit;
  }

  /**
   * The contents of the uploaded settings file, or '' without one.
   *
   * @return string
   */
  protected function read_uploaded_settings_file() {
    $file = $this->get_request_field( 'settings_file' );

    if ( ! is_array( $file ) ) {
      return '';
    }

    $type = wp_check_filetype( $file['name'], [ 'json' => 'application/json' ] );

    if ( UPLOAD_ERR_OK !== $file['error'] || 'json' !== $type['ext'] || $file['size'] > 1048576 || ! is_uploaded_file( $file['tmp_name'] ) ) {
      return '';
    }

    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading the uploaded file, which is decoded and validated next.
    return (string) file_get_contents( $file['tmp_name'] );
  }

  /**
   * Apply an integrity check's fix.
   */
  public function handle_debug_fix() {
    $this->verify_debug_admin_request();

    $key = $this->get_request_field( 'check', '' );
    $result = $this->get_debug_service()->fix( $key );

    $this->debug_log( 'Integrity fix: ' . $key, [ 'result' => is_wp_error( $result ) ? $result->get_error_message() : $result ] );

    if ( is_wp_error( $result ) ) {
      $this->add_settings_flash_notice( 'debug', $result->get_error_message(), 'error' );
    } else {
      /* translators: %d: number of items changed. */
      $this->add_settings_flash_notice( 'debug', sprintf( _n( 'Fixed %d item.', 'Fixed %d items.', $result, 'presswell-site-structure' ), $result ), 'updated' );
    }

    wp_safe_redirect( $this->get_settings_tab_url( 'debug', 'pwss-checks' ), 303 );
    exit;
  }

  /**
   * Turn debug logging off once it has been on for PWSS::DEBUG_LOG_TTL.
   */
  public function maybe_expire_debug_logging() {
    if ( 'on' !== $this->get_setting( 'debug_logging', 'off' ) ) {
      return;
    }

    $enabled_at = (int) get_option( PWSS::OPTION_DEBUG_LOG_ENABLED_AT );

    if ( $enabled_at < 1 ) {
      update_option( PWSS::OPTION_DEBUG_LOG_ENABLED_AT, time(), false );
      return;
    }

    if ( $enabled_at + PWSS::DEBUG_LOG_TTL > time() ) {
      return;
    }

    $settings = $this->settings;
    $settings['debug_logging'] = 'off';
    $this->update_settings( $settings );
    $this->settings = $settings;
    delete_option( PWSS::OPTION_DEBUG_LOG_ENABLED_AT );
  }

  /**
   * Stream the debug log to an administrator; the file itself is never served publicly.
   */
  public function handle_debug_log_download() {
    $this->verify_debug_admin_request();

    $log_path = $this->get_debug_log_path();

    if ( ! is_readable( $log_path ) ) {
      wp_die( esc_html__( 'The debug log is empty.', 'presswell-site-structure' ), '', [ 'response' => 404 ] );
    }

    nocache_headers();
    header( 'Content-Type: text/plain; charset=utf-8' );
    header( 'Content-Disposition: attachment; filename="pwss-debug-' . gmdate( 'Y-m-d' ) . '.log"' );
    header( 'Content-Length: ' . filesize( $log_path ) );

    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streaming the plugin's own log file.
    readfile( $log_path );
    exit;
  }

  /**
   * Stop an AJAX log request unless it has the debug nonce and comes from an administrator.
   *
   * @param bool $write Whether the request changes data (POST only).
   */
  protected function verify_debug_ajax_request( $write = false ) {
    if ( ! check_ajax_referer( PWSS::NONCE_DEBUG, 'nonce', false ) || ! current_user_can( 'manage_options' ) ) {
      wp_send_json_error( [ 'message' => __( 'You are not allowed to do that.', 'presswell-site-structure' ) ], 403 );
    }

    $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

    if ( $write && 'POST' !== $method ) {
      wp_send_json_error( [ 'message' => __( 'Invalid request method.', 'presswell-site-structure' ) ], 405 );
    }
  }

  /**
   * Return the end of the debug log for the viewer.
   */
  public function ajax_debug_read_log() {
    $this->verify_debug_ajax_request();

    $log = $this->read_debug_log_tail();
    $log['enabled'] = 'on' === $this->get_setting( 'debug_logging', 'off' );
    $log['enabled_at'] = (int) get_option( PWSS::OPTION_DEBUG_LOG_ENABLED_AT );
    $log['expires_at'] = $log['enabled_at'] ? $log['enabled_at'] + PWSS::DEBUG_LOG_TTL : 0;

    wp_send_json_success( $log );
  }

  /**
   * Delete the debug log from the viewer.
   */
  public function ajax_debug_clear_log() {
    $this->verify_debug_ajax_request( true );

    wp_send_json_success( [ 'cleared' => $this->clear_debug_log() ] );
  }

  // ---------------------------------------------------------------------------
  // Settings export and import

  /**
   * Download the settings as JSON.
   */
  protected function send_settings_export() {
    $data = [
      'format' => PWSS::SETTINGS_EXPORT_FORMAT,
      'version' => PWSS::VERSION,
      'exported' => gmdate( 'c' ),
      'site' => home_url( '/' ),
      'settings' => $this->settings,
    ];

    nocache_headers();
    header( 'Content-Type: application/json; charset=utf-8' );
    header( 'Content-Disposition: attachment; filename="site-structure-settings-' . gmdate( 'Y-m-d' ) . '.json"' );

    echo wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download.
    exit;
  }

  /**
   * Replace the settings with an export from this or another site.
   *
   * Page and menu IDs are site-specific: root pages whose page isn't here are dropped,
   * and menu sync is turned off when its menu isn't here, so nothing points at the
   * wrong content. The debug log setting is never imported.
   *
   * @param string $json Exported JSON.
   *
   * @return string|WP_Error Summary message.
   */
  public function import_settings_json( $json ) {
    $data = json_decode( (string) $json, true );

    if ( ! is_array( $data ) || ! isset( $data['format'], $data['settings'] ) || PWSS::SETTINGS_EXPORT_FORMAT !== $data['format'] || ! is_array( $data['settings'] ) ) {
      return new WP_Error( 'pwss_bad_import', __( 'That isn\'t a Site Structure settings export.', 'presswell-site-structure' ) );
    }

    $settings = $data['settings'];
    $notes = [];

    foreach ( isset( $settings['roots'] ) && is_array( $settings['roots'] ) ? $settings['roots'] : [] as $post_type => $root ) {
      $page_id = is_array( $root ) && isset( $root['page_id'] ) ? (int) $root['page_id'] : 0;

      if ( 'page' !== get_post_type( $page_id ) ) {
        unset( $settings['roots'][ $post_type ] );
        /* translators: %s: post type name. */
        $notes[] = sprintf( __( 'The root page for %s was skipped: its page isn\'t on this site.', 'presswell-site-structure' ), sanitize_key( $post_type ) );
      }
    }

    if ( ! empty( $settings['menu']['menu_id'] ) && ! wp_get_nav_menu_object( (int) $settings['menu']['menu_id'] ) ) {
      $settings['menu']['enabled'] = false;
      $settings['menu']['menu_id'] = 0;
      $notes[] = __( 'Menu sync was turned off: its menu isn\'t on this site. Choose one on the Menu tab.', 'presswell-site-structure' );
    }

    if ( isset( $settings['menu'] ) && is_array( $settings['menu'] ) ) {
      $navigation = isset( $settings['menu']['navigation_id'] ) ? (int) $settings['menu']['navigation_id'] : 0;
      $settings['menu']['navigation_id'] = 'wp_navigation' === get_post_type( $navigation ) ? $navigation : 0;
    }

    $settings['debug_logging'] = $this->get_setting( 'debug_logging', 'off' );
    $this->replace_settings( $settings );
    $this->debug_log( 'Settings imported.', [ 'from' => isset( $data['site'] ) ? (string) $data['site'] : '', 'notes' => $notes ] );

    return implode( ' ', array_merge( [ __( 'Settings imported.', 'presswell-site-structure' ) ], $notes ) );
  }

  // ---------------------------------------------------------------------------
  // Debug log (the same in every Presswell plugin)

  /**
   * Absolute path of the directory that holds the debug log.
   *
   * @return string
   */
  public function get_debug_log_dir() {
    $upload_dir = wp_upload_dir( null, false );

    return trailingslashit( $upload_dir['basedir'] ) . PWSS::DEBUG_LOG_DIR;
  }

  /**
   * The debug log filename, with a random token stored once per site so the file can't
   * be found by guessing where web servers ignore the directory's deny rules.
   *
   * @return string
   */
  protected function get_debug_log_filename() {
    $token = get_option( PWSS::OPTION_DEBUG_LOG_TOKEN );

    if ( ! is_string( $token ) || '' === $token ) {
      $token = wp_generate_password( 20, false, false );
      add_option( PWSS::OPTION_DEBUG_LOG_TOKEN, $token, '', false );
      $token = get_option( PWSS::OPTION_DEBUG_LOG_TOKEN, $token );
    }

    $default = 'debug-' . $token . '.log';

    /**
     * Filter the debug log's file name, inside uploads/pwss-logs/. The default has a random
     * token, so the log can't be guessed even where the folder's deny rules don't apply.
     *
     * @param string $filename File name (a path is reduced to its base name).
     */
    $filename = apply_filters( 'pwss_debug_log_filename', $default );

    return is_string( $filename ) && '' !== trim( $filename ) ? wp_basename( trim( $filename ) ) : $default;
  }

  /**
   * Absolute path of the debug log.
   *
   * @return string
   */
  public function get_debug_log_path() {
    return trailingslashit( $this->get_debug_log_dir() ) . $this->get_debug_log_filename();
  }

  /**
   * Create the log directory with rules that keep it from being served publicly.
   *
   * @return bool Whether the directory is ready.
   */
  protected function ensure_debug_log_dir() {
    $dir = $this->get_debug_log_dir();

    if ( ! wp_mkdir_p( $dir ) ) {
      return false;
    }

    $guards = [
      'index.php' => "<?php\n// Silence is golden.\n",
      '.htaccess' => "# Keep Presswell Site Structure logs private.\n<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n",
    ];

    foreach ( $guards as $file => $contents ) {
      $path = trailingslashit( $dir ) . $file;

      if ( ! file_exists( $path ) ) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Small guard files in the plugin's own log directory.
        file_put_contents( $path, $contents );
      }
    }

    return true;
  }

  /**
   * Move an oversized log to `.1`, keeping one previous file.
   *
   * @param string $log_path Absolute log path.
   */
  protected function maybe_rotate_debug_log( $log_path ) {
    clearstatcache( true, $log_path );

    /**
     * Filter the size at which the debug log is rotated (one previous file is kept).
     *
     * @param int $bytes Size in bytes. Default 5 MB.
     */
    $max = (int) apply_filters( 'pwss_debug_log_max_bytes', PWSS::DEBUG_LOG_MAX_BYTES );

    if ( file_exists( $log_path ) && filesize( $log_path ) >= ( $max > 0 ? $max : PWSS::DEBUG_LOG_MAX_BYTES ) ) {
      // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Rotating the plugin's own log file.
      rename( $log_path, $log_path . '.1' );
    }
  }

  /**
   * Read the end of the debug log for display.
   *
   * @param int $max_lines Maximum lines.
   * @param int $max_bytes Maximum bytes read from the end.
   *
   * @return array{exists: bool, size: int, contents: string, truncated: bool}
   */
  public function read_debug_log_tail( $max_lines = 300, $max_bytes = 262144 ) {
    $log_path = $this->get_debug_log_path();
    clearstatcache( true, $log_path );

    if ( ! is_readable( $log_path ) ) {
      return [ 'exists' => false, 'size' => 0, 'contents' => '', 'truncated' => false ];
    }

    $size = (int) filesize( $log_path );
    $offset = max( 0, $size - (int) $max_bytes );

    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading the plugin's own local log file.
    $contents = (string) file_get_contents( $log_path, false, null, $offset );
    $lines = preg_split( '/\r\n|\n/', rtrim( $contents, "\r\n" ) );

    if ( $offset > 0 ) {
      array_shift( $lines );
    }

    $truncated = $offset > 0 || count( $lines ) > $max_lines;

    return [
      'exists' => true,
      'size' => $size,
      'contents' => implode( "\n", array_slice( $lines, -1 * (int) $max_lines ) ),
      'truncated' => $truncated,
    ];
  }

  /**
   * Delete the debug log and its rotated copy.
   *
   * @return bool
   */
  public function clear_debug_log() {
    $deleted = false;

    foreach ( [ $this->get_debug_log_path(), $this->get_debug_log_path() . '.1' ] as $path ) {
      if ( file_exists( $path ) ) {
        wp_delete_file( $path );
        $deleted = true;
      }
    }

    return $deleted;
  }

  /**
   * Write a log line when debug logging is on.
   *
   * @param string $message Message.
   * @param array  $context Structured context.
   */
  public function debug_log( $message, array $context = [] ) {
    if ( 'on' !== $this->get_setting( 'debug_logging', 'off' ) || ! $this->ensure_debug_log_dir() ) {
      return;
    }

    $log_path = $this->get_debug_log_path();
    $this->maybe_rotate_debug_log( $log_path );
    $line = sprintf( '[%s UTC] [PWSS] %s', gmdate( 'Y-m-d H:i:s' ), sanitize_text_field( (string) $message ) );

    if ( ! empty( $context ) ) {
      $encoded = wp_json_encode( $this->sanitize_debug_log_value( $context ) );

      if ( false !== $encoded ) {
        $line .= ' ' . $encoded;
      }
    }

    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Writing to the plugin's own log file while debug logging is on.
    error_log( $line . PHP_EOL, 3, $log_path );
  }

  /**
   * Clean log context: secrets are redacted and long strings shortened.
   *
   * @param mixed $value Context value.
   *
   * @return mixed
   */
  protected function sanitize_debug_log_value( $value ) {
    if ( is_object( $value ) ) {
      $value = (array) $value;
    }

    if ( is_array( $value ) ) {
      $sanitized = [];

      foreach ( $value as $key => $item ) {
        if ( is_string( $key ) && preg_match( '/(api_?key|access_?key|private_?key|secret|password|passwd|credential|nonce|binary|authorization|authtoken|(^|_)auth(_|$)|(^|_)token$)/', str_replace( '-', '_', sanitize_key( $key ) ) ) ) {
          $sanitized[ $key ] = '[redacted]';
          continue;
        }

        $sanitized[ $key ] = $this->sanitize_debug_log_value( $item );
      }

      return $sanitized;
    }

    if ( is_string( $value ) ) {
      $value = sanitize_text_field( $value );

      return mb_strlen( $value ) > 300 ? mb_substr( $value, 0, 300 ) . '...' : $value;
    }

    return $value;
  }
}
