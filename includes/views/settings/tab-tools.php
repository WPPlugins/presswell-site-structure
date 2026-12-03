<?php
/**
 * Settings tab: Tools. Importers (each shown only when its data is found), maintenance
 * tools, and settings export and import, in sections like every Presswell plugin's.
 */
if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

// Included from render_view(), so these variables are local to that method.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$report_rows = static function( $report ) {
  $rows = [];

  if ( ! is_array( $report ) ) {
    return $rows;
  }

  if ( isset( $report['source'] ) && 'ordering' === $report['source'] ) {
    $rows[ __( 'Found', 'presswell-site-structure' ) ] = implode( ', ', (array) $report['plugins'] );
    $rows[ __( 'Post types (tree on)', 'presswell-site-structure' ) ] = implode( ', ', wp_list_pluck( (array) $report['post_types'], 'label' ) );

    $terms = [];
    foreach ( (array) $report['taxonomies'] as $row ) {
      $terms[] = $row['label'] . ' (' . (int) $row['terms'] . ')';
    }
    $rows[ __( 'Term order copied', 'presswell-site-structure' ) ] = implode( ', ', $terms );

    return $rows;
  }

  if ( isset( $report['breadcrumbs'], $report['post_types'] ) ) {
    $crumbs = $report['breadcrumbs'];
    $rows[ __( 'Home', 'presswell-site-structure' ) ] = $crumbs['show_home'] ? ( '' !== $crumbs['home_label'] ? $crumbs['home_label'] : __( 'Home', 'presswell-site-structure' ) ) : __( 'Hidden', 'presswell-site-structure' );
    $rows[ __( 'Separator', 'presswell-site-structure' ) ] = $crumbs['separator'];
    $rows[ __( 'Link current page', 'presswell-site-structure' ) ] = $crumbs['link_current'] ? __( 'Yes', 'presswell-site-structure' ) : __( 'No', 'presswell-site-structure' );
    $rows[ __( 'Schema.org data', 'presswell-site-structure' ) ] = $crumbs['schema'] ? __( 'Yes', 'presswell-site-structure' ) : __( 'No', 'presswell-site-structure' );

    $terms = [];
    foreach ( $report['post_types'] as $post_type => $row ) {
      $terms[] = $post_type . ': ' . ( '' === $row['taxonomy'] ? '—' : $row['taxonomy'] );
    }
    $rows[ __( 'Terms in post trails', 'presswell-site-structure' ) ] = implode( ', ', $terms );

    $roots = [];
    foreach ( $report['roots'] as $post_type => $title ) {
      $roots[] = $post_type . ' → ' . $title;
    }
    $rows[ __( 'Root pages adopted', 'presswell-site-structure' ) ] = implode( ', ', $roots );
    $rows[ __( 'Theme calls to replace', 'presswell-site-structure' ) ] = implode( ', ', (array) $report['theme_calls'] );
    $rows[ __( 'NavXT blocks to replace', 'presswell-site-structure' ) ] = implode( ', ', (array) $report['blocks'] );
    $rows[ __( 'NavXT widgets', 'presswell-site-structure' ) ] = (string) (int) $report['widgets'];

    return $rows;
  }

  if ( isset( $report['source'] ) && 'nsfp' === $report['source'] ) {
    foreach ( (array) $report['post_types'] as $row ) {
      $detail = [];
      /* translators: %d: number of posts. */
      $detail[] = sprintf( _n( '%d featured', '%d featured', (int) $row['posts'], 'presswell-site-structure' ), (int) $row['posts'] );

      if ( $row['already'] ) {
        /* translators: %d: number of posts. */
        $detail[] = sprintf( __( '%d already featured', 'presswell-site-structure' ), (int) $row['already'] );
      }

      /* translators: %d: limit. */
      $detail[] = $row['limit'] ? sprintf( __( 'limit %d', 'presswell-site-structure' ), (int) $row['limit'] ) : __( 'no limit', 'presswell-site-structure' );
      $rows[ $row['label'] ] = implode( ', ', $detail );
    }

    $rows[ __( 'Theme queries to replace', 'presswell-site-structure' ) ] = implode( ', ', (array) $report['theme_calls'] );
    $rows[ __( 'NS Featured Posts widgets', 'presswell-site-structure' ) ] = (string) (int) $report['widgets'];

    return $rows;
  }

  if ( isset( $report['source'] ) && 'reorder_by_term' === $report['source'] ) {
    $rows[ __( 'Terms with an order', 'presswell-site-structure' ) ] = (string) (int) $report['terms'];
    $rows[ __( 'Post positions', 'presswell-site-structure' ) ] = (string) (int) $report['posts'];
    $rows[ __( 'Taxonomies', 'presswell-site-structure' ) ] = implode( ', ', (array) $report['taxonomies'] );
    $rows[ __( 'Skipped (term not found)', 'presswell-site-structure' ) ] = (string) count( (array) $report['skipped'] );

    if ( ! empty( $report['ignored'] ) ) {
      $rows[ __( 'Left out (menus)', 'presswell-site-structure' ) ] = (string) count( (array) $report['ignored'] );
    }

    return $rows;
  }

  if ( isset( $report['settings']['post_types'] ) ) {
    $rows[ __( 'Tree post types', 'presswell-site-structure' ) ] = implode( ', ', (array) $report['settings']['post_types'] );
  }

  if ( ! empty( $report['settings']['menu'] ) ) {
    $menu = wp_get_nav_menu_object( (int) $report['settings']['menu']['menu_id'] );
    $rows[ __( 'Menu', 'presswell-site-structure' ) ] = ( $menu ? $menu->name : '#' . (int) $report['settings']['menu']['menu_id'] ) . ( ! empty( $report['settings']['menu']['enabled'] ) ? '' : ' ' . __( '(sync off)', 'presswell-site-structure' ) );
  }

  if ( ! empty( $report['settings']['roots'] ) ) {
    $roots = [];
    foreach ( $report['settings']['roots'] as $post_type => $page_id ) {
      $roots[] = $post_type . ' → ' . get_the_title( (int) $page_id );
    }
    $rows[ __( 'Root pages', 'presswell-site-structure' ) ] = implode( ', ', $roots );
  }

  if ( isset( $report['meta'] ) && is_array( $report['meta'] ) ) {
    $rows[ __( 'Page settings copied', 'presswell-site-structure' ) ] = (string) array_sum( $report['meta'] );
  }

  if ( isset( $report['page_items'] ) ) {
    $rows[ __( 'Menu items for pages', 'presswell-site-structure' ) ] = (string) (int) $report['page_items'];
  }

  if ( isset( $report['links'] ) && is_array( $report['links'] ) ) {
    /* translators: 1: adopted count, 2: created count, 3: skipped count. */
    $rows[ __( 'Links', 'presswell-site-structure' ) ] = sprintf( __( '%1$d kept, %2$d recreated, %3$d skipped', 'presswell-site-structure' ), (int) $report['links']['adopted'], (int) $report['links']['created'], (int) $report['links']['skipped'] );
  }

  if ( ! empty( $report['theme_calls'] ) ) {
    $rows[ __( 'Theme code to update', 'presswell-site-structure' ) ] = implode( ', ', (array) $report['theme_calls'] );
  }

  foreach ( [ 'posts' => __( 'Link posts', 'presswell-site-structure' ), 'meta' => __( 'Meta rows', 'presswell-site-structure' ), 'options' => __( 'Options', 'presswell-site-structure' ), 'capabilities' => __( 'Role capabilities', 'presswell-site-structure' ), 'user_meta' => __( 'User preferences', 'presswell-site-structure' ) ] as $key => $label ) {
    if ( isset( $report[ $key ] ) && ! is_array( $report[ $key ] ) ) {
      $rows[ $label ] = (string) (int) $report[ $key ];
    }
  }

  return $rows;
};

