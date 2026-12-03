<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Debug_Service' ) ) {
  /**
   * The Debug tab's status rows and integrity checks, with fixes for what's safe to fix.
   */
  class PWSS_Debug_Service {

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
     * A status row.
     *
     * @param string $label  Label.
     * @param string $value  Value.
     * @param string $status `ok`, `warning`, or ''.
     *
     * @return array
     */
    protected function row( $label, $value, $status = '' ) {
      return [ 'label' => $label, 'value' => (string) $value, 'status' => $status ];
    }

    /**
     * Rows for the status table.
     *
     * @return array[]
     */
    public function get_status_rows() {
      global $wpdb;

      $rows = [];
      $rows[] = $this->row( __( 'Plugin version', 'presswell-site-structure' ), PWSS::VERSION . ( PWSS::VERSION === get_option( PWSS::OPTION_VERSION ) ? '' : ' ' . __( '(upgrade pending)', 'presswell-site-structure' ) ) );
      $rows[] = $this->row( __( 'WordPress / PHP', 'presswell-site-structure' ), get_bloginfo( 'version' ) . ' / ' . PHP_VERSION );
      $rows[] = $this->row( __( 'Persistent object cache', 'presswell-site-structure' ), wp_using_ext_object_cache() ? __( 'Yes', 'presswell-site-structure' ) : __( 'No', 'presswell-site-structure' ) );

      // Trees, with the size and cost of loading each.
      foreach ( $this->plugin->get_tree_post_types() as $post_type ) {
        $start = microtime( true );
        $nodes = $this->tree_query->load_nodes( $post_type, false );
        $ms = (int) round( ( microtime( true ) - $start ) * 1000 );
        $object = get_post_type_object( $post_type );
        /* translators: 1: item count, 2: milliseconds. */
        $rows[] = $this->row( sprintf( __( 'Tree: %s', 'presswell-site-structure' ), $object ? $object->labels->name : $post_type ), sprintf( __( '%1$s items, loaded in %2$s ms', 'presswell-site-structure' ), number_format_i18n( count( $nodes ) ), number_format_i18n( $ms ) ), $ms > 500 ? 'warning' : '' );
      }

      // Menu.
      $menu = $this->plugin->get_menu_settings();
      if ( empty( $menu['enabled'] ) ) {
        $rows[] = $this->row( __( 'Menu sync', 'presswell-site-structure' ), __( 'Off', 'presswell-site-structure' ) );
      } else {
        $object = wp_get_nav_menu_object( (int) $menu['menu_id'] );
        $rows[] = $this->row( __( 'Managed menu', 'presswell-site-structure' ), $object ? sprintf( '%s (#%d)', $object->name, $object->term_id ) : sprintf( /* translators: %d: menu ID. */ __( 'Missing (#%d)', 'presswell-site-structure' ), (int) $menu['menu_id'] ), $object ? 'ok' : 'warning' );
        $rows[] = $this->row( __( 'Menu lock', 'presswell-site-structure' ), $this->plugin->is_menu_locked() ? __( 'On', 'presswell-site-structure' ) : __( 'Off', 'presswell-site-structure' ) );

        $state = get_option( PWSS::OPTION_MENU_SYNC_STATE, [] );
        if ( empty( $state['time'] ) ) {
          $rows[] = $this->row( __( 'Last sync', 'presswell-site-structure' ), __( 'Never', 'presswell-site-structure' ), 'warning' );
        } else {
          $stats = isset( $state['stats'] ) && is_array( $state['stats'] ) ? $state['stats'] : [];
          $summary = [];
          foreach ( $stats as $key => $count ) {
            if ( is_int( $count ) && $count > 0 ) {
              $summary[] = $key . ' ' . $count;
            }
          }
          /* translators: 1: time ago, 2: result. */
          $rows[] = $this->row( __( 'Last sync', 'presswell-site-structure' ), sprintf( __( '%1$s ago: %2$s', 'presswell-site-structure' ), human_time_diff( (int) $state['time'] ), empty( $state['ok'] ) ? (string) $state['message'] : ( $summary ? implode( ', ', $summary ) : __( 'no changes', 'presswell-site-structure' ) ) ), empty( $state['ok'] ) ? 'warning' : 'ok' );
        }

        $dirty = (int) get_option( PWSS::OPTION_MENU_DIRTY );
        $next = wp_next_scheduled( PWSS::CRON_MENU_SYNC );
        $rows[] = $this->row( __( 'Pending sync', 'presswell-site-structure' ), $dirty ? sprintf( /* translators: %s: time ago. */ __( 'Waiting since %s ago', 'presswell-site-structure' ), human_time_diff( $dirty ) ) . ( $next ? ' ' . __( '(scheduled)', 'presswell-site-structure' ) : '' ) : __( 'None', 'presswell-site-structure' ), $dirty && $dirty < time() - 300 ? 'warning' : '' );

        if ( ! empty( $menu['block_target'] ) ) {
          $navigation = (int) $menu['navigation_id'];
          $exists = $navigation > 0 && 'wp_navigation' === get_post_type( $navigation ) && 'publish' === get_post_status( $navigation );
          $rows[] = $this->row( __( 'Navigation block menu', 'presswell-site-structure' ), $exists ? '#' . $navigation : __( 'Not created yet (made on the next sync)', 'presswell-site-structure' ), $exists ? 'ok' : 'warning' );
        }
      }

      // Root pages and URLs.
      $stored = get_option( PWSS::OPTION_ROOT_PATHS, [] );
      $paths = [];
      foreach ( is_array( $stored ) ? $stored : [] as $post_type => $path ) {
        $paths[] = $post_type . ' → /' . $path . '/';
      }
      $rows[] = $this->row( __( 'Root paths', 'presswell-site-structure' ), $paths ? implode( ', ', $paths ) : __( 'None', 'presswell-site-structure' ) );
      $rows[] = $this->row( __( 'Rewrite flush pending', 'presswell-site-structure' ), get_option( PWSS::OPTION_FLUSH_REWRITES ) ? __( 'Yes (on the next request)', 'presswell-site-structure' ) : __( 'No', 'presswell-site-structure' ) );
      $rows[] = $this->row( __( 'Permalinks', 'presswell-site-structure' ), '' !== (string) get_option( 'permalink_structure' ) ? (string) get_option( 'permalink_structure' ) : __( 'Plain', 'presswell-site-structure' ), '' === (string) get_option( 'permalink_structure' ) && ! empty( $stored ) ? 'warning' : '' );

      // Post order within terms.
      if ( $this->plugin->has_term_posts_schema() ) {
        $table = $this->plugin->get_term_posts_table_name();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Debug count of the plugin's own table.
        $count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
        /* translators: 1: schema version, 2: row count. */
        $rows[] = $this->row( __( 'Term post order table', 'presswell-site-structure' ), sprintf( __( 'Schema %1$s, %2$s positions', 'presswell-site-structure' ), PWSS::TERM_POSTS_SCHEMA_VERSION, number_format_i18n( $count ) ), 'ok' );
      }

      // Features, and featured posts per post type.
      $features = [];
      foreach ( array_keys( PWSS::FEATURES ) as $feature ) {
        $features[] = $feature . ' ' . ( $this->plugin->is_feature_enabled( $feature ) ? __( 'on', 'presswell-site-structure' ) : __( 'off', 'presswell-site-structure' ) );
      }
      $rows[] = $this->row( __( 'Features', 'presswell-site-structure' ), implode( ', ', $features ) );

      $featured = [];
      $featured_service = $this->plugin->get_featured_service();
      foreach ( $featured_service->get_post_types() as $post_type ) {
        $limit = $featured_service->get_limit( $post_type );
        $featured[] = $post_type . ' ' . count( $featured_service->get_ids( $post_type ) ) . ( $limit ? '/' . $limit : '' );
      }
      if ( $this->plugin->is_feature_enabled( 'featured' ) ) {
        $rows[] = $this->row( __( 'Featured posts', 'presswell-site-structure' ), $featured ? implode( ', ', $featured ) : __( 'No post types', 'presswell-site-structure' ), $featured ? '' : 'warning' );
      }

      // Other plugins.
      $seo = $this->get_active_seo_plugins();
      $rows[] = $this->row( __( 'SEO integrations', 'presswell-site-structure' ), $seo ? implode( ', ', $seo ) : __( 'None active', 'presswell-site-structure' ) );

      $crumbs = $this->plugin->get_breadcrumbs_service()->get_settings();
      if ( ! empty( $crumbs['schema'] ) && $seo ) {
        $rows[] = $this->row( __( 'Breadcrumb data', 'presswell-site-structure' ), __( 'Site Structure adds BreadcrumbList data and so may your SEO plugin; turn one off (Breadcrumbs tab) to avoid two.', 'presswell-site-structure' ), 'warning' );
      }

      $conflicts = $this->get_active_conflicts();
      $rows[] = $this->row( __( 'Plugins that overlap', 'presswell-site-structure' ), $conflicts ? implode( ', ', $conflicts ) : __( 'None active', 'presswell-site-structure' ), $conflicts ? 'warning' : 'ok' );

      /**
       * Filter the Debug tab's status rows.
       *
       * @param array[] $rows Rows, each with label, value, and status (ok, warning, or '').
       */
      $filtered = apply_filters( PWSS::FILTER_STATUS_ROWS, $rows );

      return is_array( $filtered ) ? $filtered : $rows;
    }

    /**
     * SEO plugins whose breadcrumbs and archive meta get root pages.
     *
     * @return string[]
     */
    protected function get_active_seo_plugins() {
      $plugins = [
        'Yoast SEO' => defined( 'WPSEO_VERSION' ),
        'The SEO Framework' => defined( 'THE_SEO_FRAMEWORK_VERSION' ),
        'Rank Math' => defined( 'RANK_MATH_VERSION' ),
        'All in One SEO' => defined( 'AIOSEO_VERSION' ),
      ];

      return array_keys( array_filter( $plugins ) );
    }

    /**
     * Active plugins that do part of this plugin's job and can conflict with it.
     *
     * @return string[]
     */
    protected function get_active_conflicts() {
      if ( ! function_exists( 'is_plugin_active' ) ) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
      }

      $plugins = [
        'wp-nested-pages/nestedpages.php' => 'Nested Pages',
        'reorder-by-term/reorder-by-term.php' => 'Reorder by Term',
        'breadcrumb-navxt/breadcrumb-navxt.php' => 'Breadcrumb NavXT',
        'intuitive-custom-post-order/intuitive-custom-post-order.php' => 'Intuitive Custom Post Order',
        'simple-custom-post-order/simple-custom-post-order.php' => 'Simple Custom Post Order',
        'post-types-order/post-types-order.php' => 'Post Types Order',
        'taxonomy-terms-order/taxonomy-terms-order.php' => 'Category Order and Taxonomy Terms Order',
        'metronet-reorder-posts/index.php' => 'Reorder Posts (Metronet)',
        'simple-page-ordering/simple-page-ordering.php' => 'Simple Page Ordering',
        'cms-tree-page-view/index.php' => 'CMS Tree Page View',
        'ns-featured-posts/ns-featured-posts.php' => 'NS Featured Posts',
      ];

      $active = [];
      foreach ( $plugins as $file => $name ) {
        if ( is_plugin_active( $file ) ) {
          $active[] = $name;
        }
      }

      return $active;
    }

    /**
     * Run every integrity check.
     *
     * @return array[] `{ key, label, count, examples, fix, help }` rows. `fix` is the fix
     *                 button's label, or '' when there is no safe automatic fix.
     */
    public function get_checks() {
      $checks = [];

      foreach ( $this->plugin->get_tree_post_types() as $post_type ) {
        $checks = array_merge( $checks, $this->tree_checks( $post_type ) );
      }

      if ( $this->plugin->get_managed_menu_id() > 0 ) {
        $checks = array_merge( $checks, $this->menu_checks() );
      }

      $checks[] = $this->root_path_check();
      $checks[] = $this->navigation_check();

      return array_values( array_filter( $checks ) );
    }

    /**
     * Orphans, parent loops, and sibling order for one tree.
     *
     * @param string $post_type Post type name.
     *
     * @return array[]
     */
    protected function tree_checks( $post_type ) {
      $nodes = $this->tree_query->load_nodes( $post_type, false );
      $object = get_post_type_object( $post_type );
      $label = $object ? $object->labels->name : $post_type;
      $orphans = [];
      $loops = [];

      foreach ( $nodes as $id => $node ) {
        if ( $node['flags'] & PWSS::TREE_FLAG_LINK ) {
          continue;
        }

        if ( $node['flags'] & PWSS::TREE_FLAG_ORPHAN ) {
          $orphans[] = $id;
        } elseif ( 0 === $node['parent'] && $node['raw_parent'] > 0 && isset( $nodes[ $node['raw_parent'] ] ) ) {
          // break_cycles() moved it to the top level: its stored parent leads back to it.
          $loops[] = $id;
        }
      }

      // Siblings that share an order value while others differ: their order falls back to
      // the title. Lists never reordered (all 0) and gaps are normal, so they aren't counted.
      $ambiguous = 0;
      $examples = [];

      foreach ( $this->tree_query->get_children_map( $nodes ) as $parent => $siblings ) {
        $orders = [];

        foreach ( $siblings as $id ) {
          $orders[] = $nodes[ $id ]['order'];
        }

        $distinct = count( array_unique( $orders ) );

        if ( $distinct > 1 && $distinct < count( $orders ) ) {
          $ambiguous++;
          $examples[] = 0 === (int) $parent ? __( 'top level', 'presswell-site-structure' ) : sprintf( /* translators: %s: parent title. */ __( 'under “%s”', 'presswell-site-structure' ), get_the_title( $parent ) );
        }
      }

      return [
        [
          'key' => 'orphans:' . $post_type,
          /* translators: %s: post type name. */
          'label' => sprintf( __( '%s whose parent is missing or in the trash', 'presswell-site-structure' ), $label ),
          'count' => count( $orphans ),
          'examples' => $this->titles( $orphans ),
          'fix' => __( 'Move them to the top level', 'presswell-site-structure' ),
          'help' => __( 'The tree already shows them at the top level. Restoring the parent from the trash also fixes them.', 'presswell-site-structure' ),
        ],
        [
          'key' => 'loops:' . $post_type,
          /* translators: %s: post type name. */
          'label' => sprintf( __( '%s in a parent loop', 'presswell-site-structure' ), $label ),
          'count' => count( $loops ),
          'examples' => $this->titles( $loops ),
          'fix' => __( 'Break the loops (move to the top level)', 'presswell-site-structure' ),
          'help' => __( 'Usually left by imports or direct database edits.', 'presswell-site-structure' ),
        ],
        [
          'key' => 'order:' . $post_type,
          /* translators: %s: post type name. */
          'label' => sprintf( __( '%s lists where some items share an order value', 'presswell-site-structure' ), $label ),
          'count' => $ambiguous,
          'examples' => array_slice( $examples, 0, 5 ),
          'fix' => __( 'Renumber', 'presswell-site-structure' ),
          'help' => __( 'Items with the same value are sorted by title, which may not be the intended order. Renumbering keeps what the tree shows now.', 'presswell-site-structure' ),
        ],
      ];
    }

    /**
     * Problems in the managed menu's items.
     *
     * @return array[]
     */
    protected function menu_checks() {
      $menu_id = $this->plugin->get_managed_menu_id();
      $items = PWSS_Link_Service::get_menu_items( $menu_id );
      $ids = array_map( 'intval', wp_list_pluck( $items, 'ID' ) );
      $missing = [];
      $duplicates = [];
      $unmanaged = [];
      $lost_links = [];
      $seen = [];

      foreach ( $items as $item ) {
        $role = (string) get_post_meta( $item->ID, PWSS::META_ITEM_ROLE, true );

        if ( PWSS::ITEM_ROLE_PAGE === $role ) {
          $source = (int) get_post_meta( $item->ID, PWSS::META_ITEM_SOURCE, true );
          $status = get_post_status( $source );

          if ( ! $source || ! $status || 'trash' === $status ) {
            $missing[] = (int) $item->ID;
          } elseif ( isset( $seen[ $source ] ) ) {
            $duplicates[] = (int) $item->ID;
          }

          $seen[ $source ] = true;
        } elseif ( PWSS::ITEM_ROLE_LINK === $role ) {
          $parent = (int) get_post_meta( $item->ID, PWSS::META_ITEM_PARENT, true );

          if ( $parent > 0 && ! in_array( $parent, $ids, true ) && ! in_array( get_post_status( $parent ), [ 'publish', 'draft', 'pending', 'private', 'future' ], true ) ) {
            $lost_links[] = (int) $item->ID;
          }
        } else {
          $unmanaged[] = (int) $item->ID;
        }
      }

      $titles = static function( array $item_ids ) {
        return array_slice( array_map( static function( $id ) {
          $item = wp_setup_nav_menu_item( get_post( $id ) );

          return '#' . $id . ( isset( $item->title ) && '' !== $item->title ? ' ' . $item->title : '' );
        }, $item_ids ), 0, 5 );
      };

      return [
        [
          'key' => 'menu-missing',
          'label' => __( 'Menu items for pages that no longer exist', 'presswell-site-structure' ),
          'count' => count( $missing ),
          'examples' => $titles( $missing ),
          'fix' => __( 'Sync the menu', 'presswell-site-structure' ),
          'help' => __( 'A sync removes them.', 'presswell-site-structure' ),
        ],
        [
          'key' => 'menu-duplicates',
          'label' => __( 'Extra menu items for the same page', 'presswell-site-structure' ),
          'count' => count( $duplicates ),
          'examples' => $titles( $duplicates ),
          'fix' => __( 'Delete the extra items', 'presswell-site-structure' ),
          'help' => __( 'The first item for each page is kept.', 'presswell-site-structure' ),
        ],
        [
          'key' => 'menu-unmanaged',
          'label' => __( 'Menu items added outside the tree', 'presswell-site-structure' ),
          'count' => count( $unmanaged ),
          'examples' => $titles( $unmanaged ),
          'fix' => __( 'Sync the menu', 'presswell-site-structure' ),
          'help' => __( 'A sync adopts them as pages or links.', 'presswell-site-structure' ),
        ],
        [
          'key' => 'menu-lost-links',
          'label' => __( 'Links whose parent is gone', 'presswell-site-structure' ),
          'count' => count( $lost_links ),
          'examples' => $titles( $lost_links ),
          'fix' => __( 'Move them to the top level', 'presswell-site-structure' ),
          'help' => '',
        ],
      ];
    }

    /**
     * Stored root paths that no longer match the pages.
     *
     * @return array
     */
    protected function root_path_check() {
      $stored = get_option( PWSS::OPTION_ROOT_PATHS, [] );
      $stored = is_array( $stored ) ? $stored : [];
      $computed = $this->plugin->compute_root_paths();
      $differ = [];

      foreach ( array_unique( array_merge( array_keys( $stored ), array_keys( $computed ) ) ) as $post_type ) {
        $old = isset( $stored[ $post_type ] ) ? $stored[ $post_type ] : '';
        $new = isset( $computed[ $post_type ] ) ? $computed[ $post_type ] : '';

        if ( $old !== $new ) {
          $differ[] = $post_type . ': /' . $old . '/ → /' . $new . '/';
        }
      }

      return [
        'key' => 'root-paths',
        'label' => __( 'Root page paths out of date', 'presswell-site-structure' ),
        'count' => count( $differ ),
        'examples' => $differ,
        'fix' => __( 'Update paths and flush rewrite rules', 'presswell-site-structure' ),
        'help' => __( 'Paths update by themselves when pages change; this catches edits made outside WordPress.', 'presswell-site-structure' ),
      ];
    }

    /**
     * Navigation block menus other than the managed one with the managed menu's name,
     * such as the fallbacks core creates when a Navigation block can't load its menu.
     *
     * @return array|null
     */
    protected function navigation_check() {
      $settings = $this->plugin->get_menu_settings();

      if ( empty( $settings['block_target'] ) || empty( $settings['navigation_id'] ) ) {
        return null;
      }

      $managed = (int) $settings['navigation_id'];
      $title = get_the_title( $managed );
      $others = array_values( array_diff( get_posts( [ 'post_type' => 'wp_navigation', 'post_status' => [ 'publish', 'draft' ], 'numberposts' => 21, 'title' => $title, 'fields' => 'ids' ] ), [ $managed ] ) );

      return [
        'key' => 'navigation-copies',
        /* translators: %s: menu name. */
        'label' => sprintf( __( 'Other Navigation menus named “%s”', 'presswell-site-structure' ), $title ),
        'count' => count( $others ),
        'examples' => array_map( static function( $id ) {
          return '#' . $id;
        }, $others ),
        'fix' => '',
        'help' => __( 'Often copies core made while a Navigation block couldn\'t load the managed menu. Check which your templates use, then delete the others under Appearance › Editor › Navigation.', 'presswell-site-structure' ),
      ];
    }

    /**
     * Apply a check's fix.
     *
     * @param string $key Check key.
     *
     * @return int|WP_Error Items changed.
     */
    public function fix( $key ) {
      list( $check, $post_type ) = array_pad( explode( ':', (string) $key, 2 ), 2, '' );

      if ( '' !== $post_type && ! in_array( $post_type, $this->plugin->get_tree_post_types(), true ) ) {
        return new WP_Error( 'pwss_unknown_check', __( 'Unknown check.', 'presswell-site-structure' ) );
      }

      switch ( $check ) {
        case 'orphans':
        case 'loops':
          $flag = 'orphans' === $check;
          $fixed = 0;

          foreach ( $this->tree_query->load_nodes( $post_type, false ) as $id => $node ) {
            $is_orphan = (bool) ( $node['flags'] & PWSS::TREE_FLAG_ORPHAN );
            $is_loop = ! $is_orphan && 0 === $node['parent'] && $node['raw_parent'] > 0;

            if ( ! ( $node['flags'] & PWSS::TREE_FLAG_LINK ) && ( $flag ? $is_orphan : $is_loop ) ) {
              wp_update_post( [ 'ID' => $id, 'post_parent' => 0 ] );
              $fixed++;
            }
          }

          return $fixed;

        case 'order':
          $result = $this->plugin->renumber_tree( $post_type, false );

          return $result['posts'] + $result['links'];

        case 'menu-missing':
        case 'menu-unmanaged':
          $result = $this->plugin->run_menu_sync();

          return is_wp_error( $result ) ? $result : (int) $result['deleted'] + (int) $result['adopted'];

        case 'menu-duplicates':
          $fixed = 0;
          $seen = [];

          foreach ( PWSS_Link_Service::get_menu_items( $this->plugin->get_managed_menu_id() ) as $item ) {
            if ( PWSS::ITEM_ROLE_PAGE !== get_post_meta( $item->ID, PWSS::META_ITEM_ROLE, true ) ) {
              continue;
            }

            $source = (int) get_post_meta( $item->ID, PWSS::META_ITEM_SOURCE, true );

            if ( isset( $seen[ $source ] ) ) {
              $this->plugin->with_menu_write( static function() use ( $item ) {
                wp_delete_post( $item->ID, true );
              } );
              $fixed++;
            }

            $seen[ $source ] = true;
          }

          $this->plugin->mark_menu_dirty();

          return $fixed;

        case 'menu-lost-links':
          $fixed = 0;
          $ids = array_map( 'intval', wp_list_pluck( PWSS_Link_Service::get_menu_items( $this->plugin->get_managed_menu_id() ), 'ID' ) );

          foreach ( $ids as $id ) {
            $parent = (int) get_post_meta( $id, PWSS::META_ITEM_PARENT, true );

            if ( PWSS::ITEM_ROLE_LINK === get_post_meta( $id, PWSS::META_ITEM_ROLE, true ) && $parent > 0 && ! in_array( $parent, $ids, true ) && ! in_array( get_post_status( $parent ), [ 'publish', 'draft', 'pending', 'private', 'future' ], true ) ) {
              update_post_meta( $id, PWSS::META_ITEM_PARENT, 0 );
              $fixed++;
            }
          }

          wp_cache_set_posts_last_changed();
          $this->plugin->mark_menu_dirty();

          return $fixed;

        case 'root-paths':
          $this->plugin->refresh_root_paths_now();
          update_option( PWSS::OPTION_FLUSH_REWRITES, 1, false );

          return 1;
      }

      return new WP_Error( 'pwss_unknown_check', __( 'Unknown check.', 'presswell-site-structure' ) );
    }

    /**
     * Titles of a few posts, for examples.
     *
     * @param int[] $ids Post IDs.
     *
     * @return string[]
     */
    protected function titles( array $ids ) {
      return array_map( static function( $id ) {
        return '#' . $id . ' ' . get_the_title( $id );
      }, array_slice( $ids, 0, 5 ) );
    }
  }
}
