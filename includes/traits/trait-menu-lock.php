<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Keeps the managed menu read-only outside the tree: Appearance › Menus, the Customizer,
 * the REST API, and anything that checks capabilities. Other menus stay editable.
 */
trait PWSS_Menu_Lock_Trait {

  /**
   * Whether a REST read of the managed Navigation menu is under way.
   *
   * @var bool
   */
  protected $navigation_read = false;

  /**
   * Register lock hooks.
   */
  protected function construct_menu_lock_trait() {
    add_filter( 'map_meta_cap', [ $this, 'filter_menu_item_caps' ], 10, 4 );
    add_filter( 'rest_pre_dispatch', [ $this, 'filter_menu_rest_requests' ], 10, 3 );
    add_filter( 'rest_request_after_callbacks', [ $this, 'end_navigation_read' ] );
    add_action( 'customize_register', [ $this, 'lock_menu_in_customizer' ], 1000 );
    add_action( 'customize_save_validation_before', [ $this, 'validate_customizer_menu_changes' ] );

    if ( ! is_admin() ) {
      return;
    }

    // Appearance › Menus checks a nonce before each change; these run once it's verified.
    add_action( 'check_admin_referer', [ $this, 'guard_nav_menus_change' ], 10, 2 );
    add_action( 'check_ajax_referer', [ $this, 'guard_nav_menus_change' ], 10, 2 );
    add_action( 'admin_notices', [ $this, 'render_nav_menus_notice' ] );
    add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_nav_menus_lock_assets' ] );
  }

  /**
   * Whether the managed menu is locked right now.
   *
   * @return bool
   */
  public function is_menu_locked() {
    $settings = $this->get_menu_settings();
    $locked = ! empty( $settings['lock'] ) && $this->get_managed_menu_id() > 0;

    /**
     * Filter whether the managed menu is read-only outside the tree.
     *
     * @param bool $locked Whether the lock applies.
     */
    return (bool) apply_filters( PWSS::FILTER_MENU_LOCKED, $locked );
  }

  /**
   * Whether a request should be refused because it would change the managed menu.
   *
   * @param int $menu_id Menu term ID the request targets.
   *
   * @return bool
   */
  protected function is_locked_menu( $menu_id ) {
    return ! $this->is_menu_writing() && $this->is_menu_locked() && (int) $menu_id === $this->get_managed_menu_id();
  }

  /**
   * Menu term ID a menu item belongs to, or 0.
   *
   * @param int $item_id Menu item ID.
   *
   * @return int
   */
  protected function get_item_menu_id( $item_id ) {
    $terms = wp_get_object_terms( (int) $item_id, 'nav_menu', [ 'fields' => 'ids' ] );

    return is_array( $terms ) && ! empty( $terms ) ? (int) $terms[0] : 0;
  }

  /**
   * Message shown wherever an edit to the managed menu is refused.
   *
   * @return string
   */
  protected function get_menu_lock_message() {
    $tree_url = $this->get_tree_url( $this->get_menu_settings()['source_post_type'] );

    return sprintf(
      /* translators: %s: link to the page tree. */
      __( 'This menu is kept in sync with the page tree and can only be edited there: %s', 'presswell-site-structure' ),
      '<a href="' . esc_url( $tree_url ) . '">' . esc_html__( 'open the page tree', 'presswell-site-structure' ) . '</a>'
    );
  }

  /**
   * Deny editing or deleting the managed menu's items through capability checks.
   *
   * @param string[] $caps    Primitive capabilities.
   * @param string   $cap     Meta capability.
   * @param int      $user_id User ID.
   * @param array    $args    Arguments; the object ID first.
   *
   * @return string[]
   */
  public function filter_menu_item_caps( $caps, $cap, $user_id, $args ) {
    if ( ! in_array( $cap, [ 'edit_post', 'delete_post' ], true ) || empty( $args[0] ) ) {
      return $caps;
    }

    $navigation_id = $this->get_managed_navigation_id();

    if ( $navigation_id > 0 && (int) $args[0] === $navigation_id ) {
      // The editor loads Navigation menus in the edit context, which checks edit_post.
      // Reads pass so the locked menu shows (read-only); writes stay refused.
      return $this->is_menu_writing() || $this->navigation_read || ! $this->is_menu_locked() ? $caps : [ 'do_not_allow' ];
    }

    if ( 'nav_menu_item' !== get_post_type( (int) $args[0] ) ) {
      return $caps;
    }

    if ( $this->is_locked_menu( $this->get_item_menu_id( (int) $args[0] ) ) ) {
      return [ 'do_not_allow' ];
    }

    return $caps;
  }

