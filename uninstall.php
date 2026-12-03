<?php
/**
 * Removes Presswell Site Structure data when the plugin is deleted (never on deactivation).
 *
 * Internal data (caches, sync and import state, saved screen state, the debug log) is
 * always removed. Editors' data (settings, menu labels, orders) is removed only when the
 * "Remove Data" setting is on. Page order and parents live in core fields and always
 * stay, as do the managed menu and its items: they are the site's content, and keep
 * working as a normal menu.
 *
 * @package Presswell Site Structure
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
  exit;
}

require_once __DIR__ . '/includes/helpers/class-constants.php';

if ( ! function_exists( 'pwss_uninstall_site' ) ) {
  /**
   * Remove the plugin's data for the current site.
   */
  function pwss_uninstall_site() {
    global $wpdb;

    // Read before anything is deleted: the flag lives in the settings option.
    $settings = get_option( PWSS::SETTINGS_KEY );
    $remove_user_data = is_array( $settings ) && isset( $settings['remove_data_on_uninstall'] ) && 'on' === $settings['remove_data_on_uninstall'];

    // Internal state: always removed. Root paths and sync state are rebuilt on reinstall.
    $options = [
      PWSS::OPTION_VERSION,
      PWSS::OPTION_ROOT_PATHS,
      PWSS::OPTION_FLUSH_REWRITES,
      PWSS::OPTION_MENU_SYNC_STATE,
      PWSS::OPTION_MENU_SYNC_LOCK,
      PWSS::OPTION_MENU_DIRTY,
      PWSS::OPTION_IMPORT_REPORT,
      PWSS::OPTION_CLEANUP_REPORT,
      PWSS::OPTION_IMPORT_BACKUP,
      PWSS::OPTION_RBT_IMPORT_REPORT,
      PWSS::OPTION_NAVXT_IMPORT_REPORT,
      PWSS::OPTION_ORDER_PLUGINS_IMPORT_REPORT,
      PWSS::OPTION_NSFP_IMPORT_REPORT,
      PWSS::OPTION_DEBUG_LOG_TOKEN,
      PWSS::OPTION_DEBUG_LOG_ENABLED_AT,
    ];

    foreach ( $options as $option ) {
      delete_option( $option );
    }

    // Per-user notice and import preview transients use dynamic names.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup of prefixed rows.
    $wpdb->query(
      $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
        $wpdb->esc_like( '_transient_' . PWSS::KEY . '_' ) . '%',
        $wpdb->esc_like( '_transient_timeout_' . PWSS::KEY . '_' ) . '%'
      )
    );

    // Saved screen state.
    delete_metadata( 'user', 0, PWSS::META_USER_EXPANDED, '', true );

    // Editors' data: settings, page menu settings, hide-in-tree flags, link positions,
    // featured posts, term order, and post order within terms. Kept unless "Remove Data" is on, so a
    // reinstall picks up where it left off.
    if ( $remove_user_data ) {
      delete_option( PWSS::SETTINGS_KEY );
      delete_option( PWSS::TERM_POSTS_SCHEMA_KEY );

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup of prefixed rows.
      $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_pwss_' ) . '%' ) );
      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup of prefixed rows.
      $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->termmeta} WHERE meta_key LIKE %s", $wpdb->esc_like( '_pwss_' ) . '%' ) );
      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping the plugin's own table on uninstall.
      $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . PWSS::TERM_POSTS_TABLE_SLUG ) );
    }

    // Debug logs, their rotated copies, and the guard files (each site has its own uploads dir).
    $upload_dir = wp_upload_dir( null, false );
    $log_dir = trailingslashit( $upload_dir['basedir'] ) . PWSS::DEBUG_LOG_DIR;

    if ( is_dir( $log_dir ) ) {
      // scandir() includes dotfiles like .htaccess on every platform.
      foreach ( (array) scandir( $log_dir ) as $log_file ) {
        $log_path = trailingslashit( $log_dir ) . $log_file;

        if ( is_file( $log_path ) ) {
          wp_delete_file( $log_path );
        }
      }

      // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removing the plugin's own empty log directory.
      rmdir( $log_dir );
    }

    wp_clear_scheduled_hook( PWSS::CRON_MENU_SYNC );

    // Rules rebuild with each post type's registered slug.
    delete_option( 'rewrite_rules' );
  }
}

if ( is_multisite() ) {
  foreach ( get_sites( [ 'fields' => 'ids', 'number' => 0 ] ) as $pwss_site_id ) {
    switch_to_blog( (int) $pwss_site_id );
    pwss_uninstall_site();
    restore_current_blog();
  }
} else {
  pwss_uninstall_site();
}