$render_report = static function( $report, $title ) use ( $report_rows ) {
  if ( ! is_array( $report ) ) {
    return;
  }
  ?>
  <h3><?php echo esc_html( $title ); ?></h3>
  <?php if ( empty( $report['ok'] ) ) : ?>
    <p><span class="pwss-badge is-error"><?php echo esc_html( isset( $report['error'] ) ? $report['error'] : '' ); ?></span></p>
    <?php return; ?>
  <?php endif; ?>
  <table class="widefat striped pwss-import-report">
    <tbody>
      <?php foreach ( $report_rows( $report ) as $label => $value ) : ?>
        <tr>
          <th scope="row"><?php echo esc_html( $label ); ?></th>
          <td><?php echo esc_html( '' === $value ? '—' : $value ); ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php if ( ! empty( $report['warnings'] ) ) : ?>
    <ul class="pwss-import-warnings">
      <?php foreach ( (array) $report['warnings'] as $warning ) : ?>
        <li><span class="pwss-badge is-warning"><?php echo esc_html__( 'Note', 'presswell-site-structure' ); ?></span> <?php echo esc_html( $warning ); ?></li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
  <?php
};

$render_menu_preview = static function( $preview ) {
  if ( ! is_array( $preview ) ) {
    return;
  }

  $labels = [
    'added' => [ __( 'Added', 'presswell-site-structure' ), 'is-success' ],
    'removed' => [ __( 'Removed', 'presswell-site-structure' ), 'is-error' ],
    'moved' => [ __( 'Moved', 'presswell-site-structure' ), 'is-info' ],
    'renamed' => [ __( 'Renamed', 'presswell-site-structure' ), 'is-warning' ],
    'changed' => [ __( 'Link changed', 'presswell-site-structure' ), 'is-warning' ],
  ];
  $counts = $preview['counts'];
  $summary = [];
  $count_labels = [
    /* translators: %d: number of menu items. */
    'added' => _n( '%d added', '%d added', $counts['added'], 'presswell-site-structure' ),
    /* translators: %d: number of menu items. */
    'removed' => _n( '%d removed', '%d removed', $counts['removed'], 'presswell-site-structure' ),
    /* translators: %d: number of menu items. */
    'moved' => _n( '%d moved', '%d moved', $counts['moved'], 'presswell-site-structure' ),
    /* translators: %d: number of menu items. */
    'renamed' => _n( '%d renamed', '%d renamed', $counts['renamed'], 'presswell-site-structure' ),
    /* translators: %d: number of menu items. */
    'changed' => _n( '%d link changed', '%d links changed', $counts['changed'], 'presswell-site-structure' ),
  ];

  foreach ( $count_labels as $mark => $text ) {
    if ( $counts[ $mark ] > 0 ) {
      $summary[] = sprintf( $text, $counts[ $mark ] );
    }
  }

  $list = static function( array $rows, $empty ) use ( $labels ) {
    if ( ! $rows ) {
      echo '<p class="pwss-muted">' . esc_html( $empty ) . '</p>';
      return;
    }

    // Unchanged parents of changed rows stay in "Only show changes", so nesting reads right.
    $context = [];
    foreach ( $rows as $index => $row ) {
      $depth = $row['marks'] ? $row['depth'] : 0;

      for ( $before = $index - 1; $before >= 0 && $depth > 0; $before-- ) {
        if ( $rows[ $before ]['depth'] < $depth ) {
          $context[ $before ] = true;
          $depth = $rows[ $before ]['depth'];
        }
      }
    }
    ?>
    <ul class="pwss-menu-diff-list">
      <?php foreach ( $rows as $index => $row ) : ?>
        <li class="<?php echo esc_attr( $row['marks'] ? 'is-changed' : ( isset( $context[ $index ] ) ? 'is-unchanged is-context' : 'is-unchanged' ) ); ?>" style="<?php echo esc_attr( '--pwss-depth: ' . (int) $row['depth'] ); ?>">
          <span class="pwss-menu-diff-label"><?php echo esc_html( $row['label'] ); ?></span>
          <?php foreach ( $row['marks'] as $mark ) : ?>
            <span class="pwss-badge <?php echo esc_attr( $labels[ $mark ][1] ); ?>"><?php echo esc_html( $labels[ $mark ][0] ); ?></span>
          <?php endforeach; ?>
          <span class="pwss-menu-diff-url pwss-muted"><?php echo esc_html( wp_make_link_relative( $row['url'] ) ); ?></span>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php
  };
  ?>
  <div class="pwss-menu-diff">
    <h4>
      <?php
      /* translators: %s: menu name. */
      echo esc_html( sprintf( __( 'Menu: %s', 'presswell-site-structure' ), $preview['menu'] ) );
      ?>
    </h4>
    <p>
      <?php
      if ( ! $summary ) {
        echo esc_html__( 'The menu will look the same.', 'presswell-site-structure' );
      } else {
        /* translators: %s: list of changes, such as "2 added, 1 moved". */
        echo esc_html( sprintf( __( 'After the import and the next menu sync: %s.', 'presswell-site-structure' ), implode( ', ', $summary ) ) );
      }

      if ( empty( $preview['sync'] ) ) {
        echo ' ' . esc_html__( 'Menu sync stays off, so the menu isn\'t rebuilt from the tree.', 'presswell-site-structure' );
      }
      ?>
    </p>
    <?php if ( $summary ) : ?>
      <label class="pwss-menu-diff-filter"><input type="checkbox" checked> <?php echo esc_html__( 'Only show changes', 'presswell-site-structure' ); ?></label>
    <?php endif; ?>
    <div class="pwss-menu-diff-columns">
      <div>
        <h5><?php echo esc_html__( 'Now', 'presswell-site-structure' ); ?></h5>
        <?php $list( $preview['before'], __( 'Nothing shows in the menu.', 'presswell-site-structure' ) ); ?>
      </div>
      <div>
        <h5><?php echo esc_html__( 'After import', 'presswell-site-structure' ); ?></h5>
        <?php $list( $preview['after'], __( 'Nothing shows in the menu.', 'presswell-site-structure' ) ); ?>
      </div>
    </div>
  </div>
  <?php
};

