<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Ensures the table that holds post order within terms exists and is up to date.
 */
trait PWSS_Term_Posts_Schema_Trait {

  /**
   * Name of the post-in-term order table.
   *
   * @return string
   */
  public function get_term_posts_table_name() {
    global $wpdb;

    return $wpdb->prefix . PWSS::TERM_POSTS_TABLE_SLUG;
  }

  /**
   * Whether the table exists at the current schema version. One autoloaded option read.
   *
   * @return bool
   */
  public function has_term_posts_schema() {
    return PWSS::TERM_POSTS_SCHEMA_VERSION === get_option( PWSS::TERM_POSTS_SCHEMA_KEY );
  }

  /**
   * Create or update the table when the stored schema version differs.
   *
   * One row per post per term: `position` orders the posts within that term. Posts
   * without a row sort after ordered posts, newest first.
   */
  public function ensure_term_posts_schema() {
    global $wpdb;

    if ( $this->has_term_posts_schema() ) {
      return;
    }

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $sql = 'CREATE TABLE ' . $this->get_term_posts_table_name() . ' (
      term_taxonomy_id bigint(20) unsigned NOT NULL,
      object_id bigint(20) unsigned NOT NULL,
      position int(10) unsigned NOT NULL DEFAULT 0,
      PRIMARY KEY  (term_taxonomy_id,object_id),
      KEY term_position (term_taxonomy_id,position),
      KEY object_id (object_id)
    ) ' . $wpdb->get_charset_collate() . ';';

    dbDelta( $sql );

    update_option( PWSS::TERM_POSTS_SCHEMA_KEY, PWSS::TERM_POSTS_SCHEMA_VERSION, true );
  }
}
