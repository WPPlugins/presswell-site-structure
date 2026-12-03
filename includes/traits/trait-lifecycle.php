<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Runs version upgrades once per release.
 */
trait PWSS_Lifecycle_Trait {

  /**
   * Register lifecycle hooks.
   */
  protected function construct_lifecycle_trait() {
    add_action( 'init', [ $this, 'maybe_run_upgrades' ], 5 );
  }

  /**
   * Run upgrade steps when the stored version differs from the code.
   *
   * Comparing a stored version runs once per release, however the plugin was
   * updated (updater, SFTP, git, deploy), and costs one autoloaded option read
   * on every other request.
   */
  public function maybe_run_upgrades() {
    $stored = get_option( PWSS::OPTION_VERSION );

    if ( PWSS::VERSION === $stored ) {
      return;
    }

    if ( ! empty( $this->get_term_posts_taxonomies() ) ) {
      $this->ensure_term_posts_schema();
    }

    // Rewrite rules depend on root page paths, which may be computed differently between versions.
    update_option( PWSS::OPTION_FLUSH_REWRITES, 1, false );
    update_option( PWSS::OPTION_VERSION, PWSS::VERSION, true );
  }
}
