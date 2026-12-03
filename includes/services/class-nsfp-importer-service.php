<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_NSFP_Importer_Service' ) ) {
  /**
   * Imports from NS Featured Posts: its post types and limits, and its featured posts.
   *
   * NS Featured Posts marks posts with `_is_ns_featured_post = yes` and keeps its settings
   * in `nsfp_plugin_options`: `nsfp_posttypes`, `nsfp_radio_mode` (one featured post),
   * `nsfp_max_types` with `nsfp_max_posts` (a limit). It has no order, so featured posts
   * are imported newest first, as its widget lists them. Its data is never changed, so
   * theme queries on its meta keep working until they're switched over.
   */
  class PWSS_NSFP_Importer_Service {

    const OPTION = 'nsfp_plugin_options';
    const PLUGIN = 'ns-featured-posts/ns-featured-posts.php';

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
     * Whether NS Featured Posts left settings or featured posts.
     *
     * @return array{options: bool, posts: int, found: bool}
     */
    public function detect() {
      $options = is_array( get_option( self::OPTION, null ) );
      $posts = $this->count_featured();

      return [ 'options' => $options, 'posts' => $posts, 'found' => $options || $posts > 0 ];
    }

    /**
     * Import, or report what an import would do.
     *
     * @param bool $dry_run Only report.
     *
     * @return array Report: `ok`, `dry_run`, `source`, `post_types`, `theme_calls`, `widgets`, `warnings`.
     */
    public function import( $dry_run = true ) {
      $detected = $this->detect();

      if ( ! $detected['found'] ) {
        return [ 'ok' => false, 'error' => __( 'No NS Featured Posts data was found.', 'presswell-site-structure' ) ];
      }

      $options = $this->get_options();
      $warnings = [];
      $types = [];
      $existing = (array) $this->plugin->get_setting( 'featured', [] );
      $service = $this->plugin->get_featured_service();

      foreach ( array_unique( array_merge( $options['post_types'], $this->get_featured_types() ) ) as $post_type ) {
        $object = get_post_type_object( $post_type );

        if ( ! $object || ! $object->show_ui || 'attachment' === $post_type ) {
          continue;
        }

        $limit = 0;

        if ( in_array( $post_type, $options['radio'], true ) ) {
          $limit = 1;
        } elseif ( in_array( $post_type, $options['max_types'], true ) ) {
          $limit = $options['max'];
        }

        if ( isset( $existing[ $post_type ] ) ) {
          $limit = (int) $existing[ $post_type ]['limit'];
        }

        $ids = $this->get_featured_ids( $post_type );
        $already = array_values( array_filter( $ids, [ $service, 'is_featured' ] ) );
        $new = array_values( array_diff( $ids, $already ) );
        $room = $limit > 0 ? max( 0, $limit - count( $service->get_ids( $post_type ) ) ) : count( $new );
        $skipped = array_slice( $new, $room );
        $new = array_slice( $new, 0, $room );

        if ( $skipped ) {
          /* translators: 1: number of posts, 2: post type name, 3: limit. */
          $warnings[] = sprintf( _n( '%2$s: %1$d featured post was left out, as the limit is %3$d. The newest were kept.', '%2$s: %1$d featured posts were left out, as the limit is %3$d. The newest were kept.', count( $skipped ), 'presswell-site-structure' ), count( $skipped ), $object->labels->name, $limit );
        }

        $types[ $post_type ] = [
          'label' => $object->labels->name,
          'limit' => $limit,
          'posts' => count( $new ),
          'already' => count( $already ),
          'skipped' => count( $skipped ),
          'ids' => $new,
        ];
      }

      if ( ! function_exists( 'is_plugin_active' ) ) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
      }

      if ( is_plugin_active( self::PLUGIN ) ) {
        $warnings[] = __( 'NS Featured Posts is still active. Deactivate it after importing, so the list has one star column.', 'presswell-site-structure' );
      }

      $report = [
        'ok' => true,
        'dry_run' => (bool) $dry_run,
        'source' => 'nsfp',
        'post_types' => array_map( static function( $row ) {
          unset( $row['ids'] );
          return $row;
        }, $types ),
        'theme_calls' => $this->find_theme_calls(),
        'widgets' => $this->count_widgets(),
        'warnings' => $warnings,
      ];

      if ( $report['theme_calls'] ) {
        $report['warnings'][] = __( 'Theme queries still read NS Featured Posts\' meta key (listed below). Replace them with \'pwss_featured\' => true, or they stop following changes made here.', 'presswell-site-structure' );
      }

      if ( $report['widgets'] ) {
        $report['warnings'][] = __( 'NS Featured Posts widgets are in use; replace them with the Featured Posts block.', 'presswell-site-structure' );
      }

      if ( empty( $types ) ) {
        $report['warnings'][] = __( 'None of its post types are registered on this site.', 'presswell-site-structure' );
      }

      if ( $dry_run ) {
        return $report;
      }

      $all = get_option( PWSS::SETTINGS_KEY, [] );
      $all = is_array( $all ) ? $all : [];
      $all['features']['featured'] = true;

      foreach ( $types as $post_type => $row ) {
        // NS Featured Posts had no order (its widget listed by date), so manual order starts
        // off; a type already set up here keeps its choice.
        $all['featured'][ $post_type ] = [
          'limit' => $row['limit'],
          'manual_order' => isset( $existing[ $post_type ] ) && $service->is_manually_ordered( $post_type ),
        ];
      }

      $this->plugin->replace_settings( $all );

      // Newly featured posts go after the ones already featured here.
      foreach ( $types as $post_type => $row ) {
        $start = count( $service->get_ids( $post_type ) );
        $positions = [];

        foreach ( $row['ids'] as $index => $post_id ) {
          $positions[ $post_id ] = $start + $index;
        }

        $service->write_positions( $positions );
      }

      update_option( PWSS::OPTION_NSFP_IMPORT_REPORT, array_merge( $report, [ 'time' => time() ] ), false );

      return $report;
    }

    /**
     * NS Featured Posts' settings, with its defaults for missing keys. Its post type lists
     * were keyed arrays before version 1.4.3, and lists of names since.
     *
     * @return array{post_types: string[], radio: string[], max_types: string[], max: int}
     */
    protected function get_options() {
      $stored = get_option( self::OPTION, [] );
      $stored = is_array( $stored ) ? $stored : [];

      $list = static function( $value ) {
        $value = (array) $value;

        if ( array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
          $value = array_keys( array_filter( $value ) );
        }

        return array_values( array_filter( array_map( 'sanitize_key', array_map( 'strval', $value ) ) ) );
      };

      return [
        'post_types' => $list( array_key_exists( 'nsfp_posttypes', $stored ) ? $stored['nsfp_posttypes'] : [ 'post' ] ),
        'radio' => $list( isset( $stored['nsfp_radio_mode'] ) ? $stored['nsfp_radio_mode'] : [] ),
        'max_types' => $list( isset( $stored['nsfp_max_types'] ) ? $stored['nsfp_max_types'] : [] ),
        'max' => isset( $stored['nsfp_max_posts'] ) ? absint( $stored['nsfp_max_posts'] ) : 3,
      ];
    }

    /**
     * Posts NS Featured Posts marked, newest first (trashed ones left out).
     *
     * @param string $post_type Post type name.
     *
     * @return int[]
     */
    protected function get_featured_ids( $post_type ) {
      global $wpdb;

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time import read.
      return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = 'yes' WHERE p.post_type = %s AND p.post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) ORDER BY p.post_date DESC, p.ID DESC", PWSS::NSFP_META_KEY, $post_type ) ) );
    }

    /**
     * Post types that have posts NS Featured Posts marked.
     *
     * @return string[]
     */
    protected function get_featured_types() {
      global $wpdb;

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time import scan.
      return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT p.post_type FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = 'yes' WHERE p.post_status NOT IN ( 'trash', 'auto-draft', 'inherit' )", PWSS::NSFP_META_KEY ) ) );
    }

    /**
     * Posts marked as featured by NS Featured Posts.
     *
     * @return int
     */
    protected function count_featured() {
      global $wpdb;

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time import check.
      return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT( DISTINCT post_id ) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = 'yes'", PWSS::NSFP_META_KEY ) );
    }

    /**
     * Theme files that read NS Featured Posts' meta key.
     *
     * @return string[] `path:line` entries, relative to the themes directory.
     */
    protected function find_theme_calls() {
      return ( new PWSS_Theme_Scan_Service() )->find( '/' . preg_quote( PWSS::NSFP_META_KEY, '/' ) . '/' );
    }

    /**
     * Active NS Featured Posts widgets.
     *
     * @return int
     */
    protected function count_widgets() {
      $widgets = get_option( 'widget_nsfp-featured-post-widget', [] );

      return is_array( $widgets ) ? count( array_filter( array_keys( $widgets ), 'is_int' ) ) : 0;
    }
  }
}
