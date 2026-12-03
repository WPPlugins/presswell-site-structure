<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * The block editor's "Navigation" panel: a page's menu settings, saved with the post.
 *
 * The fields travel as one REST field, `pwss_nav`, on the menu's source post type. It
 * reads and writes through the same methods as the tree's quick edit, so validation,
 * permissions, and the menu sync are shared.
 */
trait PWSS_Editor_Panel_Trait {

  /**
   * Register editor panel hooks.
   */
  protected function construct_editor_panel_trait() {
    add_action( 'rest_api_init', [ $this, 'register_nav_rest_field' ] );
    add_action( 'enqueue_block_editor_assets', [ $this, 'enqueue_editor_nav_panel' ] );
  }

  /**
   * Add `pwss_nav` to the menu source post type's REST responses when a menu is managed.
   */
  public function register_nav_rest_field() {
    if ( $this->get_managed_menu_id() < 1 ) {
      return;
    }

    $settings = $this->get_menu_settings();

    register_rest_field( $settings['source_post_type'], PWSS::REST_NAV_FIELD, [
      'get_callback' => [ $this, 'get_nav_rest_field' ],
      'update_callback' => [ $this, 'update_nav_rest_field' ],
      'schema' => [
        'description' => __( 'Menu settings for this item in the managed menu.', 'presswell-site-structure' ),
        'type' => [ 'object', 'null' ],
        'context' => [ 'edit' ],
        'properties' => [
          'hidden' => [ 'type' => 'boolean' ],
          'label' => [ 'type' => 'string' ],
          'attr_title' => [ 'type' => 'string' ],
          'classes' => [ 'type' => 'string' ],
          'target' => [ 'type' => 'boolean' ],
          'url' => [ 'type' => 'string' ],
        ],
      ],
    ] );
  }

  /**
   * REST read: the nav fields, or null for users who can't edit them.
   *
   * @param array $object Prepared post data.
   *
   * @return array|null
   */
  public function get_nav_rest_field( $object ) {
    $post_id = isset( $object['id'] ) ? (int) $object['id'] : 0;

    return $post_id > 0 && $this->can_edit_nav_fields( $post_id ) ? $this->get_nav_fields( $post_id ) : null;
  }

  /**
   * REST write: save the nav fields that were sent.
   *
   * Revisions and autosaves are skipped: nav fields belong to the post itself.
   *
   * @param array|null $value  Submitted fields.
   * @param WP_Post    $post   Post being saved.
   *
   * @return true|WP_Error|null
   */
  public function update_nav_rest_field( $value, $post ) {
    $settings = $this->get_menu_settings();

    if ( ! is_array( $value ) || ! $post instanceof WP_Post || $settings['source_post_type'] !== $post->post_type ) {
      return null;
    }

    $fields = array_intersect_key( $value, array_flip( [ 'hidden', 'label', 'attr_title', 'classes', 'target', 'url' ] ) );

    if ( $fields === array_intersect_key( $this->get_nav_fields( $post->ID ), $fields ) ) {
      return true;
    }

    return $this->save_nav_fields( $post->ID, $fields );
  }

  /**
   * Load the panel for the menu's source post type, for users who can edit navigation.
   */
  public function enqueue_editor_nav_panel() {
    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    $settings = $this->get_menu_settings();
    $menu_id = $this->get_managed_menu_id();

    if ( ! $screen || $menu_id < 1 || $settings['source_post_type'] !== $screen->post_type || ! current_user_can( $this->get_menu_capability() ) ) {
      return;
    }

    wp_enqueue_script( PWSS::HANDLE_EDITOR_NAV_JS, $this->get_asset_url( 'js/pwss-editor-nav.js' ), [ 'wp-plugins', 'wp-editor', 'wp-element', 'wp-components', 'wp-data', 'wp-i18n' ], PWSS::VERSION, true );

    $menu = wp_get_nav_menu_object( $menu_id );

    $data = [
      'field' => PWSS::REST_NAV_FIELD,
      'menuName' => $menu ? $menu->name : '',
      'i18n' => [
        'title' => __( 'Navigation', 'presswell-site-structure' ),
        /* translators: %s: menu name. */
        'help' => __( 'How this page appears in the “%s” menu. Changes sync when you save.', 'presswell-site-structure' ),
        'hidden' => __( 'Hide in menu', 'presswell-site-structure' ),
        'hiddenHelp' => __( 'Its child pages are hidden too.', 'presswell-site-structure' ),
        'label' => __( 'Menu label', 'presswell-site-structure' ),
        'labelPlaceholder' => __( 'Same as the title', 'presswell-site-structure' ),
        'attrTitle' => __( 'Title attribute', 'presswell-site-structure' ),
        'classes' => __( 'CSS classes', 'presswell-site-structure' ),
        'target' => __( 'Open in a new tab', 'presswell-site-structure' ),
        'url' => __( 'Custom URL', 'presswell-site-structure' ),
        'urlPlaceholder' => __( 'Link to the page', 'presswell-site-structure' ),
      ],
    ];

    wp_add_inline_script( PWSS::HANDLE_EDITOR_NAV_JS, 'window.' . PWSS::JS_EDITOR_NAV_OBJECT . ' = ' . wp_json_encode( $data ) . ';', 'before' );
  }
}
