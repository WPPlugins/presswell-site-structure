<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Menu_Diff_Service' ) ) {
  /**
   * Compare two versions of a menu as visitors see them: published items only, nested.
   *
   * Works on item records (PWSS_Menu_Sync_Service::item_record() and simulate()), so it
   * can compare the menu today with the one a plan would leave behind.
   */
  class PWSS_Menu_Diff_Service {

    /**
     * Compare two menus.
     *
     * Items are matched by ID (new items by their `page:{ID}` key). Each row is marked:
     * `added` (shows after, not before), `removed` (shows before, not after), `moved`
     * (another parent, or another place among the siblings both menus share), `renamed`
     * (another label), and `changed` (another URL, target, CSS classes, or title attribute).
     *
     * @param array $before Item records keyed by ID, in menu order.
     * @param array $after  Item records keyed by ID or key, in menu order.
     *
     * @return array{before: array[], after: array[], counts: array<string, int>}
     *   Rows are `{ label, url, depth, marks }`, in display order.
     */
    public function compare( array $before, array $after ) {
      $old = $this->rows( $before );
      $new = $this->rows( $after );
      $counts = [ 'added' => 0, 'removed' => 0, 'moved' => 0, 'renamed' => 0, 'changed' => 0, 'unchanged' => 0 ];
      $old_siblings = $this->sibling_positions( $old, $new );
      $new_siblings = $this->sibling_positions( $new, $old );

      foreach ( $new as $key => $row ) {
        if ( ! isset( $old[ $key ] ) ) {
          $new[ $key ]['marks'][] = 'added';
          $counts['added']++;
          continue;
        }

        $was = $old[ $key ];
        $marks = [];

        if ( $was['parent'] !== $row['parent'] || $old_siblings[ $key ] !== $new_siblings[ $key ] ) {
          $marks[] = 'moved';
        }

        if ( $was['label'] !== $row['label'] ) {
          $marks[] = 'renamed';
        }

        if ( $was['url'] !== $row['url'] || $was['target'] !== $row['target'] || $was['classes'] !== $row['classes'] || $was['attr_title'] !== $row['attr_title'] ) {
          $marks[] = 'changed';
        }

        foreach ( $marks as $mark ) {
          $counts[ $mark ]++;
        }

        if ( ! $marks ) {
          $counts['unchanged']++;
        }

        $old[ $key ]['marks'] = $marks;
        $new[ $key ]['marks'] = $marks;
      }

      foreach ( $old as $key => $row ) {
        if ( ! isset( $new[ $key ] ) ) {
          $old[ $key ]['marks'][] = 'removed';
          $counts['removed']++;
        }
      }

      return [
        'before' => array_values( array_map( [ $this, 'public_row' ], $old ) ),
        'after' => array_values( array_map( [ $this, 'public_row' ], $new ) ),
        'counts' => $counts,
      ];
    }

    /**
     * Published items as display rows, nested, keyed by item key.
     *
     * An item under a parent that doesn't show is listed at the top level, as menus
     * show orphans.
     *
     * @param array $items Item records, in menu order.
     *
     * @return array<int|string, array>
     */
    protected function rows( array $items ) {
      $shown = array_filter( $items, static function( $item ) {
        return 'publish' === $item['status'];
      } );

      $children = [];
      foreach ( $shown as $key => $item ) {
        $parent = isset( $shown[ $item['parent'] ] ) && $item['parent'] !== $key ? $item['parent'] : 0;
        $children[ $parent ][] = $key;
      }

      $rows = [];
      $add = function( $parent, $depth ) use ( &$add, &$rows, $children, $shown ) {
        foreach ( isset( $children[ $parent ] ) ? $children[ $parent ] : [] as $key ) {
          if ( isset( $rows[ $key ] ) ) {
            continue;
          }

          $item = $shown[ $key ];
          $rows[ $key ] = [
            'key' => $key,
            'parent' => $parent,
            'depth' => $depth,
            'label' => $this->label( $item ),
            'url' => $this->url( $item ),
            'target' => (string) $item['target'],
            'classes' => (string) $item['classes'],
            'attr_title' => (string) $item['attr_title'],
            'marks' => [],
          ];

          $add( $key, $depth + 1 );
        }
      };

      $add( 0, 0 );

      return $rows;
    }

    /**
     * Each row's place among its siblings, counting only siblings both menus show under
     * the same parent.
     *
     * Without this, every item after an added or moved one would count as moved.
     *
     * @param array $rows  Rows of one menu.
     * @param array $other Rows of the other menu.
     *
     * @return array<int|string, int>
     */
    protected function sibling_positions( array $rows, array $other ) {
      $positions = [];
      $next = [];

      foreach ( $rows as $key => $row ) {
        if ( ! isset( $other[ $key ] ) || $other[ $key ]['parent'] !== $row['parent'] ) {
          continue;
        }

        $parent = (string) $row['parent'];
        $next[ $parent ] = isset( $next[ $parent ] ) ? $next[ $parent ] + 1 : 0;
        $positions[ $key ] = $next[ $parent ];
      }

      return $positions;
    }

    /**
     * The label a menu shows for an item.
     *
     * @param array $item Item record.
     *
     * @return string
     */
    protected function label( array $item ) {
      $label = '' !== trim( (string) $item['label'] ) ? $item['label'] : $item['title'];

      if ( '' === trim( (string) $label ) ) {
        if ( 'post_type' === $item['type'] ) {
          $label = get_the_title( (int) $item['object_id'] );
        } elseif ( 'taxonomy' === $item['type'] ) {
          $term = get_term( (int) $item['object_id'], (string) $item['object'] );
          $label = $term instanceof WP_Term ? $term->name : '';
        } elseif ( 'post_type_archive' === $item['type'] ) {
          $object = get_post_type_object( (string) $item['object'] );
          $label = $object ? $object->labels->archives : '';
        }
      }

      $label = trim( wp_strip_all_tags( (string) $label ) );

      return '' !== $label ? $label : (string) $item['url'];
    }

    /**
     * The URL an item links to.
     *
     * @param array $item Item record.
     *
     * @return string
     */
    protected function url( array $item ) {
      $url = '';

      if ( 'post_type' === $item['type'] ) {
        $url = (string) get_permalink( (int) $item['object_id'] );
      } elseif ( 'taxonomy' === $item['type'] ) {
        $link = get_term_link( (int) $item['object_id'], (string) $item['object'] );
        $url = is_wp_error( $link ) ? '' : $link;
      } elseif ( 'post_type_archive' === $item['type'] ) {
        $url = (string) get_post_type_archive_link( (string) $item['object'] );
      }

      return '' !== $url ? $url : (string) $item['url'];
    }

    /**
     * A row with only what the screen shows.
     *
     * @param array $row Row.
     *
     * @return array{label: string, url: string, depth: int, marks: string[]}
     */
    protected function public_row( array $row ) {
      return [
        'label' => $row['label'],
        'url' => $row['url'],
        'depth' => $row['depth'],
        'marks' => $row['marks'],
      ];
    }
  }
}
