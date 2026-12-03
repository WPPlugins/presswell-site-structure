<?php
/**
 * Settings tab: post types and root pages. Included inside the tab's form from settings.php.
 */
if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

// Included from render_view(), so these variables are local to that method.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
?>
<h2><?php echo esc_html__( 'Page Tree', 'presswell-site-structure' ); ?></h2>
<p>
  <?php echo esc_html__( 'Reorder any post type by dragging. Hierarchical types (like pages) can also be nested; flat types are ordered in a single list.', 'presswell-site-structure' ); ?>
</p>

<table class="widefat striped pwss-tree-settings-table">
  <thead>
    <tr>
      <th scope="col"><?php echo esc_html__( 'Post type', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Tree view', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Replace list', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Allow nesting', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Maximum levels', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Use order on site', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Thumbnails', 'presswell-site-structure' ); ?></th>
    </tr>
  </thead>
  <tbody>
    <?php foreach ( $tree_rows as $row ) : ?>
      <?php $field_base = 'pwss_post_types[' . $row['post_type'] . ']'; ?>
      <tr>
        <td>
          <strong><?php echo esc_html( $row['label'] ); ?></strong>
          <div class="pwss-muted"><code><?php echo esc_html( $row['post_type'] ); ?></code></div>
          <?php if ( '' !== $row['tree_url'] ) : ?>
            <a href="<?php echo esc_url( $row['tree_url'] ); ?>"><?php echo esc_html__( 'Open tree', 'presswell-site-structure' ); ?></a>
          <?php endif; ?>
        </td>
        <?php foreach ( [ 'enabled' => __( 'Show tree', 'presswell-site-structure' ), 'replace_list' => __( 'Replace list screen', 'presswell-site-structure' ), 'nesting' => __( 'Allow nesting', 'presswell-site-structure' ) ] as $key => $label ) : ?>
          <td>
            <?php if ( 'nesting' === $key && ! $row['hierarchical'] ) : ?>
              <span class="pwss-muted" title="<?php echo esc_attr__( 'Flat post types are ordered without nesting.', 'presswell-site-structure' ); ?>">—</span>
            <?php else : ?>
              <input type="hidden" name="<?php echo esc_attr( $field_base . '[' . $key . ']' ); ?>" value="0">
              <input type="checkbox" name="<?php echo esc_attr( $field_base . '[' . $key . ']' ); ?>" value="1" aria-label="<?php echo esc_attr( $label ); ?>" <?php checked( ! empty( $row[ $key ] ) ); ?>>
            <?php endif; ?>
          </td>
        <?php endforeach; ?>
        <td>
          <?php if ( $row['hierarchical'] ) : ?>
            <input type="number" min="0" max="50" class="small-text" name="<?php echo esc_attr( $field_base . '[max_depth]' ); ?>" value="<?php echo esc_attr( (string) (int) $row['max_depth'] ); ?>" aria-label="<?php echo esc_attr__( 'Maximum levels (0 for no limit)', 'presswell-site-structure' ); ?>">
            <span class="pwss-muted"><?php echo esc_html__( '0 = no limit', 'presswell-site-structure' ); ?></span>
          <?php else : ?>
            <span class="pwss-muted">—</span>
          <?php endif; ?>
        </td>
        <td>
          <input type="hidden" name="<?php echo esc_attr( $field_base . '[apply_front_end]' ); ?>" value="0">
          <input type="checkbox" name="<?php echo esc_attr( $field_base . '[apply_front_end]' ); ?>" value="1" aria-label="<?php echo esc_attr__( 'Use this order on the site', 'presswell-site-structure' ); ?>" <?php checked( ! empty( $row['apply_front_end'] ) ); ?>>
        </td>
        <td>
          <?php if ( $row['supports_thumbnails'] ) : ?>
            <input type="hidden" name="<?php echo esc_attr( $field_base . '[thumbnails]' ); ?>" value="0">
            <input type="checkbox" name="<?php echo esc_attr( $field_base . '[thumbnails]' ); ?>" value="1" aria-label="<?php echo esc_attr__( 'Show featured images in the tree', 'presswell-site-structure' ); ?>" <?php checked( ! empty( $row['thumbnails'] ) ); ?>>
          <?php else : ?>
            <span class="pwss-muted" title="<?php echo esc_attr__( 'This post type has no featured images.', 'presswell-site-structure' ); ?>">—</span>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
  </tbody>
