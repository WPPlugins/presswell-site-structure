<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * The managed navigation menu: settings, page nav fields, links, and when to sync.
 */
trait PWSS_Menu_Trait {

  /**
   * Lazily constructed link service.
   *
   * @var PWSS_Link_Service|null
   */
  protected $link_service = null;

  /**
   * Lazily constructed navigation block service.
   *
   * @var PWSS_Navigation_Block_Service|null
   */
  protected $navigation_block_service = null;

  /**
   * Lazily constructed menu sync service.
   *
   * @var PWSS_Menu_Sync_Service|null
   */
  protected $menu_sync_service = null;

  /**
   * Whether something changed this request that the menu should reflect.
   *
   * @var bool
   */
  protected $menu_dirty = false;

  /**
   * Nesting depth of writes the plugin makes to the managed menu (they bypass the lock).
   *
   * @var int
   */
  protected $menu_writing = 0;

  /**
   * Register menu hooks.
   */
  protected function construct_menu_trait() {
    add_action( 'wp_insert_post', [ $this, 'maybe_hide_new_page_in_nav' ], 10, 3 );
    add_action( 'clean_post_cache', [ $this, 'mark_menu_dirty_for_post' ], 10, 2 );
    add_action( PWSS::HOOK_TREE_MOVED, [ $this, 'mark_menu_dirty' ] );
    add_action( PWSS::HOOK_LINK_SAVED, [ $this, 'mark_menu_dirty' ] );
    add_action( PWSS::HOOK_LINK_DELETED, [ $this, 'mark_menu_dirty' ] );
    add_action( 'shutdown', [ $this, 'maybe_sync_menu_on_shutdown' ] );
    add_action( PWSS::CRON_MENU_SYNC, [ $this, 'run_scheduled_menu_sync' ] );

    if ( ! is_admin() ) {
      return;
    }

    add_action( 'admin_post_' . PWSS::ACTION_MENU_SYNC, [ $this, 'handle_menu_sync_request' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_LINK_SAVE, [ $this, 'ajax_link_save' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_LINK_DELETE, [ $this, 'ajax_link_delete' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_LINK_SEARCH, [ $this, 'ajax_link_search' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_NAV_SAVE, [ $this, 'ajax_nav_save' ] );
    add_action( 'wp_ajax_' . PWSS::AJAX_MENU_SYNC, [ $this, 'ajax_menu_sync' ] );
  }

  /**
   * Return the link service.
   *
   * @return PWSS_Link_Service
   */
  public function get_link_service() {
    if ( null === $this->link_service ) {
      $this->link_service = new PWSS_Link_Service( $this );
    }

    return $this->link_service;
  }

  /**
   * Return the menu sync service.
   *
   * @return PWSS_Menu_Sync_Service
   */
  public function get_menu_sync_service() {
    if ( null === $this->menu_sync_service ) {
      $this->menu_sync_service = new PWSS_Menu_Sync_Service( $this, $this->get_tree_query_service() );
    }

    return $this->menu_sync_service;
  }

  /**
   * Return the navigation block service.
   *
   * @return PWSS_Navigation_Block_Service
   */
  protected function get_navigation_block_service() {
    if ( null === $this->navigation_block_service ) {
      $this->navigation_block_service = new PWSS_Navigation_Block_Service( $this );
    }

    return $this->navigation_block_service;
  }

  /**
   * The managed Navigation block menu's post ID when that target is on, otherwise 0.
   *
   * @return int
   */
  public function get_managed_navigation_id() {
    $settings = $this->get_menu_settings();

    if ( empty( $settings['block_target'] ) || $this->get_managed_menu_id() < 1 ) {
      return 0;
    }

    return (int) $settings['navigation_id'];
  }

  /**
   * Menu settings.
   *
   * @return array
   */
  public function get_menu_settings() {
    $menu = $this->get_setting( 'menu', [] );

    return is_array( $menu ) ? $menu : $this->get_default_menu_settings();
  }

  /**
   * The managed menu's ID when sync is on and the menu exists, otherwise 0.
   *
   * @return int
   */
  public function get_managed_menu_id() {
    $settings = $this->get_menu_settings();

    if ( empty( $settings['enabled'] ) || empty( $settings['menu_id'] ) ) {
      return 0;
    }

    return wp_get_nav_menu_object( (int) $settings['menu_id'] ) ? (int) $settings['menu_id'] : 0;
  }

  /**
   * The managed menu's ID when a post type's tree feeds it, otherwise 0.
   *
   * @param string $post_type Post type name.
   *
   * @return int
   */
  public function get_tree_menu_id( $post_type ) {
    $settings = $this->get_menu_settings();

    return $post_type === $settings['source_post_type'] ? $this->get_managed_menu_id() : 0;
  }

  /**
   * Capability needed to edit navigation: page nav fields, links, and manual sync.
   *
   * @return string
   */
  public function get_menu_capability() {
    $settings = $this->get_menu_settings();
    $capability = ! empty( $settings['editors_can_edit'] ) ? 'edit_others_pages' : 'edit_theme_options';

    /**
     * Filter the capability needed to edit the managed menu from the tree.
     *
     * @param string $capability Capability.
     */
    $filtered = apply_filters( PWSS::FILTER_MENU_CAPABILITY, $capability );

    return is_string( $filtered ) && '' !== $filtered ? $filtered : $capability;
  }

  /**
   * Run a write to the managed menu with the lock bypassed.
   *
   * @param callable $callback Write.
   *
   * @return mixed The callback's return value.
   */
  public function with_menu_write( callable $callback ) {
    $this->menu_writing++;

    try {
      return $callback();
    } finally {
      $this->menu_writing--;
    }
  }

  /**
   * Whether the plugin itself is writing to the managed menu right now.
   *
   * @return bool
   */
  public function is_menu_writing() {
    return $this->menu_writing > 0;
  }

  /**
   * Hide new pages in the menu when that setting is on.
   *
   * @param int     $post_id Post ID.
   * @param WP_Post $post    Post.
   * @param bool    $update  Whether this is an update.
   */
  public function maybe_hide_new_page_in_nav( $post_id, $post, $update ) {
    $settings = $this->get_menu_settings();

    if ( $update || empty( $settings['new_pages_hidden'] ) || ! $post instanceof WP_Post || $post->post_type !== $settings['source_post_type'] || 'auto-draft' === $post->post_status ) {
      return;
    }

    if ( '' === (string) get_post_meta( $post_id, PWSS::META_NAV_HIDDEN, true ) ) {
      update_post_meta( $post_id, PWSS::META_NAV_HIDDEN, '1' );
    }
  }

  /**
   * Mark the menu out of date when a page of the source type changes.
   *
   * @param int     $post_id Post ID.
   * @param WP_Post $post    Post.
   */
  public function mark_menu_dirty_for_post( $post_id, $post = null ) {
    if ( $this->menu_dirty || ! $post instanceof WP_Post ) {
      return;
    }

    $settings = $this->get_menu_settings();

    if ( ! empty( $settings['enabled'] ) && $post->post_type === $settings['source_post_type'] ) {
      $this->menu_dirty = true;
    }
  }

  /**
   * Mark the menu out of date.
   */
  public function mark_menu_dirty() {
    $this->menu_dirty = true;
  }

  /**
   * Sync once at the end of a request that changed something, after the response is sent
   * when the server allows it.
   */
  public function maybe_sync_menu_on_shutdown() {
    if ( ! $this->menu_dirty || $this->get_managed_menu_id() < 1 ) {
      return;
    }

    $this->menu_dirty = false;

    /**
     * Whether to sync the menu a few seconds later by cron instead of at the end of the request.
     *
     * @param bool $deferred Default false.
     */
    if ( apply_filters( PWSS::FILTER_MENU_SYNC_DEFERRED, false ) ) {
      update_option( PWSS::OPTION_MENU_DIRTY, time(), false );

      if ( ! wp_next_scheduled( PWSS::CRON_MENU_SYNC ) ) {
        wp_schedule_single_event( time() + 5, PWSS::CRON_MENU_SYNC );
      }

      return;
    }

    if ( function_exists( 'fastcgi_finish_request' ) && ! defined( 'WP_TESTS_DOMAIN' ) ) {
      fastcgi_finish_request();
    }

    $this->run_menu_sync();
  }

  /**
   * Sync from cron after a deferred change.
   */
  public function run_scheduled_menu_sync() {
    if ( ! get_option( PWSS::OPTION_MENU_DIRTY ) ) {
      return;
    }

    delete_option( PWSS::OPTION_MENU_DIRTY );
    $this->run_menu_sync();
  }

  /**
   * Sync the managed menu now and record the result.
   *
   * @return array|WP_Error Counts, or an error.
   */
  public function run_menu_sync() {
    $settings = $this->get_menu_settings();

    if ( $this->get_managed_menu_id() < 1 ) {
      return new WP_Error( 'pwss_no_menu', __( 'Menu sync is off, or the managed menu no longer exists.', 'presswell-site-structure' ) );
    }

    $started = microtime( true );
    $result = $this->get_menu_sync_service()->sync( $settings );

    if ( ! is_wp_error( $result ) && ! empty( $settings['block_target'] ) ) {
      $navigation = $this->get_navigation_block_service()->sync( (int) $settings['menu_id'], (int) $settings['navigation_id'] );

      if ( is_wp_error( $navigation ) ) {
        $result = $navigation;
      } else {
        $result['navigation'] = $navigation['written'] ? 1 : 0;

        if ( $navigation['navigation_id'] !== (int) $settings['navigation_id'] ) {
          $stored = $this->settings;
          $stored['menu']['navigation_id'] = $navigation['navigation_id'];
          $this->update_settings( $stored );
          $this->settings = $stored;
        }
      }
    }

    $this->debug_log( 'Menu sync', [
      'ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
      'result' => is_wp_error( $result ) ? $result->get_error_message() : $result,
    ] );

    update_option( PWSS::OPTION_MENU_SYNC_STATE, [
      'time' => time(),
      'ok' => ! is_wp_error( $result ),
      'message' => is_wp_error( $result ) ? $result->get_error_message() : '',
      'stats' => is_wp_error( $result ) ? [] : $result,
    ], false );

    // The sync's own writes shouldn't schedule another sync.
    $this->menu_dirty = false;

    return $result;
  }

  /**
   * Last sync result.
   *
   * @return array{time: int, ok: bool, message: string, stats: array}
   */
  public function get_menu_sync_state() {
    $state = get_option( PWSS::OPTION_MENU_SYNC_STATE, [] );

    return [
      'time' => isset( $state['time'] ) ? (int) $state['time'] : 0,
      'ok' => ! empty( $state['ok'] ),
      'message' => isset( $state['message'] ) ? (string) $state['message'] : '',
      'stats' => isset( $state['stats'] ) && is_array( $state['stats'] ) ? $state['stats'] : [],
    ];
  }

  /**
   * Sync state formatted for the tree and settings screens.
   *
   * @return array{time: int, label: string, ok: bool}
   */
  public function get_menu_sync_summary() {
    $state = $this->get_menu_sync_state();

    if ( $state['time'] < 1 ) {
      return [ 'time' => 0, 'ok' => true, 'label' => __( 'Not synced yet', 'presswell-site-structure' ) ];
    }

    /* translators: %s: human-readable time difference, e.g. "5 mins". */
    $label = sprintf( __( 'Menu synced %s ago', 'presswell-site-structure' ), human_time_diff( $state['time'] ) );

    if ( ! $state['ok'] ) {
      /* translators: %s: error message. */
      $label = sprintf( __( 'Menu sync failed: %s', 'presswell-site-structure' ), $state['message'] );
    }

    return [ 'time' => $state['time'], 'ok' => $state['ok'], 'label' => $label ];
  }

  /**
   * Nav fields of a page, for quick edit.
   *
   * @param int $post_id Page ID.
   *
   * @return array
   */
  public function get_nav_fields( $post_id ) {
    return [
      'hidden' => '1' === (string) get_post_meta( $post_id, PWSS::META_NAV_HIDDEN, true ),
      'label' => (string) get_post_meta( $post_id, PWSS::META_NAV_LABEL, true ),
      'attr_title' => (string) get_post_meta( $post_id, PWSS::META_NAV_ATTR_TITLE, true ),
      'classes' => (string) get_post_meta( $post_id, PWSS::META_NAV_CLASSES, true ),
      'target' => '_blank' === get_post_meta( $post_id, PWSS::META_NAV_TARGET, true ),
      'url' => (string) get_post_meta( $post_id, PWSS::META_NAV_URL, true ),
    ];
  }

  /**
   * Whether the current user can edit a page's nav fields.
   *
   * @param int $post_id Page ID.
   *
   * @return bool
   */
  public function can_edit_nav_fields( $post_id ) {
    $settings = $this->get_menu_settings();

    return $this->get_managed_menu_id() > 0
      && get_post_type( $post_id ) === $settings['source_post_type']
      && current_user_can( $this->get_menu_capability() )
      && current_user_can( 'edit_post', $post_id );
  }

  /**
   * Save a page's nav fields. Only given fields change.
   *
   * @param int   $post_id Page ID.
   * @param array $fields  Raw fields.
   *
   * @return true|WP_Error
   */
  public function save_nav_fields( $post_id, array $fields ) {
    if ( ! $this->can_edit_nav_fields( $post_id ) ) {
      return new WP_Error( 'pwss_forbidden', __( 'You are not allowed to edit this item\'s navigation.', 'presswell-site-structure' ), [ 'status' => 403 ] );
    }

    $values = [];

    if ( array_key_exists( 'hidden', $fields ) ) {
      $values[ PWSS::META_NAV_HIDDEN ] = ! empty( $fields['hidden'] ) ? '1' : '';
    }

    if ( isset( $fields['label'] ) && is_scalar( $fields['label'] ) ) {
      $values[ PWSS::META_NAV_LABEL ] = sanitize_text_field( (string) $fields['label'] );
    }

    if ( isset( $fields['attr_title'] ) && is_scalar( $fields['attr_title'] ) ) {
      $values[ PWSS::META_NAV_ATTR_TITLE ] = sanitize_text_field( (string) $fields['attr_title'] );
    }

    if ( isset( $fields['classes'] ) && is_scalar( $fields['classes'] ) ) {
      $values[ PWSS::META_NAV_CLASSES ] = implode( ' ', array_filter( array_map( 'sanitize_html_class', preg_split( '/\s+/', (string) $fields['classes'] ) ) ) );
    }

    if ( array_key_exists( 'target', $fields ) ) {
      $values[ PWSS::META_NAV_TARGET ] = ! empty( $fields['target'] ) ? '_blank' : '';
    }

    if ( isset( $fields['url'] ) && is_scalar( $fields['url'] ) ) {
      $url = trim( (string) $fields['url'] );
      $values[ PWSS::META_NAV_URL ] = 0 === strpos( $url, '#' ) ? sanitize_text_field( $url ) : esc_url_raw( $url );
    }

    foreach ( $values as $key => $value ) {
      if ( '' === $value ) {
        delete_post_meta( $post_id, $key );
      } else {
        update_post_meta( $post_id, $key, $value );
      }
    }

    if ( ! empty( $values ) ) {
      wp_cache_set_posts_last_changed();
      $this->mark_menu_dirty();
    }

    return true;
  }

  /**
   * Turn the settings form's menu fields into menu settings, creating a menu when asked.
   *
   * @param array $raw     Posted `pwss_menu` fields.
   * @param array $current Current menu settings.
   *
   * @return array
   */
  protected function prepare_menu_settings_from_request( array $raw, array $current ) {
    $menu_id = isset( $raw['menu_id'] ) && is_scalar( $raw['menu_id'] ) ? (string) $raw['menu_id'] : '0';

    if ( 'new' === $menu_id ) {
      $name = __( 'Main Menu', 'presswell-site-structure' );
      $suffix = 1;

      while ( wp_get_nav_menu_object( $name ) ) {
        $suffix++;
        /* translators: %d: number added to make the menu name unique. */
        $name = sprintf( __( 'Main Menu %d', 'presswell-site-structure' ), $suffix );
      }

      $created = wp_create_nav_menu( $name );
      $raw['menu_id'] = is_wp_error( $created ) ? 0 : (int) $created;
    }

    $settings = $this->sanitize_menu_settings( array_merge( $current, $raw ) );

    if ( $settings['menu_id'] > 0 && ! wp_get_nav_menu_object( $settings['menu_id'] ) ) {
      $settings['menu_id'] = 0;
    }

    return $settings;
  }

  /**
   * Handle the settings screen's "Sync now" button.
   */
  public function handle_menu_sync_request() {
    $this->verify_settings_request( PWSS::NONCE_MENU );

    $result = $this->run_menu_sync();

    if ( is_wp_error( $result ) ) {
      $this->add_settings_flash_notice( 'menu-sync', $result->get_error_message(), 'error' );
    } else {
      $this->add_settings_flash_notice( 'menu-sync', __( 'Menu synced.', 'presswell-site-structure' ), 'updated' );
    }

    wp_safe_redirect( $this->get_settings_tab_url( 'menu' ), 303 );
    exit;
  }

  /**
   * Stop a menu AJAX request unless the nonce, method, tree, and capability check out.
   *
   * @param bool $write Whether the request changes data.
   *
   * @return array{post_type: string, menu_id: int}
   */
  protected function verify_menu_request( $write ) {
    $post_type = $this->verify_tree_request( $write, PWSS::NONCE_MENU );
    $menu_id = $this->get_tree_menu_id( $post_type );

    if ( $menu_id < 1 || ! current_user_can( $this->get_menu_capability() ) ) {
      wp_send_json_error( [ 'code' => 'pwss_forbidden', 'message' => __( 'You are not allowed to edit the menu.', 'presswell-site-structure' ) ], 403 );
    }

    return [ 'post_type' => $post_type, 'menu_id' => $menu_id ];
  }

  /**
   * Create or update a link.
   */
  public function ajax_link_save() {
    $context = $this->verify_menu_request( true );
    $payload = $this->get_tree_payload();
    $id = isset( $payload['id'] ) && is_scalar( $payload['id'] ) ? absint( $payload['id'] ) : 0;
    $nodes = $this->get_tree_query_service()->load_nodes( $context['post_type'], false );

    if ( $id > 0 ) {
      $result = $this->get_link_service()->update( $context['menu_id'], $id, $payload );
    } else {
      $result = $this->get_link_service()->create( $context['menu_id'], $payload, $nodes );
    }

    if ( is_wp_error( $result ) ) {
      $this->send_tree_error( $result );
    }

    $response = $this->get_tree_rows_payload( $context['post_type'], [ (int) $result ] );
    $response['id'] = (int) $result;

    if ( 0 === $id ) {
      $fresh = $this->get_tree_query_service()->get_children_map( $this->get_tree_query_service()->load_nodes( $context['post_type'], false ) );
      $parent = isset( $payload['parent'] ) && is_scalar( $payload['parent'] ) ? absint( $payload['parent'] ) : 0;
      $response['children'] = [ (string) $parent => isset( $fresh[ $parent ] ) ? array_values( $fresh[ $parent ] ) : [] ];
    }

    wp_send_json_success( $response );
  }

  /**
   * Delete a link.
   */
  public function ajax_link_delete() {
    $context = $this->verify_menu_request( true );
    $payload = $this->get_tree_payload();
    $id = isset( $payload['id'] ) && is_scalar( $payload['id'] ) ? absint( $payload['id'] ) : 0;
    $nodes = $this->get_tree_query_service()->load_nodes( $context['post_type'], false );

    $result = $this->get_link_service()->delete( $context['menu_id'], $id, $nodes );

    if ( is_wp_error( $result ) ) {
      $this->send_tree_error( $result );
    }

    wp_send_json_success( [ 'deleted' => $id, 'moved' => $result ] );
  }

  /**
   * Search content for the link dialog.
   */
  public function ajax_link_search() {
    $this->verify_menu_request( false );

    wp_send_json_success( [ 'results' => $this->get_link_service()->search( $this->get_request_field( 'q' ) ) ] );
  }

  /**
   * Save a page's nav fields (the tree's quick "Hide in menu" action).
   */
  public function ajax_nav_save() {
    $context = $this->verify_menu_request( true );
    $payload = $this->get_tree_payload();
    $post_id = $this->get_tree_post_id( $context['post_type'], $payload );
    $fields = isset( $payload['nav'] ) && is_array( $payload['nav'] ) ? $payload['nav'] : [];

    $result = $this->save_nav_fields( $post_id, $fields );

    if ( is_wp_error( $result ) ) {
      $this->send_tree_error( $result );
    }

    wp_send_json_success( $this->get_tree_rows_payload( $context['post_type'], [ $post_id ] ) );
  }

  /**
   * Sync now from the tree screen.
   */
  public function ajax_menu_sync() {
    $this->verify_menu_request( true );
    $result = $this->run_menu_sync();

    if ( is_wp_error( $result ) ) {
      $this->send_tree_error( $result );
    }

    wp_send_json_success( [ 'stats' => $result, 'summary' => $this->get_menu_sync_summary() ] );
  }
}
