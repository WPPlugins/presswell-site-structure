<?php
/**
 * Settings tab: breadcrumbs. Included inside the tab's form from settings.php.
 */
if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

// Included from render_view(), so these variables are local to that method.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
?>
<h2><?php echo esc_html__( 'Breadcrumbs', 'presswell-site-structure' ); ?></h2>
<p>
  <?php echo esc_html__( 'Defaults for the Breadcrumbs block, the [pwss_breadcrumbs] shortcode, and pwss_breadcrumbs(). Each can override them. Trails follow the page tree, and posts sit under their root page.', 'presswell-site-structure' ); ?>
</p>

<table class="form-table" role="presentation">
  <tr>
    <th scope="row"><label for="pwss-crumb-home"><?php echo esc_html__( 'Home', 'presswell-site-structure' ); ?></label></th>
    <td>
      <input type="hidden" name="pwss_breadcrumbs[show_home]" value="0">
      <label><input type="checkbox" name="pwss_breadcrumbs[show_home]" value="1" <?php checked( $breadcrumb_settings['show_home'] ); ?>> <?php echo esc_html__( 'Start with a link to the home page, labelled', 'presswell-site-structure' ); ?></label>
      <input type="text" id="pwss-crumb-home" class="regular-text" name="pwss_breadcrumbs[home_label]" value="<?php echo esc_attr( $breadcrumb_settings['home_label'] ); ?>" placeholder="<?php echo esc_attr__( 'Home', 'presswell-site-structure' ); ?>">
    </td>
  </tr>
  <tr>
    <th scope="row"><label for="pwss-crumb-separator"><?php echo esc_html__( 'Separator', 'presswell-site-structure' ); ?></label></th>
    <td>
      <input type="text" id="pwss-crumb-separator" class="small-text" name="pwss_breadcrumbs[separator]" value="<?php echo esc_attr( $breadcrumb_settings['separator'] ); ?>">
      <p class="description"><?php echo esc_html__( 'Leave empty to add separators with CSS instead.', 'presswell-site-structure' ); ?></p>
    </td>
  </tr>
  <tr>
    <th scope="row"><?php echo esc_html__( 'Options', 'presswell-site-structure' ); ?></th>
    <td>
      <?php
      $crumb_options = [
        'use_nav_labels' => __( 'Use pages’ menu labels', 'presswell-site-structure' ),
        'link_current' => __( 'Link the current page', 'presswell-site-structure' ),
        'show_paged' => __( 'Add “Page 2” and so on to paged listings', 'presswell-site-structure' ),
        'schema' => __( 'Add schema.org BreadcrumbList data (turn off if your SEO plugin adds its own)', 'presswell-site-structure' ),
      ];
      ?>
      <?php foreach ( $crumb_options as $key => $label ) : ?>
        <input type="hidden" name="<?php echo esc_attr( 'pwss_breadcrumbs[' . $key . ']' ); ?>" value="0">
        <label><input type="checkbox" name="<?php echo esc_attr( 'pwss_breadcrumbs[' . $key . ']' ); ?>" value="1" <?php checked( ! empty( $breadcrumb_settings[ $key ] ) ); ?>> <?php echo esc_html( $label ); ?></label><br>
      <?php endforeach; ?>
    </td>
  </tr>
</table>

<h2>Single Posts</h2>
<table class="widefat striped pwss-crumb-types-table">
  <thead>
    <tr>
      <th scope="col"><?php echo esc_html__( 'Post type', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Display taxonomy', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Include parent terms', 'presswell-site-structure' ); ?></th>
    </tr>
  </thead>
  <tbody>
    <?php foreach ( $breadcrumb_type_rows as $row ) : ?>
      <?php $field_base = 'pwss_breadcrumbs[post_types][' . $row['post_type'] . ']'; ?>
      <tr>
        <td><strong><?php echo esc_html( $row['label'] ); ?></strong></td>
        <td>
          <?php if ( empty( $row['taxonomies'] ) ) : ?>
            <span class="pwss-muted"><?php echo esc_html__( 'No taxonomies', 'presswell-site-structure' ); ?></span>
            <input type="hidden" name="<?php echo esc_attr( $field_base . '[taxonomy]' ); ?>" value="">
          <?php else : ?>
            <select name="<?php echo esc_attr( $field_base . '[taxonomy]' ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: post type name. */ __( 'Term shown for %s', 'presswell-site-structure' ), $row['label'] ) ); ?>">
              <option value=""><?php echo esc_html__( 'None', 'presswell-site-structure' ); ?></option>
              <?php foreach ( $row['taxonomies'] as $taxonomy => $taxonomy_label ) : ?>
                <option value="<?php echo esc_attr( $taxonomy ); ?>" <?php selected( $row['taxonomy'], $taxonomy ); ?>><?php echo esc_html( $taxonomy_label ); ?></option>
              <?php endforeach; ?>
            </select>
          <?php endif; ?>
        </td>
        <td>
          <?php if ( empty( $row['taxonomies'] ) ) : ?>
            <span class="pwss-muted">—</span>
            <input type="hidden" name="<?php echo esc_attr( $field_base . '[term_parents]' ); ?>" value="<?php echo $row['term_parents'] ? '1' : '0'; ?>">
          <?php else : ?>
            <input type="hidden" name="<?php echo esc_attr( $field_base . '[term_parents]' ); ?>" value="0">
            <input type="checkbox" name="<?php echo esc_attr( $field_base . '[term_parents]' ); ?>" value="1" aria-label="<?php echo esc_attr__( 'Include parent terms', 'presswell-site-structure' ); ?>" <?php checked( $row['term_parents'] ); ?>>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
  </tbody>
</table>

<?php if ( ! empty( $breadcrumb_taxonomy_rows ) ) : ?>
  <h2>Post Type Archives</h2>
  <table class="widefat striped pwss-crumb-taxonomies-table">
    <thead>
      <tr>
        <th scope="col"><?php echo esc_html__( 'Post type', 'presswell-site-structure' ); ?></th>
        <th scope="col"><?php echo esc_html__( 'Include parent terms', 'presswell-site-structure' ); ?></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ( $breadcrumb_taxonomy_rows as $row ) : ?>
        <?php $field_base = 'pwss_breadcrumbs[taxonomies][' . $row['taxonomy'] . ']'; ?>
        <tr>
          <td><strong><?php echo esc_html( $row['label'] ); ?></strong></td>
          <td>
            <input type="hidden" name="<?php echo esc_attr( $field_base . '[term_parents]' ); ?>" value="0">
            <input type="checkbox" name="<?php echo esc_attr( $field_base . '[term_parents]' ); ?>" value="1" aria-label="<?php echo esc_attr__( 'Include parent terms', 'presswell-site-structure' ); ?>" <?php checked( $row['term_parents'] ); ?>>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
<?php endif; ?>
