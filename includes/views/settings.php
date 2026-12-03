<?php
/**
 * Settings › Site Structure: tabs, each with its own form or tools.
 */
if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

// Included from render_view(), so these variables are local to that method.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
?>
<div class="wrap pwss-settings">
  <h1><?php echo esc_html__( 'Site Structure', 'presswell-site-structure' ); ?></h1>

  <nav class="nav-tab-wrapper pwss-nav-tab-wrapper" aria-label="<?php echo esc_attr__( 'Settings sections', 'presswell-site-structure' ); ?>">
    <?php foreach ( $tabs as $tab => $label ) : ?>
      <a href="<?php echo esc_url( $this->get_settings_tab_url( $tab ) ); ?>" class="nav-tab <?php echo $tab === $active_tab ? 'nav-tab-active' : ''; ?>" <?php echo $tab === $active_tab ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
    <?php endforeach; ?>
  </nav>

  <?php if ( in_array( $active_tab, PWSS::SETTINGS_FORM_TABS, true ) ) : ?>
    <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="POST" class="pwss-settings-form">
      <input type="hidden" name="action" value="<?php echo esc_attr( PWSS::ACTION_UPDATE_SETTINGS ); ?>">
      <input type="hidden" name="pwss_tab" value="<?php echo esc_attr( $active_tab ); ?>">
      <?php wp_nonce_field( PWSS::NONCE_UPDATE_SETTINGS ); ?>
      <?php include __DIR__ . '/settings/tab-' . $active_tab . '.php'; ?>
      <?php submit_button( __( 'Save Settings', 'presswell-site-structure' ) ); ?>
    </form>

    <?php if ( 'menu' === $active_tab ) : ?>
      <form id="pwss-menu-sync-form" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="POST">
        <input type="hidden" name="action" value="<?php echo esc_attr( PWSS::ACTION_MENU_SYNC ); ?>">
        <?php wp_nonce_field( PWSS::NONCE_MENU ); ?>
      </form>
    <?php endif; ?>
  <?php else : ?>
    <?php include __DIR__ . '/settings/tab-' . $active_tab . '.php'; ?>
  <?php endif; ?>
</div>