  /**
   * End a managed Navigation menu read once its callbacks ran.
   *
   * @param mixed $response Response.
   *
   * @return mixed
   */
  public function end_navigation_read( $response ) {
    $this->navigation_read = false;

    return $response;
  }

  /**
   * Refuse REST writes to the managed menu and its items.
   *
   * @param mixed           $result  Response to short-circuit with, or null.
   * @param WP_REST_Server  $server  Server.
   * @param WP_REST_Request $request Request.
   *
   * @return mixed
   */
  public function filter_menu_rest_requests( $result, $server, $request ) {
    if ( null !== $result || ! $request instanceof WP_REST_Request ) {
      return $result;
    }

    // Reads (and OPTIONS, which the editor uses to ask what it may do) aren't writes.
    if ( in_array( $request->get_method(), [ 'OPTIONS', 'HEAD' ], true ) ) {
      return $result;
    }

    if ( 'GET' === $request->get_method() ) {
      // Reading the managed Navigation menu, including in the editor's edit context.
      // The allowance ends before the response's Allow header is worked out, so the
      // editor still sees the menu as not editable.
      if ( preg_match( '#^/wp/v2/navigation/(\d+)/?$#', $request->get_route(), $matches ) && (int) $matches[1] === $this->get_managed_navigation_id() ) {
        $this->navigation_read = true;
      }

      return $result;
    }

    $route = $request->get_route();
    $menu_id = 0;

    if ( preg_match( '#^/wp/v2/menus/(\d+)#', $route, $matches ) ) {
      $menu_id = (int) $matches[1];
    } elseif ( preg_match( '#^/wp/v2/menu-items/(\d+)#', $route, $matches ) ) {
      $menu_id = $this->get_item_menu_id( (int) $matches[1] );

      // Moving an item into the managed menu is also an edit to it.
      if ( ! $this->is_locked_menu( $menu_id ) && null !== $request->get_param( 'menus' ) ) {
        $menu_id = (int) $request->get_param( 'menus' );
      }
    } elseif ( preg_match( '#^/wp/v2/menu-items/?$#', $route ) ) {
      $menu_id = (int) $request->get_param( 'menus' );
    } elseif ( preg_match( '#^/wp/v2/navigation/(\d+)#', $route, $matches ) && (int) $matches[1] === $this->get_managed_navigation_id() && $this->is_menu_locked() && ! $this->is_menu_writing() ) {
      $this->debug_log( 'Locked menu: REST write refused', [ 'route' => $request->get_route(), 'method' => $request->get_method(), 'user' => get_current_user_id() ] );

      return new WP_Error( 'pwss_menu_locked', wp_strip_all_tags( $this->get_menu_lock_message() ), [ 'status' => 403 ] );
    }

    if ( $menu_id > 0 && $this->is_locked_menu( $menu_id ) ) {
      $this->debug_log( 'Locked menu: REST write refused', [ 'route' => $request->get_route(), 'method' => $request->get_method(), 'user' => get_current_user_id() ] );

      return new WP_Error( 'pwss_menu_locked', wp_strip_all_tags( $this->get_menu_lock_message() ), [ 'status' => 403 ] );
    }

    return $result;
  }

  /**
   * Refuse changes to the managed menu on Appearance › Menus.
   *
   * Runs from core's check_admin_referer() and check_ajax_referer(), after the nonce for
   * the change was verified, and only for the nonces core's menu changes use. Viewing the
   * menu and managing theme locations stay available.
   *
   * @param string    $action Nonce action.
   * @param false|int $result Whether the nonce was valid.
   */
  public function guard_nav_menus_change( $action, $result ) {
    if ( ! $result || ! is_string( $action ) || ! $this->is_menu_locked() ) {
      return;
    }

    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Core verified this request's nonce; $result says so.
    if ( preg_match( '/^delete-menu_item_(\d+)$/', $action, $match ) ) {
      // The item and the menu are part of these nonces' actions.
      $targets = [ $this->get_item_menu_id( (int) $match[1] ) ];
    } elseif ( preg_match( '/^delete-nav_menu-(\d+)$/', $action, $match ) ) {
      $targets = [ (int) $match[1] ];
    } elseif ( 'move-menu_item' === $action ) {
      $item_id = isset( $_REQUEST['menu-item'] ) && is_scalar( $_REQUEST['menu-item'] ) ? absint( $_REQUEST['menu-item'] ) : 0;
      $targets = [ $this->get_item_menu_id( $item_id ) ];
    } elseif ( 'nav_menus_bulk_actions' === $action ) {
      $targets = isset( $_REQUEST['menus_to_delete'] ) && is_array( $_REQUEST['menus_to_delete'] ) ? array_map( 'absint', wp_unslash( $_REQUEST['menus_to_delete'] ) ) : [];
    } elseif ( in_array( $action, [ 'update-nav_menu', 'add-menu_item' ], true ) ) {
      // Saving a menu, or adding items to it (with or without JavaScript).
      $targets = [ isset( $_REQUEST['menu'] ) && is_scalar( $_REQUEST['menu'] ) ? absint( $_REQUEST['menu'] ) : 0 ];
    } else {
      return;
    }
    // phpcs:enable

    foreach ( $targets as $target ) {
      if ( $this->is_locked_menu( $target ) ) {
        $this->debug_log( 'Locked menu: Appearance › Menus change refused', [ 'action' => $action, 'user' => get_current_user_id() ] );

        if ( wp_doing_ajax() ) {
          wp_die( -1, 403 );
        }

        wp_die( wp_kses_post( $this->get_menu_lock_message() ), esc_html__( 'Menu locked', 'presswell-site-structure' ), [ 'response' => 403, 'back_link' => true ] );
      }
    }
  }

