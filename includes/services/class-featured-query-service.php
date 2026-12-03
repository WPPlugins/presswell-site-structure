<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Featured_Query_Service' ) ) {
  /**
   * Loads a post type's featured posts as a flat tree, in their featured order, for the
   * arrange screen. Row details come from the post tree.
   */
  class PWSS_Featured_Query_Service extends PWSS_Tree_Query_Service {

    /**
     * Load the featured posts of a type, in order. Positions are made contiguous, so the
     * client and the order service see one list.
     *
     * @param string $post_type Post type name.
     * @param bool   $use_cache Unused: featured lists are small and always read fresh.
     *
     * @return array<int, array> Nodes keyed by post ID, in display order.
     */
    public function load_nodes( $post_type, $use_cache = true ) {
      global $wpdb;

      $post_type = (string) $post_type;
      $statuses = $this->get_statuses( $post_type );

      if ( '' === $post_type || empty( $statuses ) ) {
        return [];
      }

      $placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
      // The order they're shown in: by hand, else the site's tree order, else newest first.
      if ( $this->plugin->get_featured_service()->is_manually_ordered( $post_type ) ) {
        $order = 'position ASC, p.post_date DESC';
      } elseif ( $this->plugin->is_tree_order_applied( $post_type ) ) {
        $order = 'p.menu_order ASC, p.post_date DESC';
      } else {
        $order = 'p.post_date DESC';
      }

      // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,PluginCheck.Security.DirectDB.UnescapedDBParameter -- One lean query per list; the status placeholders are built above and passed with the rest as one array, and $order is one of the fixed clauses above.
      $rows = $wpdb->get_results(
        $wpdb->prepare(
          "SELECT p.ID, p.post_title, p.post_status, p.post_author, p.post_password, CAST( m.meta_value AS SIGNED ) AS position FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = %s AND p.post_status IN ( {$placeholders} ) ORDER BY {$order}, p.ID DESC",
          array_merge( [ PWSS::META_FEATURED, $post_type ], $statuses )
        ),
        ARRAY_A
      );
      // phpcs:enable

      $nodes = [];

      foreach ( (array) $rows as $row ) {
        $id = (int) $row['ID'];

        if ( isset( $nodes[ $id ] ) ) {
          continue;
        }

        $nodes[ $id ] = [
          'id' => $id,
          'parent' => 0,
          'raw_parent' => 0,
          // Stored positions can have gaps; the order service compares against these.
          'order' => count( $nodes ),
          'stored_order' => (int) $row['position'],
          'title' => (string) $row['post_title'],
          'status' => (string) $row['post_status'],
          'author' => (int) $row['post_author'],
          'flags' => '' !== (string) $row['post_password'] ? PWSS::TREE_FLAG_PASSWORD : 0,
        ];
      }

      return $nodes;
    }
  }
}
