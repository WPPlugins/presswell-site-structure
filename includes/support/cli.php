<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * CLI command registration.
 */

if ( ! function_exists( 'pwss_register_cli_commands' ) ) {
  /**
   * Register WP-CLI commands when available.
   */
  function pwss_register_cli_commands() {
    if ( ! defined( 'WP_CLI' ) || ! constant( 'WP_CLI' ) ) {
      return;
    }

    if ( ! function_exists( 'presswell_site_structure' ) || ! class_exists( 'WP_CLI' ) ) {
      return;
    }

    $cli_class = 'WP_CLI';
    $cli_add_command = static function( $name, $callback ) use ( $cli_class ) {
      call_user_func( [ $cli_class, 'add_command' ], $name, $callback );
    };
    $cli_log = static function( $message ) use ( $cli_class ) {
      call_user_func( [ $cli_class, 'log' ], $message );
    };
    $cli_error = static function( $message ) use ( $cli_class ) {
      call_user_func( [ $cli_class, 'error' ], $message );
    };

    /**
     * List post type root pages, recomputing their paths.
     *
     * ## OPTIONS
     *
     * [--flush=<bool>]
     * : Flush rewrite rules when a path changed.
     * ---
     * default: 'true'
     * ---
     */
    $cli_add_command(
      'pwss roots',
      function( $args, $assoc_args ) use ( $cli_log, $cli_error ) {
        $result = presswell_site_structure()->run_roots_cli( $assoc_args );

        if ( empty( $result['ok'] ) ) {
          $cli_error( isset( $result['error'] ) ? $result['error'] : 'Could not read root pages.' );
          return;
        }

        if ( empty( $result['roots'] ) ) {
          $cli_log( 'No root pages assigned.' );
          return;
        }

        foreach ( $result['roots'] as $row ) {
          $cli_log( sprintf( '%s: page %d, /%s/ (%s)', $row['post_type'], $row['page_id'], $row['path'], $row['status'] ) );
        }

        $cli_log( ! empty( $result['changed'] ) ? 'Paths changed; rewrite rules flushed.' : 'Paths unchanged.' );
      }
    );

    $print_report = static function( array $report ) use ( $cli_log ) {
      foreach ( $report as $key => $value ) {
        if ( in_array( $key, [ 'ok', 'time', 'warnings', 'error', 'menu_preview', 'urls' ], true ) ) {
          continue;
        }

        $cli_log( $key . ': ' . ( is_array( $value ) ? wp_json_encode( $value ) : var_export( $value, true ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- CLI output.
      }

      // The import dry run's menu preview: only rows that change, after the import and its first sync.
      if ( ! empty( $report['menu_preview'] ) ) {
        $preview = $report['menu_preview'];
        $cli_log( 'Menu "' . $preview['menu'] . '"' . ( $preview['sync'] ? '' : ' (sync stays off)' ) . ': ' . wp_json_encode( $preview['counts'] ) );

        foreach ( [ 'after', 'before' ] as $side ) {
          foreach ( $preview[ $side ] as $row ) {
            $marks = 'after' === $side ? array_diff( $row['marks'], [ 'removed' ] ) : array_intersect( $row['marks'], [ 'removed' ] );

            if ( $marks ) {
              $cli_log( '  ' . str_repeat( '  ', $row['depth'] ) . $row['label'] . ' [' . implode( ', ', $marks ) . '] ' . $row['url'] );
            }
          }
        }
      }

      foreach ( isset( $report['urls'] ) ? (array) $report['urls'] : [] as $row ) {
        $cli_log( 'URLs of ' . $row['label'] . ( $row['changed'] ? '' : ': unchanged' ) );

        if ( $row['changed'] ) {
          $cli_log( '  archive: ' . ( '' !== $row['archive'][0] ? $row['archive'][0] : '—' ) . ' → ' . ( '' !== $row['archive'][1] ? $row['archive'][1] : '—' ) );
          $cli_log( '  e.g. ' . $row['example'][0] . ' → ' . $row['example'][1] . ' (' . $row['posts'] . ' posts)' );
        }
      }

      foreach ( isset( $report['warnings'] ) ? (array) $report['warnings'] : [] as $warning ) {
        $cli_log( 'Note: ' . $warning );
      }
    };

    /**
     * Import Nested Pages data. Dry run by default.
     *
     * ## OPTIONS
     *
     * [--dry-run=<bool>]
     * : Only report what would change.
     * ---
     * default: 'true'
     * ---
     */
    $cli_add_command(
      'pwss import',
      function( $args, $assoc_args ) use ( $cli_log, $cli_error, $print_report ) {
        $report = presswell_site_structure()->run_import_cli( $assoc_args );

        if ( empty( $report['ok'] ) ) {
          $cli_error( isset( $report['error'] ) ? $report['error'] : 'Import failed.' );
          return;
        }

        $print_report( $report );
        $cli_log( ! empty( $report['dry_run'] ) ? 'Dry run: nothing changed. Run with --dry-run=false to import.' : 'Import complete.' );
      }
    );

    /**
     * Undo the Nested Pages import: restore the menu and settings from before it, and
     * delete the page settings it copied. Available until the cleanup runs.
     */
    $cli_add_command(
      'pwss import-undo',
      function( $args, $assoc_args ) use ( $cli_log, $cli_error, $print_report ) {
        $report = presswell_site_structure()->run_import_undo_cli();

        if ( empty( $report['ok'] ) ) {
          $cli_error( isset( $report['error'] ) ? $report['error'] : 'Undo failed.' );
          return;
        }

        $print_report( $report );
        $cli_log( 'Import undone.' );
      }
    );

    /**
     * Delete Nested Pages leftovers after an import. Dry run by default.
     *
     * ## OPTIONS
     *
     * [--dry-run=<bool>]
     * : Only report what would be deleted.
     * ---
     * default: 'true'
     * ---
     */
    $cli_add_command(
      'pwss import-cleanup',
      function( $args, $assoc_args ) use ( $cli_log, $cli_error, $print_report ) {
        $report = presswell_site_structure()->run_import_cleanup_cli( $assoc_args );

        if ( empty( $report['ok'] ) ) {
          $cli_error( isset( $report['error'] ) ? $report['error'] : 'Cleanup failed.' );
          return;
        }

        $print_report( $report );
        $cli_log( ! empty( $report['dry_run'] ) ? 'Dry run: nothing deleted. Run with --dry-run=false to delete.' : 'Nested Pages data deleted.' );
      }
    );

    /**
     * Import post order within terms from Reorder by Term. Dry run by default.
     *
     * ## OPTIONS
     *
     * [--dry-run=<bool>]
     * : Only report what would be imported.
     * ---
     * default: 'true'
     * ---
     */
    $cli_add_command(
      'pwss import-reorder-by-term',
      function( $args, $assoc_args ) use ( $cli_log, $print_report ) {
        $report = presswell_site_structure()->run_rbt_import_cli( $assoc_args );

        $print_report( $report );
        $cli_log( ! empty( $report['dry_run'] ) ? 'Dry run: nothing changed. Run with --dry-run=false to import.' : 'Post order imported.' );
      }
    );

    /**
     * Import Breadcrumb NavXT settings into the breadcrumb settings, and list where the
     * theme and content still use NavXT. Dry run by default.
     *
     * ## OPTIONS
     *
     * [--dry-run=<bool>]
     * : Only report what would change.
     * ---
     * default: 'true'
     * ---
     */
    $cli_add_command(
      'pwss import-navxt',
      function( $args, $assoc_args ) use ( $cli_log, $cli_error ) {
        $report = presswell_site_structure()->run_navxt_import_cli( $assoc_args );

        if ( empty( $report['ok'] ) ) {
          $cli_error( isset( $report['error'] ) ? $report['error'] : 'Import failed.' );
          return;
        }

        $cli_log( 'Breadcrumb settings:' );
        foreach ( $report['breadcrumbs'] as $key => $value ) {
          $cli_log( '  ' . $key . ': ' . ( is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : '"' . $value . '"' ) );
        }

        $cli_log( 'Single post trails:' );
        foreach ( $report['post_types'] as $post_type => $row ) {
          $cli_log( '  ' . $post_type . ': ' . ( '' === $row['taxonomy'] ? 'no term' : $row['taxonomy'] . ( $row['term_parents'] ? ' (with parents)' : '' ) ) );
        }

        foreach ( $report['roots'] as $post_type => $title ) {
          $cli_log( 'Root page for ' . $post_type . ': ' . $title . ' (breadcrumbs and menu highlighting only; URLs unchanged)' );
        }

        foreach ( [ 'theme_calls' => 'Theme calls to replace:', 'blocks' => 'NavXT blocks to replace:' ] as $key => $heading ) {
          if ( ! empty( $report[ $key ] ) ) {
            $cli_log( $heading );
            foreach ( $report[ $key ] as $entry ) {
              $cli_log( '  ' . $entry );
            }
          }
        }

        if ( $report['widgets'] ) {
          $cli_log( 'NavXT widgets in use: ' . $report['widgets'] );
        }

        foreach ( $report['warnings'] as $warning ) {
          $cli_log( 'Note: ' . $warning );
        }

        $cli_log( ! empty( $report['dry_run'] ) ? 'Dry run: nothing changed. Run with --dry-run=false to import.' : 'Breadcrumb settings imported.' );
      }
    );

    /**
     * Import post and term order from other ordering plugins. Dry run by default.
     *
     * Reads Intuitive Custom Post Order, Simple Custom Post Order, Post Types Order,
     * Category Order and Taxonomy Terms Order, and Reorder Posts (Metronet).
     *
     * ## OPTIONS
     *
     * [--dry-run=<bool>]
     * : Only report what would change.
     * ---
     * default: 'true'
     * ---
     */
    $cli_add_command(
      'pwss import-ordering',
      function( $args, $assoc_args ) use ( $cli_log, $cli_error ) {
        $report = presswell_site_structure()->run_order_plugins_import_cli( $assoc_args );

        if ( empty( $report['ok'] ) ) {
          $cli_error( isset( $report['error'] ) ? $report['error'] : 'Import failed.' );
          return;
        }

        $cli_log( 'Found: ' . ( $report['plugins'] ? implode( ', ', $report['plugins'] ) : 'term_order values only' ) );

        foreach ( $report['post_types'] as $post_type => $row ) {
          $cli_log( 'Post type ' . $post_type . ': tree on' . ( $row['front_end'] ? ', order used on the site' : '' ) );
        }

        foreach ( $report['taxonomies'] as $taxonomy => $row ) {
          $cli_log( 'Taxonomy ' . $taxonomy . ': ' . $row['terms'] . ' term positions' . ( $row['front_end'] ? ', order used on the site' : '' ) );
        }

        foreach ( $report['warnings'] as $warning ) {
          $cli_log( 'Note: ' . $warning );
        }

        $cli_log( ! empty( $report['dry_run'] ) ? 'Dry run: nothing changed. Run with --dry-run=false to import.' : 'Order imported.' );
      }
    );

    /**
     * Import from NS Featured Posts: its post types, limits, and featured posts. Dry run
     * by default.
     *
     * ## OPTIONS
     *
     * [--dry-run=<bool>]
     * : Only report what would change.
     * ---
     * default: 'true'
     * ---
     */
    $cli_add_command(
      'pwss import-featured',
      function( $args, $assoc_args ) use ( $cli_log, $cli_error ) {
        $report = presswell_site_structure()->run_nsfp_import_cli( $assoc_args );

        if ( empty( $report['ok'] ) ) {
          $cli_error( isset( $report['error'] ) ? $report['error'] : 'Import failed.' );
          return;
        }

        foreach ( $report['post_types'] as $post_type => $row ) {
          $cli_log( 'Post type ' . $post_type . ': ' . $row['posts'] . ' featured' . ( $row['already'] ? ', ' . $row['already'] . ' already featured' : '' ) . ( $row['limit'] ? ', limit ' . $row['limit'] : '' ) . ( $row['skipped'] ? ', ' . $row['skipped'] . ' over the limit' : '' ) );
        }

        if ( ! empty( $report['theme_calls'] ) ) {
          $cli_log( 'Theme queries to replace:' );
          foreach ( $report['theme_calls'] as $entry ) {
            $cli_log( '  ' . $entry );
          }
        }

        if ( $report['widgets'] ) {
          $cli_log( 'NS Featured Posts widgets in use: ' . $report['widgets'] );
        }

        foreach ( $report['warnings'] as $warning ) {
          $cli_log( 'Note: ' . $warning );
        }

        $cli_log( ! empty( $report['dry_run'] ) ? 'Dry run: nothing changed. Run with --dry-run=false to import.' : 'Featured posts imported.' );
      }
    );

    /**
     * Print a post type's tree.
     *
     * ## OPTIONS
     *
     * [--post_type=<post_type>]
     * : Post type.
     * ---
     * default: page
     * ---
     *
     * [--published]
     * : Only published posts (and their published descendants).
     *
     * [--format=<format>]
     * : `text` (indented) or `json` (nested, as pwss_get_tree() returns it).
     * ---
     * default: text
     * ---
     */
    $cli_add_command(
      'pwss tree',
      function( $args, $assoc_args ) use ( $cli_log, $cli_error ) {
        $post_type = isset( $assoc_args['post_type'] ) ? sanitize_key( $assoc_args['post_type'] ) : 'page';

        if ( ! post_type_exists( $post_type ) ) {
          $cli_error( 'Unknown post type: ' . $post_type );
          return;
        }

        if ( isset( $assoc_args['format'] ) && 'json' === $assoc_args['format'] ) {
          $statuses = empty( $assoc_args['published'] ) ? [ 'publish', 'future', 'draft', 'pending', 'private' ] : [ 'publish' ];
          $cli_log( wp_json_encode( pwss_get_tree( $post_type, [ 'statuses' => $statuses, 'include_links' => true ] ), JSON_PRETTY_PRINT ) );
          return;
        }

        $lines = presswell_site_structure()->get_tree_cli_lines( $post_type, empty( $assoc_args['published'] ) );

        foreach ( $lines ? $lines : [ 'No items.' ] as $line ) {
          $cli_log( $line );
        }
      }
    );

    /**
     * Make sibling order contiguous (0, 1, 2…) in a post type's tree. Dry run by default.
     *
     * ## OPTIONS
     *
     * [--post_type=<post_type>]
     * : Post type.
     * ---
     * default: page
     * ---
     *
     * [--dry-run=<bool>]
     * : Only report what would change.
     * ---
     * default: 'true'
     * ---
     */
    $cli_add_command(
      'pwss renumber',
      function( $args, $assoc_args ) use ( $cli_log, $cli_error ) {
        $post_type = isset( $assoc_args['post_type'] ) ? sanitize_key( $assoc_args['post_type'] ) : 'page';
        $plugin = presswell_site_structure();

        if ( ! in_array( $post_type, $plugin->get_tree_post_types(), true ) ) {
          $cli_error( 'The tree is not enabled for ' . $post_type . '.' );
          return;
        }

        $dry_run = ! isset( $assoc_args['dry-run'] ) || ! in_array( strtolower( (string) $assoc_args['dry-run'] ), [ '0', 'false', 'no' ], true );
        $result = $plugin->renumber_tree( $post_type, $dry_run );

        $cli_log( sprintf( '%d sibling lists, %d posts, %d links %s.', $result['lists'], $result['posts'], $result['links'], $dry_run ? 'would be renumbered' : 'renumbered' ) );

        if ( $dry_run && ( $result['posts'] || $result['links'] ) ) {
          $cli_log( 'Dry run: nothing changed. Run with --dry-run=false to renumber.' );
        } elseif ( ! $dry_run && ( $result['posts'] || $result['links'] ) && $plugin->get_managed_menu_id() > 0 ) {
          $sync = $plugin->run_menu_sync();
          $cli_log( is_wp_error( $sync ) ? 'Menu sync: ' . $sync->get_error_message() : 'Menu synced.' );
        }
      }
    );

    /**
     * Sync the managed menu with the tree now.
     */
    $cli_add_command(
      'pwss sync-menu',
      function() use ( $cli_log, $cli_error ) {
        $result = presswell_site_structure()->run_menu_sync();

        if ( is_wp_error( $result ) ) {
          $cli_error( $result->get_error_message() );
          return;
        }

        $cli_log( 'Menu synced: ' . wp_json_encode( $result ) );
      }
    );
  }
}
add_action( 'plugins_loaded', 'pwss_register_cli_commands', 20 );
