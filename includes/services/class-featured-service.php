<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Featured_Service' ) ) {
  /**
   * Featured posts: which posts are featured, in what order, and the per post type limit.
   *
   * A featured post has `_pwss_featured` meta holding its position in its post type's
   * featured list, so the flag travels with the post (exports, REST, meta queries) and
   * queries sort by it directly. Positions are renumbered only when the list is arranged;
   * a newly featured post goes to the end.
   */
  class PWSS_Featured_Service {

    /**
     * Plugin instance.
     *
     * @var Presswell_Site_Structure
     */
    protected $plugin;

    /**
     * Create the service.
     *
     * @param Presswell_Site_Structure $plugin Plugin instance.
     */
    public function __construct( $plugin ) {
      $this->plugin = $plugin;
    }

    /**
     * Post types with featured posts turned on (registered ones only).
     *
     * @return string[]
     */
    public function get_post_types() {
      if ( ! $this->plugin->is_feature_enabled( 'featured' ) ) {
        return [];
      }

      return array_values( array_filter( array_keys( (array) $this->plugin->get_setting( 'featured', [] ) ), 'post_type_exists' ) );
    }

    /**
     * Whether a post type has featured posts.
     *
     * @param string $post_type Post type name.
     *
     * @return bool
     */
    public function is_enabled_for( $post_type ) {
      return in_array( (string) $post_type, $this->get_post_types(), true );
    }

    /**
     * Most featured posts a post type may have: 0 for no limit. With 1, featuring a post
     * replaces the featured one.
     *
     * @param string $post_type Post type name.
     *
     * @return int
     */
    public function get_limit( $post_type ) {
      $settings = (array) $this->plugin->get_setting( 'featured', [] );

      return isset( $settings[ $post_type ]['limit'] ) ? (int) $settings[ $post_type ]['limit'] : 0;
    }

    /**
     * Whether a post type's featured posts are arranged by hand. When off (date-based types
     * such as events), they keep their query's own order and the Featured screen can't drag.
     *
     * @param string $post_type Post type name.
     *
     * @return bool
     */
    public function is_manually_ordered( $post_type ) {
      $settings = (array) $this->plugin->get_setting( 'featured', [] );

      return ! isset( $settings[ $post_type ]['manual_order'] ) || ! empty( $settings[ $post_type ]['manual_order'] );
    }

    /**
     * Capability to feature and arrange a post type's posts: editing others' posts, so
     * editors can and authors can't.
     *
     * @param string $post_type Post type name.
     *
     * @return string
     */
    public function get_capability( $post_type ) {
      $object = get_post_type_object( $post_type );
      $capability = $object ? $object->cap->edit_others_posts : 'edit_others_posts';

      /**
       * Filter the capability needed to feature and arrange posts of a type.
       *
       * @param string $capability Capability.
       * @param string $post_type  Post type name.
       */
      return (string) apply_filters( PWSS::FILTER_FEATURED_CAPABILITY, $capability, $post_type );
    }

    /**
     * Whether the current user may feature or unfeature a post.
     *
     * @param int|WP_Post $post Post.
     *
     * @return bool
     */
    public function can_feature( $post ) {
      $post = get_post( $post );

      return $post instanceof WP_Post
        && $this->is_enabled_for( $post->post_type )
        && current_user_can( $this->get_capability( $post->post_type ) )
        && current_user_can( 'edit_post', $post->ID );
    }

    /**
     * Whether a post is featured.
     *
     * @param int $post_id Post ID.
     *
     * @return bool
     */
    public function is_featured( $post_id ) {
      return metadata_exists( 'post', (int) $post_id, PWSS::META_FEATURED );
    }

    /**
     * A post type's featured posts in order, leaving out trashed ones.
     *
     * @param string $post_type Post type name.
     *
     * @return int[]
     */
    public function get_ids( $post_type ) {
      global $wpdb;

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Small, indexed list read for admin screens and limits.
      $ids = $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = %s AND p.post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) ORDER BY CAST( m.meta_value AS SIGNED ) ASC, p.post_date DESC, p.ID DESC", PWSS::META_FEATURED, $post_type ) );

      return array_values( array_unique( array_map( 'intval', (array) $ids ) ) );
    }

    /**
     * Feature a post, at the end of its list.
     *
     * At the limit, a limit of 1 replaces the featured post; a higher limit refuses.
     *
     * @param int $post_id Post ID.
     *
     * @return array|WP_Error `featured` (true), `replaced` (post IDs no longer featured).
     */
    public function feature( $post_id ) {
      $post = get_post( (int) $post_id );

      if ( ! $post instanceof WP_Post || ! $this->is_enabled_for( $post->post_type ) ) {
        return new WP_Error( 'pwss_featured_off', __( 'Featured posts are not turned on for this post type.', 'presswell-site-structure' ), [ 'status' => 400 ] );
      }

      if ( $this->is_featured( $post->ID ) ) {
        return [ 'featured' => true, 'replaced' => [] ];
      }

      $limit = $this->get_limit( $post->post_type );
      $current = $this->get_ids( $post->post_type );
      $replaced = [];

      if ( 1 === $limit ) {
        $replaced = $current;
      } elseif ( $limit > 0 && count( $current ) >= $limit ) {
        $object = get_post_type_object( $post->post_type );

        return new WP_Error( 'pwss_featured_full', sprintf(
          /* translators: 1: number, 2: post type name, e.g. "Posts". */
          _n( 'Only %1$d of your %2$s can be featured. Remove one from featured first.', 'Only %1$d of your %2$s can be featured. Remove one from featured first.', $limit, 'presswell-site-structure' ),
          $limit,
          $object ? $object->labels->name : $post->post_type
        ), [ 'status' => 409 ] );
      }

      foreach ( $replaced as $replaced_id ) {
        $this->unfeature( $replaced_id );
      }

      update_post_meta( $post->ID, PWSS::META_FEATURED, $this->get_next_position( $post->post_type ) );
      $this->fire_changed( $post, true );

      return [ 'featured' => true, 'replaced' => $replaced ];
    }

    /**
     * Stop featuring a post.
     *
     * @param int $post_id Post ID.
     *
     * @return array `featured` (false), `replaced` (empty).
     */
    public function unfeature( $post_id ) {
      $post = get_post( (int) $post_id );

      if ( $post instanceof WP_Post && delete_post_meta( $post->ID, PWSS::META_FEATURED ) ) {
        $this->fire_changed( $post, false );
      }

      return [ 'featured' => false, 'replaced' => [] ];
    }

    /**
     * Feature or unfeature a post.
     *
     * @param int  $post_id  Post ID.
     * @param bool $featured Whether it should be featured.
     *
     * @return array|WP_Error
     */
    public function set( $post_id, $featured ) {
      return $featured ? $this->feature( $post_id ) : $this->unfeature( $post_id );
    }

    /**
     * Feature or unfeature several posts (bulk actions), in the order given.
     *
     * Featuring fills each post type's list up to its limit and reports the rest. With a
     * limit of 1, only the first post is featured, replacing the featured one, rather than
     * each replacing the one before. Posts the user can't feature are skipped.
     *
     * @param int[] $post_ids Post IDs.
     * @param bool  $featured Whether they should be featured.
     *
     * @return array{changed: int[], unchanged: int[], refused: int[], replaced: int[], message: string}
     */
    public function set_many( array $post_ids, $featured ) {
      $result = [ 'changed' => [], 'unchanged' => [], 'refused' => [], 'replaced' => [], 'message' => '' ];
      $post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );
      $single_done = [];
      $limits = [];

      // With a limit of 1, a selected post that's already featured stays the one, wherever
      // it is in the selection.
      foreach ( $featured ? $post_ids : [] as $post_id ) {
        $type = get_post_type( $post_id );

        if ( $type && 1 === $this->get_limit( $type ) && $this->is_featured( $post_id ) ) {
          $single_done[ $type ] = true;
        }
      }

      foreach ( $post_ids as $post_id ) {
        $post = get_post( $post_id );

        if ( ! $post instanceof WP_Post || ! $this->can_feature( $post ) ) {
          $result['refused'][] = $post_id;
          continue;
        }

        if ( (bool) $featured === $this->is_featured( $post_id ) ) {
          $result['unchanged'][] = $post_id;
          continue;
        }

        if ( ! $featured ) {
          $this->unfeature( $post_id );
          $result['changed'][] = $post_id;
          continue;
        }

        $limit = $this->get_limit( $post->post_type );

        if ( 1 === $limit && isset( $single_done[ $post->post_type ] ) ) {
          $result['refused'][] = $post_id;
          $limits[ $post->post_type ] = 1;
          continue;
        }

        $outcome = $this->feature( $post_id );

        if ( is_wp_error( $outcome ) ) {
          $result['refused'][] = $post_id;
          $limits[ $post->post_type ] = $limit;
          continue;
        }

        $single_done[ $post->post_type ] = true;
        $result['changed'][] = $post_id;
        $result['replaced'] = array_merge( $result['replaced'], $outcome['replaced'] );
      }

      $result['replaced'] = array_values( array_diff( array_unique( $result['replaced'] ), $result['changed'] ) );
      $result['message'] = $this->describe_bulk_result( $result, (bool) $featured, $limits );

      return $result;
    }

    /**
     * A notice for a bulk change: how many changed, and why any didn't.
     *
     * @param array $result   set_many() result.
     * @param bool  $featured Whether posts were featured.
     * @param array $limits   Post type => limit, for types whose limit refused posts.
     *
     * @return string
     */
    protected function describe_bulk_result( array $result, $featured, array $limits ) {
      $changed = count( $result['changed'] );
      $parts = [];

      $parts[] = $featured
        /* translators: %d: number of posts. */
        ? sprintf( _n( '%d post featured.', '%d posts featured.', $changed, 'presswell-site-structure' ), $changed )
        /* translators: %d: number of posts. */
        : sprintf( _n( '%d post removed from featured.', '%d posts removed from featured.', $changed, 'presswell-site-structure' ), $changed );

      if ( $result['refused'] && $limits ) {
        $limit = min( $limits );
        $parts[] = 1 === $limit
          /* translators: %d: number of posts. */
          ? sprintf( _n( '%d was not: only one can be featured.', '%d were not: only one can be featured.', count( $result['refused'] ), 'presswell-site-structure' ), count( $result['refused'] ) )
          /* translators: 1: number of posts, 2: limit. */
          : sprintf( _n( '%1$d was not: the limit is %2$d.', '%1$d were not: the limit is %2$d.', count( $result['refused'] ), 'presswell-site-structure' ), count( $result['refused'] ), $limit );
      } elseif ( $result['refused'] ) {
        /* translators: %d: number of posts. */
        $parts[] = sprintf( _n( '%d could not be changed.', '%d could not be changed.', count( $result['refused'] ), 'presswell-site-structure' ), count( $result['refused'] ) );
      }

      return implode( ' ', $parts );
    }

    /**
     * Save positions for posts in a featured list (the arrange screen and the importer).
     *
     * @param array<int, int> $positions Post ID => position.
     */
    public function write_positions( array $positions ) {
      foreach ( $positions as $post_id => $position ) {
        update_post_meta( (int) $post_id, PWSS::META_FEATURED, max( 0, (int) $position ) );
      }
    }

    /**
     * The position after the last featured post of a type.
     *
     * @param string $post_type Post type name.
     *
     * @return int
     */
    protected function get_next_position( $post_type ) {
      global $wpdb;

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed MAX() when a post is featured.
      $max = $wpdb->get_var( $wpdb->prepare( "SELECT MAX( CAST( m.meta_value AS SIGNED ) ) FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_type = %s", PWSS::META_FEATURED, $post_type ) );

      return null === $max ? 0 : (int) $max + 1;
    }

    /**
     * Announce a change to a post's featured status.
     *
     * @param WP_Post $post     Post.
     * @param bool    $featured Whether it's now featured.
     */
    protected function fire_changed( WP_Post $post, $featured ) {
      /**
       * Fires after a post is featured or stops being featured.
       *
       * @param int    $post_id   Post ID.
       * @param bool   $featured  Whether it's now featured.
       * @param string $post_type Post type name.
       */
      do_action( PWSS::HOOK_FEATURED_CHANGED, (int) $post->ID, (bool) $featured, $post->post_type );
    }
  }
}