$render_url_changes = static function( $urls ) {
  if ( empty( $urls ) ) {
    return;
  }

  $change = static function( array $pair ) {
    echo esc_html( '' !== $pair[0] ? wp_make_link_relative( $pair[0] ) : '—' );

    if ( $pair[0] !== $pair[1] ) {
      echo ' → <strong>' . esc_html( '' !== $pair[1] ? wp_make_link_relative( $pair[1] ) : '—' ) . '</strong>';
    }
  };
  ?>
  <h4><?php echo esc_html__( 'URLs', 'presswell-site-structure' ); ?></h4>
  <table class="widefat striped pwss-url-changes">
    <thead>
      <tr>
        <th scope="col"><?php echo esc_html__( 'Post type', 'presswell-site-structure' ); ?></th>
        <th scope="col"><?php echo esc_html__( 'Archive', 'presswell-site-structure' ); ?></th>
        <th scope="col"><?php echo esc_html__( 'Example post', 'presswell-site-structure' ); ?></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ( $urls as $row ) : ?>
        <tr>
          <td>
            <?php echo esc_html( $row['label'] ); ?>
            <?php if ( $row['changed'] ) : ?>
              <span class="pwss-muted">
                <?php
                /* translators: %d: number of posts. */
                echo esc_html( sprintf( _n( '%d post', '%d posts', $row['posts'], 'presswell-site-structure' ), $row['posts'] ) );
                ?>
              </span>
            <?php else : ?>
              <span class="pwss-badge"><?php echo esc_html__( 'Unchanged', 'presswell-site-structure' ); ?></span>
            <?php endif; ?>
          </td>
          <td><?php $change( $row['archive'] ); ?></td>
          <td>
            <?php
            if ( '' !== $row['example'][0] ) {
              $change( $row['example'] );
            } else {
              echo '—';
            }
            ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
  <?php if ( in_array( true, array_column( $urls, 'changed' ), true ) ) : ?>
    <p class="pwss-muted"><?php echo esc_html__( 'Old post URLs aren\'t redirected. WordPress finds some by their slug; add redirects for links you rely on.', 'presswell-site-structure' ); ?></p>
  <?php endif; ?>
  <?php
};

