<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Reorder_By_Term_Importer_Service' ) ) {
  /**
   * Imports post order within terms from the Reorder by Term plugin.
   *
   * Reorder by Term keeps one post meta value per post per term,
   * `_reorder_term_{taxonomy}_{term slug}`, holding the post's position. Positions are
   * rebuilt per post type from those values (ties by title, as Reorder by Term sorts),
   * then written to the term order table. The plugin's meta is left in place, so theme
   * queries that read it keep working until they are switched over.
   */
  class PWSS_Reorder_By_Term_Importer_Service {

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
     * Whether Reorder by Term is active.
     *
     * @return bool
     */
    public function is_active() {
      return function_exists( 'reorder_by_term_instantiate' ) || class_exists( 'Reorder_By_Term' );
    }

    /**
     * Number of Reorder by Term meta keys (one per ordered term).
     *
     * @return int
     */
    public function count_keys() {
      return count( $this->get_meta_keys() );
    }

    /**
     * Import, or report what an import would do.
     *
     * @param bool $dry_run Only report.
     *
     * @return array Report: `ok`, `dry_run`, `terms`, `posts`, `skipped`, `taxonomies`, `warnings`.
     */
    public function import( $dry_run = true ) {
      $report = [
        'source' => 'reorder_by_term',
        'ok' => true,
        'dry_run' => (bool) $dry_run,
        'terms' => 0,
        'posts' => 0,
        'skipped' => [],
        'ignored' => [],
        'taxonomies' => [],
        'warnings' => [],
      ];

      if ( $this->is_active() ) {
        $report['warnings'][] = __( 'Reorder by Term is still active. Orders changed there after the import are not copied; deactivate it once your theme no longer needs it.', 'presswell-site-structure' );
      }

      $keys = $this->get_meta_keys();

      if ( empty( $keys ) ) {
        $report['warnings'][] = __( 'No Reorder by Term data was found.', 'presswell-site-structure' );

        return $report;
      }

      if ( ! $dry_run ) {
        $this->plugin->ensure_term_posts_schema();
      }

      foreach ( $keys as $key ) {
        $term = $this->resolve_term( $key );

        if ( ! $term ) {
          $report['skipped'][] = $key;
          continue;
        }

        // Menus, link categories, and formats aren't term lists editors order posts in;
        // menu order is the menu sync's.
        $object = get_taxonomy( $term->taxonomy );
        if ( ! $object || ! $object->show_ui || in_array( $term->taxonomy, [ 'nav_menu', 'link_category', 'post_format' ], true ) ) {
          $report['ignored'][] = $key;
          continue;
        }

        $positions = $this->get_positions( $key, $term );

        if ( empty( $positions ) ) {
          continue;
        }

        $report['terms']++;
        $report['posts'] += count( $positions );
        $report['taxonomies'][ $term->taxonomy ] = true;

        if ( ! $dry_run ) {
          $writer = $this->plugin->get_term_posts_order_service();
          $writer->set_scope( [ 'term_taxonomy_id' => (int) $term->term_taxonomy_id ] );
          $writer->write_positions( $positions );
        }
      }

      $report['taxonomies'] = array_keys( $report['taxonomies'] );

      if ( ! $dry_run ) {
        $this->plugin->enable_term_posts_ordering( $report['taxonomies'] );
        update_option( PWSS::OPTION_RBT_IMPORT_REPORT, array_merge( $report, [ 'time' => time() ] ), false );
      }

      return $report;
    }

    /**
     * Distinct Reorder by Term meta keys.
     *
     * @return string[]
     */
    protected function get_meta_keys() {
      global $wpdb;

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time import scan.
      return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( PWSS::RBT_META_PREFIX ) . '%' ) ) );
    }

    /**
     * The term a meta key belongs to. Taxonomy names can contain underscores, so the
     * longest registered taxonomy that prefixes the key wins.
     *
     * @param string $key Meta key.
     *
     * @return WP_Term|null
     */
    protected function resolve_term( $key ) {
      $rest = substr( $key, strlen( PWSS::RBT_META_PREFIX ) );
      $taxonomies = get_taxonomies();

      usort( $taxonomies, static function( $a, $b ) {
        return strlen( $b ) - strlen( $a );
      } );

      foreach ( $taxonomies as $taxonomy ) {
        if ( 0 !== strpos( $rest, $taxonomy . '_' ) ) {
          continue;
        }

        $term = get_term_by( 'slug', substr( $rest, strlen( $taxonomy ) + 1 ), $taxonomy );

        if ( $term instanceof WP_Term ) {
          return $term;
        }
      }

      return null;
    }

    /**
     * Positions for the posts still in the term, numbered per post type.
     *
     * @param string  $key  Meta key.
     * @param WP_Term $term Term.
     *
     * @return array<int, int> Post ID => position.
     */
    protected function get_positions( $key, WP_Term $term ) {
      global $wpdb;

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time import read.
      $rows = $wpdb->get_results(
        $wpdb->prepare(
          "SELECT p.ID, p.post_type, p.post_title, pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID AND tr.term_taxonomy_id = %d WHERE pm.meta_key = %s AND p.post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) ORDER BY pm.meta_value + 0 ASC, p.post_title ASC",
          (int) $term->term_taxonomy_id,
          $key
        ),
        ARRAY_A
      );

      $by_type = [];
      foreach ( (array) $rows as $row ) {
        $by_type[ $row['post_type'] ][] = $row;
      }

      // Rows come sorted as Reorder by Term's `meta_value_num title` query sorts them, ties
      // included: by the database's collation, which orders punctuation unlike PHP.
      $positions = [];
      foreach ( $by_type as $type_rows ) {
        foreach ( $type_rows as $index => $row ) {
          $positions[ (int) $row['ID'] ] = $index;
        }
      }

      return $positions;
    }
  }
}
