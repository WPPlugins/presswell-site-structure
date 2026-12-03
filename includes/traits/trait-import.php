<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * The Nested Pages importer: Tools screen, form handlers, and WP-CLI adapters.
 */
trait PWSS_Import_Trait {

  /**
   * Lazily constructed importer service.
   *
   * @var PWSS_Importer_Service|null
   */
  protected $importer_service = null;

  /**
   * Lazily constructed Reorder by Term importer service.
   *
   * @var PWSS_Reorder_By_Term_Importer_Service|null
   */
  protected $rbt_importer_service = null;

  /**
   * Register import hooks.
   */
  protected function construct_import_trait() {
    if ( ! is_admin() ) {
      return;
    }

    add_action( 'admin_init', [ $this, 'register_importers' ] );
    // Core denies unregistered pages in menu.php, before admin_init; this runs just before.
    add_action( 'admin_page_access_denied', [ $this, 'redirect_old_import_page' ] );
    add_action( 'admin_post_' . PWSS::ACTION_IMPORT, [ $this, 'handle_import_request' ] );
    add_action( 'admin_post_' . PWSS::ACTION_IMPORT_CLEANUP, [ $this, 'handle_import_cleanup_request' ] );
    add_action( 'admin_post_' . PWSS::ACTION_IMPORT_UNDO, [ $this, 'handle_import_undo_request' ] );
    add_action( 'admin_post_' . PWSS::ACTION_IMPORT_RBT, [ $this, 'handle_rbt_import_request' ] );
    add_action( 'admin_post_' . PWSS::ACTION_IMPORT_NAVXT, [ $this, 'handle_navxt_import_request' ] );
    add_action( 'admin_post_' . PWSS::ACTION_IMPORT_ORDER_PLUGINS, [ $this, 'handle_order_plugins_import_request' ] );
    add_action( 'admin_post_' . PWSS::ACTION_IMPORT_NSFP, [ $this, 'handle_nsfp_import_request' ] );
  }

  /**
   * Import from NS Featured Posts (or its dry run) from the Tools tab.
   */
  public function handle_nsfp_import_request() {
    $this->verify_settings_request( PWSS::NONCE_IMPORT );

    $dry_run = ! $this->is_import_run_requested();
    $report = ( new PWSS_NSFP_Importer_Service( $this ) )->import( $dry_run );

    if ( $dry_run ) {
      set_transient( $this->get_import_preview_key(), [ 'type' => 'nsfp', 'report' => $report ], HOUR_IN_SECONDS );
    } else {
      delete_transient( $this->get_import_preview_key() );
    }

    $this->redirect_to_import_page( $report, $dry_run ? __( 'Dry run complete. Nothing was changed.', 'presswell-site-structure' ) : __( 'Featured posts imported from NS Featured Posts.', 'presswell-site-structure' ) );
  }

  /**
   * WP-CLI adapter for `wp pwss import-featured`.
   *
   * @param array $assoc_args `dry-run` (default true).
   *
   * @return array Report.
   */
  public function run_nsfp_import_cli( $assoc_args = [] ) {
    $report = ( new PWSS_NSFP_Importer_Service( $this ) )->import( $this->is_cli_dry_run( $assoc_args ) );
    $this->log_import_report( $report );

    return $report;
  }

  /**
   * Return the Reorder by Term importer service.
   *
   * @return PWSS_Reorder_By_Term_Importer_Service
   */
  protected function get_rbt_importer_service() {
    if ( null === $this->rbt_importer_service ) {
      $this->rbt_importer_service = new PWSS_Reorder_By_Term_Importer_Service( $this );
    }

    return $this->rbt_importer_service;
  }

  /**
   * Import post order within terms from Reorder by Term (or its dry run) from the Tools tab.
   */
  public function handle_rbt_import_request() {
    $this->verify_settings_request( PWSS::NONCE_IMPORT );

    $dry_run = ! $this->is_import_run_requested();
    $report = $this->get_rbt_importer_service()->import( $dry_run );

    if ( $dry_run ) {
      set_transient( $this->get_import_preview_key(), [ 'type' => 'rbt', 'report' => $report ], HOUR_IN_SECONDS );
    } else {
      delete_transient( $this->get_import_preview_key() );
    }

    $this->redirect_to_import_page( $report, $dry_run ? __( 'Dry run complete. Nothing was changed.', 'presswell-site-structure' ) : __( 'Post order imported from Reorder by Term.', 'presswell-site-structure' ) );
  }