$button_form = static function( $action, $run, $label, $primary, $confirm = '' ) {
  ?>
  <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="POST" class="pwss-import-form" data-pwss-confirm="<?php echo esc_attr( $confirm ); ?>">
    <input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
    <input type="hidden" name="run" value="<?php echo $run ? '1' : '0'; ?>">
    <?php wp_nonce_field( PWSS::NONCE_IMPORT ); ?>
    <button type="submit" class="button <?php echo $primary ? 'button-primary' : ''; ?>"><?php echo esc_html( $label ); ?></button>
  </form>
  <?php
};
?>
<?php
$np_visible = $detected['found'] || $nested_pages_active || is_array( $import_report ) || is_array( $cleanup_report );
$anything = $np_visible || $rbt_keys > 0 || is_array( $rbt_report ) || $navxt_found || is_array( $navxt_report ) || $ordering_detected['found'] || is_array( $ordering_report ) || $nsfp_detected['found'] || is_array( $nsfp_report );
?>
<div class="pwss-tools">

<?php if ( ! $anything ) : ?>
  <h2><?php echo esc_html__( 'Import from Other Plugins', 'presswell-site-structure' ); ?></h2>
  <p><?php echo esc_html__( 'Nothing to import. When one of these plugins has left data on this site, its importer appears here:', 'presswell-site-structure' ); ?></p>
  <ul class="pwss-import-sources">
    <li><?php echo esc_html__( 'Nested Pages: tree and menu settings, page menu settings, links, the synced menu, and root pages', 'presswell-site-structure' ); ?></li>
    <li><?php echo esc_html__( 'Reorder by Term: post order within terms', 'presswell-site-structure' ); ?></li>
    <li><?php echo esc_html__( 'Breadcrumb NavXT: breadcrumb settings and root pages', 'presswell-site-structure' ); ?></li>
    <li><?php echo esc_html__( 'Intuitive Custom Post Order, Simple Custom Post Order, Post Types Order, Category Order and Taxonomy Terms Order, and Reorder Posts: post and term order', 'presswell-site-structure' ); ?></li>
    <li><?php echo esc_html__( 'NS Featured Posts: featured posts and their limits', 'presswell-site-structure' ); ?></li>
  </ul>
  <p class="pwss-muted"><?php echo esc_html__( 'Each importer starts with a dry run and leaves the other plugin\'s data in place. Only the Nested Pages cleanup, a separate step, deletes it.', 'presswell-site-structure' ); ?></p>
