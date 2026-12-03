<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Term_Tree_Query_Service' ) ) {
  /**
   * Loads a taxonomy's terms as tree nodes, in the same shape as the post tree, so the
   * order service and tree script work with them unchanged.
   */
  class PWSS_Term_Tree_Query_Service extends PWSS_Tree_Query_Service {

    /**
     * Order reported for terms that have never been ordered: after every ordered term.
     */
    const UNORDERED = 2147483647;

    /**
     * Load every term of a taxonomy, ordered by tree order, then name.
     *
     * @param string $taxonomy  Taxonomy name.
     * @param bool   $use_cache Whether a cached copy may be returned. Saves pass false.
     *
     * @return array<int, array> Nodes keyed by term ID, in display order.
     */
    public function load_nodes( $taxonomy, $use_cache = true ) {
      global $wpdb;

      $cache_key = 'terms:' . $taxonomy . ':' . wp_cache_get_last_changed( 'terms' );

      if ( $use_cache ) {
        $cached = wp_cache_get( $cache_key, PWSS::CACHE_GROUP );

        if ( is_array( $cached ) ) {
          return $cached;
        }
      }

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One lean query for the whole taxonomy, cached above against terms last_changed.
      $rows = $wpdb->get_results(
        $wpdb->prepare(
          "SELECT t.term_id, t.name, tt.parent, tt.count, tm.meta_value AS term_order FROM {$wpdb->terms} t INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id LEFT JOIN {$wpdb->termmeta} tm ON tm.term_id = t.term_id AND tm.meta_key = %s WHERE tt.taxonomy = %s",
          PWSS::META_TERM_ORDER,
          $taxonomy
        ),
        ARRAY_A
      );

      $nodes = [];
      foreach ( (array) $rows as $row ) {
        $id = (int) $row['term_id'];
        $order = null === $row['term_order'] || '' === $row['term_order'] ? self::UNORDERED : (int) $row['term_order'];

        $nodes[ $id ] = [
          'id' => $id,
          'parent' => (int) $row['parent'],
          'raw_parent' => (int) $row['parent'],
          'order' => $order,
          'title' => (string) $row['name'],
          'status' => 'publish',
          'author' => 0,
          'flags' => 0,
          'count' => (int) $row['count'],
        ];
      }

      uasort( $nodes, static function( $a, $b ) {
        if ( $a['order'] !== $b['order'] ) {
          return $a['order'] < $b['order'] ? -1 : 1;
        }

        $by_name = strcasecmp( $a['title'], $b['title'] );

        return 0 !== $by_name ? $by_name : $a['id'] - $b['id'];
      } );

      foreach ( $nodes as $id => $node ) {
        if ( $node['parent'] > 0 && ( ! isset( $nodes[ $node['parent'] ] ) || $node['parent'] === $id ) ) {
          $nodes[ $id ]['parent'] = 0;
        }
      }

      $nodes = $this->break_cycles( $nodes );

      wp_cache_set( $cache_key, $nodes, PWSS::CACHE_GROUP, HOUR_IN_SECONDS );

      return $nodes;
    }

    /**
     * Display details for rendered term rows.
     *
     * @param string $taxonomy Taxonomy name.
     * @param int[]  $ids      Term IDs.
     *
     * @return array<int, array>
     */
    public function load_rows( $taxonomy, array $ids ) {
      $ids = array_slice( array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) ), 0, PWSS::ROWS_BATCH_LIMIT );
      $object = get_taxonomy( $taxonomy );
      $rows = [];

      if ( empty( $ids ) || ! $object ) {
        return $rows;
      }

      $terms = get_terms( [ 'taxonomy' => $taxonomy, 'include' => $ids, 'hide_empty' => false, 'orderby' => 'include' ] );

      foreach ( is_array( $terms ) ? $terms : [] as $term ) {
        $link = get_term_link( $term );
        $can_edit = current_user_can( 'edit_term', $term->term_id );

        $rows[ (int) $term->term_id ] = [
          'id' => (int) $term->term_id,
          'title' => $term->name,
          /* translators: %s: number of posts. */
          'states' => [ sprintf( _n( '%s item', '%s items', (int) $term->count, 'presswell-site-structure' ), number_format_i18n( (int) $term->count ) ) ],
          'author' => '',
          'date' => '',
          'edit_url' => $can_edit ? (string) get_edit_term_link( $term, $taxonomy ) : '',
          'view_url' => ! is_wp_error( $link ) && $object->public ? (string) $link : '',
          'view_label' => __( 'View', 'presswell-site-structure' ),
          'locked_by' => '',
          'can_edit' => $can_edit,
          'can_delete' => current_user_can( 'delete_term', $term->term_id ),
          'row_actions' => $this->get_term_row_actions( $term, $taxonomy ),
          'order_posts_url' => $this->plugin->get_term_posts_action_url( $term ),
        ];
      }

      return $rows;
    }

    /**
     * Links other plugins add to the term list's rows, as tree menu links.
     *
     * @param WP_Term $term     Term.
     * @param string  $taxonomy Taxonomy name.
     *
     * @return array[] `{ key, label, href, target }` rows.
     */
    protected function get_term_row_actions( WP_Term $term, $taxonomy ) {
      $core = [ 'edit' => '', 'inline hide-if-no-js' => '', 'delete' => '', 'view' => '' ];
      // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Core's {taxonomy}_row_actions, so other plugins' row actions show in the term tree.
      $actions = apply_filters( $taxonomy . '_row_actions', $core, $term );
      $items = [];

      foreach ( is_array( $actions ) ? $actions : [] as $key => $html ) {
        // The plugin's own "Order posts" action is a tree action, not another plugin's.
        if ( array_key_exists( $key, $core ) || 'pwss_order_posts' === $key || ! is_string( $html ) || '' === trim( $html ) ) {
          continue;
        }

        $link = $this->parse_action_link( $html );

        if ( null !== $link ) {
          $items[] = array_merge( [ 'key' => (string) $key ], $link );
        }
      }

      return $items;
    }
  }
}
