<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Link_Service' ) ) {
  /**
   * Links in the tree: custom URLs, terms, archives, and posts of other types.
   *
   * A link is stored only as a `nav_menu_item` in the managed menu. Its place in the tree
   * is plugin meta on the item (parent node and order), never its menu position, which
   * the sync rewrites.
   */
  class PWSS_Link_Service {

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
     * Link items of the managed menu as tree nodes.
     *
     * @param int $menu_id Managed menu term ID.
     *
     * @return array<int, array> Nodes keyed by item ID, in the tree node shape.
     */
    public function get_link_nodes( $menu_id ) {
      $nodes = [];

      foreach ( $this->get_link_items( $menu_id ) as $item ) {
        $id = (int) $item->ID;
        $parent = (int) get_post_meta( $id, PWSS::META_ITEM_PARENT, true );
        $hidden = '1' === (string) get_post_meta( $id, PWSS::META_NAV_HIDDEN, true );

        $nodes[ $id ] = [
          'id' => $id,
          'parent' => $parent,
          'raw_parent' => $parent,
          'order' => (int) get_post_meta( $id, PWSS::META_ITEM_ORDER, true ),
          'title' => $this->get_item_label( $item ),
          'status' => PWSS::LINK_STATUS,
          'author' => 0,
          'flags' => PWSS::TREE_FLAG_LINK | ( $hidden ? PWSS::TREE_FLAG_NAV_HIDDEN : 0 ),
        ];
      }

      return $nodes;
    }

    /**
     * Set-up link items of a menu, drafts (hidden links) included.
     *
     * @param int $menu_id Menu term ID.
     *
     * @return WP_Post[]
     */
    public function get_link_items( $menu_id ) {
      if ( $menu_id < 1 ) {
        return [];
      }

      $links = [];

      foreach ( self::get_menu_items( $menu_id ) as $item ) {
        if ( PWSS::ITEM_ROLE_LINK === get_post_meta( $item->ID, PWSS::META_ITEM_ROLE, true ) ) {
          $links[] = $item;
        }
      }

      return $links;
    }

    /**
     * Every item of a menu, set up, in menu order, whatever its status.
     *
     * wp_get_nav_menu_items() drops items it considers invalid (such as items for trashed
     * pages) outside wp-admin, and the sync runs on front-end requests and from cron.
     *
     * @param int $menu_id Menu term ID.
     *
     * @return WP_Post[]
     */
    public static function get_menu_items( $menu_id ) {
      $posts = get_posts( [
        'post_type' => 'nav_menu_item',
        'post_status' => [ 'publish', 'draft', 'pending', 'private' ],
        'numberposts' => -1,
        'orderby' => 'menu_order',
        'order' => 'ASC',
        // The raw menu: no language or ordering filters from other plugins.
        'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Reads the managed menu's own items, unfiltered, for the sync diff.
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- One indexed term_taxonomy_id clause.
        'tax_query' => [
          [
            'taxonomy' => 'nav_menu',
            'field' => 'term_taxonomy_id',
            'terms' => self::get_menu_term_taxonomy_id( $menu_id ),
            'include_children' => false,
          ],
        ],
      ] );

      return array_map( 'wp_setup_nav_menu_item', $posts );
    }

    /**
     * Term taxonomy ID of a menu, which the tax query needs.
     *
     * @param int $menu_id Menu term ID.
     *
     * @return int
     */
    protected static function get_menu_term_taxonomy_id( $menu_id ) {
      $menu = wp_get_nav_menu_object( (int) $menu_id );

      return $menu ? (int) $menu->term_taxonomy_id : 0;
    }

    /**
     * Label shown for a link: its own title, or the linked object's title.
     *
     * @param WP_Post $item Set-up menu item.
     *
     * @return string
     */
    protected function get_item_label( $item ) {
      $title = isset( $item->title ) ? (string) $item->title : '';

      if ( '' === trim( $title ) && isset( $item->url ) ) {
        $title = (string) $item->url;
      }

      return wp_strip_all_tags( $title );
    }

    /**
     * Display details for link rows.
     *
     * @param int[] $ids Item IDs.
     *
     * @return array<int, array>
     */
    public function get_link_rows( array $ids ) {
      $rows = [];
      $can_edit = current_user_can( $this->plugin->get_menu_capability() );

      foreach ( $ids as $id ) {
        $post = get_post( (int) $id );

        if ( ! $post instanceof WP_Post || 'nav_menu_item' !== $post->post_type ) {
          continue;
        }

        $item = wp_setup_nav_menu_item( $post );
        $hidden = '1' === (string) get_post_meta( $item->ID, PWSS::META_NAV_HIDDEN, true );
        $states = [ $this->get_type_label( $item ) ];

        if ( $hidden ) {
          $states[] = __( 'Hidden in menu', 'presswell-site-structure' );
        }

        if ( ! empty( $item->_invalid ) ) {
          $states[] = __( 'Invalid', 'presswell-site-structure' );
        }

        $rows[ (int) $item->ID ] = [
          'id' => (int) $item->ID,
          'title' => $this->get_item_label( $item ),
          'states' => array_values( array_filter( array_map( 'wp_strip_all_tags', $states ) ) ),
          'author' => '',
          'date' => '',
          'edit_url' => '',
          'view_url' => (string) $item->url,
          'view_label' => __( 'Visit', 'presswell-site-structure' ),
          'locked_by' => '',
          'can_edit' => $can_edit,
          'can_delete' => $can_edit,
          'link' => [
            'type' => (string) $item->type,
            'object' => (string) $item->object,
            'object_id' => (int) $item->object_id,
            'url' => (string) $item->url,
            'label' => (string) $item->post_title,
            'original_title' => 'custom' === $item->type ? '' : wp_strip_all_tags( (string) $this->get_object_title( $item ) ),
            'attr_title' => (string) $item->attr_title,
            'classes' => implode( ' ', array_filter( (array) $item->classes ) ),
            'target' => (string) $item->target,
            'hidden' => $hidden,
          ],
        ];
      }

      return $rows;
    }

    /**
     * What kind of link an item is: "Page", "Category", "Archive", "Custom Link".
     *
     * Core's type_label carries the target page's post states (such as a root page's
     * "People Page"), which describe the page, not the link to it.
     *
     * @param WP_Post $item Set-up menu item.
     *
     * @return string
     */
    protected function get_type_label( $item ) {
      if ( 'post_type' === $item->type ) {
        $object = get_post_type_object( $item->object );

        return $object ? $object->labels->singular_name : (string) $item->object;
      }

      if ( 'taxonomy' === $item->type ) {
        $taxonomy = get_taxonomy( $item->object );

        return $taxonomy ? $taxonomy->labels->singular_name : (string) $item->object;
      }

      if ( 'post_type_archive' === $item->type ) {
        return __( 'Archive', 'presswell-site-structure' );
      }

      return __( 'Custom Link', 'presswell-site-structure' );
    }

    /**
     * Title of the object an object link points to.
     *
     * @param WP_Post $item Set-up menu item.
     *
     * @return string
     */
    protected function get_object_title( $item ) {
      if ( 'post_type' === $item->type ) {
        return get_the_title( (int) $item->object_id );
      }

      if ( 'taxonomy' === $item->type ) {
        $term = get_term( (int) $item->object_id, $item->object );

        return $term && ! is_wp_error( $term ) ? $term->name : '';
      }

      if ( 'post_type_archive' === $item->type ) {
        $object = get_post_type_object( $item->object );

        return $object ? $object->labels->archives : '';
      }

      return '';
    }

    /**
     * Create a link under a tree node.
     *
     * @param int   $menu_id Managed menu term ID.
     * @param array $args    `type`, `object`, `object_id`, `url`, `title`, `parent`,
     *                       `target`, `classes`, `attr_title`, `hidden`.
     * @param array $nodes   Current tree nodes (pages and links), keyed by ID.
     *
     * @return int|WP_Error New item ID.
     */
    public function create( $menu_id, array $args, array $nodes ) {
      $target = $this->resolve_target( $args );

      if ( is_wp_error( $target ) ) {
        return $target;
      }

      $parent = isset( $args['parent'] ) && is_scalar( $args['parent'] ) ? absint( $args['parent'] ) : 0;

      if ( 0 !== $parent && ! isset( $nodes[ $parent ] ) ) {
        return new WP_Error( 'pwss_invalid_parent', __( 'That parent no longer exists.', 'presswell-site-structure' ), [ 'status' => 422 ] );
      }

      $order = 0;
      foreach ( $nodes as $node ) {
        if ( $node['parent'] === $parent ) {
          $order = max( $order, $node['order'] + 1 );
        }
      }

      $fields = $this->sanitize_display_fields( $args );
      $hidden = ! empty( $args['hidden'] );

      $item_id = $this->plugin->with_menu_write( function() use ( $menu_id, $target, $fields, $hidden ) {
        return wp_update_nav_menu_item( $menu_id, 0, [
          'menu-item-type' => $target['type'],
          'menu-item-object' => $target['object'],
          'menu-item-object-id' => $target['object_id'],
          'menu-item-url' => $target['url'],
          'menu-item-title' => $fields['title'],
          'menu-item-attr-title' => $fields['attr_title'],
          'menu-item-classes' => $fields['classes'],
          'menu-item-target' => $fields['target'],
          'menu-item-status' => $hidden ? 'draft' : 'publish',
        ] );
      } );

      if ( is_wp_error( $item_id ) || ! $item_id ) {
        return new WP_Error( 'pwss_save_failed', is_wp_error( $item_id ) ? $item_id->get_error_message() : __( 'The link could not be saved.', 'presswell-site-structure' ), [ 'status' => 500 ] );
      }

      update_post_meta( $item_id, PWSS::META_ITEM_ROLE, PWSS::ITEM_ROLE_LINK );
      update_post_meta( $item_id, PWSS::META_ITEM_PARENT, $parent );
      update_post_meta( $item_id, PWSS::META_ITEM_ORDER, $order );

      if ( $hidden ) {
        update_post_meta( $item_id, PWSS::META_NAV_HIDDEN, '1' );
      }

      wp_cache_set_posts_last_changed();

      /**
       * Fires after a link is created or updated from the tree.
       *
       * @param int  $item_id Menu item ID.
       * @param bool $created Whether the link is new.
       */
      do_action( PWSS::HOOK_LINK_SAVED, (int) $item_id, true );

      return (int) $item_id;
    }

    /**
     * Update a link's label, URL (custom links only), display fields, and visibility.
     *
     * @param int   $menu_id Managed menu term ID.
     * @param int   $item_id Menu item ID.
     * @param array $args    Fields to change.
     *
     * @return int|WP_Error
     */
    public function update( $menu_id, $item_id, array $args ) {
      $item = $this->get_link_item( $menu_id, $item_id );

      if ( is_wp_error( $item ) ) {
        return $item;
      }

      $current = [
        'title' => (string) $item->post_title,
        'url' => (string) $item->url,
        'attr_title' => (string) $item->attr_title,
        'classes' => implode( ' ', array_filter( (array) $item->classes ) ),
        'target' => (string) $item->target,
      ];
      $fields = $this->sanitize_display_fields( array_merge( $current, $args ) );
      $url = $current['url'];

      if ( 'custom' === $item->type && isset( $args['url'] ) ) {
        $url = $this->sanitize_url( $args['url'] );

        if ( '' === $url ) {
          return new WP_Error( 'pwss_invalid_url', __( 'Enter a URL.', 'presswell-site-structure' ), [ 'status' => 422 ] );
        }
      }

      $hidden = array_key_exists( 'hidden', $args ) ? ! empty( $args['hidden'] ) : '1' === (string) get_post_meta( $item->ID, PWSS::META_NAV_HIDDEN, true );

      // wp_update_nav_menu_item() resets any field it isn't given, so pass them all.
      $result = $this->plugin->with_menu_write( function() use ( $menu_id, $item, $fields, $url, $hidden ) {
        return wp_update_nav_menu_item( $menu_id, $item->ID, [
          'menu-item-db-id' => $item->ID,
          'menu-item-type' => $item->type,
          'menu-item-object' => $item->object,
          'menu-item-object-id' => $item->object_id,
          'menu-item-url' => 'custom' === $item->type ? $url : '',
          'menu-item-title' => $fields['title'],
          'menu-item-attr-title' => $fields['attr_title'],
          'menu-item-description' => $item->description,
          'menu-item-classes' => $fields['classes'],
          'menu-item-xfn' => $item->xfn,
          'menu-item-target' => $fields['target'],
          'menu-item-parent-id' => $item->menu_item_parent,
          'menu-item-position' => $item->menu_order,
          'menu-item-status' => $hidden ? 'draft' : 'publish',
        ] );
      } );

      if ( is_wp_error( $result ) ) {
        return new WP_Error( 'pwss_save_failed', $result->get_error_message(), [ 'status' => 500 ] );
      }

      if ( $hidden ) {
        update_post_meta( $item->ID, PWSS::META_NAV_HIDDEN, '1' );
      } else {
        delete_post_meta( $item->ID, PWSS::META_NAV_HIDDEN );
      }

      wp_cache_set_posts_last_changed();

      /** This action is documented in includes/services/class-link-service.php */
      do_action( PWSS::HOOK_LINK_SAVED, (int) $item->ID, false );

      return (int) $item->ID;
    }

    /**
     * Delete a link. Links under it move up to its parent.
     *
     * @param int   $menu_id Managed menu term ID.
     * @param int   $item_id Menu item ID.
     * @param array $nodes   Current tree nodes, keyed by ID.
     *
     * @return int[]|WP_Error IDs of links that moved up.
     */
    public function delete( $menu_id, $item_id, array $nodes ) {
      $item = $this->get_link_item( $menu_id, $item_id );

      if ( is_wp_error( $item ) ) {
        return $item;
      }

      $parent = (int) get_post_meta( $item->ID, PWSS::META_ITEM_PARENT, true );
      $moved = [];

      foreach ( $nodes as $node ) {
        if ( $node['parent'] === (int) $item->ID && ( $node['flags'] & PWSS::TREE_FLAG_LINK ) ) {
          update_post_meta( $node['id'], PWSS::META_ITEM_PARENT, $parent );
          $moved[] = $node['id'];
        }
      }

      $this->plugin->with_menu_write( function() use ( $item ) {
        wp_delete_post( $item->ID, true );
      } );

      wp_cache_set_posts_last_changed();

      /**
       * Fires after a link is deleted from the tree.
       *
       * @param int $item_id Deleted menu item ID.
       */
      do_action( PWSS::HOOK_LINK_DELETED, (int) $item->ID );

      return $moved;
    }

    /**
     * Search content a link can point to.
     *
     * @param string $query Search text.
     *
     * @return array[] `{ type, object, object_id, title, label }` rows.
     */
    public function search( $query ) {
      $query = trim( sanitize_text_field( (string) $query ) );
      $results = [];

      foreach ( get_post_types( [ 'show_in_nav_menus' => true ], 'objects' ) as $post_type => $object ) {
        if ( ! empty( $object->has_archive ) && ( '' === $query || false !== stripos( $object->labels->archives, $query ) ) ) {
          $results[] = [
            'type' => 'post_type_archive',
            'object' => $post_type,
            'object_id' => 0,
            'title' => $object->labels->archives,
            'label' => __( 'Archive', 'presswell-site-structure' ),
          ];
        }

        if ( '' === $query ) {
          continue;
        }

        $posts = get_posts( [
          'post_type' => $post_type,
          'post_status' => 'publish',
          's' => $query,
          'posts_per_page' => 10,
          'no_found_rows' => true,
          'update_post_meta_cache' => false,
          'update_post_term_cache' => false,
        ] );

        foreach ( $posts as $post ) {
          $results[] = [
            'type' => 'post_type',
            'object' => $post_type,
            'object_id' => (int) $post->ID,
            // Plain text for the picker, which sets text rather than HTML.
            'title' => html_entity_decode( get_the_title( $post ), ENT_QUOTES, get_bloginfo( 'charset' ) ),
            'label' => $object->labels->singular_name,
          ];
        }
      }

      if ( '' !== $query ) {
        foreach ( get_taxonomies( [ 'show_in_nav_menus' => true ], 'objects' ) as $taxonomy => $object ) {
          $terms = get_terms( [
            'taxonomy' => $taxonomy,
            'search' => $query,
            'number' => 10,
            'hide_empty' => false,
          ] );

          foreach ( is_array( $terms ) ? $terms : [] as $term ) {
            $results[] = [
              'type' => 'taxonomy',
              'object' => $taxonomy,
              'object_id' => (int) $term->term_id,
              'title' => html_entity_decode( $term->name, ENT_QUOTES, get_bloginfo( 'charset' ) ),
              'label' => $object->labels->singular_name,
            ];
          }
        }
      }

      return array_slice( $results, 0, 50 );
    }

    /**
     * Load a link item of the managed menu.
     *
     * @param int $menu_id Menu term ID.
     * @param int $item_id Menu item ID.
     *
     * @return WP_Post|WP_Error Set-up menu item.
     */
    public function get_link_item( $menu_id, $item_id ) {
      $post = get_post( (int) $item_id );

      if (
        ! $post instanceof WP_Post ||
        'nav_menu_item' !== $post->post_type ||
        PWSS::ITEM_ROLE_LINK !== get_post_meta( $post->ID, PWSS::META_ITEM_ROLE, true ) ||
        ! is_object_in_term( $post->ID, 'nav_menu', (int) $menu_id )
      ) {
        return new WP_Error( 'pwss_invalid_item', __( 'That link no longer exists.', 'presswell-site-structure' ), [ 'status' => 422 ] );
      }

      return wp_setup_nav_menu_item( $post );
    }

    /**
     * Validate what a new link points to.
     *
     * @param array $args Raw link arguments.
     *
     * @return array|WP_Error `{ type, object, object_id, url }`.
     */
    protected function resolve_target( array $args ) {
      $type = isset( $args['type'] ) && is_string( $args['type'] ) ? $args['type'] : 'custom';
      $object = isset( $args['object'] ) && is_string( $args['object'] ) ? sanitize_key( $args['object'] ) : '';
      $object_id = isset( $args['object_id'] ) && is_scalar( $args['object_id'] ) ? absint( $args['object_id'] ) : 0;
      $invalid = new WP_Error( 'pwss_invalid_link', __( 'That link target is not available.', 'presswell-site-structure' ), [ 'status' => 422 ] );

      if ( 'custom' === $type ) {
        $url = $this->sanitize_url( isset( $args['url'] ) ? $args['url'] : '' );

        if ( '' === $url ) {
          return new WP_Error( 'pwss_invalid_url', __( 'Enter a URL.', 'presswell-site-structure' ), [ 'status' => 422 ] );
        }

        return [ 'type' => 'custom', 'object' => 'custom', 'object_id' => 0, 'url' => $url ];
      }

      if ( 'post_type' === $type ) {
        $post_type = get_post_type_object( $object );
        $post = get_post( $object_id );

        if ( ! $post_type || empty( $post_type->show_in_nav_menus ) || ! $post || $post->post_type !== $object ) {
          return $invalid;
        }

        return [ 'type' => 'post_type', 'object' => $object, 'object_id' => $object_id, 'url' => '' ];
      }

      if ( 'taxonomy' === $type ) {
        $taxonomy = get_taxonomy( $object );
        $term = $taxonomy ? get_term( $object_id, $object ) : null;

        if ( ! $taxonomy || empty( $taxonomy->show_in_nav_menus ) || ! $term || is_wp_error( $term ) ) {
          return $invalid;
        }

        return [ 'type' => 'taxonomy', 'object' => $object, 'object_id' => $object_id, 'url' => '' ];
      }

      if ( 'post_type_archive' === $type ) {
        $post_type = get_post_type_object( $object );

        if ( ! $post_type || empty( $post_type->has_archive ) ) {
          return $invalid;
        }

        return [ 'type' => 'post_type_archive', 'object' => $object, 'object_id' => 0, 'url' => '' ];
      }

      return $invalid;
    }

    /**
     * Sanitize a link URL; `#` and relative URLs are allowed, as in core's menu editor.
     *
     * @param mixed $url Raw URL.
     *
     * @return string
     */
    protected function sanitize_url( $url ) {
      if ( ! is_scalar( $url ) ) {
        return '';
      }

      $url = trim( (string) $url );

      if ( '#' === $url || 0 === strpos( $url, '#' ) ) {
        return sanitize_text_field( $url );
      }

      return esc_url_raw( $url );
    }

    /**
     * Sanitize the display fields shared by every link type.
     *
     * @param array $args Raw fields.
     *
     * @return array{title: string, attr_title: string, classes: string, target: string}
     */
    protected function sanitize_display_fields( array $args ) {
      $classes = isset( $args['classes'] ) && is_scalar( $args['classes'] ) ? (string) $args['classes'] : '';

      return [
        'title' => isset( $args['title'] ) && is_scalar( $args['title'] ) ? sanitize_text_field( (string) $args['title'] ) : '',
        'attr_title' => isset( $args['attr_title'] ) && is_scalar( $args['attr_title'] ) ? sanitize_text_field( (string) $args['attr_title'] ) : '',
        'classes' => implode( ' ', array_filter( array_map( 'sanitize_html_class', preg_split( '/\s+/', $classes ) ) ) ),
        'target' => ! empty( $args['target'] ) && '_blank' === $args['target'] ? '_blank' : '',
      ];
    }
  }
}