<?php endif; ?>

<?php if ( $np_visible ) : ?>
<?php $pwss_sections = 1; ?>
<h2><?php echo esc_html__( 'Import from Nested Pages', 'presswell-site-structure' ); ?></h2>
<p>
  <?php echo esc_html__( 'Bring over Nested Pages settings, page menu settings, links, and the synced menu. Run a dry run first to see what will change. Page order and parents are already in WordPress and need no import.', 'presswell-site-structure' ); ?>
</p>

<?php if ( $nested_pages_active ) : ?>
  <div class="notice notice-warning inline"><p><?php echo esc_html__( 'Nested Pages is active. Deactivate it before importing; you can run a dry run now.', 'presswell-site-structure' ); ?></p></div>
<?php endif; ?>

<h3><?php echo esc_html__( '1. Import', 'presswell-site-structure' ); ?></h3>
<?php if ( ! $detected['found'] ) : ?>
  <p class="pwss-muted"><?php echo esc_html__( 'No Nested Pages data was found.', 'presswell-site-structure' ); ?></p>
<?php else : ?>
  <p>
    <?php
    /* translators: 1: options count, 2: link count, 3: meta row count. */
    echo esc_html( sprintf( __( 'Found %1$d settings, %2$d links, and %3$d page settings from Nested Pages.', 'presswell-site-structure' ), $detected['options'], $detected['links'], $detected['meta'] ) );
    ?>
  </p>
  <div class="pwss-import-buttons">
    <?php $button_form( PWSS::ACTION_IMPORT, false, __( 'Dry run', 'presswell-site-structure' ), false ); ?>
    <?php if ( ! $nested_pages_active ) : ?>
      <?php $button_form( PWSS::ACTION_IMPORT, true, __( 'Import', 'presswell-site-structure' ), true ); ?>
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php
if ( is_array( $preview ) && 'import' === $preview['type'] ) {
  $render_report( $preview['report'], __( 'Dry run', 'presswell-site-structure' ) );

  if ( ! empty( $preview['report']['ok'] ) ) {
    $render_menu_preview( isset( $preview['report']['menu_preview'] ) ? $preview['report']['menu_preview'] : null );
    $render_url_changes( isset( $preview['report']['urls'] ) ? $preview['report']['urls'] : [] );
  }
}