  /**
   * Explain the lock on Appearance › Menus.
   */
  public function render_nav_menus_notice() {
    global $nav_menu_selected_id;

    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

    if ( ! $screen || 'nav-menus' !== $screen->id || $this->get_managed_menu_id() < 1 || (int) $nav_menu_selected_id !== $this->get_managed_menu_id() ) {
      return;
    }

    if ( $this->is_menu_locked() ) {
      printf( '<div class="notice notice-info pwss-menu-lock-notice"><p>%s</p></div>', wp_kses_post( $this->get_menu_lock_message() ) );
      return;
    }

    printf(
      '<div class="notice notice-warning"><p>%s</p></div>',
      esc_html__( 'This menu is synced from the page tree. Pages in it are rebuilt on every sync, so changes to them here will be overwritten. Links you add here are kept and appear in the tree.', 'presswell-site-structure' )
    );
  }

  /**
   * Make the managed menu read-only on Appearance › Menus.
   *
   * @param string $hook_suffix Current admin page.
   */
  public function enqueue_nav_menus_lock_assets( $hook_suffix ) {
    global $nav_menu_selected_id;

    if ( 'nav-menus.php' !== $hook_suffix || ! $this->is_menu_locked() || (int) $nav_menu_selected_id !== $this->get_managed_menu_id() ) {
      return;
    }

    wp_enqueue_style( PWSS::HANDLE_MENU_LOCK_CSS, $this->get_asset_url( 'css/pwss-menu-lock.css' ), [], PWSS::VERSION );
  }

  /**
   * Remove the managed menu's section from the Customizer.
   *
   * @param WP_Customize_Manager $wp_customize Customizer.
   */
  public function lock_menu_in_customizer( $wp_customize ) {
    if ( ! $wp_customize instanceof WP_Customize_Manager || ! $this->is_menu_locked() ) {
      return;
    }

    $wp_customize->remove_section( 'nav_menu[' . $this->get_managed_menu_id() . ']' );
  }

  /**
   * Refuse Customizer saves that change the managed menu or its items.
   *
   * @param WP_Customize_Manager $wp_customize Customizer.
   */
  public function validate_customizer_menu_changes( $wp_customize ) {
    if ( ! $wp_customize instanceof WP_Customize_Manager || ! $this->is_menu_locked() ) {
      return;
    }

    $managed = $this->get_managed_menu_id();

    foreach ( (array) $wp_customize->unsanitized_post_values() as $setting_id => $value ) {
      $locked = false;

      if ( 'nav_menu[' . $managed . ']' === $setting_id ) {
        $locked = true;
      } elseif ( preg_match( '/^nav_menu_item\[(-?\d+)\]$/', $setting_id, $matches ) ) {
        $item_id = (int) $matches[1];
        $target = is_array( $value ) && isset( $value['nav_menu_term_id'] ) ? (int) $value['nav_menu_term_id'] : 0;
        $locked = $target === $managed || ( $item_id > 0 && $this->get_item_menu_id( $item_id ) === $managed );
      }

      if ( ! $locked ) {
        continue;
      }

      add_filter( 'customize_validate_' . $setting_id, function( $validity ) {
        if ( is_wp_error( $validity ) ) {
          $validity->add( 'pwss_menu_locked', wp_strip_all_tags( $this->get_menu_lock_message() ) );
        }

        return $validity;
      } );
    }
  }
}
