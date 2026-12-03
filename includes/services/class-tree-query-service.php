<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Tree_Query_Service' ) ) {
  /**
   * Loads the lean tree skeleton for a hierarchical post type and row details on demand.
   *
   * The skeleton is one query over the posts table with no content, meta, or terms, so it
   * stays small at 20,000 pages. Display details are loaded only for rendered rows.
   */
  class PWSS_Tree_Query_Service {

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
     * Statuses shown in the tree: those core shows in its "All" list, never trash.
     *
     * @param string $post_type Post type name.
     *
     * @return string[]
     */
    public function get_statuses( $post_type ) {
      $statuses = array_values( get_post_stati( [ 'show_in_admin_all_list' => true ] ) );

      /**
       * Filter the post statuses shown in the tree.
       *
       * @param string[] $statuses  Status names.
       * @param string   $post_type Post type name.
       */
      $filtered = apply_filters( PWSS::FILTER_TREE_POST_STATUSES, $statuses, $post_type );

      if ( ! is_array( $filtered ) ) {
        return $statuses;
      }

      $filtered = array_values( array_filter( array_map( 'strval', $filtered ), static function( $status ) {
        return 'trash' !== $status && 'auto-draft' !== $status && '' !== $status;
      } ) );

      return empty( $filtered ) ? $statuses : $filtered;
    }

    /**
     * Load every node of a post type, ordered by parent then position.
     *
     * Parents that aren't in the tree (trashed or missing) are reported as 0, so orphans
     * show at the top level like core's list does, and saves use the same view.
     *
     * @param string $post_type Post type name.
     * @param bool   $use_cache Whether a cached copy may be returned. Saves pass false.
     *
     * @return array<int, array{id: int, parent: int, order: int, title: string, status: string, author: int, flags: int, raw_parent: int}>
     *   Keyed by post ID, in display order.
     */
    public function load_nodes( $post_type, $use_cache = true ) {
      $statuses = $this->get_statuses( $post_type );
      $menu_id = $this->plugin->get_tree_menu_id( $post_type );
      $cache_key = 'tree:' . $post_type . ':' . $menu_id . ':' . md5( implode( ',', $statuses ) ) . ':' . wp_cache_get_last_changed( 'posts' );

      if ( $use_cache ) {
        $cached = wp_cache_get( $cache_key, PWSS::CACHE_GROUP );

        if ( is_array( $cached ) ) {
          return $cached;
        }
      }

      $links = $menu_id > 0 ? $this->plugin->get_link_service()->get_link_nodes( $menu_id ) : [];
      $nodes = $this->assemble_nodes( $this->load_page_nodes( $post_type ), $links );

      wp_cache_set( $cache_key, $nodes, PWSS::CACHE_GROUP, HOUR_IN_SECONDS );

      return $nodes;
    }

    /**
     * Load a post type's posts as tree nodes, without links, in one query.
     *
     * @param string $post_type Post type name.
     *
     * @return array<int, array> Nodes keyed by post ID, in position order.
     */
    public function load_page_nodes( $post_type ) {
      global $wpdb;

      $statuses = $this->get_statuses( $post_type );
      $placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One lean query for the whole tree; load_nodes() caches the result.
      $rows = $wpdb->get_results(
        // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The values are passed as one array.
        $wpdb->prepare(
          // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is a list of %s built from the status count.
          "SELECT p.ID, p.post_parent, p.menu_order, p.post_title, p.post_status, p.post_author, p.post_password, EXISTS ( SELECT 1 FROM {$wpdb->postmeta} pm WHERE pm.post_id = p.ID AND pm.meta_key = %s AND pm.meta_value = '1' ) AS nav_hidden, EXISTS ( SELECT 1 FROM {$wpdb->postmeta} th WHERE th.post_id = p.ID AND th.meta_key = %s AND th.meta_value = '1' ) AS tree_hidden FROM {$wpdb->posts} p WHERE p.post_type = %s AND p.post_status IN ( {$placeholders} ) ORDER BY p.menu_order ASC, p.post_title ASC, p.ID ASC",
          array_merge( [ PWSS::META_NAV_HIDDEN, PWSS::META_TREE_HIDDEN, $post_type ], $statuses )
        ),
        ARRAY_A
      );

      $nodes = [];
      foreach ( (array) $rows as $row ) {
        $id = (int) $row['ID'];

        $nodes[ $id ] = [
          'id' => $id,
          'parent' => (int) $row['post_parent'],
          'raw_parent' => (int) $row['post_parent'],
          'order' => (int) $row['menu_order'],
          'title' => (string) $row['post_title'],
          'status' => (string) $row['post_status'],
          'author' => (int) $row['post_author'],
          'flags' => ( '' !== (string) $row['post_password'] ? PWSS::TREE_FLAG_PASSWORD : 0 ) | ( ! empty( $row['nav_hidden'] ) ? PWSS::TREE_FLAG_NAV_HIDDEN : 0 ) | ( ! empty( $row['tree_hidden'] ) ? PWSS::TREE_FLAG_TREE_HIDDEN : 0 ),
        ];
      }

      return $nodes;
    }

    /**
     * Build the tree from page nodes and link nodes: merge and sort them, move orphans
     * to the top level, and break parent cycles.
     *
     * @param array $pages Page nodes keyed by ID, in position order.
     * @param array $links Link nodes keyed by item ID.
     *
     * @return array Nodes keyed by ID, in display order.
     */
    public function assemble_nodes( array $pages, array $links ) {
      $nodes = $this->merge_links( $pages, $links );

      foreach ( $nodes as $id => $node ) {
        // Not `> 0`: the import preview gives links it would create negative IDs.
        if ( 0 !== $node['parent'] && ( ! isset( $nodes[ $node['parent'] ] ) || $node['parent'] === $id ) ) {
          $nodes[ $id ]['parent'] = 0;
          $nodes[ $id ]['flags'] |= PWSS::TREE_FLAG_ORPHAN;
        }
      }

      return $this->break_cycles( $nodes );
    }

    /**
     * Add link nodes and sort every sibling list by order, then title.
     *
     * Pages can never sit under a link, so a page's parent is always a page.
     *
     * @param array $nodes Page nodes keyed by ID.
     * @param array $links Link nodes keyed by item ID.
     *
     * @return array
     */
    protected function merge_links( array $nodes, array $links ) {
      if ( empty( $links ) ) {
        return $nodes;
      }

      $nodes = $nodes + $links;

      uasort( $nodes, static function( $a, $b ) {
        if ( $a['order'] !== $b['order'] ) {
          return $a['order'] < $b['order'] ? -1 : 1;
        }

        $by_title = strcasecmp( $a['title'], $b['title'] );

        return 0 !== $by_title ? $by_title : $a['id'] - $b['id'];
      } );

      return $nodes;
    }

    /**
     * Move nodes caught in a parent cycle to the top level, so the tree stays a tree.
     *
     * Cycles can't be made through this plugin, but other code can write post_parent directly.
     *
     * @param array $nodes Nodes keyed by ID.
     *
     * @return array
     */
    protected function break_cycles( array $nodes ) {
      $safe = [];

      foreach ( array_keys( $nodes ) as $id ) {
        $seen = [];
        $current = $id;

        while ( 0 !== $current && ! isset( $safe[ $current ] ) ) {
          if ( isset( $seen[ $current ] ) ) {
            $nodes[ $current ]['parent'] = 0;
            break;
          }

          $seen[ $current ] = true;
          $current = $nodes[ $current ]['parent'];
        }

        foreach ( array_keys( $seen ) as $visited ) {
          $safe[ $visited ] = true;
        }
      }

      return $nodes;
    }

    /**
     * Group node IDs by parent, keeping display order.
     *
     * @param array $nodes Nodes keyed by ID.
     *
     * @return array<int, int[]>
     */
    public function get_children_map( array $nodes ) {
      $children = [];

      foreach ( $nodes as $id => $node ) {
        $children[ $node['parent'] ][] = $id;
      }

      return $children;
    }

    /**
     * Actions other plugins add to the core list's rows, as tree menu links.
     *
     * Runs `page_row_actions` (or `post_row_actions`) with core's action keys in place and
     * keeps the extra actions that are a single link to a real URL. Actions that need the
     * list screen's JavaScript (`href="#"` plus a click handler) wouldn't work here and are
     * left out; plugins can add those through the tree's JavaScript API instead.
     *
     * @param WP_Post $post Post.
     *
     * @return array[] `{ key, label, href, target }` rows.
     */
    public function get_row_actions( WP_Post $post ) {
      $core = [ 'edit' => '', 'inline hide-if-no-js' => '', 'trash' => '', 'untrash' => '', 'delete' => '', 'view' => '', 'preview' => '' ];
      $filter = is_post_type_hierarchical( $post->post_type ) ? 'page_row_actions' : 'post_row_actions';
      // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Core's page_row_actions / post_row_actions, so other plugins' row actions show in the tree.
      $actions = apply_filters( $filter, array_intersect_key( $core, array_flip( [ 'edit', 'inline hide-if-no-js', 'trash', 'view' ] ) ), $post );
      $items = [];

      foreach ( is_array( $actions ) ? $actions : [] as $key => $html ) {
        if ( array_key_exists( $key, $core ) || ! is_string( $html ) || '' === trim( $html ) ) {
          continue;
        }

        $link = $this->parse_action_link( $html );

        if ( null !== $link ) {
          $items[] = array_merge( [ 'key' => (string) $key ], $link );
        }
      }

      /**
       * Filter the other plugins' row actions shown in a tree row's actions menu.
       *
       * @param array[] $items `{ key, label, href, target }` rows.
       * @param WP_Post $post  Post.
       */
      $filtered = apply_filters( PWSS::FILTER_ROW_ACTIONS, $items, $post );

      if ( ! is_array( $filtered ) ) {
        return $items;
      }

      $clean = [];
      foreach ( $filtered as $item ) {
        if ( is_array( $item ) && ! empty( $item['label'] ) && ! empty( $item['href'] ) ) {
          $clean[] = [
            'key' => isset( $item['key'] ) ? (string) $item['key'] : '',
            'label' => wp_strip_all_tags( (string) $item['label'] ),
            'href' => esc_url_raw( (string) $item['href'] ),
            'target' => isset( $item['target'] ) && '_blank' === $item['target'] ? '_blank' : '',
          ];
        }
      }

      return $clean;
    }

    /**
     * Read a row action's markup as one link, or null when it isn't a plain link.
     *
     * @param string $html Action markup.
     *
     * @return array{label: string, href: string, target: string}|null
     */
    protected function parse_action_link( $html ) {
      if ( ! class_exists( 'DOMDocument' ) ) {
        return null;
      }

      $doc = new DOMDocument();
      $previous = libxml_use_internal_errors( true );
      $loaded = $doc->loadHTML( '<?xml encoding="utf-8"?><div>' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING );
      libxml_clear_errors();
      libxml_use_internal_errors( $previous );

      if ( ! $loaded ) {
        return null;
      }

      $anchors = $doc->getElementsByTagName( 'a' );

      if ( 1 !== $anchors->length ) {
        return null;
      }

      $anchor = $anchors->item( 0 );
      $href = trim( (string) $anchor->getAttribute( 'href' ) );
      $label = trim( preg_replace( '/\s+/', ' ', (string) $anchor->textContent ) );

      if ( '' === $label || '' === $href || 0 === strpos( $href, '#' ) || 0 === stripos( $href, 'javascript:' ) ) {
        return null;
      }

      $href = esc_url_raw( $href );

      if ( '' === $href ) {
        return null;
      }

      return [
        'label' => $label,
        'href' => $href,
        'target' => '_blank' === $anchor->getAttribute( 'target' ) ? '_blank' : '',
      ];
    }

    /**
     * Pack nodes into the compact JSON shape the tree script reads.
     *
     * @param array $nodes Nodes keyed by ID.
     *
     * @return array{columns: string[], rows: array[]}
     */
    public function to_skeleton( array $nodes ) {
      $rows = [];

      foreach ( $nodes as $node ) {
        $title = $this->can_read_title( $node['id'], $node['status'] ) ? $node['title'] : __( 'Private', 'presswell-site-structure' );
        $rows[] = [ $node['id'], $node['parent'], $node['order'], $title, $node['status'], $node['author'], $node['flags'] ];
      }

      return [
        'columns' => [ 'id', 'parent', 'order', 'title', 'status', 'author', 'flags' ],
        'rows' => $rows,
      ];
    }

    /**
     * Whether the user may see a post's title. Like core's lists, other authors' private
     * posts are named only to users who can read them; the tree keeps their place.
     *
     * @param int    $post_id Post ID.
     * @param string $status  Post status.
     *
     * @return bool
     */
    protected function can_read_title( $post_id, $status ) {
      return 'private' !== $status || current_user_can( 'read_post', $post_id );
    }

    /**
     * A row's post states, with the date on "Scheduled": the list table has a date
     * column, but the tree doesn't.
     *
     * @param WP_Post $post Post.
     *
     * @return string[]
     */
    protected function get_row_states( WP_Post $post ) {
      $states = get_post_states( $post );

      if ( 'future' === $post->post_status && isset( $states['scheduled'] ) ) {
        /* translators: %s: date and time the post will publish. */
        $states['scheduled'] = sprintf( __( 'Scheduled for %s', 'presswell-site-structure' ), get_the_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $post ) );
      }

      return $states;
    }

    /**
     * Build display details for rendered rows.
     *
     * @param string $post_type Post type name.
     * @param int[]  $ids       Post IDs, at most PWSS::ROWS_BATCH_LIMIT.
     *
     * @return array<int, array>
     */
    public function load_rows( $post_type, array $ids ) {
      $ids = array_slice( array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) ), 0, PWSS::ROWS_BATCH_LIMIT );

      if ( empty( $ids ) ) {
        return [];
      }

      $link_rows = [];

      if ( $this->plugin->get_tree_menu_id( $post_type ) > 0 ) {
        $link_ids = array_values( array_filter( $ids, static function( $id ) {
          return 'nav_menu_item' === get_post_type( $id );
        } ) );

        if ( ! empty( $link_ids ) ) {
          $link_rows = $this->plugin->get_link_service()->get_link_rows( $link_ids );
          $ids = array_values( array_diff( $ids, $link_ids ) );
        }
      }

      if ( empty( $ids ) ) {
        return $link_rows;
      }

      _prime_post_caches( $ids, false, true );

      $posts = [];
      $author_ids = [];

      foreach ( $ids as $id ) {
        $post = get_post( $id );

        if ( $post instanceof WP_Post && $post_type === $post->post_type ) {
          $posts[] = $post;
          $author_ids[] = (int) $post->post_author;
        }
      }

      if ( ! empty( $author_ids ) ) {
        cache_users( array_unique( $author_ids ) );
      }

      // Featured images: meta was primed with the posts, so prime the attachments once.
      $thumbnail_ids = [];

      if ( $this->plugin->tree_shows_thumbnails( $post_type ) ) {
        foreach ( $posts as $post ) {
          $thumbnail_id = (int) get_post_meta( $post->ID, '_thumbnail_id', true );

          if ( $thumbnail_id > 0 ) {
            $thumbnail_ids[ $post->ID ] = $thumbnail_id;
          }
        }

        if ( ! empty( $thumbnail_ids ) ) {
          _prime_post_caches( array_values( array_unique( $thumbnail_ids ) ), false, true );
        }
      }

      if ( ! function_exists( 'get_post_states' ) ) {
        require_once ABSPATH . 'wp-admin/includes/template.php';
      }

      if ( ! function_exists( 'wp_check_post_lock' ) ) {
        require_once ABSPATH . 'wp-admin/includes/post.php';
      }

      $rows = [];

      foreach ( $posts as $post ) {
        $lock_user = wp_check_post_lock( $post->ID );
        $lock_user = $lock_user ? get_userdata( $lock_user ) : false;
        $author = get_userdata( (int) $post->post_author );
        $viewable = is_post_publicly_viewable( $post );

        $row = [
          'id' => (int) $post->ID,
          'title' => _draft_or_post_title( $post ),
          'states' => array_values( array_map( 'wp_strip_all_tags', $this->get_row_states( $post ) ) ),
          'author' => $author ? $author->display_name : '',
          'date' => get_the_date( '', $post ),
          'edit_url' => current_user_can( 'edit_post', $post->ID ) ? (string) get_edit_post_link( $post->ID, 'raw' ) : '',
          'view_url' => $viewable ? (string) get_permalink( $post ) : (string) get_preview_post_link( $post ),
          'view_label' => $viewable ? __( 'View', 'presswell-site-structure' ) : __( 'Preview', 'presswell-site-structure' ),
          'locked_by' => $lock_user ? $lock_user->display_name : '',
          'can_edit' => current_user_can( 'edit_post', $post->ID ),
          'can_delete' => current_user_can( 'delete_post', $post->ID ),
          'row_actions' => $this->get_row_actions( $post ),
        ];

        if ( isset( $thumbnail_ids[ $post->ID ] ) ) {
          $row['thumbnail'] = (string) wp_get_attachment_image_url( $thumbnail_ids[ $post->ID ], 'thumbnail' );
        }

        if ( ! $this->can_read_title( $post->ID, $post->post_status ) ) {
          $row = array_merge( $row, [
            'title' => __( 'Private', 'presswell-site-structure' ),
            'author' => '',
            'view_url' => '',
            'row_actions' => [],
            'thumbnail' => '',
          ] );
        }

        /**
         * Filter the display details of one tree row.
         *
         * @param array   $row  Row details.
         * @param WP_Post $post Post.
         */
        $filtered = apply_filters( PWSS::FILTER_TREE_NODE, $row, $post );

        $rows[ $post->ID ] = is_array( $filtered ) ? $filtered : $row;
      }

      return $rows + $link_rows;
    }
  }
}
