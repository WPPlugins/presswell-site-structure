<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Importer_Service' ) ) {
  /**
   * One-time import from Nested Pages, and a separate cleanup of its leftover data.
   *
   * Both default to a dry run that only counts. Neither runs while Nested Pages is active:
   * its menu → page sync would fight this plugin's.
   */
  class PWSS_Importer_Service {

    const NP_REDIRECT_TYPE = 'np-redirect';

    /**
     * Nested Pages page meta → plugin meta. Legacy (pre-1.7) unprefixed keys come second.
     */
    const META_MAP = [
      PWSS::META_NAV_HIDDEN => [ '_np_nav_status', 'np_nav_status' ],
      PWSS::META_NAV_LABEL => [ '_np_nav_title', 'np_nav_title' ],
      PWSS::META_NAV_ATTR_TITLE => [ '_np_title_attribute', 'np_title_attribute' ],
      PWSS::META_NAV_CLASSES => [ '_np_nav_css_classes', 'np_nav_css_classes' ],
      PWSS::META_NAV_TARGET => [ '_np_link_target', 'np_link_target' ],
      PWSS::META_NAV_URL => [ '_np_nav_custom_url' ],
      PWSS::META_TREE_HIDDEN => [ '_nested_pages_status', 'nested_pages_status' ],
    ];

    /**
     * Every Nested Pages meta key, for cleanup.
     */
    const NP_META_KEYS = [
      '_np_nav_status', 'np_nav_status', '_np_nav_title', 'np_nav_title', '_np_title_attribute', 'np_title_attribute',
      '_np_nav_css_classes', 'np_nav_css_classes', '_np_link_target', 'np_link_target', '_np_nav_custom_url',
      '_nested_pages_status', 'nested_pages_status', '_np_nav_menu_item_type', 'np_nav_menu_item_type',
      '_np_nav_menu_item_object', 'np_nav_menu_item_object', '_np_nav_menu_item_object_id', 'np_nav_menu_item_object_id',
      '_np_parent_post_type',
    ];

    /**
     * Nested Pages options, for cleanup.
     */
    const NP_OPTIONS = [
      'nestedpages_version', 'nestedpages_menusync', 'nestedpages_menu', 'nestedpages_disable_menu', 'nestedpages_ui',
      'nestedpages_allowsorting', 'nestedpages_allowsortview', 'nestedpages_posttypes', 'nestedpages_admin',
      'nested_pages_custom_fields_hidden',
    ];

    /**
     * Plugin instance.
     *
     * @var Presswell_Site_Structure
     */
    protected $plugin;

    /**
     * What the current import run writes (or would): `post_meta` rows `[ post ID, key,
     * value ]`, `items` (item ID => record fields), `links` (new link args, keyed by the
     * negative ID the preview gives them), `created` item IDs, and `redirects` marked.
     *
     * @var array
     */
    protected $changes = [];

    /**
     * Create the service.
     *
     * @param Presswell_Site_Structure $plugin Plugin instance.
     */
    public function __construct( $plugin ) {
      $this->plugin = $plugin;
    }

    /**
     * Whether Nested Pages is running.
     *
     * @return bool
     */
    public function is_nested_pages_active() {
      if ( class_exists( 'NestedPages' ) ) {
        return true;
      }

      if ( ! function_exists( 'is_plugin_active' ) ) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
      }

      return is_plugin_active( 'wp-nested-pages/nestedpages.php' );
    }

    /**
     * What Nested Pages left in the database.
     *
     * @return array{found: bool, options: int, links: int, meta: int}
     */
    public function detect() {
      global $wpdb;

      $options = 0;
      foreach ( self::NP_OPTIONS as $option ) {
        if ( false !== get_option( $option, false ) ) {
          $options++;
        }
      }

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Counting another plugin's rows on a tools screen.
      $links = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ( 'trash', 'auto-draft' )", self::NP_REDIRECT_TYPE ) );

      $placeholders = implode( ', ', array_fill( 0, count( self::NP_META_KEYS ), '%s' ) );
      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Counting another plugin's rows; $placeholders is a list of %s.
      $meta = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key IN ( {$placeholders} )", self::NP_META_KEYS ) );

      return [
        'found' => $options > 0 || $links > 0 || $meta > 0,
        'options' => $options,
        'links' => $links,
        'meta' => $meta,
      ];
    }

    /**
     * Import Nested Pages settings, page nav meta, links, and its menu.
     *
     * @param bool $dry_run Only count what would change.
     *
     * @return array Report.
     */
    public function import( $dry_run = true ) {
      $report = [
        'ok' => true,
        'dry_run' => (bool) $dry_run,
        'time' => time(),
        'settings' => [],
        'meta' => [],
        'links' => [ 'adopted' => 0, 'created' => 0, 'skipped' => 0 ],
        'page_items' => 0,
        'theme_calls' => [],
        'warnings' => [],
      ];

      if ( ! $dry_run && $this->is_nested_pages_active() ) {
        return $this->fail( $report, __( 'Deactivate Nested Pages before importing. Its menu sync would undo the import.', 'presswell-site-structure' ) );
      }

      if ( ! $this->detect()['found'] ) {
        return $this->fail( $report, __( 'No Nested Pages data was found.', 'presswell-site-structure' ) );
      }

      $this->changes = [ 'post_meta' => [], 'items' => [], 'links' => [], 'created' => [], 'redirects' => [] ];
      $settings = $this->map_settings( $report );
      $report['settings'] = $settings['summary'];
      $menu_id = (int) $settings['settings']['menu']['menu_id'];
      $has_menu = $menu_id > 0 && wp_get_nav_menu_object( $menu_id );
      $before = $has_menu ? $this->plugin->get_menu_sync_service()->read_state( $menu_id, (string) $settings['settings']['menu']['source_post_type'] ) : null;

      if ( ! $dry_run ) {
        $backup = $this->start_backup( $menu_id, $before );
        $this->plugin->replace_settings( $settings['settings'] );
      }

      $report['meta'] = $this->import_meta( $dry_run );

      if ( $has_menu ) {
        $report['page_items'] = $this->import_page_items( $menu_id, $dry_run );
        $report['links'] = $this->import_links( $menu_id, $dry_run, $report );
      } elseif ( $this->count_redirects() > 0 ) {
        $report['links']['skipped'] = $this->count_redirects();
        $report['warnings'][] = __( 'Nested Pages links were found, but there is no menu to put them in. Choose a menu in settings and import again.', 'presswell-site-structure' );
      }

      $this->add_role_warnings( $report );
      $this->add_theme_warning( $report );

      if ( $dry_run ) {
        if ( $has_menu ) {
          $report['menu_preview'] = $this->preview_menu( $before, $settings['settings']['menu'] );
        }

        $report['urls'] = $this->preview_urls( array_intersect_key( $settings['settings']['roots'], $settings['summary']['roots'] ) );
      } else {
        $this->finish_backup( $backup );
        update_option( PWSS::OPTION_IMPORT_REPORT, $report, false );
        wp_cache_set_posts_last_changed();
        $this->plugin->mark_menu_dirty();
      }

      return $report;
    }

    /**
     * The managed menu today and after the import and its first sync, compared.
     *
     * The import's changes are made on a copy of the menu's state, then the sync plans
     * against that copy with the imported menu settings. Nothing is written.
     *
     * @param array $state         Menu state from before the import.
     * @param array $menu_settings Menu settings the import would save.
     *
     * @return array{menu: string, sync: bool, before: array[], after: array[], counts: array<string, int>}
     */
    protected function preview_menu( array $state, array $menu_settings ) {
      $sync = $this->plugin->get_menu_sync_service();
      $after = $this->apply_changes_to_state( $state );

      // With sync off, the menu stays as the import leaves it.
      $items = ! empty( $menu_settings['enabled'] ) ? $sync->simulate( $sync->plan( $after, $menu_settings ) ) : $after['items'];
      $menu = wp_get_nav_menu_object( $state['menu_id'] );

      return array_merge( [
        'menu' => $menu ? $menu->name : '',
        'sync' => ! empty( $menu_settings['enabled'] ),
      ], ( new PWSS_Menu_Diff_Service() )->compare( $state['items'], $items ) );
    }

    /**
     * Make the import's recorded changes on a copy of the menu state.
     *
     * @param array $state Menu state.
     *
     * @return array
     */
    protected function apply_changes_to_state( array $state ) {
      $nav_keys = [ PWSS::META_NAV_URL, PWSS::META_NAV_LABEL, PWSS::META_NAV_ATTR_TITLE, PWSS::META_NAV_CLASSES, PWSS::META_NAV_TARGET ];

      foreach ( $this->changes['post_meta'] as $row ) {
        list( $post_id, $key, $value ) = $row;

        if ( PWSS::META_NAV_HIDDEN === $key && isset( $state['pages'][ $post_id ] ) ) {
          $state['pages'][ $post_id ]['flags'] |= PWSS::TREE_FLAG_NAV_HIDDEN;
        } elseif ( in_array( $key, $nav_keys, true ) && isset( $state['pages'][ $post_id ] ) ) {
          $state['nav_meta'][ $post_id ][ $key ] = $value;
        }
      }

      foreach ( $this->changes['links'] as $id => $args ) {
        $state['items'][ $id ] = [
          'id' => $id,
          'type' => $args['type'],
          'object' => 'custom' === $args['type'] ? 'custom' : $args['object'],
          'object_id' => 'custom' === $args['type'] ? 0 : (int) $args['object_id'],
          'url' => $args['url'],
          'title' => $args['title'],
          'label' => $args['title'],
          'attr_title' => $args['attr_title'],
          'classes' => $args['classes'],
          'target' => $args['target'],
          'status' => 'draft',
          'parent' => 0,
          'position' => 0,
          'description' => '',
          'xfn' => '',
          'role' => '',
          'source' => 0,
          'link_parent' => 0,
          'link_order' => 0,
          'hidden' => false,
        ];
      }

      foreach ( $this->changes['items'] as $id => $fields ) {
        if ( isset( $state['items'][ $id ] ) ) {
          $state['items'][ $id ] = array_merge( $state['items'][ $id ], $fields );
        }
      }

      return $state;
    }

    /**
     * How the import's root pages change post type URLs: the archive, and one post as
     * an example. Types whose URLs stay the same are listed too, so the dry run can say so.
     *
     * @param array $roots Root settings the import sets, by post type.
     *
     * @return array[] `{ post_type, label, archive: [old, new], example: [old, new], posts, changed }`.
     */
    protected function preview_urls( array $roots ) {
      global $wp_rewrite;

      $rows = [];

      foreach ( $roots as $post_type => $config ) {
        $object = get_post_type_object( $post_type );

        if ( ! $object || empty( $config['rewrite'] ) || ! $wp_rewrite instanceof WP_Rewrite || '' === (string) $wp_rewrite->permalink_structure || false === $object->rewrite || ! $object->publicly_queryable || 'publish' !== get_post_status( (int) $config['page_id'] ) ) {
          continue;
        }

        /** This filter is documented in includes/services/class-post-type-roots-service.php */
        if ( ! apply_filters( PWSS::FILTER_ROOT_REWRITE, true, $post_type, (int) $config['page_id'] ) ) {
          continue;
        }

        $path = trim( (string) get_page_uri( (int) $config['page_id'] ), '/' );
        $old_archive = $object->has_archive ? (string) get_post_type_archive_link( $post_type ) : '';
        $new_archive = ! empty( $config['archive'] ) ? home_url( user_trailingslashit( $path, 'post_type_archive' ) ) : '';
        $example = get_posts( [ 'post_type' => $post_type, 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'date', 'order' => 'DESC', 'suppress_filters' => false ] );
        $example_urls = [ '', '' ];

        if ( $example ) {
          $post = $example[0];
          $slug = $object->hierarchical ? get_page_uri( $post ) : $post->post_name;
          $example_urls = [ (string) get_permalink( $post ), home_url( user_trailingslashit( $path . '/' . $slug, 'single' ) ) ];
        }

        $counts = wp_count_posts( $post_type );

        $rows[] = [
          'post_type' => $post_type,
          'label' => $object->labels->name,
          'archive' => [ $old_archive, $new_archive ],
          'example' => $example_urls,
          'posts' => isset( $counts->publish ) ? (int) $counts->publish : 0,
          'changed' => $old_archive !== $new_archive || $example_urls[0] !== $example_urls[1],
        ];
      }

      return $rows;
    }

    /**
     * Save the menu and settings before the first import, for Undo. A later import adds
     * to the same backup, so Undo always returns to before the first one.
     *
     * @param int        $menu_id Managed menu ID, or 0.
     * @param array|null $state   Menu state, or null without a menu.
     *
     * @return array
     */
    protected function start_backup( $menu_id, $state ) {
      $backup = get_option( PWSS::OPTION_IMPORT_BACKUP );

      if ( is_array( $backup ) ) {
        return $backup;
      }

      return [
        'time' => time(),
        'settings' => $this->plugin->settings,
        'menu_id' => (int) $menu_id,
        'items' => is_array( $state ) ? array_values( $state['items'] ) : [],
        'post_meta' => [],
        'redirects' => [],
      ];
    }

    /**
     * Add this run's meta writes to the backup and save it.
     *
     * @param array $backup Backup.
     */
    protected function finish_backup( array $backup ) {
      $backup['post_meta'] = array_merge( $backup['post_meta'], $this->changes['post_meta'] );
      $backup['redirects'] = array_values( array_unique( array_merge( $backup['redirects'], $this->changes['redirects'] ) ) );

      update_option( PWSS::OPTION_IMPORT_BACKUP, $backup, false );
    }

    /**
     * Whether an import can be undone.
     *
     * @return array|null `{ time }`, or null.
     */
    public function get_undo() {
      $backup = get_option( PWSS::OPTION_IMPORT_BACKUP );

      return is_array( $backup ) ? [ 'time' => (int) $backup['time'] ] : null;
    }

    /**
     * Undo the import: restore the settings and the menu's items as they were, and
     * delete the page settings it copied (where they still hold the copied value).
     *
     * Changes made to the menu since the import are lost; page settings changed since
     * are kept.
     *
     * @return array Report.
     */
    public function undo() {
      $report = [ 'ok' => true, 'items_restored' => 0, 'items_recreated' => 0, 'items_deleted' => 0, 'meta' => 0, 'warnings' => [] ];
      $backup = get_option( PWSS::OPTION_IMPORT_BACKUP );

      if ( ! is_array( $backup ) ) {
        return $this->fail( $report, __( 'There is no import to undo.', 'presswell-site-structure' ) );
      }

      // Settings first, so the menu sync goes back to how it was before restoring the menu.
      $this->plugin->replace_settings( (array) $backup['settings'] );

      $menu_id = (int) $backup['menu_id'];

      if ( $menu_id > 0 && wp_get_nav_menu_object( $menu_id ) ) {
        $counts = $this->plugin->with_menu_write( function() use ( $menu_id, $backup ) {
          return $this->restore_menu( $menu_id, (array) $backup['items'] );
        } );
        $report = array_merge( $report, $counts );
      } elseif ( $menu_id > 0 ) {
        $report['warnings'][] = __( 'The menu no longer exists, so only settings and page settings were restored.', 'presswell-site-structure' );
      }

      foreach ( (array) $backup['post_meta'] as $row ) {
        list( $post_id, $key, $value ) = $row;

        if ( (string) get_post_meta( $post_id, $key, true ) === (string) $value ) {
          delete_post_meta( $post_id, $key );
          $report['meta']++;
        }
      }

      foreach ( (array) $backup['redirects'] as $redirect_id ) {
        delete_post_meta( (int) $redirect_id, PWSS::META_IMPORTED_ITEM );
      }

      delete_option( PWSS::OPTION_IMPORT_BACKUP );
      delete_option( PWSS::OPTION_IMPORT_REPORT );
      wp_cache_set_posts_last_changed();

      return $report;
    }

    /**
     * Put a menu's items back as recorded: delete items added since, recreate items
     * deleted since, and restore every field, position, parent, and plugin meta.
     *
     * @param int     $menu_id Menu term ID.
     * @param array[] $records Item records, in menu order.
     *
     * @return array{items_restored: int, items_recreated: int, items_deleted: int}
     */
    protected function restore_menu( $menu_id, array $records ) {
      global $wpdb;

      $counts = [ 'items_restored' => 0, 'items_recreated' => 0, 'items_deleted' => 0 ];
      $keep = [];

      foreach ( $records as $record ) {
        $keep[ (int) $record['id'] ] = true;
      }

      foreach ( PWSS_Link_Service::get_menu_items( $menu_id ) as $item ) {
        if ( ! isset( $keep[ (int) $item->ID ] ) ) {
          wp_delete_post( (int) $item->ID, true );
          $counts['items_deleted']++;
        }
      }

      // Recreate missing items first, so every parent has an ID to point at.
      $ids = [];
      foreach ( $records as $record ) {
        $id = (int) $record['id'];
        $post = get_post( $id );

        if ( $post instanceof WP_Post && 'nav_menu_item' === $post->post_type ) {
          $ids[ $id ] = $id;
          continue;
        }

        $new_id = wp_update_nav_menu_item( $menu_id, 0, [ 'menu-item-title' => $record['title'], 'menu-item-status' => 'draft' ] );

        if ( ! is_wp_error( $new_id ) && $new_id ) {
          $ids[ $id ] = (int) $new_id;
          $counts['items_recreated']++;
        }
      }

      foreach ( $records as $record ) {
        $id = (int) $record['id'];

        if ( ! isset( $ids[ $id ] ) ) {
          continue;
        }

        $parent = (int) $record['parent'];

        wp_update_nav_menu_item( $menu_id, $ids[ $id ], [
          'menu-item-db-id' => $ids[ $id ],
          'menu-item-type' => $record['type'],
          'menu-item-object' => $record['object'],
          'menu-item-object-id' => (int) $record['object_id'],
          'menu-item-url' => 'custom' === $record['type'] ? $record['url'] : '',
          'menu-item-title' => $record['title'],
          'menu-item-attr-title' => $record['attr_title'],
          'menu-item-classes' => $record['classes'],
          'menu-item-target' => $record['target'],
          'menu-item-description' => $record['description'],
          'menu-item-xfn' => $record['xfn'],
          'menu-item-status' => $record['status'],
          'menu-item-parent-id' => $parent > 0 && isset( $ids[ $parent ] ) ? $ids[ $parent ] : 0,
          'menu-item-position' => (int) $record['position'],
        ] );

        foreach ( PWSS_Menu_Sync_Service::META_KEYS as $field => $key ) {
          if ( 'xfn' === $field ) {
            continue;
          }

          $value = 'hidden' === $field ? ( $record[ $field ] ? '1' : '' ) : $record[ $field ];

          if ( '' === (string) $value || '0' === (string) $value ) {
            delete_post_meta( $ids[ $id ], $key );
          } else {
            update_post_meta( $ids[ $id ], $key, $value );
          }
        }

        if ( $ids[ $id ] === $id ) {
          $counts['items_restored']++;
        }
      }

      // wp_update_nav_menu_item() treats position 0 as "append", so write positions as recorded.
      foreach ( $records as $record ) {
        $id = isset( $ids[ (int) $record['id'] ] ) ? $ids[ (int) $record['id'] ] : 0;

        if ( $id > 0 && (int) get_post_field( 'menu_order', $id ) !== (int) $record['position'] ) {
          // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One column of the plugin's own restore; the cache is cleared next.
          $wpdb->update( $wpdb->posts, [ 'menu_order' => (int) $record['position'] ], [ 'ID' => $id ] );
          clean_post_cache( $id );
        }
      }

      return $counts;
    }

    /**
     * Delete what Nested Pages left behind: link posts, meta, options, capabilities, user meta.
     *
     * @param bool $dry_run Only count what would be deleted.
     *
     * @return array Report.
     */
    public function cleanup( $dry_run = true ) {
      global $wpdb;

      $report = [ 'ok' => true, 'dry_run' => (bool) $dry_run, 'posts' => 0, 'meta' => 0, 'options' => 0, 'capabilities' => 0, 'user_meta' => 0, 'theme_calls' => [], 'warnings' => [] ];

      if ( ! $dry_run && $this->is_nested_pages_active() ) {
        return $this->fail( $report, __( 'Deactivate Nested Pages before cleaning up its data.', 'presswell-site-structure' ) );
      }

      $this->add_theme_warning( $report );

      $imported = get_option( PWSS::OPTION_IMPORT_REPORT );
      if ( ! is_array( $imported ) || ! empty( $imported['dry_run'] ) ) {
        $report['warnings'][] = __( 'Nested Pages data has not been imported yet. Cleaning up now loses its links and menu settings.', 'presswell-site-structure' );
      }

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup of another plugin's posts.
      $redirects = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", self::NP_REDIRECT_TYPE ) ) );
      $report['posts'] = count( $redirects );

      $placeholders = implode( ', ', array_fill( 0, count( self::NP_META_KEYS ), '%s' ) );
      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Counting another plugin's rows; $placeholders is a list of %s.
      $report['meta'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key IN ( {$placeholders} )", self::NP_META_KEYS ) );

      foreach ( self::NP_OPTIONS as $option ) {
        if ( false !== get_option( $option, false ) ) {
          $report['options']++;
        }
      }

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Counting another plugin's user meta.
      $report['user_meta'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key IN ( 'np_visible_posts', 'np_status_preference' )" );

      $caps = [];
      foreach ( wp_roles()->roles as $role_name => $role ) {
        foreach ( array_keys( (array) $role['capabilities'] ) as $cap ) {
          if ( 0 === strpos( $cap, 'nestedpages_sorting_' ) ) {
            $caps[] = [ $role_name, $cap ];
          }
        }
      }
      $report['capabilities'] = count( $caps );

      if ( $dry_run ) {
        return $report;
      }

      foreach ( $redirects as $id ) {
        wp_delete_post( $id, true );
      }

      foreach ( self::NP_META_KEYS as $key ) {
        delete_metadata( 'post', 0, $key, '', true );
      }

      foreach ( self::NP_OPTIONS as $option ) {
        delete_option( $option );
      }

      delete_metadata( 'user', 0, 'np_visible_posts', '', true );
      delete_metadata( 'user', 0, 'np_status_preference', '', true );

      foreach ( $caps as $pair ) {
        $role = get_role( $pair[0] );

        if ( $role ) {
          $role->remove_cap( $pair[1] );
        }
      }

      // Undo would put back Nested Pages' menu markers with nothing left to import them from.
      delete_option( PWSS::OPTION_IMPORT_BACKUP );

      return $report;
    }

    /**
     * Map Nested Pages options onto this plugin's settings.
     *
     * @param array $report Report, for warnings.
     *
     * @return array{settings: array, summary: array}
     */
    protected function map_settings( array &$report ) {
      $settings = $this->plugin->settings;
      $summary = [ 'post_types' => [], 'menu' => null, 'roots' => [] ];
      $post_types = get_option( 'nestedpages_posttypes' );
      $eligible = $this->plugin->get_tree_eligible_post_types();

      foreach ( is_array( $post_types ) ? $post_types : [] as $post_type => $np ) {
        $post_type = sanitize_key( (string) $post_type );
        $np = is_array( $np ) ? $np : [];

        // Nested Pages saves an entry for every post type on its settings screen, so
        // plugins' internal types (ACF field groups) show up as enabled. Skip them.
        if ( ! isset( $eligible[ $post_type ] ) ) {
          continue;
        }

        if ( post_type_exists( $post_type ) ) {
          $hierarchical = is_post_type_hierarchical( $post_type );

          // Flat post types get the tree for ordering only.
          $settings['post_types'][ $post_type ] = [
            'enabled' => true,
            'replace_list' => ! empty( $np['replace_menu'] ),
            'nesting' => $hierarchical && empty( $np['disable_nesting'] ),
            'max_depth' => $hierarchical && ! empty( $np['enable_max_nesting'] ) && ! empty( $np['maximum_nesting'] ) ? absint( $np['maximum_nesting'] ) : 0,
            'apply_front_end' => false,
          ];
          $summary['post_types'][] = $post_type;
        }

        $root = ! empty( $np['post_type_page_assignment'] ) && ! empty( $np['post_type_page_assignment_page_id'] ) ? absint( $np['post_type_page_assignment_page_id'] ) : 0;

        // Nested Pages' assignment only linked the page and the post type in its admin
        // list; it never changed URLs or archives. So the root page keeps both off, and
        // the site's URLs stay as they were.
        if ( $root > 0 && 'page' === get_post_type( $root ) && post_type_exists( $post_type ) ) {
          $settings['roots'][ $post_type ] = [ 'page_id' => $root, 'rewrite' => false, 'archive' => false ];
          $summary['roots'][ $post_type ] = $root;
        }
      }

      if ( ! empty( $summary['roots'] ) ) {
        $report['warnings'][] = __( 'Root pages are set with "Use page path" and "Archive at page URL" off, because Nested Pages\' page assignments didn\'t change URLs. Turn them on under Post Types when you want them.', 'presswell-site-structure' );
      }

      $menu_id = absint( get_option( 'nestedpages_menu' ) );
      $sync_on = $this->nested_pages_sync_on();
      $ui = get_option( 'nestedpages_ui' );
      $ui = is_array( $ui ) ? $ui : [];

      if ( $menu_id > 0 && wp_get_nav_menu_object( $menu_id ) ) {
        $settings['menu'] = array_merge( $settings['menu'], [
          'enabled' => $sync_on,
          'menu_id' => $menu_id,
          'source_post_type' => 'page',
          'lock' => true,
          'include_private' => ! empty( $ui['include_private'] ),
          'new_pages_hidden' => ! empty( $ui['menu_sync_default_hide'] ),
        ] );
        $summary['menu'] = [ 'menu_id' => $menu_id, 'enabled' => $sync_on ];

        if ( ! $sync_on ) {
          $report['warnings'][] = __( 'Nested Pages menu sync was off, so menu sync stays off. Turn it on in settings when ready.', 'presswell-site-structure' );
        }
      }

      return [ 'settings' => $settings, 'summary' => $summary ];
    }

    /**
     * Copy page nav meta to this plugin's keys, without overwriting values already set.
     *
     * @param bool $dry_run Only count.
     *
     * @return array<string, int> Target key => rows written (or that would be).
     */
    protected function import_meta( $dry_run ) {
      global $wpdb;

      $source_keys = [];
      foreach ( self::META_MAP as $sources ) {
        $source_keys = array_merge( $source_keys, $sources );
      }

      $placeholders = implode( ', ', array_fill( 0, count( $source_keys ), '%s' ) );

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time import read.
      $rows = $wpdb->get_results(
        $wpdb->prepare(
          // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is a list of %s.
          "SELECT pm.post_id, pm.meta_key, pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type NOT IN ( %s, 'nav_menu_item' ) AND pm.meta_key IN ( {$placeholders} )",
          array_merge( [ self::NP_REDIRECT_TYPE ], $source_keys )
        ),
        ARRAY_A
      );

      $values = [];
      foreach ( (array) $rows as $row ) {
        $values[ (int) $row['post_id'] ][ $row['meta_key'] ] = (string) $row['meta_value'];
      }

      $counts = array_fill_keys( array_keys( self::META_MAP ), 0 );

      foreach ( $values as $post_id => $meta ) {
        foreach ( self::META_MAP as $target => $sources ) {
          $value = null;

          // The underscored key wins over the legacy key it replaced.
          foreach ( $sources as $source ) {
            if ( isset( $meta[ $source ] ) && '' !== $meta[ $source ] ) {
              $value = $meta[ $source ];
              break;
            }
          }

          $value = $this->convert_meta_value( $target, $value );

          if ( null === $value || '' !== (string) get_post_meta( $post_id, $target, true ) ) {
            continue;
          }

          $counts[ $target ]++;
          $this->changes['post_meta'][] = [ $post_id, $target, $value ];

          if ( ! $dry_run ) {
            update_post_meta( $post_id, $target, $value );
          }
        }
      }

      return $counts;
    }

    /**
     * Convert a Nested Pages meta value, or null when it means "not set".
     *
     * @param string      $target Target key.
     * @param string|null $value  Source value.
     *
     * @return string|null
     */
    protected function convert_meta_value( $target, $value ) {
      if ( null === $value || '' === $value ) {
        return null;
      }

      if ( PWSS::META_NAV_HIDDEN === $target || PWSS::META_TREE_HIDDEN === $target ) {
        return 'hide' === $value ? '1' : null;
      }

      if ( PWSS::META_NAV_TARGET === $target ) {
        return '_blank' === $value ? '_blank' : null;
      }

      if ( PWSS::META_NAV_URL === $target ) {
        $url = esc_url_raw( $value );

        return '' === $url ? null : $url;
      }

      return sanitize_text_field( $value );
    }

    /**
     * Claim the Nested Pages menu's page items (marked with XFN "page").
     *
     * @param int  $menu_id Menu term ID.
     * @param bool $dry_run Only count.
     *
     * @return int
     */
    protected function import_page_items( $menu_id, $dry_run ) {
      $count = 0;

      foreach ( PWSS_Link_Service::get_menu_items( $menu_id ) as $item ) {
        if ( 'page' !== (string) $item->xfn || 'post_type' !== $item->type || '' !== (string) get_post_meta( $item->ID, PWSS::META_ITEM_ROLE, true ) ) {
          continue;
        }

        $count++;
        $this->changes['items'][ (int) $item->ID ] = [ 'role' => PWSS::ITEM_ROLE_PAGE, 'source' => (int) $item->object_id, 'xfn' => '' ];

        if ( $dry_run ) {
          continue;
        }

        update_post_meta( $item->ID, PWSS::META_ITEM_ROLE, PWSS::ITEM_ROLE_PAGE );
        update_post_meta( $item->ID, PWSS::META_ITEM_SOURCE, (int) $item->object_id );
        update_post_meta( $item->ID, '_menu_item_xfn', '' );
      }

      return $count;
    }

    /**
     * Turn Nested Pages link posts into links: claim their menu items, or create draft
     * items for links that were hidden (Nested Pages removed those from the menu).
     *
     * @param int   $menu_id Menu term ID.
     * @param bool  $dry_run Only count.
     * @param array $report  Report, for warnings.
     *
     * @return array{adopted: int, created: int, skipped: int}
     */
    protected function import_links( $menu_id, $dry_run, array &$report ) {
      global $wpdb;

      $counts = [ 'adopted' => 0, 'created' => 0, 'skipped' => 0 ];

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time import read; the post type isn't registered once Nested Pages is off.
      $redirects = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_content, post_parent, menu_order FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ( 'trash', 'auto-draft' ) ORDER BY menu_order ASC, ID ASC", self::NP_REDIRECT_TYPE ) );

      if ( empty( $redirects ) ) {
        return $counts;
      }

      $items_by_xfn = [];
      foreach ( PWSS_Link_Service::get_menu_items( $menu_id ) as $item ) {
        if ( ctype_digit( (string) $item->xfn ) ) {
          $items_by_xfn[ (int) $item->xfn ] = $item;
        }
      }

      $item_for_redirect = [];
      $pending_parents = [];
      // With Nested Pages' sync off, the menu is what visitors saw; its links keep their labels.
      $refresh = $this->nested_pages_sync_on();
      $kept = 0;

      foreach ( $redirects as $redirect ) {
        $id = (int) $redirect->ID;
        $hidden = 'hide' === get_post_meta( $id, '_np_nav_status', true ) || 'hide' === get_post_meta( $id, 'np_nav_status', true );
        $item = isset( $items_by_xfn[ $id ] ) ? $items_by_xfn[ $id ] : null;

        if ( $item && '' !== (string) get_post_meta( $item->ID, PWSS::META_ITEM_ROLE, true ) ) {
          $item_for_redirect[ $id ] = (int) $item->ID;
          continue;
        }

        // Imported before: its menu item was cleared of the XFN marker, or created here.
        $imported = (int) get_post_meta( $id, PWSS::META_IMPORTED_ITEM, true );
        if ( $imported > 0 && get_post( $imported ) ) {
          $item_for_redirect[ $id ] = $imported;
          continue;
        }

        if ( $item ) {
          $counts['adopted']++;
          $item_id = (int) $item->ID;
          if ( $refresh ) {
            $this->changes['items'][ $item_id ] = array_merge( [ 'xfn' => '' ], $this->refresh_link_item( $item, $redirect, $hidden, $dry_run ) );
          } else {
            $this->changes['items'][ $item_id ] = [ 'xfn' => '' ];
            $kept += $this->refresh_link_item( $item, $redirect, $hidden, true ) ? 1 : 0;
          }

          if ( ! $dry_run ) {
            update_post_meta( $item_id, '_menu_item_xfn', '' );
          }
        } else {
          $args = $this->redirect_link_args( $redirect, $hidden );

          if ( null === $args ) {
            $counts['skipped']++;
            /* translators: %s: link title. */
            $report['warnings'][] = sprintf( __( 'The link “%s” points to something that no longer exists and was skipped.', 'presswell-site-structure' ), $redirect->post_title );
            continue;
          }

          $counts['created']++;

          if ( $dry_run ) {
            // The preview's stand-in for the item this would create.
            $item_id = -$id;
            $this->changes['links'][ $item_id ] = $args;
          } else {
            // Created as a draft: nothing would place it under its parent until a sync,
            // which publishes it unless Nested Pages hid it.
            $item_id = $this->plugin->get_link_service()->create( $menu_id, array_merge( $args, [ 'hidden' => true ] ), [] );

            if ( is_wp_error( $item_id ) ) {
              $counts['created']--;
              $counts['skipped']++;
              $report['warnings'][] = sprintf( '%s: %s', $redirect->post_title, $item_id->get_error_message() );
              continue;
            }

            $this->changes['created'][] = (int) $item_id;

            if ( ! $hidden ) {
              delete_post_meta( $item_id, PWSS::META_NAV_HIDDEN );
            }
          }
        }

        $item_for_redirect[ $id ] = (int) $item_id;
        $pending_parents[ (int) $item_id ] = (int) $redirect->post_parent;
        $meta = [ 'role' => PWSS::ITEM_ROLE_LINK, 'link_order' => (int) $redirect->menu_order, 'link_parent' => (int) $redirect->post_parent ];

        if ( $hidden ) {
          $meta['hidden'] = true;
        }

        $this->changes['items'][ (int) $item_id ] = array_merge( isset( $this->changes['items'][ (int) $item_id ] ) ? $this->changes['items'][ (int) $item_id ] : [], $meta );

        if ( $dry_run ) {
          continue;
        }

        $this->changes['redirects'][] = $id;
        update_post_meta( $id, PWSS::META_IMPORTED_ITEM, (int) $item_id );
        update_post_meta( $item_id, PWSS::META_ITEM_ROLE, PWSS::ITEM_ROLE_LINK );
        update_post_meta( $item_id, PWSS::META_ITEM_ORDER, (int) $redirect->menu_order );
        update_post_meta( $item_id, PWSS::META_ITEM_PARENT, (int) $redirect->post_parent );

        if ( $hidden ) {
          update_post_meta( $item_id, PWSS::META_NAV_HIDDEN, '1' );
        }
      }

      // A link under another link points at that link's new menu item.
      foreach ( $pending_parents as $item_id => $parent ) {
        if ( ! isset( $item_for_redirect[ $parent ] ) ) {
          continue;
        }

        $this->changes['items'][ $item_id ]['link_parent'] = $item_for_redirect[ $parent ];

        if ( ! $dry_run ) {
          update_post_meta( $item_id, PWSS::META_ITEM_PARENT, $item_for_redirect[ $parent ] );
        }
      }

      if ( $kept > 0 ) {
        /* translators: %d: number of links. */
        $report['warnings'][] = sprintf( _n( '%d link differs from its Nested Pages link post. Its sync was off, so the menu\'s label, URL, and settings were kept, as visitors saw them.', '%d links differ from their Nested Pages link posts. Its sync was off, so the menu\'s labels, URLs, and settings were kept, as visitors saw them.', $kept, 'presswell-site-structure' ), $kept );
      }

      return $counts;
    }

    /**
     * Whether Nested Pages kept its menu in sync with the page tree.
     *
     * @return bool
     */
    protected function nested_pages_sync_on() {
      return 'sync' === get_option( 'nestedpages_menusync' ) && 'true' !== get_option( 'nestedpages_disable_menu' );
    }

    /**
     * Bring a link's menu item up to date with its Nested Pages link post.
     *
     * Nested Pages' sync copies link edits to the menu; with its sync off, the item keeps
     * whatever it had when the menu was last synced.
     *
     * @param WP_Post $item     Menu item, set up.
     * @param object  $redirect `np-redirect` row.
     * @param bool    $hidden   Whether it was hidden.
     * @param bool    $dry_run  Only record.
     *
     * @return array Item record fields that change.
     */
    protected function refresh_link_item( $item, $redirect, $hidden, $dry_run ) {
      $args = $this->redirect_link_args( $redirect, $hidden );

      if ( null === $args ) {
        return [];
      }

      $now = [
        'title' => (string) $item->post_title,
        'attr_title' => (string) $item->attr_title,
        'classes' => implode( ' ', array_filter( (array) $item->classes ) ),
        'target' => (string) $item->target,
      ];
      $want = [
        'title' => $args['title'],
        'attr_title' => $args['attr_title'],
        'classes' => implode( ' ', array_filter( preg_split( '/\s+/', $args['classes'] ) ) ),
        'target' => '_blank' === $args['target'] ? '_blank' : '',
      ];

      if ( 'custom' === $item->type && 'custom' === $args['type'] ) {
        $now['url'] = (string) $item->url;
        $want['url'] = esc_url_raw( $args['url'] );
      }

      $changes = array_diff_assoc( $want, $now );

      if ( ! $changes ) {
        return [];
      }

      if ( isset( $changes['title'] ) ) {
        $changes['label'] = $changes['title'];
      }

      if ( ! $dry_run ) {
        $item_id = (int) $item->ID;

        $this->plugin->with_menu_write( static function() use ( $item_id, $changes ) {
          $post = [ 'ID' => $item_id ];

          if ( isset( $changes['title'] ) ) {
            $post['post_title'] = $changes['title'];
          }

          if ( isset( $changes['attr_title'] ) ) {
            $post['post_excerpt'] = $changes['attr_title'];
          }

          if ( count( $post ) > 1 ) {
            wp_update_post( wp_slash( $post ) );
          }

          if ( isset( $changes['classes'] ) ) {
            update_post_meta( $item_id, '_menu_item_classes', array_values( array_filter( explode( ' ', $changes['classes'] ) ) ) );
          }

          if ( isset( $changes['target'] ) ) {
            update_post_meta( $item_id, '_menu_item_target', $changes['target'] );
          }

          if ( isset( $changes['url'] ) ) {
            update_post_meta( $item_id, '_menu_item_url', $changes['url'] );
          }
        } );
      }

      return $changes;
    }

    /**
     * Link arguments for a Nested Pages link that has no menu item.
     *
     * @param object $redirect `np-redirect` row.
     * @param bool   $hidden   Whether it was hidden.
     *
     * @return array|null
     */
    protected function redirect_link_args( $redirect, $hidden ) {
      $id = (int) $redirect->ID;
      $type = (string) get_post_meta( $id, '_np_nav_menu_item_type', true );
      $type = '' === $type ? (string) get_post_meta( $id, 'np_nav_menu_item_type', true ) : $type;
      $object = (string) get_post_meta( $id, '_np_nav_menu_item_object', true );
      $object_id = (int) get_post_meta( $id, '_np_nav_menu_item_object_id', true );

      $args = [
        'type' => in_array( $type, [ 'post_type', 'taxonomy', 'post_type_archive' ], true ) ? $type : 'custom',
        'object' => $object,
        'object_id' => $object_id,
        'url' => (string) $redirect->post_content,
        'title' => $this->redirect_label( $redirect ),
        'target' => (string) get_post_meta( $id, '_np_link_target', true ),
        'classes' => (string) get_post_meta( $id, '_np_nav_css_classes', true ),
        'attr_title' => (string) get_post_meta( $id, '_np_title_attribute', true ),
        'hidden' => $hidden,
      ];

      if ( 'custom' === $args['type'] && '' === trim( $args['url'] ) ) {
        return null;
      }

      return $args;
    }

    /**
     * A link's label: its "Navigation Label" when set, else its title.
     *
     * @param object $redirect `np-redirect` row.
     *
     * @return string
     */
    protected function redirect_label( $redirect ) {
      foreach ( [ '_np_nav_title', 'np_nav_title' ] as $key ) {
        $label = trim( (string) get_post_meta( (int) $redirect->ID, $key, true ) );

        if ( '' !== $label ) {
          return $label;
        }
      }

      return (string) $redirect->post_title;
    }

    /**
     * Number of Nested Pages link posts.
     *
     * @return int
     */
    protected function count_redirects() {
      return $this->detect()['links'];
    }

    /**
     * List theme code that reads Nested Pages' options, meta, or link posts. The import
     * leaves those in place, but the cleanup deletes them, so the theme must change first.
     *
     * @param array $report Report, changed in place.
     */
    protected function add_theme_warning( array &$report ) {
      $report['theme_calls'] = ( new PWSS_Theme_Scan_Service() )->find( '/nestedpages_|np-redirect|[\'"]_?np_[a-z_]+[\'"]|\bNestedPages\\\\/' );

      if ( $report['theme_calls'] ) {
        $report['warnings'][] = __( 'The theme reads Nested Pages data (see "Theme code to update"). It keeps working after the import, but the cleanup deletes that data, so change the theme first: for root pages, use pwss_get_post_type_root().', 'presswell-site-structure' );
      }
    }

    /**
     * Warn about roles Nested Pages let sort that can't reorder here.
     *
     * @param array $report Report.
     */
    protected function add_role_warnings( array &$report ) {
      $roles = get_option( 'nestedpages_allowsorting' );

      foreach ( is_array( $roles ) ? $roles : [] as $role_name ) {
        $role = get_role( (string) $role_name );

        if ( $role && ! $role->has_cap( 'edit_others_pages' ) ) {
          /* translators: %s: role name. */
          $report['warnings'][] = sprintf( __( 'Nested Pages let the “%s” role reorder pages. Here reordering needs edit_others_pages; use the pwss_reorder_capability filter to change that.', 'presswell-site-structure' ), $role_name );
        }
      }
    }

    /**
     * Mark a report as failed.
     *
     * @param array  $report  Report.
     * @param string $message Error.
     *
     * @return array
     */
    protected function fail( array $report, $message ) {
      $report['ok'] = false;
      $report['error'] = $message;

      return $report;
    }
  }
}
