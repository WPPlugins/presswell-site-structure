<?php
/**
 * Settings tab: featured posts. Included inside the tab's form from settings.php.
 */
if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

// Included from render_view(), so these variables are local to that method.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
?>
<h2><?php echo esc_html__( 'Featured Posts', 'presswell-site-structure' ); ?></h2>
<p>
  <?php echo esc_html__( 'Choose the post types that can have featured posts. Each gets a star in its list, a “Featured” checkbox in the editor, and a Featured screen to arrange them. Show them with the Featured Posts block, or in a query with \'pwss_featured\' => true.', 'presswell-site-structure' ); ?>
</p>

<table class="widefat striped pwss-featured-settings-table">
  <thead>
    <tr>
      <th scope="col"><?php echo esc_html__( 'Post type', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Featured', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Limit', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Re-order', 'presswell-site-structure' ); ?></th>
      <th scope="col"><?php echo esc_html__( 'Featured now', 'presswell-site-structure' ); ?></th>
    </tr>
  </thead>
  <tbody>
    <?php foreach ( $featured_rows as $row ) : ?>
      <?php $field = 'pwss_featured[' . $row['post_type'] . ']'; ?>
      <tr>
        <th scope="row">
          <?php echo esc_html( $row['label'] ); ?>
          <code><?php echo esc_html( $row['post_type'] ); ?></code>
        </th>
        <td>
          <label>
            <input type="checkbox" name="<?php echo esc_attr( $field . '[enabled]' ); ?>" value="1" aria-label="<?php echo esc_html__( 'On', 'presswell-site-structure' ); ?>" <?php checked( $row['enabled'] ); ?>>
          </label>
        </td>
        <td>
          <label class="screen-reader-text" for="<?php echo esc_attr( 'pwss-featured-limit-' . $row['post_type'] ); ?>">
            <?php
            /* translators: %s: post type name. */
            echo esc_html( sprintf( __( 'Limit for %s', 'presswell-site-structure' ), $row['label'] ) );
            ?>
          </label>
          <input type="number" min="0" max="500" step="1" class="small-text" id="<?php echo esc_attr( 'pwss-featured-limit-' . $row['post_type'] ); ?>" name="<?php echo esc_attr( $field . '[limit]' ); ?>" value="<?php echo esc_attr( (string) $row['limit'] ); ?>">
        </td>
        <td>
          <input type="hidden" name="<?php echo esc_attr( $field . '[manual_order]' ); ?>" value="0">
          <input type="checkbox" name="<?php echo esc_attr( $field . '[manual_order]' ); ?>" value="1" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: post type name. */ __( 'Arrange featured %s by hand', 'presswell-site-structure' ), $row['label'] ) ); ?>" <?php checked( $row['manual_order'] ); ?>>
        </td>
        <td>
          <?php if ( $row['enabled'] ) : ?>
            <a href="<?php echo esc_url( $row['screen_url'] ); ?>"><?php echo esc_html( number_format_i18n( $row['count'] ) ); ?></a>
          <?php else : ?>
            —
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
  </tbody>
</table>
<p class="description">
  <?php echo esc_html__( 'Manual order off: shown by date, with no dragging. Limit: 0 for no limit. With a limit of 1, featuring a post replaces the featured one; with a higher limit, a full list must have one removed first. Turning a post type off keeps its featured posts for when it is turned on again.', 'presswell-site-structure' ); ?>
</p>