  /**
   * Import Breadcrumb NavXT settings (or its dry run) from the Tools tab.
   */
  public function handle_navxt_import_request() {
    $this->verify_settings_request( PWSS::NONCE_IMPORT );

    $dry_run = ! $this->is_import_run_requested();
    $report = ( new PWSS_NavXT_Importer_Service( $this ) )->import( $dry_run );

    if ( $dry_run ) {
      set_transient( $this->get_import_preview_key(), [ 'type' => 'navxt', 'report' => $report ], HOUR_IN_SECONDS );
    } else {
      delete_transient( $this->get_import_preview_key() );
    }

    $this->redirect_to_import_page( $report, $dry_run ? __( 'Dry run complete. Nothing was changed.', 'presswell-site-structure' ) : __( 'Breadcrumb settings imported from Breadcrumb NavXT.', 'presswell-site-structure' ) );
  }

  /**
   * Import from post and term ordering plugins (or its dry run) from the Tools tab.
   */
  public function handle_order_plugins_import_request() {
    $this->verify_settings_request( PWSS::NONCE_IMPORT );

    $dry_run = ! $this->is_import_run_requested();
    $report = ( new PWSS_Order_Plugins_Importer_Service( $this ) )->import( $dry_run );

    if ( $dry_run ) {
      set_transient( $this->get_import_preview_key(), [ 'type' => 'ordering', 'report' => $report ], HOUR_IN_SECONDS );
    } else {
      delete_transient( $this->get_import_preview_key() );
    }

    $this->redirect_to_import_page( $report, $dry_run ? __( 'Dry run complete. Nothing was changed.', 'presswell-site-structure' ) : __( 'Post and term order imported.', 'presswell-site-structure' ) );
  }

  /**
   * WP-CLI adapter for `wp pwss import-ordering`.
   *
   * @param array $assoc_args `dry-run` (default true).
   *
   * @return array Report.
   */
  public function run_order_plugins_import_cli( $assoc_args = [] ) {
    $report = ( new PWSS_Order_Plugins_Importer_Service( $this ) )->import( $this->is_cli_dry_run( $assoc_args ) );
    $this->log_import_report( $report );

    return $report;
  }

  /**
   * WP-CLI adapter for `wp pwss import-navxt`.
   *
   * @param array $assoc_args `dry-run` (default true).
   *
   * @return array Report.
   */
  public function run_navxt_import_cli( $assoc_args = [] ) {
    $service = new PWSS_NavXT_Importer_Service( $this );

    $report = $service->import( $this->is_cli_dry_run( $assoc_args ) );
    $this->log_import_report( $report );

    return $report;
  }

  /**
   * WP-CLI adapter for `wp pwss import-reorder-by-term`.
   *
   * @param array $assoc_args `dry-run` (default true).
   *
   * @return array Report.
   */
  public function run_rbt_import_cli( $assoc_args = [] ) {
    $report = $this->get_rbt_importer_service()->import( $this->is_cli_dry_run( $assoc_args ) );
    $this->log_import_report( $report );

    return $report;
  }

  /**
   * Return the importer service.
   *
   * @return PWSS_Importer_Service
   */
  protected function get_importer_service() {
    if ( null === $this->importer_service ) {
      $this->importer_service = new PWSS_Importer_Service( $this );
    }

    return $this->importer_service;
  }

  /**
   * List the importers on Tools › Import. Each entry opens the Tools tab: core runs
   * `load-importer-{id}` before any output, so it can redirect.
   */
  public function register_importers() {
    if ( ! function_exists( 'register_importer' ) || ! current_user_can( 'manage_options' ) ) {
      return;
    }

    $importers = [
      'pwss-nested-pages' => [ __( 'Nested Pages (Site Structure)', 'presswell-site-structure' ), __( 'Move Nested Pages settings, page menu settings, links, and the synced menu to Presswell Site Structure.', 'presswell-site-structure' ) ],
      'pwss-reorder-by-term' => [ __( 'Reorder by Term (Site Structure)', 'presswell-site-structure' ), __( 'Copy post order within terms from Reorder by Term.', 'presswell-site-structure' ) ],
      'pwss-navxt' => [ __( 'Breadcrumb NavXT (Site Structure)', 'presswell-site-structure' ), __( 'Copy Breadcrumb NavXT settings to Site Structure breadcrumbs.', 'presswell-site-structure' ) ],
      'pwss-ns-featured-posts' => [ __( 'NS Featured Posts (Site Structure)', 'presswell-site-structure' ), __( 'Copy featured posts and their limits from NS Featured Posts.', 'presswell-site-structure' ) ],
      'pwss-ordering' => [ __( 'Post and term ordering plugins (Site Structure)', 'presswell-site-structure' ), __( 'Import from Intuitive Custom Post Order, Simple Custom Post Order, Post Types Order, Category Order and Taxonomy Terms Order, and Reorder Posts.', 'presswell-site-structure' ) ],
    ];

    foreach ( $importers as $id => $importer ) {
      register_importer( $id, $importer[0], $importer[1], [ $this, 'render_importer_link' ] );
      add_action( 'load-importer-' . $id, [ $this, 'redirect_to_tools_tab' ] );
    }
  }

