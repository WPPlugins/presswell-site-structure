<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Post_Type_Roots_Service' ) ) {
  /**
   * Resolves post type root pages: their paths, rewrite arguments, and request routing.
   */
  class PWSS_Post_Type_Roots_Service {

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
     * Return the sanitized root configuration from settings.
     *
     * @return array<string, array{page_id: int, rewrite: bool, archive: bool}>
     */
    public function get_configured_roots() {
      $roots = $this->plugin->get_setting( 'roots', [] );

      return is_array( $roots ) ? $roots : [];
    }

    /**
     * Return a post type's configuration, or null when it has no root page.
     *
     * @param string $post_type Post type name.
     *
     * @return array{page_id: int, rewrite: bool, archive: bool}|null
     */
    public function get_root_config( $post_type ) {
      $roots = $this->get_configured_roots();

      if ( empty( $roots[ $post_type ]['page_id'] ) ) {
        return null;
      }

      return $roots[ $post_type ];
    }

    /**
     * Whether a page can be a root right now. Only published pages have stable public URLs.
     *
     * @param int $page_id Page ID.
     *
     * @return bool
     */
    public function is_active_root_page( $page_id ) {
      $page = get_post( (int) $page_id );

      return $page instanceof WP_Post && 'page' === $page->post_type && 'publish' === $page->post_status;
    }

    /**
     * Build the current path of every active root page.
     *
     * @return array<string, string> Post type => page path, without slashes.
     */
    public function compute_paths() {
      $paths = [];

      foreach ( $this->get_configured_roots() as $post_type => $config ) {
        if ( empty( $config['page_id'] ) || ! $this->is_active_root_page( $config['page_id'] ) ) {
          continue;
        }

        $path = trim( (string) get_page_uri( (int) $config['page_id'] ), '/' );

        if ( '' !== $path ) {
          $paths[ $post_type ] = $path;
        }
      }

      $posts_path = $this->get_posts_prefix_path();

      if ( '' !== $posts_path ) {
        $paths['post'] = $posts_path;
      }

      ksort( $paths );

      return $paths;
    }

    /**
     * The posts page's path when post permalinks should start with it, or ''.
     *
     * Needs the setting, a static front page, and a published posts page.
     *
     * @return string
     */
    public function get_posts_prefix_path() {
      $page_id = (int) get_option( 'page_for_posts' );

      if ( ! $this->plugin->get_setting( 'posts_prefix', false ) || 'page' !== get_option( 'show_on_front' ) || $page_id < 1 || 'publish' !== get_post_status( $page_id ) ) {
        return '';
      }

      return trim( (string) get_page_uri( $page_id ), '/' );
    }

    /**
     * Put a path in front of a permalink structure, after `/index.php/` when the site
     * uses PATHINFO permalinks. Structures that already start with it are left alone.
     *
     * @param string $structure Permalink structure, such as `/%postname%/`.
     * @param string $path      Path without slashes.
     *
     * @return string
     */
    public function prefix_structure( $structure, $path ) {
      global $wp_rewrite;

      $structure = (string) $structure;

      if ( '' === $structure || '' === $path ) {
        return $structure;
      }

      $lead = '';
      $index = '/' . ( $wp_rewrite instanceof WP_Rewrite ? $wp_rewrite->index : 'index.php' ) . '/';

      if ( 0 === strpos( $structure, $index ) ) {
        $lead = rtrim( $index, '/' );
        $structure = substr( $structure, strlen( $lead ) );
      }

      if ( 0 === strpos( $structure, '/' . $path . '/' ) ) {
        return $lead . $structure;
      }

      return $lead . '/' . $path . $structure;
    }

    /**
     * Return the stored paths read during post type registration.
     *
     * @return array<string, string>
     */
    public function get_stored_paths() {
      $stored = get_option( PWSS::OPTION_ROOT_PATHS, [] );

      if ( ! is_array( $stored ) ) {
        return [];
      }

      $paths = [];
      foreach ( $stored as $post_type => $path ) {
        if ( is_string( $post_type ) && is_string( $path ) && '' !== $path ) {
          $paths[ $post_type ] = $path;
        }
      }

      return $paths;
    }

    /**
     * Recompute paths and store them when they changed, queueing a rewrite flush.
     *
     * @return bool Whether any path changed.
     */
    public function refresh_paths() {
      $old_paths = $this->get_stored_paths();
      $new_paths = $this->compute_paths();
      $has_stored = false !== get_option( PWSS::OPTION_ROOT_PATHS, false );

      if ( $has_stored && $old_paths === $new_paths ) {
        return false;
      }

      update_option( PWSS::OPTION_ROOT_PATHS, $new_paths, true );

      if ( $old_paths === $new_paths ) {
        return false;
      }

      update_option( PWSS::OPTION_FLUSH_REWRITES, 1, false );

      /**
       * Fires when one or more post type root paths change.
       *
       * @param array $old_paths Post type => previous path.
       * @param array $new_paths Post type => new path.
       */
      do_action( PWSS::HOOK_ROOT_PATHS_CHANGED, $old_paths, $new_paths );

      return true;
    }

    /**
     * Apply a root page's path to a post type's registration arguments.
     *
     * @param array  $args      Registration arguments.
     * @param string $post_type Post type name.
     *
     * @return array
     */
    public function filter_post_type_args( $args, $post_type ) {
      $config = $this->get_root_config( $post_type );

      if ( null === $config || empty( $config['rewrite'] ) || ! is_array( $args ) ) {
        return $args;
      }

      $paths = $this->get_stored_paths();

      // A trashed or unpublished root page suspends the assignment.
      if ( empty( $paths[ $post_type ] ) ) {
        return $args;
      }

      if ( isset( $args['rewrite'] ) && false === $args['rewrite'] ) {
        return $args;
      }

      $public = ! empty( $args['public'] );
      $publicly_queryable = isset( $args['publicly_queryable'] ) ? ! empty( $args['publicly_queryable'] ) : $public;

      if ( ! $publicly_queryable ) {
        return $args;
      }

      /**
       * Whether a post type's rewrite slug follows its root page.
       *
       * @param bool   $enabled   Default true.
       * @param string $post_type Post type name.
       * @param int    $page_id   Root page ID.
       */
      if ( ! apply_filters( PWSS::FILTER_ROOT_REWRITE, true, $post_type, (int) $config['page_id'] ) ) {
        return $args;
      }

      $rewrite = ( isset( $args['rewrite'] ) && is_array( $args['rewrite'] ) ) ? $args['rewrite'] : [];
      $rewrite['slug'] = $paths[ $post_type ];
      $rewrite['with_front'] = false;

      $args['rewrite'] = $rewrite;
      $args['has_archive'] = ! empty( $config['archive'] ) ? $paths[ $post_type ] : false;

      return $args;
    }

    /**
     * Find a page that a request under a root path should route to.
     *
     * Post type rules such as `about/team/([^/]+)/?$` also match child pages of the
     * root page. Pages win, so those URLs keep working.
     *
     * @param string $request_path Request path without slashes.
     * @param array  $paths        Post type => root path.
     *
     * @return array{pagename: string, page: string}|null
     */
    public function resolve_request_page( $request_path, array $paths ) {
      $request_path = trim( (string) $request_path, '/' );

      if ( '' === $request_path || empty( $paths ) ) {
        return null;
      }

      $under_root = false;
      foreach ( $paths as $path ) {
        if ( 0 === strpos( $request_path, $path . '/' ) ) {
          $under_root = true;
          break;
        }
      }

      if ( ! $under_root ) {
        return null;
      }

      $candidates = [ [ $request_path, '' ] ];

      // Paginated pages: `about/team/history/2` is page 2 of `about/team/history`.
      if ( preg_match( '#^(.+)/([0-9]+)$#', $request_path, $matches ) ) {
        $candidates[] = [ $matches[1], $matches[2] ];
      }

      foreach ( $candidates as $candidate ) {
        $page = get_page_by_path( $candidate[0], OBJECT, 'page' );

        if ( $page instanceof WP_Post && 'trash' !== $page->post_status ) {
          return [
            'pagename' => $candidate[0],
            'page' => $candidate[1],
          ];
        }
      }

      return null;
    }
  }
}
