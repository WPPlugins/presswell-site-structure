<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Term_Posts_Query_Service' ) ) {
  /**
   * Loads the posts of one type in one term as a flat tree, in their order within that
   * term. Row details come from the post tree.
   */
  class PWSS_Term_Posts_Query_Service extends PWSS_Tree_Query_Service {

    /**
     * Load the posts in a term, in display order: ordered posts by position, then the
     * rest newest first, which is how the site orders them too.
     *
     * Posts without a stored position get the positions that follow, so the client and
     * the order service see one contiguous list.
     *
     * @param array $scope     `term_taxonomy_id`, `post_type`.
     * @param bool  $use_cache Unused: term lists are small and always read fresh.
     *
     * @return array<int, array> Nodes keyed by post ID, in display order.
     */
    public function load_nodes( $scope, $use_cache = true ) {
      global $wpdb;

      $tt_id = isset( $scope['term_taxonomy_id'] ) ? (int) $scope['term_taxonomy_id'] : 0;
      $post_type = isset( $scope['post_type'] ) ? (string) $scope['post_type'] : '';
      $statuses = $this->get_statuses( $post_type );

      if ( $tt_id < 1 || '' === $post_type || empty( $statuses ) ) {
        return [];
      }

      $table = $this->plugin->get_term_posts_table_name();
      $placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

      // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One lean query per term; the status placeholders are built above and passed with the rest as one array.
      $rows = $wpdb->get_results(
        $wpdb->prepare(
          "SELECT p.ID, p.post_title, p.post_status, p.post_author, p.post_password, o.position FROM {$wpdb->posts} p INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID AND tr.term_taxonomy_id = %d LEFT JOIN %i o ON o.object_id = p.ID AND o.term_taxonomy_id = %d WHERE p.post_type = %s AND p.post_status IN ( {$placeholders} ) ORDER BY o.position IS NULL, o.position ASC, p.post_date DESC, p.ID DESC",
          array_merge( [ $tt_id, $table, $tt_id, $post_type ], $statuses )
        ),
        ARRAY_A
      );
      // phpcs:enable

      $nodes = [];
      $next = 0;

      foreach ( (array) $rows as $row ) {
        $id = (int) $row['ID'];
        $order = null === $row['position'] ? $next : (int) $row['position'];
        $next = max( $next, $order ) + 1;

        $nodes[ $id ] = [
          'id' => $id,
          'parent' => 0,
          'raw_parent' => 0,
          'order' => $order,
          'title' => (string) $row['post_title'],
          'status' => (string) $row['post_status'],
          'author' => (int) $row['post_author'],
          'flags' => '' !== (string) $row['post_password'] ? PWSS::TREE_FLAG_PASSWORD : 0,
          'stored' => null !== $row['position'],
        ];
      }

      return $nodes;
    }
  }
}
