<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Shared helpers for view rendering and plugin path/url resolution.
 */
trait PWSS_Helpers_Trait {

  /**
   * Fields of the current request, read once its nonce and method were verified.
   *
   * @var array
   */
  protected $request = [];

  /**
   * Render a view file from includes/views.
   *
   * @param string $relative_path Relative path under includes/views.
   * @param array  $context       Variables extracted for the view.
   */
  protected function render_view( $relative_path, array $context = [] ) {
    $view_path = $this->get_plugin_path( 'includes/views/' . ltrim( $relative_path, '/' ) );

    if ( ! file_exists( $view_path ) ) {
      return;
    }

    extract( $context, EXTR_SKIP );
    require $view_path;
  }

  /**
   * Build an absolute path inside the plugin directory.
   *
   * @param string $path Optional relative path.
   *
   * @return string
   */
  protected function get_plugin_path( $path = '' ) {
    $base = plugin_dir_path( Presswell_Site_Structure::PLUGIN_FILE );

    if ( '' === $path ) {
      return $base;
    }

    return $base . ltrim( $path, '/' );
  }

  /**
   * Build a public URL inside the plugin directory.
   *
   * @param string $path Optional relative path.
   *
   * @return string
   */
  protected function get_plugin_url( $path = '' ) {
    $base = plugin_dir_url( Presswell_Site_Structure::PLUGIN_FILE );

    if ( '' === $path ) {
      return $base;
    }

    return $base . ltrim( $path, '/' );
  }

  /**
   * Build an asset URL under the assets/ directory.
   *
   * @param string $relative_path Relative asset path.
   *
   * @return string
   */
  protected function get_asset_url( $relative_path ) {
    return $this->get_plugin_url( 'assets/' . ltrim( $relative_path, '/' ) );
  }

  /**
   * Stop an AJAX request unless its nonce is valid (and it's a POST, for a write), then
   * read the fields the plugin's AJAX handlers use. Handlers read them with
   * get_request_field(), never from the superglobals.
   *
   * @param string $nonce_action Nonce action.
   * @param bool   $write        Whether the request changes data.
   */
  protected function verify_ajax_request( $nonce_action, $write = false ) {
    if ( ! check_ajax_referer( $nonce_action, 'nonce', false ) ) {
      wp_send_json_error( [ 'code' => 'pwss_bad_nonce', 'message' => __( 'Your session expired. Reload the page and try again.', 'presswell-site-structure' ) ], 403 );
    }

    $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

    if ( $write && 'POST' !== $method ) {
      wp_send_json_error( [ 'code' => 'pwss_bad_method', 'message' => __( 'Invalid request method.', 'presswell-site-structure' ) ], 405 );
    }

    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON, decoded below; handlers cast each field they use.
    $payload = isset( $_POST['payload'] ) && is_string( $_POST['payload'] ) ? json_decode( wp_unslash( $_POST['payload'] ), true ) : null;

    $this->request = [
      'post_type' => isset( $_REQUEST['post_type'] ) && is_string( $_REQUEST['post_type'] ) ? sanitize_key( wp_unslash( $_REQUEST['post_type'] ) ) : '',
      'taxonomy' => isset( $_REQUEST['taxonomy'] ) && is_string( $_REQUEST['taxonomy'] ) ? sanitize_key( wp_unslash( $_REQUEST['taxonomy'] ) ) : '',
      'term_id' => isset( $_REQUEST['term_id'] ) && is_scalar( $_REQUEST['term_id'] ) ? absint( $_REQUEST['term_id'] ) : 0,
      'object_type' => isset( $_REQUEST['object_type'] ) && is_string( $_REQUEST['object_type'] ) ? sanitize_key( wp_unslash( $_REQUEST['object_type'] ) ) : '',
      'id' => isset( $_REQUEST['id'] ) && is_scalar( $_REQUEST['id'] ) ? absint( $_REQUEST['id'] ) : 0,
      'ids' => isset( $_REQUEST['ids'] ) && is_string( $_REQUEST['ids'] ) ? array_values( array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_REQUEST['ids'] ) ) ) ) ) ) : [],
      'q' => isset( $_REQUEST['q'] ) && is_string( $_REQUEST['q'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['q'] ) ) : '',
      'payload' => is_array( $payload ) ? $payload : [],
    ];
  }

  /**
   * A field from the request verified by verify_ajax_request() or verify_settings_request().
   *
   * @param string $key     Field name.
   * @param mixed  $default Value when the field wasn't sent.
   *
   * @return mixed
   */
  protected function get_request_field( $key, $default = null ) {
    return array_key_exists( $key, $this->request ) ? $this->request[ $key ] : $default;
  }
}
