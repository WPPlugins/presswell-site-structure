<?php
/**
 * Debug tab log viewer. The same in every Presswell plugin; debug-log.js fills it in.
 */
if ( ! defined( 'ABSPATH' ) ) {
  exit;
}
?>
<div id="pwss-debug-log" class="pwss-debug-log" aria-busy="true">
  <h2><?php echo esc_html__( 'Debug Log', 'presswell-site-structure' ); ?></h2>

  <p class="pwss-debug-log-loading">
    <span class="spinner is-active"></span>
    <span class="screen-reader-text"><?php echo esc_html__( 'Loading the debug log…', 'presswell-site-structure' ); ?></span>
  </p>

  <div class="pwss-debug-log-body" hidden>
    <p id="pwss-debug-log-status" aria-live="polite"></p>
    <div class="pwss-debug-log-actions">
      <button type="button" class="button" id="pwss-debug-log-refresh"><?php echo esc_html__( 'Refresh', 'presswell-site-structure' ); ?></button>
      <button type="button" class="button" id="pwss-debug-log-clear"><?php echo esc_html__( 'Clear Log', 'presswell-site-structure' ); ?></button>
      <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="POST" class="pwss-debug-log-download">
        <input type="hidden" name="action" value="<?php echo esc_attr( PWSS::ACTION_DEBUG_DOWNLOAD_LOG ); ?>" />
        <?php wp_nonce_field( PWSS::NONCE_DEBUG ); ?>
        <?php submit_button( __( 'Download', 'presswell-site-structure' ), 'secondary', 'submit', false, [ 'id' => 'pwss-debug-log-download' ] ); ?>
      </form>
    </div>
    <pre id="pwss-debug-log-output" class="pwss-debug-log-output" tabindex="0"></pre>
  </div>
</div>
