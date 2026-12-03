<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Structure_Blocks_Service' ) ) {
  /**
   * What the Root Page, Page Tree, and Previous / Next Page blocks show: the root page
   * of the current view, a branch of a tree, and the pages before and after the current
   * one in tree order. Rendering markup is kept here too, so the blocks and any template
   * code share it.
   */
  class PWSS_Structure_Blocks_Service {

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
     * The root page to show: a post type's, or with no post type, the current view's
     * (an archive or blog home served at its root page, or a single post of a type with
     * one). 0 when there's none, or the visitor can't see it.
     *
     * @param string $post_type Post type, or '' for the current view.
     *
     * @return int
     */
    public function get_root_page_id( $post_type = '' ) {
      if ( '' !== $post_type ) {
        $page_id = $this->plugin->get_post_type_root( $post_type );
      } else {
        $page_id = $this->plugin->get_archive_page();

        if ( ! $page_id && is_singular() ) {
          $page_id = $this->plugin->get_post_type_root( (string) get_post_type( get_queried_object_id() ) );
        }
      }

      return $page_id && $this->is_visible( $page_id ) ? (int) $page_id : 0;
    }

    /**
     * The page whose place in the tree the current view has: the page itself, or for a
     * post type archive or a single post of a type with a root page, that root page.
     *
     * @param string $post_type Tree post type.
     *
     * @return int
     */
    public function get_context_page_id( $post_type = 'page' ) {
      if ( is_singular( $post_type ) ) {
        return (int) get_queried_object_id();
      }

      if ( 'page' === $post_type ) {
        $root = $this->get_root_page_id();

        if ( $root ) {
          return $root;
        }
      }

      // The block renderer endpoint (editor previews) sets up the edited post.
      $post = get_post();

      return $post instanceof WP_Post && $post_type === $post->post_type ? (int) $post->ID : 0;
    }

    /**
     * Whether the current visitor can see a post.
     *
     * @param int $post_id Post ID.
     *
     * @return bool
     */
    protected function is_visible( $post_id ) {
      $status = get_post_status( $post_id );

      return 'publish' === $status || ( 'private' === $status && current_user_can( 'read_post', $post_id ) );
    }

    /**
     * Arguments for a page tree, with defaults.
     *
     * @param array $args Arguments: `post_type`, `source` (section, children, site),
     *                    `page_id` (for children; 0 for the current page), `depth`
     *                    (0 for all), `show_parent`, `use_nav_labels`,
     *                    `exclude_nav_hidden`, `expand` (all, current).
     *
     * @return array
     */
    public function prepare_page_tree_args( array $args ) {
      $args = array_merge( [
        'post_type' => 'page',
        'source' => 'section',
        'page_id' => 0,
        'depth' => 0,
        'show_parent' => true,
        'use_nav_labels' => true,
        'exclude_nav_hidden' => true,
        'expand' => 'all',
      ], $args );

      $args['post_type'] = sanitize_key( (string) $args['post_type'] );
      $args['source'] = in_array( $args['source'], [ 'section', 'children', 'site' ], true ) ? $args['source'] : 'section';
      $args['expand'] = 'current' === $args['expand'] ? 'current' : 'all';
      $args['page_id'] = absint( $args['page_id'] );
      $args['depth'] = min( absint( $args['depth'] ), 10 );

      return $args;
    }

    /**
     * A branch of a tree for the current view.
     *
     * @param array $args See prepare_page_tree_args().
     *
     * @return array{parent: int, rows: array[], current: int, ancestors: int[]}
     */
    public function get_page_tree( array $args ) {
      $args = $this->prepare_page_tree_args( $args );
      $empty = [ 'parent' => 0, 'rows' => [], 'current' => 0, 'ancestors' => [] ];

      if ( null === $this->plugin->get_tree_settings( $args['post_type'] ) ) {
        return $empty;
      }

      $current = $this->get_context_page_id( $args['post_type'] );
      $ancestors = $current ? array_map( 'intval', get_post_ancestors( $current ) ) : [];
      $parent = 0;

      if ( 'section' === $args['source'] ) {
        // The current page's top-level ancestor; with no current page, the whole tree.
        $parent = $ancestors ? (int) end( $ancestors ) : $current;
      } elseif ( 'children' === $args['source'] ) {
        $parent = $args['page_id'] ? $args['page_id'] : $current;

        if ( ! $parent ) {
          return $empty;
        }
      }

      $rows = $this->plugin->get_tree( $args['post_type'], [
        'parent' => $parent,
        'depth' => $args['depth'],
        'exclude_nav_hidden' => $args['exclude_nav_hidden'],
      ] );

      return [ 'parent' => $parent, 'rows' => $rows, 'current' => $current, 'ancestors' => $ancestors ];
    }

    /**
     * A page tree as a navigation list.
     *
     * @param array  $args               See prepare_page_tree_args(), plus `label`.
     * @param string $wrapper_attributes Attributes for the `<nav>` (from the block).
     *
     * @return string
     */
    public function render_page_tree( array $args, $wrapper_attributes = '' ) {
      $args = $this->prepare_page_tree_args( $args );
      $tree = $this->get_page_tree( $args );

      if ( empty( $tree['rows'] ) ) {
        return '';
      }

      $title = function( $id ) use ( $args ) {
        return $args['use_nav_labels'] ? pwss_get_nav_label( $id ) : get_the_title( $id );
      };

      $render = function( array $rows, $level ) use ( &$render, $tree, $args, $title ) {
        $html = '<ul class="pwss-page-tree__list">';

        foreach ( $rows as $row ) {
          $id = (int) $row['id'];
          $is_current = $id === $tree['current'];
          $is_ancestor = in_array( $id, $tree['ancestors'], true );
          $open = 'all' === $args['expand'] || $is_current || $is_ancestor;
          $classes = [ 'pwss-page-tree__item' ];

          if ( $row['children'] ) {
            $classes[] = 'has-children';
          }

          if ( $is_current ) {
            $classes[] = 'is-current';
          } elseif ( $is_ancestor ) {
            $classes[] = 'is-ancestor';
          }

          $html .= '<li class="' . esc_attr( implode( ' ', $classes ) ) . '">';
          $html .= '<a href="' . esc_url( get_permalink( $id ) ) . '"' . ( $is_current ? ' aria-current="page"' : '' ) . '>' . esc_html( $title( $id ) ) . '</a>';

          if ( $row['children'] && $open ) {
            $html .= $render( $row['children'], $level + 1 );
          }

          $html .= '</li>';
        }

        return $html . '</ul>';
      };

      $heading = '';
      // A draft or private parent of published pages isn't named.
      $parent_visible = $tree['parent'] && $this->is_visible( $tree['parent'] );

      if ( $parent_visible && $args['show_parent'] ) {
        $is_current = $tree['parent'] === $tree['current'];
        $heading = '<p class="pwss-page-tree__parent' . ( $is_current ? ' is-current' : ' is-ancestor' ) . '"><a href="' . esc_url( get_permalink( $tree['parent'] ) ) . '"' . ( $is_current ? ' aria-current="page"' : '' ) . '>' . esc_html( $title( $tree['parent'] ) ) . '</a></p>';
      }

      $label = isset( $args['label'] ) && '' !== trim( (string) $args['label'] ) ? (string) $args['label'] : ( $parent_visible ? $title( $tree['parent'] ) : __( 'Pages', 'presswell-site-structure' ) );

      if ( '' === $wrapper_attributes ) {
        $wrapper_attributes = 'class="pwss-page-tree"';
      }

      return '<nav ' . $wrapper_attributes . ' aria-label="' . esc_attr( $label ) . '">' . $heading . $render( $tree['rows'], 0 ) . '</nav>';
    }

    /**
     * The pages before and after a post in tree order: among its siblings, or through the
     * whole tree read top to bottom (a page, its children, then its next sibling).
     *
     * @param int    $post_id            Post ID.
     * @param string $scope              'siblings' or 'tree'.
     * @param bool   $exclude_nav_hidden Skip pages hidden in the menu.
     *
     * @return array{previous: int, next: int}
     */
    public function get_adjacent( $post_id, $scope = 'siblings', $exclude_nav_hidden = true ) {
      $post = get_post( $post_id );
      $none = [ 'previous' => 0, 'next' => 0 ];

      if ( ! $post instanceof WP_Post || null === $this->plugin->get_tree_settings( $post->post_type ) ) {
        return $none;
      }

      $args = [ 'exclude_nav_hidden' => (bool) $exclude_nav_hidden ];

      if ( 'tree' === $scope ) {
        $order = [];
        $flatten = function( array $rows ) use ( &$flatten, &$order ) {
          foreach ( $rows as $row ) {
            $order[] = (int) $row['id'];
            $flatten( $row['children'] );
          }
        };
        $flatten( $this->plugin->get_tree( $post->post_type, $args ) );
      } else {
        $order = array_map( 'intval', wp_list_pluck( $this->plugin->get_tree( $post->post_type, array_merge( $args, [ 'parent' => (int) $post->post_parent, 'depth' => 1 ] ) ), 'id' ) );
      }

      $index = array_search( (int) $post->ID, $order, true );

      if ( false === $index ) {
        return $none;
      }

      return [
        'previous' => $index > 0 ? $order[ $index - 1 ] : 0,
        'next' => isset( $order[ $index + 1 ] ) ? $order[ $index + 1 ] : 0,
      ];
    }

    /**
     * Previous and next links for the current post, in tree order.
     *
     * @param array  $args               `scope`, `exclude_nav_hidden`, `use_nav_labels`,
     *                                   `show_titles`, `previous_label`, `next_label`.
     * @param string $wrapper_attributes Attributes for the `<nav>` (from the block).
     *
     * @return string
     */
    public function render_page_navigation( array $args, $wrapper_attributes = '' ) {
      $args = array_merge( [
        'post_id' => 0,
        'scope' => 'siblings',
        'exclude_nav_hidden' => true,
        'use_nav_labels' => true,
        'show_titles' => true,
        'previous_label' => '',
        'next_label' => '',
      ], $args );

      $post_id = $args['post_id'] ? (int) $args['post_id'] : ( is_singular() ? (int) get_queried_object_id() : (int) get_the_ID() );
      $adjacent = $this->get_adjacent( $post_id, 'tree' === $args['scope'] ? 'tree' : 'siblings', (bool) $args['exclude_nav_hidden'] );

      if ( ! $adjacent['previous'] && ! $adjacent['next'] ) {
        return '';
      }

      $labels = [
        'previous' => '' !== trim( (string) $args['previous_label'] ) ? (string) $args['previous_label'] : __( 'Previous', 'presswell-site-structure' ),
        'next' => '' !== trim( (string) $args['next_label'] ) ? (string) $args['next_label'] : __( 'Next', 'presswell-site-structure' ),
      ];
      $links = '';

      foreach ( [ 'previous' => 'prev', 'next' => 'next' ] as $key => $rel ) {
        $id = $adjacent[ $key ];

        if ( ! $id ) {
          // Keeps "Next" on the right when there's no previous page.
          $links .= '<span class="pwss-page-navigation__' . $key . ' is-empty"></span>';
          continue;
        }

        $title = $args['use_nav_labels'] ? pwss_get_nav_label( $id ) : get_the_title( $id );
        $links .= '<a class="pwss-page-navigation__' . $key . '" href="' . esc_url( get_permalink( $id ) ) . '" rel="' . $rel . '">';
        $links .= '<span class="pwss-page-navigation__label">' . esc_html( $labels[ $key ] ) . '</span>';

        if ( $args['show_titles'] ) {
          $links .= '<span class="pwss-page-navigation__title">' . esc_html( $title ) . '</span>';
        }

        $links .= '</a>';
      }

      if ( '' === $wrapper_attributes ) {
        $wrapper_attributes = 'class="pwss-page-navigation"';
      }

      return '<nav ' . $wrapper_attributes . ' aria-label="' . esc_attr__( 'Pages', 'presswell-site-structure' ) . '">' . $links . '</nav>';
    }
  }
}