</table>


<h2><?php echo esc_html__( 'Post Type Root Pages', 'presswell-site-structure' ); ?></h2>
<p>
  <?php echo esc_html__( 'Assign a page as the home of a post type. Its URLs follow the page\'s path, its archive is served at the page\'s URL, and the page is highlighted in menus while viewing that type.', 'presswell-site-structure' ); ?>
</p>

<table class="widefat striped pwss-roots-table">
  <thead>
    <tr>
      <th scope="col"><?php echo esc_html__( 'Post type', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Root page', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'URLs', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Use page path', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Archive at page URL', 'presswell-site-structure' ); ?></th>
    </tr>
  </thead>
  <tbody>
    <tr>
      <td><strong><?php echo esc_html__( 'Posts', 'presswell-site-structure' ); ?></strong></td>
      <td>
        <?php if ( $posts_page_id > 0 ) : ?>
          <?php echo esc_html( get_the_title( $posts_page_id ) ); ?>
        <?php else : ?>
          <span class="pwss-muted"><?php echo esc_html__( 'None', 'presswell-site-structure' ); ?></span>
        <?php endif; ?>
        <div class="pwss-muted">
          <?php
          printf(
            /* translators: %s: link to Reading settings. */
            esc_html__( 'Set in %s.', 'presswell-site-structure' ),
            '<a href="' . esc_url( admin_url( 'options-reading.php' ) ) . '">' . esc_html__( 'Reading settings', 'presswell-site-structure' ) . '</a>'
          );
          ?>
        </div>
      </td>
      <td>
        <?php if ( '' !== $posts_prefix_path ) : ?>
          <code><?php echo esc_html( '/' . $posts_prefix_path . $posts_structure_example ); ?></code>
        <?php elseif ( '' !== $posts_structure_example ) : ?>
          <code><?php echo esc_html( $posts_structure_example ); ?></code>
        <?php else : ?>
          <span class="pwss-muted"><?php echo esc_html__( 'Plain permalinks', 'presswell-site-structure' ); ?></span>
        <?php endif; ?>
      </td>
      <td>
        <?php if ( $posts_page_id > 0 && '' !== $posts_structure_example ) : ?>
          <input type="hidden" name="pwss_posts_prefix" value="0">
          <input type="checkbox" name="pwss_posts_prefix" value="1" aria-label="<?php echo esc_attr__( 'Start post URLs with the posts page path', 'presswell-site-structure' ); ?>" <?php checked( $posts_prefix ); ?>>
          <p class="description"><?php echo esc_html__( 'Only posts change; categories, tags, dates, and other post types keep their URLs.', 'presswell-site-structure' ); ?></p>
        <?php else : ?>
          <span class="pwss-muted" title="<?php echo esc_attr__( 'Needs a posts page and pretty permalinks.', 'presswell-site-structure' ); ?>">—</span>
        <?php endif; ?>
      </td>
      <td class="pwss-muted"><?php echo esc_html__( 'Always (the blog home)', 'presswell-site-structure' ); ?></td>
    </tr>

    <?php if ( empty( $root_rows ) ) : ?>
      <tr>
        <td colspan="5" class="pwss-muted"><?php echo esc_html__( 'No custom post types with public URLs are registered.', 'presswell-site-structure' ); ?></td>
      </tr>
    <?php endif; ?>

    <?php foreach ( $root_rows as $row ) : ?>
      <?php
      $field_base = 'pwss_roots[' . $row['post_type'] . ']';
      $field_id = 'pwss-root-' . $row['post_type'];
      ?>
      <tr>
        <td>
          <label for="<?php echo esc_attr( $field_id ); ?>"><strong><?php echo esc_html( $row['label'] ); ?></strong></label>
          <div class="pwss-muted"><code><?php echo esc_html( $row['post_type'] ); ?></code></div>
        </td>
        <td>
          <?php $page = $row['page']; ?>
          <div class="pwss-page-picker">
            <input type="hidden" class="pwss-page-picker-value" name="<?php echo esc_attr( $field_base . '[page_id]' ); ?>" value="<?php echo esc_attr( (string) $row['page_id'] ); ?>">
            <input type="search" id="<?php echo esc_attr( $field_id ); ?>" class="pwss-page-picker-search" value="<?php echo esc_attr( $page ? $page['title'] : ( $row['page_id'] > 0 ? '#' . $row['page_id'] : '' ) ); ?>" placeholder="<?php echo esc_attr__( 'Search pages…', 'presswell-site-structure' ); ?>" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="<?php echo esc_attr( $field_id . '-results' ); ?>">
            <ul id="<?php echo esc_attr( $field_id . '-results' ); ?>" class="pwss-page-picker-results" role="listbox" aria-label="<?php echo esc_attr__( 'Pages', 'presswell-site-structure' ); ?>" hidden></ul>
            <div class="pwss-muted pwss-page-picker-path"><?php echo esc_html( $page ? $page['path'] . ( '' !== $page['status'] ? ' — ' . $page['status'] : '' ) : '' ); ?></div>
          </div>
          <?php if ( $row['suspended'] ) : ?>
            <p><span class="pwss-badge is-warning"><?php echo esc_html__( 'Page not published; registered URLs in use', 'presswell-site-structure' ); ?></span></p>
          <?php endif; ?>
        </td>
        <td>
          <?php if ( ! $row['has_urls'] ) : ?>
            <span class="pwss-muted"><?php echo esc_html__( 'No public URLs', 'presswell-site-structure' ); ?></span>
          <?php elseif ( '' !== $row['path'] && $row['rewrite'] ) : ?>
            <code>/<?php echo esc_html( $row['path'] ); ?>/…</code>
            <?php if ( $row['registered_slug'] !== $row['path'] ) : ?>
              <div class="pwss-muted">
                <?php
                /* translators: %s: rewrite slug the post type was registered with. */
                echo esc_html( sprintf( __( 'Registered as /%s/', 'presswell-site-structure' ), $row['registered_slug'] ) );
                ?>
              </div>
            <?php endif; ?>
          <?php else : ?>
            <code>/<?php echo esc_html( $row['registered_slug'] ); ?>/…</code>
          <?php endif; ?>
        </td>
        <td>
          <input type="hidden" name="<?php echo esc_attr( $field_base . '[rewrite]' ); ?>" value="0">
          <input type="checkbox" name="<?php echo esc_attr( $field_base . '[rewrite]' ); ?>" value="1" aria-label="<?php echo esc_attr__( 'Use page path for URLs', 'presswell-site-structure' ); ?>" <?php checked( $row['rewrite'] ); ?> <?php disabled( ! $row['has_urls'] ); ?>>
        </td>
        <td>
          <input type="hidden" name="<?php echo esc_attr( $field_base . '[archive]' ); ?>" value="0">
          <input type="checkbox" name="<?php echo esc_attr( $field_base . '[archive]' ); ?>" value="1" aria-label="<?php echo esc_attr__( 'Serve archive at page URL', 'presswell-site-structure' ); ?>" <?php checked( $row['archive'] ); ?> <?php disabled( ! $row['has_urls'] ); ?>>
        </td>
      </tr>
    <?php endforeach; ?>
  </tbody>
</table>