if ( is_array( $import_report ) ) {
  /* translators: %s: date and time. */
  $render_report( $import_report, sprintf( __( 'Imported %s', 'presswell-site-structure' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $import_report['time'] ) ) );
}

if ( is_array( $import_undo ) ) :
  ?>
  <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="POST" class="pwss-import-form" data-pwss-confirm="<?php echo esc_attr__( 'Undo the import? Menu changes made since then are lost.', 'presswell-site-structure' ); ?>">
    <input type="hidden" name="action" value="<?php echo esc_attr( PWSS::ACTION_IMPORT_UNDO ); ?>">
    <?php wp_nonce_field( PWSS::NONCE_IMPORT ); ?>
    <p>
      <?php echo esc_html__( 'Undo restores the menu and settings from before the import and removes the page settings it copied. Available until the cleanup.', 'presswell-site-structure' ); ?>
    </p>
    <button type="submit" class="button"><?php echo esc_html__( 'Undo import', 'presswell-site-structure' ); ?></button>
  </form>
  <?php
endif;
?>

<h3><?php echo esc_html__( '2. Clean up', 'presswell-site-structure' ); ?></h3>
<p><?php echo esc_html__( 'After checking the tree and the menu, delete what Nested Pages left behind: its link posts, page settings, options, role capabilities, and saved preferences. Your pages and menu are not touched.', 'presswell-site-structure' ); ?></p>
<div class="pwss-import-buttons">
  <?php $button_form( PWSS::ACTION_IMPORT_CLEANUP, false, __( 'Dry run', 'presswell-site-structure' ), false ); ?>
  <?php if ( ! $nested_pages_active && is_array( $import_report ) ) : ?>
    <?php $button_form( PWSS::ACTION_IMPORT_CLEANUP, true, __( 'Delete Nested Pages data', 'presswell-site-structure' ), false, __( 'Permanently delete Nested Pages\' link posts, page settings, options, role capabilities, and preferences? This can\'t be undone.', 'presswell-site-structure' ) ); ?>
  <?php endif; ?>
</div>

<?php
if ( is_array( $preview ) && 'cleanup' === $preview['type'] ) {
  $render_report( $preview['report'], __( 'Cleanup dry run', 'presswell-site-structure' ) );
}

if ( is_array( $cleanup_report ) ) {
  $render_report( $cleanup_report, __( 'Cleaned up', 'presswell-site-structure' ) );
}
?>

<?php endif; ?>

<?php if ( $rbt_keys > 0 || is_array( $rbt_report ) ) : ?>
  <?php echo empty( $pwss_sections ) ? '' : '<hr>'; $pwss_sections = 1; ?>
  <h2><?php echo esc_html__( 'Import from Reorder by Term', 'presswell-site-structure' ); ?></h2>
  <p>
    <?php
    /* translators: %d: number of ordered terms. */
    echo esc_html( sprintf( _n( 'Found a post order for %d term from Reorder by Term.', 'Found post orders for %d terms from Reorder by Term.', $rbt_keys, 'presswell-site-structure' ), $rbt_keys ) );
    echo ' ';
    echo esc_html__( 'Importing copies each order and turns on “Order posts in terms” for those taxonomies. Reorder by Term’s data is left in place, so theme queries that read it keep working until you switch them to the new order.', 'presswell-site-structure' );
    ?>
  </p>
  <div class="pwss-import-buttons">
    <?php $button_form( PWSS::ACTION_IMPORT_RBT, false, __( 'Dry run', 'presswell-site-structure' ), false ); ?>
    <?php $button_form( PWSS::ACTION_IMPORT_RBT, true, __( 'Import post order', 'presswell-site-structure' ), true ); ?>
  </div>

  <?php
  if ( is_array( $preview ) && 'rbt' === $preview['type'] ) {
    $render_report( $preview['report'], __( 'Dry run', 'presswell-site-structure' ) );
  }

  if ( is_array( $rbt_report ) ) {
    /* translators: %s: date and time. */
    $render_report( $rbt_report, sprintf( __( 'Imported %s', 'presswell-site-structure' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $rbt_report['time'] ) ) );
  }
  ?>