  /**
   * Send Tools › Import entries to the Tools tab.
   */
  public function redirect_to_tools_tab() {
    wp_safe_redirect( $this->get_settings_tab_url( 'tools' ) );
    exit;
  }

  /**
   * Fallback for an importer entry when the redirect didn't happen.
   */
  public function render_importer_link() {
    printf( '<div class="wrap"><p><a href="%s">%s</a></p></div>', esc_url( $this->get_settings_tab_url( 'tools' ) ), esc_html__( 'Open Settings › Site Structure › Tools', 'presswell-site-structure' ) );
  }

  /**
   * The importers used to live on Tools › Site Structure Import; keep that URL working (it opens the Tools tab).
   */
  public function redirect_old_import_page() {
    global $pagenow;

    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing.
    if ( 'tools.php' === $pagenow && isset( $_GET['page'] ) && PWSS::IMPORT_PAGE_SLUG === sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
      $this->redirect_to_tools_tab();
    }
  }

  /**
   * Data for the Tools tab's importers.
   *
   * @return array
   */
  public function get_import_tab_context() {
    return [
      'detected' => $this->get_importer_service()->detect(),
      'nested_pages_active' => $this->get_importer_service()->is_nested_pages_active(),
      'preview' => get_transient( $this->get_import_preview_key() ),
      'import_report' => get_option( PWSS::OPTION_IMPORT_REPORT ),
      'import_undo' => $this->get_importer_service()->get_undo(),
      'cleanup_report' => get_option( PWSS::OPTION_CLEANUP_REPORT ),
      'rbt_keys' => $this->get_rbt_importer_service()->count_keys(),
      'rbt_report' => get_option( PWSS::OPTION_RBT_IMPORT_REPORT ),
      'navxt_found' => is_array( get_option( 'bcn_options', null ) ) || ( new PWSS_NavXT_Importer_Service( $this ) )->is_active(),
      'navxt_report' => get_option( PWSS::OPTION_NAVXT_IMPORT_REPORT ),
      'ordering_detected' => ( new PWSS_Order_Plugins_Importer_Service( $this ) )->detect(),
      'ordering_report' => get_option( PWSS::OPTION_ORDER_PLUGINS_IMPORT_REPORT ),
      'nsfp_detected' => ( new PWSS_NSFP_Importer_Service( $this ) )->detect(),
      'nsfp_report' => get_option( PWSS::OPTION_NSFP_IMPORT_REPORT ),
    ];
  }

  /**
   * Transient key for the current user's last dry-run report.
   *
   * @return string
   */
  protected function get_import_preview_key() {
    return PWSS::KEY . '_import_preview_' . get_current_user_id();
  }

  /**
   * Whether a posted form asked for a real run rather than a dry run.
   *
   * @return bool
   */
  protected function is_import_run_requested() {
    return (bool) $this->get_request_field( 'run', false );
  }

  /**
   * Run the import (or its dry run) from the Tools tab.
   */
  public function handle_import_request() {
    $this->verify_settings_request( PWSS::NONCE_IMPORT );

    $dry_run = ! $this->is_import_run_requested();
    $report = $this->get_importer_service()->import( $dry_run );

    if ( $dry_run ) {
      set_transient( $this->get_import_preview_key(), [ 'type' => 'import', 'report' => $report ], HOUR_IN_SECONDS );
    } else {
      delete_transient( $this->get_import_preview_key() );
    }

    $this->redirect_to_import_page( $report, $dry_run ? __( 'Dry run complete. Nothing was changed.', 'presswell-site-structure' ) : __( 'Import complete. The menu syncs next.', 'presswell-site-structure' ) );
  }

