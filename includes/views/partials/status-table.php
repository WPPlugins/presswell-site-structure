<?php
/**
 * Debug tab status table. Included from render_view(), so its variables are local.
 *
 * @var array $rows Rows, each with label, value, and status (ok, warning, or '').
 */
if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
$rows = isset( $rows ) && is_array( $rows ) ? $rows : [];
?>
<h2><?php echo esc_html__( 'Status', 'presswell-site-structure' ); ?></h2>
<table class="widefat striped pwss-status-table">
  <tbody>
    <?php foreach ( $rows as $row ) : ?>
      <?php $status = isset( $row['status'] ) ? (string) $row['status'] : ''; ?>
      <tr class="<?php echo 'warning' === $status ? 'is-warning' : ( 'ok' === $status ? 'is-ok' : '' ); ?>">
        <th scope="row"><?php echo esc_html( (string) $row['label'] ); ?></th>
        <td>
          <?php if ( 'warning' === $status ) : ?>
            <span class="dashicons dashicons-warning" aria-hidden="true"></span>
            <span class="screen-reader-text"><?php echo esc_html__( 'Needs attention:', 'presswell-site-structure' ); ?></span>
          <?php endif; ?>
          <?php echo esc_html( (string) $row['value'] ); ?>
        </td>
      </tr>
    <?php endforeach; ?>
  </tbody>
</table>