<?php endif; ?>
<?php if ( $navxt_found || is_array( $navxt_report ) ) : ?>
  <?php echo empty( $pwss_sections ) ? '' : '<hr>'; $pwss_sections = 1; ?>
  <h2><?php echo esc_html__( 'Import from Breadcrumb NavXT', 'presswell-site-structure' ); ?></h2>
  <p>
    <?php echo esc_html__( 'Copies Breadcrumb NavXT\'s settings into the breadcrumb settings, and its custom post type root pages (for breadcrumbs and menu highlighting only; URLs don\'t change). The report lists theme files, content, and widgets that still use NavXT. NavXT\'s own settings are left in place.', 'presswell-site-structure' ); ?>
  </p>
  <div class="pwss-import-buttons">
    <?php $button_form( PWSS::ACTION_IMPORT_NAVXT, false, __( 'Dry run', 'presswell-site-structure' ), false ); ?>
    <?php $button_form( PWSS::ACTION_IMPORT_NAVXT, true, __( 'Import breadcrumb settings', 'presswell-site-structure' ), true ); ?>
  </div>

  <?php
  if ( is_array( $preview ) && 'navxt' === $preview['type'] ) {
    $render_report( $preview['report'], __( 'Dry run', 'presswell-site-structure' ) );
  }

  if ( is_array( $navxt_report ) ) {
    /* translators: %s: date and time. */
    $render_report( $navxt_report, sprintf( __( 'Imported %s', 'presswell-site-structure' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $navxt_report['time'] ) ) );
  }
  ?>
<?php endif; ?>
<?php if ( $ordering_detected['found'] || is_array( $ordering_report ) ) : ?>
  <?php echo empty( $pwss_sections ) ? '' : '<hr>'; $pwss_sections = 1; ?>
  <h2><?php echo esc_html__( 'Import from post and term ordering plugins', 'presswell-site-structure' ); ?></h2>
  <p>
    <?php echo esc_html__( 'For Intuitive Custom Post Order, Simple Custom Post Order, Post Types Order, Category Order and Taxonomy Terms Order, and Reorder Posts. Post order is already stored where the tree reads it, so this turns on a tree (and “Use order on site”) for the post types they ordered. Term order is copied from their term_order column, and term ordering is turned on. Their data is left in place.', 'presswell-site-structure' ); ?>
  </p>
  <div class="pwss-import-buttons">
    <?php $button_form( PWSS::ACTION_IMPORT_ORDER_PLUGINS, false, __( 'Dry run', 'presswell-site-structure' ), false ); ?>
    <?php $button_form( PWSS::ACTION_IMPORT_ORDER_PLUGINS, true, __( 'Import order', 'presswell-site-structure' ), true ); ?>
  </div>

  <?php
  if ( is_array( $preview ) && 'ordering' === $preview['type'] ) {
    $render_report( $preview['report'], __( 'Dry run', 'presswell-site-structure' ) );
  }

  if ( is_array( $ordering_report ) ) {
    /* translators: %s: date and time. */
    $render_report( $ordering_report, sprintf( __( 'Imported %s', 'presswell-site-structure' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $ordering_report['time'] ) ) );
  }
  ?>
<?php endif; ?>

<?php if ( $nsfp_detected['found'] || is_array( $nsfp_report ) ) : ?>
  <?php echo empty( $pwss_sections ) ? '' : '<hr>'; $pwss_sections = 1; ?>
  <h2><?php echo esc_html__( 'Import from NS Featured Posts', 'presswell-site-structure' ); ?></h2>
  <p>
    <?php
    if ( $nsfp_detected['posts'] > 0 ) {
      /* translators: %d: number of posts. */
      echo esc_html( sprintf( _n( 'Found %d featured post from NS Featured Posts.', 'Found %d featured posts from NS Featured Posts.', $nsfp_detected['posts'], 'presswell-site-structure' ), $nsfp_detected['posts'] ) );
      echo ' ';
    }
    echo esc_html__( 'Importing turns on Featured Posts for its post types with the same limits (radio mode becomes a limit of 1), and features the same posts, newest first. The report lists theme queries and widgets that still use it. Its data is left in place.', 'presswell-site-structure' );
    ?>
  </p>
  <div class="pwss-import-buttons">
    <?php $button_form( PWSS::ACTION_IMPORT_NSFP, false, __( 'Dry run', 'presswell-site-structure' ), false ); ?>
    <?php $button_form( PWSS::ACTION_IMPORT_NSFP, true, __( 'Import featured posts', 'presswell-site-structure' ), true ); ?>
  </div>

  <?php
  if ( is_array( $preview ) && 'nsfp' === $preview['type'] ) {
    $render_report( $preview['report'], __( 'Dry run', 'presswell-site-structure' ) );
  }

  if ( is_array( $nsfp_report ) ) {
    /* translators: %s: date and time. */
    $render_report( $nsfp_report, sprintf( __( 'Imported %s', 'presswell-site-structure' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $nsfp_report['time'] ) ) );
  }
  ?>
