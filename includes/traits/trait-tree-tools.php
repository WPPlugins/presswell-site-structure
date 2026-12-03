<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Tree helpers for themes and WP-CLI: a nested tree, and renumbering sibling order.
 */
trait PWSS_Tree_Tools_Trait {

  /**
   * A post type's tree as nested arrays, for templates (sitemaps, section menus).
   *
   * A post that doesn't match the filters drops out with its whole branch, as in the
   * menu: a child of a draft page isn't reachable through it.
   *
   * @param string $post_type Post type name.
   * @param array  $args {
   *   @type string[] $statuses           Statuses to include. Default `[ 'publish' ]`.
   *   @type int      $parent             Return only this post's descendants. Default 0 (all).
   *   @type int      $depth              Levels to return; 0 for all. Default 0.
   *   @type bool     $exclude_nav_hidden Leave out posts hidden in the menu. Default false.
   *   @type bool     $include_links      Include the menu's links (menu source type only). Default false.
   * }
   *
   * @return array[] `{ id, title, type, url?, children }` rows, in tree order.
   */
  public function get_tree( $post_type = 'page', array $args = [] ) {
    $args = array_merge( [
      'statuses' => [ 'publish' ],
      'parent' => 0,
      'depth' => 0,
      'exclude_nav_hidden' => false,
      'include_links' => false,
    ], $args );

    $nodes = $this->get_tree_query_service()->load_nodes( (string) $post_type );
    $children = $this->get_tree_query_service()->get_children_map( $nodes );
    $statuses = array_map( 'strval', (array) $args['statuses'] );
    $link_ids = array_keys( array_filter( $nodes, static function( $node ) {
      return (bool) ( $node['flags'] & PWSS::TREE_FLAG_LINK );
    } ) );
    $link_urls = [];

    if ( $args['include_links'] && ! empty( $link_ids ) ) {
      foreach ( $link_ids as $link_id ) {
        $item = wp_setup_nav_menu_item( get_post( $link_id ) );
        $link_urls[ $link_id ] = $item && isset( $item->url ) ? (string) $item->url : '';
      }
    }

    $build = function( $parent, $level ) use ( &$build, $nodes, $children, $statuses, $args, $link_urls ) {
      $rows = [];

      if ( empty( $children[ $parent ] ) || ( $args['depth'] > 0 && $level > $args['depth'] ) ) {
        return $rows;
      }

      foreach ( $children[ $parent ] as $id ) {
        $node = $nodes[ $id ];
        $is_link = (bool) ( $node['flags'] & PWSS::TREE_FLAG_LINK );

        if ( $is_link && ! $args['include_links'] ) {
          continue;
        }

        if ( ! $is_link && ! in_array( $node['status'], $statuses, true ) ) {
          continue;
        }

        if ( $args['exclude_nav_hidden'] && ( $node['flags'] & PWSS::TREE_FLAG_NAV_HIDDEN ) ) {
          continue;
        }

        $row = [
          'id' => (int) $id,
          'title' => $node['title'],
          'type' => $is_link ? 'link' : 'post',
        ];

        if ( $is_link ) {
          $row['url'] = isset( $link_urls[ $id ] ) ? $link_urls[ $id ] : '';
        }

        $row['children'] = $build( $id, $level + 1 );
        $rows[] = $row;
      }

      return $rows;
    };

    return $build( (int) $args['parent'], 1 );
  }

  /**
   * Make every sibling list's order contiguous from 0, as tree moves leave it.
   *
   * Imports and other plugins can leave gaps or duplicate `menu_order` values; this
   * writes the order the tree already shows. Links are renumbered with the pages beside
   * them. Modified dates are untouched.
   *
   * @param string $post_type Post type name.
   * @param bool   $dry_run   Only count.
   *
   * @return array `{ lists, posts, links }`: sibling lists changed and items rewritten.
   */
  public function renumber_tree( $post_type, $dry_run = true ) {
    $nodes = $this->get_tree_query_service()->load_nodes( (string) $post_type, false );
    $children = $this->get_tree_query_service()->get_children_map( $nodes );
    $posts = [];
    $links = [];
    $lists = 0;

    foreach ( $children as $siblings ) {
      $changed = false;

      foreach ( array_values( $siblings ) as $index => $id ) {
        if ( $nodes[ $id ]['order'] === $index ) {
          continue;
        }

        $changed = true;

        if ( $nodes[ $id ]['flags'] & PWSS::TREE_FLAG_LINK ) {
          $links[ $id ] = $index;
        } else {
          $posts[ $id ] = $index;
        }
      }

      $lists += $changed ? 1 : 0;
    }

    if ( ! $dry_run && ( $posts || $links ) ) {
      $this->get_order_service()->write_orders( $posts );
      $this->get_order_service()->write_link_orders( $links );
      $this->mark_menu_dirty();
    }

    return [
      'dry_run' => (bool) $dry_run,
      'lists' => $lists,
      'posts' => count( $posts ),
      'links' => count( $links ),
    ];
  }

  /**
   * Lines for `wp pwss tree`: one per item, indented by depth.
   *
   * @param string $post_type Post type name.
   * @param bool   $all       Include every status the tree shows, not only published.
   *
   * @return string[]
   */
  public function get_tree_cli_lines( $post_type, $all = true ) {
    $statuses = $all ? $this->get_tree_query_service()->get_statuses( $post_type ) : [ 'publish' ];
    $tree = $this->get_tree( $post_type, [ 'statuses' => $statuses, 'include_links' => true ] );
    $nodes = $this->get_tree_query_service()->load_nodes( $post_type );
    $lines = [];

    $walk = static function( array $rows, $depth ) use ( &$walk, &$lines, $nodes ) {
      foreach ( $rows as $row ) {
        $node = $nodes[ $row['id'] ];
        $notes = [];

        if ( 'link' === $row['type'] ) {
          $notes[] = 'link ' . $row['url'];
        } elseif ( 'publish' !== $node['status'] ) {
          $notes[] = $node['status'];
        }

        if ( $node['flags'] & PWSS::TREE_FLAG_NAV_HIDDEN ) {
          $notes[] = 'hidden in menu';
        }

        $lines[] = str_repeat( '  ', $depth ) . ( '' === $row['title'] ? '(no title)' : $row['title'] ) . ' #' . $row['id'] . ( $notes ? ' [' . implode( ', ', $notes ) . ']' : '' );
        $walk( $row['children'], $depth + 1 );
      }
    };
    $walk( $tree, 0 );

    return $lines;
  }
}