  /**
   * Undo the Nested Pages import from the Tools tab.
   */
  public function handle_import_undo_request() {
    $this->verify_settings_request( PWSS::NONCE_IMPORT );

    $report = $this->get_importer_service()->undo();
    delete_transient( $this->get_import_preview_key() );

    $this->redirect_to_import_page( $report, __( 'Import undone. The menu and settings are back to how they were.', 'presswell-site-structure' ) );
  }

  /**
   * Run the cleanup (or its dry run) from the Tools tab.
   */
  public function handle_import_cleanup_request() {
    $this->verify_settings_request( PWSS::NONCE_IMPORT );

    $dry_run = ! $this->is_import_run_requested();
    $report = $this->get_importer_service()->cleanup( $dry_run );

    if ( $dry_run ) {
      set_transient( $this->get_import_preview_key(), [ 'type' => 'cleanup', 'report' => $report ], HOUR_IN_SECONDS );
    } else {
      delete_transient( $this->get_import_preview_key() );

      if ( ! empty( $report['ok'] ) ) {
        update_option( PWSS::OPTION_CLEANUP_REPORT, $report, false );
      }
    }

    $this->redirect_to_import_page( $report, $dry_run ? __( 'Dry run complete. Nothing was deleted.', 'presswell-site-structure' ) : __( 'Nested Pages data deleted.', 'presswell-site-structure' ) );
  }

  /**
   * Log an importer run: its outcome and counts, without the per-item detail.
   *
   * @param array $report Importer report.
   */
  protected function log_import_report( array $report ) {
    $summary = [];

    foreach ( $report as $key => $value ) {
      $summary[ $key ] = is_array( $value ) && array_keys( $value ) === range( 0, count( $value ) - 1 ) ? count( $value ) : $value;
    }

    $this->debug_log( 'Import' . ( ! empty( $report['dry_run'] ) ? ' (dry run)' : '' ), $summary );
  }

  /**
   * Queue the result notice and return to the import screen.
   *
   * @param array  $report  Report.
   * @param string $success Message when the report is OK.
   */
  protected function redirect_to_import_page( array $report, $success ) {
    $this->log_import_report( $report );

    if ( empty( $report['ok'] ) ) {
      $this->add_settings_flash_notice( 'tools', isset( $report['error'] ) ? $report['error'] : __( 'The import failed.', 'presswell-site-structure' ), 'error' );
    } else {
      $this->add_settings_flash_notice( 'tools', $success, 'updated' );
    }

    wp_safe_redirect( $this->get_settings_tab_url( 'tools' ), 303 );
    exit;
  }

  /**
   * WP-CLI adapter for `wp pwss import`.
   *
   * @param array $assoc_args `dry-run` (default true).
   *
   * @return array Report.
   */
  public function run_import_cli( $assoc_args = [] ) {
    $report = $this->get_importer_service()->import( $this->is_cli_dry_run( $assoc_args ) );

    // CLI requests end without the shutdown sync running reliably before output, so sync now.
    if ( ! empty( $report['ok'] ) && empty( $report['dry_run'] ) && $this->get_managed_menu_id() > 0 ) {
      $sync = $this->run_menu_sync();
      $report['sync'] = is_wp_error( $sync ) ? $sync->get_error_message() : $sync;
    }

    return $report;
  }

  /**
   * WP-CLI adapter for `wp pwss import-cleanup`.
   *
   * @param array $assoc_args `dry-run` (default true).
   *
   * @return array Report.
   */
  public function run_import_cleanup_cli( $assoc_args = [] ) {
    $report = $this->get_importer_service()->cleanup( $this->is_cli_dry_run( $assoc_args ) );

    if ( ! empty( $report['ok'] ) && empty( $report['dry_run'] ) ) {
      update_option( PWSS::OPTION_CLEANUP_REPORT, $report, false );
    }

    return $report;
  }

  /**
   * WP-CLI adapter for `wp pwss import-undo`.
   *
   * @return array Report.
   */
  public function run_import_undo_cli() {
    return $this->get_importer_service()->undo();
  }

  /**
   * Read `--dry-run`, which defaults to true.
   *
   * @param array $assoc_args CLI arguments.
   *
   * @return bool
   */
  protected function is_cli_dry_run( $assoc_args ) {
    if ( ! isset( $assoc_args['dry-run'] ) ) {
      return true;
    }

    return ! in_array( strtolower( (string) $assoc_args['dry-run'] ), [ '0', 'false', 'no' ], true );
  }
}