<?php endif; ?>

<?php
$tool_section = static function( $title, $description, $tool, $button, $confirm = '' ) {
  ?>
  <hr>
  <h2><?php echo esc_html( $title ); ?></h2>
  <p><?php echo esc_html( $description ); ?></p>
  <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="POST" data-pwss-confirm="<?php echo esc_attr( $confirm ); ?>">
    <input type="hidden" name="action" value="<?php echo esc_attr( PWSS::ACTION_DEBUG_TOOL ); ?>">
    <input type="hidden" name="tool" value="<?php echo esc_attr( $tool ); ?>">
    <?php wp_nonce_field( PWSS::NONCE_DEBUG ); ?>
    <?php submit_button( $button, 'primary', 'submit', true ); ?>
  </form>
  <?php
};

if ( $menu_enabled ) {
  $tool_section( __( 'Sync Menu', 'presswell-site-structure' ), __( 'Rebuild the managed menu (and its Navigation block menu) from the tree now, instead of after the next change.', 'presswell-site-structure' ), 'sync_menu', __( 'Sync Menu', 'presswell-site-structure' ) );
}

$tool_section( __( 'Update Root Paths', 'presswell-site-structure' ), __( 'Recompute root page paths and flush rewrite rules. Try this when a post type\'s URLs return 404.', 'presswell-site-structure' ), 'refresh_roots', __( 'Update Root Paths', 'presswell-site-structure' ) );
$tool_section( __( 'Clear Tree Caches', 'presswell-site-structure' ), __( 'Rebuild cached trees on their next load, after changes made outside WordPress.', 'presswell-site-structure' ), 'clear_caches', __( 'Clear Tree Caches', 'presswell-site-structure' ) );
$tool_section( __( 'Reset Expanded Rows', 'presswell-site-structure' ), __( 'Forget which rows every user has expanded, so trees open collapsed.', 'presswell-site-structure' ), 'reset_expanded', __( 'Reset Expanded Rows', 'presswell-site-structure' ), __( 'Collapse the trees for every user?', 'presswell-site-structure' ) );
$tool_section( __( 'Export Settings', 'presswell-site-structure' ), __( 'Download these settings as JSON to copy them to another site.', 'presswell-site-structure' ), 'export_settings', __( 'Export Settings', 'presswell-site-structure' ) );
?>

<hr>
<h2><?php echo esc_html__( 'Import Settings', 'presswell-site-structure' ); ?></h2>
<p><?php echo esc_html__( 'Replace these settings with an export. Root pages and the managed menu are matched by ID, so on another site they\'re skipped when the page or menu isn\'t found; choose them again after importing.', 'presswell-site-structure' ); ?></p>
<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="POST" enctype="multipart/form-data" data-pwss-confirm="<?php echo esc_attr__( 'Replace all Site Structure settings with this export?', 'presswell-site-structure' ); ?>">
  <input type="hidden" name="action" value="<?php echo esc_attr( PWSS::ACTION_DEBUG_TOOL ); ?>">
  <input type="hidden" name="tool" value="import_settings">
  <?php wp_nonce_field( PWSS::NONCE_DEBUG ); ?>
  <label for="pwss_settings_file"><?php echo esc_html__( 'JSON File', 'presswell-site-structure' ); ?></label>
  <input type="file" name="pwss_settings_file" id="pwss_settings_file" accept="application/json,.json">
  <?php submit_button( __( 'Import Settings', 'presswell-site-structure' ), 'primary' ); ?>
</form>
</div>
