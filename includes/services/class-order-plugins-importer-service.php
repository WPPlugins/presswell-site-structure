<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Order_Plugins_Importer_Service' ) ) {
  /**
   * Imports from drag-and-drop ordering plugins: Intuitive Custom Post Order, Simple
   * Custom Post Order, Post Types Order, Category Order and Taxonomy Terms Order, and
   * Metronet's Reorder Posts.
   *
   * Post order needs no copying: those plugins store it in `menu_order`, as the tree does.
   * The import turns on a tree (and "use order on site") for the post types they ordered.
   * Term order lives in a `term_order` column they add to `wp_terms`; it's copied to
   * `_pwss_order` term meta per sibling list, and term ordering is turned on. Their data
   * is never changed.
   */
  class PWSS_Order_Plugins_Importer_Service {

    const PLUGINS = [
      'icpo' => [ 'Intuitive Custom Post Order', 'intuitive-custom-post-order/intuitive-custom-post-order.php', 'hicpo_options' ],
      'scpo' => [ 'Simple Custom Post Order', 'simple-custom-post-order/simple-custom-post-order.php', 'scporder_options' ],
      'pto' => [ 'Post Types Order', 'post-types-order/post-types-order.php', 'cpto_options' ],
      'tto' => [ 'Category Order and Taxonomy Terms Order', 'taxonomy-terms-order/taxonomy-terms-order.php', 'tto_options' ],
      'mrp' => [ 'Reorder Posts (Metronet)', 'metronet-reorder-posts/index.php', 'metronet-reorder-posts' ],
    ];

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
     * Which ordering plugins left settings, and whether `wp_terms.term_order` exists.
     *
     * @return array{plugins: array<string, array>, term_order: bool, found: bool}
     */
    public function detect() {
      $plugins = [];

      foreach ( self::PLUGINS as $key => $plugin ) {
        $options = get_option( $plugin[2], null );

        if ( is_array( $options ) ) {
          $plugins[ $key ] = $options;
        }
      }

      $term_order = $this->has_term_order_column();

      return [
        'plugins' => $plugins,
        'term_order' => $term_order,
        'found' => ! empty( $plugins ) || ( $term_order && $this->count_ordered_terms() > 0 ),
      ];
    }

    /**
     * Import, or report what an import would do.
     *
     * @param bool $dry_run Only report.
     *
     * @return array Report: `ok`, `dry_run`, `source`, `plugins`, `post_types`, `taxonomies`, `warnings`.
     */
    public function import( $dry_run = true ) {
      $detected = $this->detect();

      if ( ! $detected['found'] ) {
        return [ 'ok' => false, 'error' => __( 'No data from a post or term ordering plugin was found.', 'presswell-site-structure' ) ];
      }

      $options = $detected['plugins'];
      $warnings = [];
      $post_types = $this->find_post_types( $options, $warnings );
      $taxonomies = $detected['term_order'] ? $this->find_taxonomies( $options ) : [];
      $positions = [];

      foreach ( array_keys( $taxonomies ) as $taxonomy ) {
        $positions[ $taxonomy ] = $this->term_positions( $taxonomy );
        $taxonomies[ $taxonomy ]['terms'] = count( $positions[ $taxonomy ] );
      }

      if ( ! function_exists( 'is_plugin_active' ) ) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
      }

      foreach ( self::PLUGINS as $plugin ) {
        if ( is_plugin_active( $plugin[1] ) ) {
          /* translators: %s: plugin name. */
          $warnings[] = sprintf( __( 'Deactivate %s after importing: it also re-sorts queries.', 'presswell-site-structure' ), $plugin[0] );
        }
      }

      $report = [
        'ok' => true,
        'dry_run' => (bool) $dry_run,
        'source' => 'ordering',
        'plugins' => array_values( array_map( static function( $key ) {
          return self::PLUGINS[ $key ][0];
        }, array_keys( $options ) ) ),
        'post_types' => $post_types,
        'taxonomies' => $taxonomies,
        'warnings' => $warnings,
      ];

      if ( $dry_run ) {
        return $report;
      }

      foreach ( $positions as $term_positions ) {
        foreach ( $term_positions as $term_id => $position ) {
          update_term_meta( $term_id, PWSS::META_TERM_ORDER, $position );
        }
      }

      if ( ! empty( $positions ) ) {
        wp_cache_set_terms_last_changed();
      }

      $settings = get_option( PWSS::SETTINGS_KEY, [] );
      $settings = is_array( $settings ) ? $settings : [];

      foreach ( $post_types as $post_type => $row ) {
        $current = isset( $settings['post_types'][ $post_type ] ) ? $settings['post_types'][ $post_type ] : [];
        $settings['post_types'][ $post_type ] = array_merge( [ 'replace_list' => is_post_type_hierarchical( $post_type ), 'nesting' => is_post_type_hierarchical( $post_type ), 'max_depth' => 0, 'thumbnails' => false ], $current, [
          'enabled' => true,
          'apply_front_end' => $row['front_end'] || ! empty( $current['apply_front_end'] ),
        ] );
      }

      foreach ( $taxonomies as $taxonomy => $row ) {
        $current = isset( $settings['taxonomies'][ $taxonomy ] ) ? $settings['taxonomies'][ $taxonomy ] : [];
        $settings['taxonomies'][ $taxonomy ] = array_merge( [ 'replace_list' => true, 'order_posts' => false, 'posts_front_end' => false ], $current, [
          'enabled' => true,
          'apply_front_end' => $row['front_end'] || ! empty( $current['apply_front_end'] ),
        ] );
      }

      $this->plugin->replace_settings( $settings );
      update_option( PWSS::OPTION_ORDER_PLUGINS_IMPORT_REPORT, array_merge( $report, [ 'time' => time() ] ), false );

      return $report;
    }

    /**
     * Post types the plugins ordered: the explicit lists of ICPO and SCPO, with Post
     * Types Order's "auto sort" every type with a custom order (unless hidden there), and
     * the types turned on in Reorder Posts.
     *
     * @param array    $options  Plugin options by key.
     * @param string[] $warnings Report warnings, added to.
     *
     * @return array<string, array{label: string, front_end: bool}>
     */
    protected function find_post_types( array $options, array &$warnings = [] ) {
      global $wpdb;

      // Post type => whether the source sorted it on the site.
      $found = [];

      foreach ( [ 'icpo', 'scpo' ] as $key ) {
        foreach ( isset( $options[ $key ]['objects'] ) ? (array) $options[ $key ]['objects'] : [] as $post_type ) {
          $found[ (string) $post_type ] = true;
        }
      }

      // Reorder Posts sorts a type on the site only when its "Menu Order" setting says so.
      $metronet = isset( $options['mrp'] ) ? $options['mrp'] : [];
      foreach ( isset( $metronet['post_types'] ) ? (array) $metronet['post_types'] : [] as $post_type => $state ) {
        if ( 'on' !== $state ) {
          continue;
        }

        $sort = isset( $metronet['menu_order'][ $post_type ] ) ? (array) $metronet['menu_order'][ $post_type ] : [];
        $front_end = isset( $sort['orderby'] ) && 'menu_order' === $sort['orderby'];
        $found[ (string) $post_type ] = ! empty( $found[ (string) $post_type ] ) || $front_end;

        if ( $front_end && isset( $sort['order'] ) && 'DESC' === strtoupper( (string) $sort['order'] ) && post_type_exists( $post_type ) ) {
          /* translators: %s: post type name. */
          $warnings[] = sprintf( __( 'Reorder Posts listed %s in reverse order on the site. Here the order runs first to last, so check those lists.', 'presswell-site-structure' ), get_post_type_object( $post_type )->labels->name );
        }
      }

      if ( isset( $options['pto'] ) && '1' === (string) ( isset( $options['pto']['autosort'] ) ? $options['pto']['autosort'] : '' ) ) {
        $hidden = isset( $options['pto']['show_reorder_interfaces'] ) ? (array) $options['pto']['show_reorder_interfaces'] : [];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time import scan.
        $ordered = $wpdb->get_col( "SELECT DISTINCT post_type FROM {$wpdb->posts} WHERE menu_order <> 0 AND post_status NOT IN ( 'trash', 'auto-draft', 'inherit' )" );

        foreach ( $ordered as $post_type ) {
          $slug = 'post' === $post_type ? 'edit.php' : 'edit.php?post_type=' . $post_type;

          if ( ! isset( $hidden[ $slug ] ) || 'hide' !== $hidden[ $slug ] ) {
            $found[ (string) $post_type ] = true;
          }
        }
      }

      $rows = [];

      foreach ( $found as $post_type => $sorted ) {
        $object = get_post_type_object( $post_type );

        if ( ! $object || ! $object->show_ui || 'attachment' === $post_type ) {
          continue;
        }

        $rows[ $post_type ] = [ 'label' => $object->labels->name, 'front_end' => $sorted && ! $object->hierarchical ];
      }

      return $rows;
    }

    /**
     * Taxonomies with a term order: ICPO's and SCPO's lists, and any taxonomy with
     * `term_order` values (Taxonomy Terms Order orders every taxonomy).
     *
     * @param array $options Plugin options by key.
     *
     * @return array<string, array{label: string, front_end: bool}>
     */
    protected function find_taxonomies( array $options ) {
      global $wpdb;

      $listed = [];

      foreach ( [ 'icpo', 'scpo' ] as $key ) {
        foreach ( isset( $options[ $key ]['tags'] ) ? (array) $options[ $key ]['tags'] : [] as $taxonomy ) {
          $listed[ (string) $taxonomy ] = true;
        }
      }

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time import scan.
      $ordered = $wpdb->get_col( "SELECT DISTINCT tt.taxonomy FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE t.term_order <> 0" );
      $autosort = isset( $options['tto']['autosort'] ) && '1' === (string) $options['tto']['autosort'];
      $rows = [];

      foreach ( array_unique( array_merge( array_keys( $listed ), $ordered ) ) as $taxonomy ) {
        $object = get_taxonomy( $taxonomy );

        if ( ! $object || ! $object->show_ui || in_array( $taxonomy, [ 'nav_menu', 'link_category', 'post_format' ], true ) ) {
          continue;
        }

        $rows[ $taxonomy ] = [
          'label' => $object->labels->name,
          // ICPO and SCPO always sort their taxonomies on the site; TTO when "auto sort" is on.
          'front_end' => isset( $listed[ $taxonomy ] ) || $autosort || empty( array_diff_key( $options, [ 'mrp' => true ] ) ),
          'terms' => 0,
        ];
      }

      return $rows;
    }

    /**
     * Each term's position among its siblings, by `term_order` then name.
     *
     * @param string $taxonomy Taxonomy name.
     *
     * @return array<int, int> Term ID => position.
     */
    protected function term_positions( $taxonomy ) {
      global $wpdb;

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time import read.
      $rows = $wpdb->get_results( $wpdb->prepare( "SELECT t.term_id, t.name, t.term_order, tt.parent FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE tt.taxonomy = %s", $taxonomy ), ARRAY_A );
      $siblings = [];

      foreach ( (array) $rows as $row ) {
        $siblings[ (int) $row['parent'] ][] = $row;
      }

      $positions = [];

      foreach ( $siblings as $list ) {
        usort( $list, static function( $a, $b ) {
          $by_order = (int) $a['term_order'] - (int) $b['term_order'];

          return 0 !== $by_order ? $by_order : strcasecmp( $a['name'], $b['name'] );
        } );

        foreach ( $list as $index => $row ) {
          $positions[ (int) $row['term_id'] ] = $index;
        }
      }

      return $positions;
    }

    /**
     * Whether `wp_terms` has the `term_order` column these plugins add.
     *
     * @return bool
     */
    protected function has_term_order_column() {
      global $wpdb;

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time import check.
      return (bool) $wpdb->get_var( "SHOW COLUMNS FROM {$wpdb->terms} LIKE 'term_order'" );
    }

    /**
     * Terms with a non-zero `term_order`.
     *
     * @return int
     */
    protected function count_ordered_terms() {
      global $wpdb;

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time import check.
      return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->terms} WHERE term_order <> 0" );
    }
  }
}
