<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Lifecycle registration and hook callbacks for plugin activation/deactivation.
 */

if ( ! function_exists( 'pwss_register_lifecycle_hooks' ) ) {
  /**
   * Register activation and deactivation callbacks.
   *
   * @param string $plugin_file Main plugin file path.
   */
  function pwss_register_lifecycle_hooks( $plugin_file ) {
    register_activation_hook( $plugin_file, 'presswell_site_structure_activation_hook' );
    register_deactivation_hook( $plugin_file, 'presswell_site_structure_deactivation_hook' );
  }
}

if ( ! function_exists( 'presswell_site_structure_activation_hook' ) ) {
  /**
   * Queue a rewrite flush for root page slugs. WordPress itself refuses activation when
   * the header's Requires at least or Requires PHP isn't met.
   *
   * @param bool $_network_wide Whether activation is network-wide.
   */
  // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Public lifecycle callback intentionally named for plugin helper API.
  function presswell_site_structure_activation_hook( $_network_wide ) {
    update_option( PWSS::OPTION_FLUSH_REWRITES, 1, false );
  }
}

if ( ! function_exists( 'presswell_site_structure_deactivation_hook' ) ) {
  /**
   * Drop the stored rewrite rules so they rebuild without root page slugs.
   *
   * Flushing here would rebuild them with this plugin's filters still attached.
   *
   * @param bool $_network_wide Whether deactivation is network-wide.
   */
  // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Public lifecycle callback intentionally named for plugin helper API.
  function presswell_site_structure_deactivation_hook( $_network_wide ) {
    delete_option( 'rewrite_rules' );
  }
}
