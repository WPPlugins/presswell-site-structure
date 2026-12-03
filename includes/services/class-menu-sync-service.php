<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Menu_Sync_Service' ) ) {
  /**
   * One-way sync from the tree to the managed menu.
   *
   * Builds the menu the tree implies, compares it with the stored items, and writes only
   * what changed. Items are updated in place so their IDs (and other plugins' item meta)
   * survive. Hidden items stay in the menu as drafts. Links are never deleted here.
   */
  class PWSS_Menu_Sync_Service {

    /**
     * Item record fields stored as item meta, and their meta keys.
     */
    const META_KEYS = [
      'role' => PWSS::META_ITEM_ROLE,
      'source' => PWSS::META_ITEM_SOURCE,
      'link_parent' => PWSS::META_ITEM_PARENT,
      'link_order' => PWSS::META_ITEM_ORDER,
      'hidden' => PWSS::META_NAV_HIDDEN,
      'xfn' => '_menu_item_xfn',
    ];

    /**
     * Plugin instance.
     *
     * @var Presswell_Site_Structure
     */
    protected $plugin;

    /**
     * Tree query service.
     *
     * @var PWSS_Tree_Query_Service
     */
    protected $tree_query;

    /**
     * Nav meta of every page for the current sync: page ID => meta key => value.
     *
     * @var array<int, array<string, string>>
     */
    protected $nav_meta = [];

    /**
     * Create the service.
     *
     * @param Presswell_Site_Structure $plugin     Plugin instance.
     * @param PWSS_Tree_Query_Service  $tree_query Tree query service.
     */
    public function __construct( $plugin, $tree_query ) {
      $this->plugin = $plugin;
      $this->tree_query = $tree_query;
    }

    /**
     * Sync the managed menu with the tree.
     *
     * @param array $settings Menu settings.
     *
     * @return array|WP_Error Counts: created, updated, moved, deleted, adopted.
     */
    public function sync( array $settings ) {
      $menu_id = (int) $settings['menu_id'];
      $post_type = (string) $settings['source_post_type'];

      if ( $menu_id < 1 || ! wp_get_nav_menu_object( $menu_id ) ) {
        return new WP_Error( 'pwss_no_menu', __( 'The managed menu no longer exists.', 'presswell-site-structure' ) );
      }

      if ( ! add_option( PWSS::OPTION_MENU_SYNC_LOCK, time(), '', false ) ) {
        $locked_at = (int) get_option( PWSS::OPTION_MENU_SYNC_LOCK );

        if ( $locked_at + PWSS::MENU_SYNC_LOCK_TTL > time() ) {
          return new WP_Error( 'pwss_sync_running', __( 'A menu sync is already running.', 'presswell-site-structure' ) );
        }

        update_option( PWSS::OPTION_MENU_SYNC_LOCK, time(), false );
      }

      try {
        $stats = $this->plugin->with_menu_write( function() use ( $menu_id, $post_type, $settings ) {
          return $this->apply( $this->plan( $this->read_state( $menu_id, $post_type ), $settings ) );
        } );
      } finally {
        delete_option( PWSS::OPTION_MENU_SYNC_LOCK );
      }

      if ( $stats['created'] + $stats['updated'] + $stats['moved'] + $stats['deleted'] + $stats['adopted'] > 0 ) {
        wp_cache_set_posts_last_changed();

        // Lets cache and CDN purge plugins see the change once.
        do_action( 'wp_update_nav_menu', $menu_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's own hook, fired on purpose.
      }

      /**
       * Fires after the managed menu is synced with the tree.
       *
       * @param int   $menu_id Menu term ID.
       * @param array $stats   Counts of created, updated, moved, deleted, and adopted items.
       */
      do_action( PWSS::HOOK_MENU_SYNCED, $menu_id, $stats );

      return $stats;
    }

    /**
     * Read what a sync works from: the menu's items, the source post type's tree nodes
     * (without links), and their nav meta. Nothing is written.
     *
     * @param int    $menu_id   Menu term ID.
     * @param string $post_type Source post type.
     *
     * @return array{menu_id: int, post_type: string, items: array<int, array>, pages: array<int, array>, nav_meta: array<int, array<string, string>>}
     */
    public function read_state( $menu_id, $post_type ) {
      $items = [];

      foreach ( PWSS_Link_Service::get_menu_items( $menu_id ) as $item ) {
        $items[ (int) $item->ID ] = $this->item_record( $item );
      }

      return [
        'menu_id' => (int) $menu_id,
        'post_type' => (string) $post_type,
        'items' => $items,
        'pages' => $this->tree_query->load_page_nodes( $post_type ),
        'nav_meta' => $this->load_nav_meta( $post_type ),
      ];
    }

    /**
     * Work out what a sync would change, without writing anything.
     *
     * Adoption runs first, on the state: items the plugin didn't create are claimed, as
     * a real sync would. Changes are listed in the order a sync makes them, so a parent
     * item is always created before its children.
     *
     * @param array $state    From read_state(), possibly changed by the caller (the import preview).
     * @param array $settings Menu settings.
     *
     * @return array{menu_id: int, adopted: int, item_meta: array, page_meta: int[], writes: array[], structure: array, state: array}
     *   `writes` holds `[ 'create', key, page ID, fields, parent, position ]`, `[ 'update', item ID, changes ]`,
     *   and `[ 'delete', item ID ]`. A new item's key is `page:{ID}`; parents are item IDs or such keys.
     */
    public function plan( array $state, array $settings ) {
      $plan = [
        'menu_id' => (int) $state['menu_id'],
        'adopted' => 0,
        'item_meta' => [],
        'page_meta' => [],
        'writes' => [],
        'structure' => [],
      ];

      $plan['adopted'] = $this->plan_adoption( $state, $plan );

      $nodes = $this->tree_query->assemble_nodes( $state['pages'], $this->link_nodes( $state['items'] ) );
      $children = $this->tree_query->get_children_map( $nodes );
      $items = $state['items'];
      $page_items = [];

      foreach ( $items as $item ) {
        if ( PWSS::ITEM_ROLE_PAGE === $item['role'] && $item['source'] > 0 && ! isset( $page_items[ $item['source'] ] ) ) {
          $page_items[ $item['source'] ] = $item;
        }
      }

      $this->nav_meta = $state['nav_meta'];

      $desired = [];
      $this->walk( $children, $nodes, 0, true, $settings, $desired );

      $item_keys = [];
      $position = 0;

      foreach ( $desired as $node_id => $want ) {
        $position++;
        $is_link = (bool) ( $nodes[ $node_id ]['flags'] & PWSS::TREE_FLAG_LINK );
        $parent_item = $want['parent'] !== 0 && isset( $item_keys[ $want['parent'] ] ) ? $item_keys[ $want['parent'] ] : 0;

        if ( $is_link ) {
          if ( ! isset( $items[ $node_id ] ) ) {
            continue;
          }

          $item = $items[ $node_id ];
          $item_keys[ $node_id ] = $item['id'];

          if ( $item['status'] !== $want['status'] ) {
            $plan['writes'][] = [ 'update', $item['id'], [ 'status' => $want['status'], 'parent' => $parent_item, 'position' => $position ] ];
          } elseif ( $item['parent'] !== $parent_item || $item['position'] !== $position ) {
            $plan['structure'][ $item['id'] ] = [ $parent_item, $position ];
          }

          continue;
        }

        $fields = $this->page_fields( $node_id, $want['status'] );
        $item = isset( $page_items[ $node_id ] ) ? $page_items[ $node_id ] : null;

        if ( ! $item ) {
          // Hidden and unpublished pages only keep items they already had (as drafts, so
          // the item ID survives). Never creating them keeps the menu sized to what shows,
          // not to the whole tree.
          if ( 'publish' !== $want['status'] ) {
            continue;
          }

          $item_keys[ $node_id ] = 'page:' . $node_id;
          $plan['writes'][] = [ 'create', 'page:' . $node_id, $node_id, $fields, $parent_item, $position ];

          continue;
        }

        $item_keys[ $node_id ] = $item['id'];
        unset( $page_items[ $node_id ] );

        if ( $this->content_differs( $item, $fields ) ) {
          $plan['writes'][] = [ 'update', $item['id'], array_merge( $fields, [ 'parent' => $parent_item, 'position' => $position ] ) ];
        } elseif ( $item['parent'] !== $parent_item || $item['position'] !== $position ) {
          $plan['structure'][ $item['id'] ] = [ $parent_item, $position ];
        }
      }

      // Page items left over belong to pages that are trashed or gone.
      foreach ( $page_items as $source => $item ) {
        $status = get_post_status( $source );

        if ( false === $status ) {
          $plan['writes'][] = [ 'delete', $item['id'] ];
        } elseif ( 'draft' !== $item['status'] ) {
          $plan['writes'][] = [ 'update', $item['id'], [ 'status' => 'draft' ] ];
        }
      }

      $plan['state'] = $state;

      return $plan;
    }

    /**
     * Write a plan.
     *
     * @param array $plan From plan().
     *
     * @return array Counts: created, updated, moved, deleted, adopted.
     */
    protected function apply( array $plan ) {
      $menu_id = $plan['menu_id'];
      $stats = [ 'created' => 0, 'updated' => 0, 'moved' => 0, 'deleted' => 0, 'adopted' => $plan['adopted'] ];
      $keys = self::META_KEYS;

      foreach ( $plan['item_meta'] as $item_id => $meta ) {
        foreach ( $meta as $field => $value ) {
          update_post_meta( $item_id, $keys[ $field ], is_bool( $value ) ? ( $value ? '1' : '' ) : $value );
        }
      }

      foreach ( $plan['page_meta'] as $page_id ) {
        update_post_meta( $page_id, PWSS::META_NAV_HIDDEN, '1' );
      }

      if ( $plan['page_meta'] ) {
        wp_cache_set_posts_last_changed();
      }

      $ids = [];
      $resolve = static function( $parent ) use ( &$ids ) {
        if ( is_int( $parent ) ) {
          return $parent;
        }

        // A parent whose creation failed: the item goes to the top level.
        return isset( $ids[ $parent ] ) ? $ids[ $parent ] : 0;
      };

      foreach ( $plan['writes'] as $write ) {
        if ( 'create' === $write[0] ) {
          $new_id = $this->create_page_item( $menu_id, $write[2], $write[3], $resolve( $write[4] ), $write[5] );

          if ( $new_id ) {
            $ids[ $write[1] ] = $new_id;
            $stats['created']++;
          }
        } elseif ( 'update' === $write[0] ) {
          $changes = $write[2];

          if ( array_key_exists( 'parent', $changes ) ) {
            $changes['parent'] = $resolve( $changes['parent'] );
          }

          $this->update_item( $menu_id, $plan['state']['items'][ $write[1] ], $changes );
          $stats['updated']++;
        } else {
          wp_delete_post( $write[1], true );
          $stats['deleted']++;
        }
      }

      $structure = [];
      foreach ( $plan['structure'] as $item_id => $change ) {
        $structure[ $item_id ] = [ $resolve( $change[0] ), $change[1] ];
      }

      $stats['moved'] = $this->write_structure( $structure );

      return $stats;
    }

    /**
     * The menu a plan leaves behind: every item, drafts included, with the plan's
     * changes made. New items are keyed `page:{ID}`.
     *
     * @param array $plan From plan().
     *
     * @return array<int|string, array> Item records, in menu order.
     */
    public function simulate( array $plan ) {
      $items = $plan['state']['items'];

      foreach ( $plan['writes'] as $write ) {
        if ( 'create' === $write[0] ) {
          $items[ $write[1] ] = array_merge( $this->fields_record( $write[3] ), [
            'id' => $write[1],
            'parent' => $write[4],
            'position' => $write[5],
            'role' => PWSS::ITEM_ROLE_PAGE,
            'source' => (int) $write[2],
          ] );
        } elseif ( 'update' === $write[0] ) {
          $changes = $write[2];
          $item = array_merge( $items[ $write[1] ], array_intersect_key( $changes, $this->fields_record( [] ) ) );

          if ( array_key_exists( 'parent', $changes ) ) {
            $item['parent'] = $changes['parent'];
            $item['position'] = $changes['position'];
          }

          if ( isset( $changes['title'] ) || isset( $changes['url'] ) || isset( $changes['object_id'] ) ) {
            $item['label'] = '';
          }

          $items[ $write[1] ] = $item;
        } else {
          unset( $items[ $write[1] ] );
        }
      }

      foreach ( $plan['structure'] as $item_id => $change ) {
        $items[ $item_id ]['parent'] = $change[0];
        $items[ $item_id ]['position'] = $change[1];
      }

      uasort( $items, static function( $a, $b ) {
        return $a['position'] <=> $b['position'];
      } );

      return $items;
    }

    /**
     * Item fields, with defaults, in the shape of an item record.
     *
     * @param array $fields Item fields.
     *
     * @return array
     */
    protected function fields_record( array $fields ) {
      return array_merge( [
        'type' => 'custom',
        'object' => 'custom',
        'object_id' => 0,
        'url' => '',
        'title' => '',
        'label' => '',
        'attr_title' => '',
        'classes' => '',
        'target' => '',
        'status' => 'publish',
      ], array_intersect_key( $fields, array_flip( [ 'type', 'object', 'object_id', 'url', 'title', 'attr_title', 'classes', 'target', 'status' ] ) ) );
    }

    /**
     * A set-up menu item as a plain record, with the plugin's item meta.
     *
     * @param WP_Post $item Set-up menu item.
     *
     * @return array
     */
    public function item_record( $item ) {
      $id = (int) $item->ID;

      return [
        'id' => $id,
        'type' => (string) $item->type,
        'object' => (string) $item->object,
        'object_id' => (int) $item->object_id,
        'url' => (string) $item->url,
        'title' => (string) $item->post_title,
        'label' => (string) $item->title,
        'attr_title' => (string) $item->attr_title,
        'classes' => implode( ' ', array_filter( (array) $item->classes ) ),
        'target' => (string) $item->target,
        'status' => (string) $item->post_status,
        'parent' => (int) $item->menu_item_parent,
        'position' => (int) $item->menu_order,
        'description' => (string) $item->description,
        'xfn' => (string) $item->xfn,
        'role' => (string) get_post_meta( $id, PWSS::META_ITEM_ROLE, true ),
        'source' => (int) get_post_meta( $id, PWSS::META_ITEM_SOURCE, true ),
        'link_parent' => (int) get_post_meta( $id, PWSS::META_ITEM_PARENT, true ),
        'link_order' => (int) get_post_meta( $id, PWSS::META_ITEM_ORDER, true ),
        'hidden' => '1' === (string) get_post_meta( $id, PWSS::META_NAV_HIDDEN, true ),
      ];
    }

    /**
     * Tree nodes for the link items among item records, as the link service builds them.
     *
     * @param array $items Item records keyed by ID.
     *
     * @return array<int, array>
     */
    protected function link_nodes( array $items ) {
      $nodes = [];

      foreach ( $items as $id => $item ) {
        if ( PWSS::ITEM_ROLE_LINK !== $item['role'] ) {
          continue;
        }

        $nodes[ $id ] = [
          'id' => $id,
          'parent' => $item['link_parent'],
          'raw_parent' => $item['link_parent'],
          'order' => $item['link_order'],
          'title' => wp_strip_all_tags( '' === trim( $item['label'] ) ? $item['url'] : $item['label'] ),
          'status' => PWSS::LINK_STATUS,
          'author' => 0,
          'flags' => PWSS::TREE_FLAG_LINK | ( $item['hidden'] ? PWSS::TREE_FLAG_NAV_HIDDEN : 0 ),
        ];
      }

      return $nodes;
    }

    /**
     * Take over items the plugin didn't create: page items become managed page items
     * (duplicates become links to the page), and anything else becomes a link.
     *
     * Changes the state and records the meta to write in the plan.
     *
     * @param array $state State, changed in place.
     * @param array $plan  Plan, for `item_meta` and `page_meta`.
     *
     * @return int Number of items adopted.
     */
    protected function plan_adoption( array &$state, array &$plan ) {
      $post_type = $state['post_type'];
      $adopted = 0;
      $claimed = [];

      foreach ( $state['items'] as $item ) {
        if ( PWSS::ITEM_ROLE_PAGE === $item['role'] ) {
          $claimed[ $item['source'] ] = true;
        }
      }

      $unmanaged = array_keys( array_filter( $state['items'], static function( $item ) {
        return '' === $item['role'];
      } ) );

      if ( empty( $unmanaged ) ) {
        return 0;
      }

      // Pages that already exist in the menu keep showing; pages that don't are hidden,
      // so taking over an existing menu doesn't add every page to it.
      $first_adoption = empty( $claimed );

      foreach ( $unmanaged as $id ) {
        $item = $state['items'][ $id ];
        $is_page = 'post_type' === $item['type'] && $post_type === $item['object'] && ! isset( $claimed[ $item['object_id'] ] );

        if ( $is_page ) {
          $this->set_item_meta( $state, $plan, $id, [ 'role' => PWSS::ITEM_ROLE_PAGE, 'source' => $item['object_id'] ] );
          $claimed[ $item['object_id'] ] = true;

          if ( 'draft' === $item['status'] ) {
            $this->hide_page( $state, $plan, $item['object_id'] );
          }
        } else {
          $meta = [
            'role' => PWSS::ITEM_ROLE_LINK,
            'link_parent' => $this->adopted_parent( $item, $state['items'] ),
            'link_order' => $item['position'],
          ];

          if ( 'draft' === $item['status'] ) {
            $meta['hidden'] = true;
          }

          $this->set_item_meta( $state, $plan, $id, $meta );
        }

        $adopted++;
      }

      if ( $first_adoption ) {
        foreach ( array_keys( $state['pages'] ) as $page_id ) {
          if ( ! isset( $claimed[ $page_id ] ) ) {
            $this->hide_page( $state, $plan, $page_id );
          }
        }
      }

      return $adopted;
    }

    /**
     * Set an item's meta in the state and record it in the plan.
     *
     * @param array $state   State.
     * @param array $plan    Plan.
     * @param int   $item_id Item ID.
     * @param array $meta    Record field => value (see META_KEYS).
     */
    protected function set_item_meta( array &$state, array &$plan, $item_id, array $meta ) {
      $state['items'][ $item_id ] = array_merge( $state['items'][ $item_id ], $meta );
      $plan['item_meta'][ $item_id ] = array_merge( isset( $plan['item_meta'][ $item_id ] ) ? $plan['item_meta'][ $item_id ] : [], $meta );
    }

    /**
     * Hide a page in the menu, in the state and in the plan.
     *
     * @param array $state   State.
     * @param array $plan    Plan.
     * @param int   $page_id Page ID.
     */
    protected function hide_page( array &$state, array &$plan, $page_id ) {
      if ( isset( $state['pages'][ $page_id ] ) ) {
        $state['pages'][ $page_id ]['flags'] |= PWSS::TREE_FLAG_NAV_HIDDEN;
      }

      $plan['page_meta'][] = (int) $page_id;
    }

    /**
     * Tree parent for an adopted link: the page or link whose item it sits under.
     *
     * @param array $item  Item record.
     * @param array $items Item records keyed by ID.
     *
     * @return int Page ID, link item ID, or 0.
     */
    protected function adopted_parent( array $item, array $items ) {
      $parent_item = $item['parent'];

      if ( $parent_item < 1 || ! isset( $items[ $parent_item ] ) ) {
        return 0;
      }

      $parent = $items[ $parent_item ];

      if ( PWSS::ITEM_ROLE_PAGE === $parent['role'] ) {
        return $parent['source'];
      }

      if ( 'post_type' === $parent['type'] && '' === $parent['role'] ) {
        return $parent['object_id'];
      }

      return $parent['id'];
    }

    /**
     * Walk the tree in order, recording each node's desired parent and status.
     *
     * @param array $children Children map.
     * @param array $nodes    Nodes keyed by ID.
     * @param int   $parent   Parent node.
     * @param bool  $active   Whether every ancestor is shown.
     * @param array $settings Menu settings.
     * @param array $desired  Output: node ID => `{ parent, status }`, in menu order.
     */
    protected function walk( array $children, array $nodes, $parent, $active, array $settings, array &$desired ) {
      foreach ( isset( $children[ $parent ] ) ? $children[ $parent ] : [] as $id ) {
        $node = $nodes[ $id ];
        $shown = $active && $this->is_shown( $node, $settings );

        $desired[ $id ] = [
          'parent' => $parent,
          'status' => $shown ? 'publish' : 'draft',
        ];

        $this->walk( $children, $nodes, $id, $shown, $settings, $desired );
      }
    }

    /**
     * Whether a node shows in the menu, ignoring its ancestors.
     *
     * @param array $node     Tree node.
     * @param array $settings Menu settings.
     *
     * @return bool
     */
    protected function is_shown( array $node, array $settings ) {
      if ( $node['flags'] & ( PWSS::TREE_FLAG_NAV_HIDDEN | PWSS::TREE_FLAG_ORPHAN ) ) {
        return false;
      }

      if ( $node['flags'] & PWSS::TREE_FLAG_LINK ) {
        return true;
      }

      return 'publish' === $node['status'] || ( 'private' === $node['status'] && ! empty( $settings['include_private'] ) );
    }

    /**
     * Item fields for a page, from its nav meta.
     *
     * @param int    $page_id Page ID.
     * @param string $status  Desired item status.
     *
     * @return array
     */
    protected function page_fields( $page_id, $status ) {
      $meta = isset( $this->nav_meta[ $page_id ] ) ? $this->nav_meta[ $page_id ] : [];
      $get = static function( $key ) use ( $meta ) {
        return isset( $meta[ $key ] ) ? (string) $meta[ $key ] : '';
      };
      $url = $get( PWSS::META_NAV_URL );
      $label = $get( PWSS::META_NAV_LABEL );

      // WordPress stores an item title that matches the page's own title as empty, so a
      // label equal to the title would differ on every sync.
      if ( '' === $url && $label === (string) get_post_field( 'post_title', $page_id ) ) {
        $label = '';
      }

      $fields = [
        'type' => '' !== $url ? 'custom' : 'post_type',
        'object' => '' !== $url ? 'custom' : get_post_type( $page_id ),
        'object_id' => '' !== $url ? 0 : (int) $page_id,
        'url' => $url,
        // A custom URL item has no object to take its title from.
        'title' => '' === $label && '' !== $url ? get_the_title( $page_id ) : $label,
        'attr_title' => $get( PWSS::META_NAV_ATTR_TITLE ),
        'classes' => $get( PWSS::META_NAV_CLASSES ),
        'target' => '_blank' === $get( PWSS::META_NAV_TARGET ) ? '_blank' : '',
        'status' => $status,
      ];

      /**
       * Filter the fields of a page's menu item before they are compared and written.
       *
       * @param array $fields  Item fields.
       * @param int   $page_id Page ID.
       */
      $filtered = apply_filters( PWSS::FILTER_MENU_ITEM_ARGS, $fields, $page_id );

      return is_array( $filtered ) ? array_merge( $fields, array_intersect_key( $filtered, $fields ) ) : $fields;
    }

    /**
     * Load only the plugin's nav meta for a post type's pages, in one query.
     *
     * Priming the full meta cache would also load page builder data for every page.
     *
     * @param string $post_type Source post type.
     *
     * @return array<int, array<string, string>>
     */
    protected function load_nav_meta( $post_type ) {
      global $wpdb;

      $keys = [ PWSS::META_NAV_URL, PWSS::META_NAV_LABEL, PWSS::META_NAV_ATTR_TITLE, PWSS::META_NAV_CLASSES, PWSS::META_NAV_TARGET ];

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One read of five known keys per sync.
      $rows = $wpdb->get_results(
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Six values, passed as one array.
        $wpdb->prepare(
          "SELECT pm.post_id, pm.meta_key, pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type = %s AND pm.meta_key IN ( %s, %s, %s, %s, %s )",
          array_merge( [ $post_type ], $keys )
        ),
        ARRAY_A
      );

      $meta = [];
      foreach ( (array) $rows as $row ) {
        $meta[ (int) $row['post_id'] ][ $row['meta_key'] ] = (string) $row['meta_value'];
      }

      return $meta;
    }

    /**
     * Whether an item's content differs from what the page wants.
     *
     * @param array $item   Item record.
     * @param array $fields Desired fields.
     *
     * @return bool
     */
    protected function content_differs( array $item, array $fields ) {
      $current = [
        'type' => $item['type'],
        'object' => $item['object'],
        'object_id' => 'custom' === $item['type'] ? 0 : $item['object_id'],
        'url' => 'custom' === $item['type'] ? $item['url'] : '',
        'title' => $item['title'],
        'attr_title' => $item['attr_title'],
        'classes' => $item['classes'],
        'target' => $item['target'],
        'status' => $item['status'],
      ];

      foreach ( $current as $key => $value ) {
        if ( (string) $value !== (string) $fields[ $key ] ) {
          return true;
        }
      }

      return false;
    }

    /**
     * Create a page's menu item.
     *
     * @param int   $menu_id     Menu term ID.
     * @param int   $page_id     Page ID.
     * @param array $fields      Item fields.
     * @param int   $parent_item Parent menu item ID.
     * @param int   $position    Menu position.
     *
     * @return int New item ID, or 0.
     */
    protected function create_page_item( $menu_id, $page_id, array $fields, $parent_item, $position ) {
      $item_id = wp_update_nav_menu_item( $menu_id, 0, $this->item_args( $fields, $parent_item, $position ) );

      if ( is_wp_error( $item_id ) || ! $item_id ) {
        return 0;
      }

      update_post_meta( $item_id, PWSS::META_ITEM_ROLE, PWSS::ITEM_ROLE_PAGE );
      update_post_meta( $item_id, PWSS::META_ITEM_SOURCE, (int) $page_id );

      return (int) $item_id;
    }

    /**
     * Update an item, keeping every field that isn't being changed.
     *
     * @param int   $menu_id Menu term ID.
     * @param array $item    Item record.
     * @param array $changes Fields to change, plus `parent` and `position`.
     */
    protected function update_item( $menu_id, array $item, array $changes ) {
      $fields = array_merge( [
        'type' => $item['type'],
        'object' => $item['object'],
        'object_id' => $item['object_id'],
        'url' => 'custom' === $item['type'] ? $item['url'] : '',
        'title' => $item['title'],
        'attr_title' => $item['attr_title'],
        'classes' => $item['classes'],
        'target' => $item['target'],
        'status' => $item['status'],
      ], $changes );

      $parent = array_key_exists( 'parent', $changes ) ? (int) $changes['parent'] : $item['parent'];
      $position = array_key_exists( 'position', $changes ) ? (int) $changes['position'] : $item['position'];
      $args = $this->item_args( $fields, $parent, $position );
      $args['menu-item-db-id'] = $item['id'];
      $args['menu-item-description'] = $item['description'];
      $args['menu-item-xfn'] = $item['xfn'];

      wp_update_nav_menu_item( $menu_id, $item['id'], $args );
    }

    /**
     * Arguments for wp_update_nav_menu_item().
     *
     * @param array $fields   Item fields.
     * @param int   $parent   Parent item ID.
     * @param int   $position Menu position.
     *
     * @return array
     */
    protected function item_args( array $fields, $parent, $position ) {
      return [
        'menu-item-type' => $fields['type'],
        'menu-item-object' => $fields['object'],
        'menu-item-object-id' => (int) $fields['object_id'],
        'menu-item-url' => $fields['url'],
        'menu-item-title' => $fields['title'],
        'menu-item-attr-title' => $fields['attr_title'],
        'menu-item-classes' => $fields['classes'],
        'menu-item-target' => $fields['target'],
        'menu-item-status' => $fields['status'],
        'menu-item-parent-id' => (int) $parent,
        'menu-item-position' => (int) $position,
      ];
    }

    /**
     * Write position and parent changes directly. A move shifts every later item's
     * position, so this avoids a full item save for each of them.
     *
     * @param array<int, array{0: int, 1: int}> $structure Item ID => [ parent item, position ].
     *
     * @return int Number of items written.
     */
    protected function write_structure( array $structure ) {
      global $wpdb;

      if ( empty( $structure ) ) {
        return 0;
      }

      $orders = [];
      foreach ( $structure as $item_id => $change ) {
        $orders[ (int) $item_id ] = (int) $change[1];

        if ( (int) get_post_meta( $item_id, '_menu_item_menu_item_parent', true ) !== (int) $change[0] ) {
          update_post_meta( $item_id, '_menu_item_menu_item_parent', (string) (int) $change[0] );
        }
      }

      foreach ( array_chunk( $orders, PWSS::ORDER_BATCH_SIZE, true ) as $chunk ) {
        $cases = [];
        $values = [];

        foreach ( $chunk as $id => $order ) {
          $cases[] = 'WHEN %d THEN %d';
          $values[] = $id;
          $values[] = $order;
        }

        $values = array_merge( $values, array_keys( $chunk ) );

        // Batched position writes (caches are invalidated below). The CASE and IN lists are
        // %d placeholders built from the chunk size, so the query is prepared as a whole.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $wpdb->query(
          $wpdb->prepare(
            "UPDATE {$wpdb->posts} SET menu_order = CASE ID " . implode( ' ', $cases ) . ' END WHERE ID IN ( ' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ' )',
            $values
          )
        );
        // phpcs:enable

        foreach ( array_keys( $chunk ) as $id ) {
          wp_cache_delete( (int) $id, 'posts' );
        }
      }

      return count( $structure );
    }
  }
}
