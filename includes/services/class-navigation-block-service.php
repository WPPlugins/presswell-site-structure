<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Navigation_Block_Service' ) ) {
  /**
   * Keeps a `wp_navigation` post (the Navigation block's menu in block themes) matching the
   * managed classic menu, which stays the source of its items.
   */
  class PWSS_Navigation_Block_Service {

    /**
     * Plugin instance.
     *
     * @var Presswell_Site_Structure
     */
    protected $plugin;

    /**
     * Create the service.
     *
     * @param Presswell_Site_Structure $plugin Plugin instance.
     */
    public function __construct( $plugin ) {
      $this->plugin = $plugin;
    }

    /**
     * Write the navigation post when its blocks changed, creating it the first time.
     *
     * @param int $menu_id       Managed menu term ID.
     * @param int $navigation_id Navigation post ID, or 0.
     *
     * @return array{navigation_id: int, written: bool}|WP_Error
     */
    public function sync( $menu_id, $navigation_id ) {
      $markup = $this->build_markup( $menu_id );
      $hash = md5( $markup );
      $post = $navigation_id > 0 ? get_post( $navigation_id ) : null;

      if ( ! $post instanceof WP_Post || 'wp_navigation' !== $post->post_type || 'trash' === $post->post_status ) {
        $menu = wp_get_nav_menu_object( $menu_id );

        $created = $this->plugin->with_menu_write( static function() use ( $menu, $markup ) {
          return wp_insert_post( [
            'post_type' => 'wp_navigation',
            'post_status' => 'publish',
            'post_title' => $menu ? $menu->name : __( 'Main Menu', 'presswell-site-structure' ),
            'post_content' => wp_slash( $markup ),
          ], true );
        } );

        if ( is_wp_error( $created ) ) {
          return $created;
        }

        update_post_meta( $created, PWSS::META_NAVIGATION_HASH, $hash );

        return [ 'navigation_id' => (int) $created, 'written' => true ];
      }

      if ( get_post_meta( $post->ID, PWSS::META_NAVIGATION_HASH, true ) === $hash && $post->post_content === $markup ) {
        return [ 'navigation_id' => (int) $post->ID, 'written' => false ];
      }

      $updated = $this->plugin->with_menu_write( static function() use ( $post, $markup ) {
        return wp_update_post( [
          'ID' => $post->ID,
          'post_content' => wp_slash( $markup ),
        ], true );
      } );

      if ( is_wp_error( $updated ) ) {
        return $updated;
      }

      update_post_meta( $post->ID, PWSS::META_NAVIGATION_HASH, $hash );

      return [ 'navigation_id' => (int) $post->ID, 'written' => true ];
    }

    /**
     * Serialized Navigation inner blocks for the menu's published items.
     *
     * @param int $menu_id Menu term ID.
     *
     * @return string
     */
    public function build_markup( $menu_id ) {
      $items = array_filter( PWSS_Link_Service::get_menu_items( $menu_id ), static function( $item ) {
        return 'publish' === $item->post_status && empty( $item->_invalid );
      } );

      $by_parent = [];
      foreach ( $items as $item ) {
        $by_parent[ (int) $item->menu_item_parent ][] = $item;
      }

      $markup = serialize_blocks( $this->build_blocks( $by_parent, 0 ) );

      /**
       * Filter the block markup written to the managed Navigation menu.
       *
       * @param string $markup  Serialized blocks.
       * @param int    $menu_id Managed classic menu ID.
       */
      $filtered = apply_filters( PWSS::FILTER_NAVIGATION_BLOCK_MARKUP, $markup, $menu_id );

      return is_string( $filtered ) ? $filtered : $markup;
    }

    /**
     * Build blocks for one level, recursing into children (submenus).
     *
     * Attributes match core's conversion of classic menus to Navigation blocks.
     *
     * @param array $by_parent Items grouped by parent item ID, in menu order.
     * @param int   $parent    Parent item ID.
     *
     * @return array[]
     */
    protected function build_blocks( array $by_parent, $parent ) {
      $blocks = [];

      foreach ( isset( $by_parent[ $parent ] ) ? $by_parent[ $parent ] : [] as $item ) {
        $children = $this->build_blocks( $by_parent, (int) $item->ID );
        $classes = implode( ' ', array_filter( (array) $item->classes ) );
        $attrs = array_filter( [
          'label' => wp_strip_all_tags( (string) $item->title ),
          'type' => 'custom' === $item->object ? null : (string) $item->object,
          'id' => 'custom' === $item->object ? null : (int) $item->object_id,
          'url' => (string) $item->url,
          'kind' => str_replace( '_', '-', (string) $item->type ),
          'opensInNewTab' => '_blank' === $item->target ? true : null,
          'title' => '' !== (string) $item->attr_title ? (string) $item->attr_title : null,
          'className' => '' !== $classes ? $classes : null,
          'rel' => '' !== (string) $item->xfn ? (string) $item->xfn : null,
          'description' => '' !== (string) $item->description ? (string) $item->description : null,
        ], static function( $value ) {
          return null !== $value;
        } );

        $blocks[] = [
          'blockName' => empty( $children ) ? 'core/navigation-link' : 'core/navigation-submenu',
          'attrs' => $attrs,
          'innerBlocks' => $children,
          'innerHTML' => '',
          'innerContent' => array_fill( 0, count( $children ), null ),
        ];
      }

      return $blocks;
    }
  }
}
