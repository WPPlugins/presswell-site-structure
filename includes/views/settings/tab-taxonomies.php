<?php
/**
 * Settings tab: taxonomies. Included inside the tab's form from settings.php.
 */
if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

// Included from render_view(), so these variables are local to that method.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
?>
<h2><?php echo esc_html__( 'Taxonomies', 'presswell-site-structure' ); ?></h2>
<p>
  <?php echo esc_html__( 'Reorder terms by dragging. Hierarchical taxonomies (like categories) can also be nested. With “Replace list table” on, the term screen shows the tree beside the Add form; otherwise the term list gets a “Reorder” button.', 'presswell-site-structure' ); ?>
  <?php echo esc_html__( 'With “Order posts in terms” on, each term gets an “Order posts” action for arranging the posts in that term, separately from their order anywhere else.', 'presswell-site-structure' ); ?>
</p>

<table class="widefat striped pwss-tree-settings-table pwss-term-settings-table">
  <thead>
    <tr>
      <th scope="col"><?php echo esc_html__( 'Taxonomy', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Reorder', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Replace list table', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Use order on site', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Order posts in terms', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Use post order on site', 'presswell-site-structure' ); ?></th>
    </tr>
  </thead>
  <tbody>
    <?php foreach ( $term_rows as $row ) : ?>
      <?php $field_base = 'pwss_taxonomies[' . $row['taxonomy'] . ']'; ?>
      <tr>
        <td>
          <strong><?php echo esc_html( $row['label'] ); ?></strong>
          <div class="pwss-muted"><code><?php echo esc_html( $row['taxonomy'] ); ?></code></div>
          <?php if ( '' !== $row['tree_url'] ) : ?>
            <a href="<?php echo esc_url( $row['tree_url'] ); ?>"><?php echo esc_html__( 'Open tree', 'presswell-site-structure' ); ?></a>
          <?php endif; ?>
        </td>
        <?php foreach ( [ 'enabled' => __( 'Reorder', 'presswell-site-structure' ), 'replace_list' => __( 'Replace the term list table with the tree', 'presswell-site-structure' ), 'apply_front_end' => __( 'Use this order on the site', 'presswell-site-structure' ), 'order_posts' => __( 'Order posts within each term', 'presswell-site-structure' ), 'posts_front_end' => __( 'Use the post order on term archives and single-term queries', 'presswell-site-structure' ) ] as $key => $label ) : ?>
          <td>
            <input type="hidden" name="<?php echo esc_attr( $field_base . '[' . $key . ']' ); ?>" value="0">
            <input type="checkbox" name="<?php echo esc_attr( $field_base . '[' . $key . ']' ); ?>" value="1" aria-label="<?php echo esc_attr( $label ); ?>" <?php checked( ! empty( $row[ $key ] ) ); ?>>
          </td>
        <?php endforeach; ?>
      </tr>
    <?php endforeach; ?>
  </tbody>
</table>
