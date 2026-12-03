<?php
/**
 * Settings tab: Debug. Status, integrity checks with fixes, and the debug log.
 */
if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

// Included from render_view(), so these variables are local to that method.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound

$debug_button = static function( $action, array $fields, $label, $class = 'button', $confirm = '' ) {
  ?>
  <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="POST" class="pwss-inline-form">
    <input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
    <?php foreach ( $fields as $name => $value ) : ?>
      <input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>">
    <?php endforeach; ?>
    <?php wp_nonce_field( PWSS::NONCE_DEBUG ); ?>
    <button type="submit" class="<?php echo esc_attr( $class ); ?>" data-pwss-confirm="<?php echo esc_attr( $confirm ); ?>"><?php echo esc_html( $label ); ?></button>
  </form>
  <?php
};
?>
<div class="pwss-debug">
  <?php $this->render_view( 'partials/status-table.php', [ 'rows' => $status_rows ] ); ?>

  <h2 id="pwss-checks"><?php echo esc_html__( 'Integrity Checks', 'presswell-site-structure' ); ?></h2>
  <p><?php echo esc_html__( 'Problems in the stored structure, usually left by imports, other plugins, or direct database edits. Fixes are offered only where they are safe.', 'presswell-site-structure' ); ?></p>
  <table class="widefat striped pwss-checks-table">
    <thead>
      <tr>
        <th scope="col"><?php echo esc_html__( 'Check', 'presswell-site-structure' ); ?></th>
        <th scope="col"><?php echo esc_html__( 'Found', 'presswell-site-structure' ); ?></th>
        <th scope="col"><?php echo esc_html__( 'Fix', 'presswell-site-structure' ); ?></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ( $checks as $check ) : ?>
        <tr class="<?php echo $check['count'] > 0 ? 'is-warning' : 'is-ok'; ?>">
          <td>
            <strong><?php echo esc_html( $check['label'] ); ?></strong>
            <?php if ( $check['count'] > 0 && '' !== $check['help'] ) : ?>
              <div class="pwss-muted"><?php echo esc_html( $check['help'] ); ?></div>
            <?php endif; ?>
            <?php if ( ! empty( $check['examples'] ) ) : ?>
              <div class="pwss-check-examples"><?php echo esc_html( implode( ', ', $check['examples'] ) ); ?><?php echo $check['count'] > count( $check['examples'] ) ? esc_html( ', …' ) : ''; ?></div>
            <?php endif; ?>
          </td>
          <td>
            <?php if ( $check['count'] > 0 ) : ?>
              <span class="dashicons dashicons-warning" aria-hidden="true"></span>
              <?php echo esc_html( number_format_i18n( $check['count'] ) ); ?>
            <?php else : ?>
              <span class="dashicons dashicons-yes" aria-hidden="true"></span>
              <?php echo esc_html__( 'None', 'presswell-site-structure' ); ?>
            <?php endif; ?>
          </td>
          <td>
            <?php if ( $check['count'] > 0 && '' !== $check['fix'] ) : ?>
              <?php $debug_button( PWSS::ACTION_DEBUG_FIX, [ 'check' => $check['key'] ], $check['fix'] ); ?>
            <?php else : ?>
              <span class="pwss-muted">—</span>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>

  <?php if ( ! $logging ) : ?>
    <div class="notice notice-info inline pwss-debug-logging-off">
      <p>
        <?php echo esc_html__( 'Debug logging is off.', 'presswell-site-structure' ); ?>
        <a href="<?php echo esc_url( $this->get_settings_tab_url( 'settings' ) ); ?>"><?php echo esc_html__( 'Turn it on in Settings', 'presswell-site-structure' ); ?></a>
      </p>
    </div>
  <?php endif; ?>

  <?php $this->render_view( 'partials/debug-log.php' ); ?>
</div>
