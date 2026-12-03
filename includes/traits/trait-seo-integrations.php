<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Root pages in SEO plugins' breadcrumbs (Yoast SEO, The SEO Framework, Rank Math, All in
 * One SEO): the root page and its ancestors replace the post type archive crumb. A post
 * type archive served at its root page also uses that page's SEO title and description
 * (Yoast, The SEO Framework, Rank Math; All in One SEO keeps its own archive titles).
 *
 * Only custom post types with a root page are changed; posts are left to each plugin's
 * own "blog page" handling. The hooks do nothing unless those plugins run them.
 */
trait PWSS_Seo_Integrations_Trait {

  /**
   * Register SEO plugin hooks.
   */
  protected function construct_seo_integrations_trait() {
    if ( is_admin() && ! wp_doing_ajax() ) {
      return;
    }

    // Root page titles and descriptions on archives.
    add_filter( 'the_seo_framework_title_from_custom_field', [ $this, 'filter_tsf_archive_title' ], 10, 2 );
    add_filter( 'the_seo_framework_custom_field_description', [ $this, 'filter_tsf_archive_description' ], 10, 2 );
    add_filter( 'wpseo_title', [ $this, 'filter_yoast_archive_title' ] );
    add_filter( 'wpseo_opengraph_title', [ $this, 'filter_yoast_archive_title' ] );
    add_filter( 'wpseo_metadesc', [ $this, 'filter_yoast_archive_description' ] );
    add_filter( 'wpseo_opengraph_desc', [ $this, 'filter_yoast_archive_description' ] );
    add_filter( 'rank_math/frontend/title', [ $this, 'filter_rank_math_archive_title' ] );
    add_filter( 'rank_math/frontend/description', [ $this, 'filter_rank_math_archive_description' ] );

    // Breadcrumb trails: only with the Breadcrumbs feature on.
    if ( ! $this->is_feature_enabled( 'breadcrumbs' ) ) {
      return;
    }

    add_filter( 'the_seo_framework_breadcrumb_list', [ $this, 'filter_tsf_breadcrumbs' ], 10, 2 );
    add_filter( 'wpseo_breadcrumb_links', [ $this, 'filter_yoast_breadcrumbs' ] );
    add_filter( 'rank_math/frontend/breadcrumb/items', [ $this, 'filter_rank_math_breadcrumbs' ] );
    add_filter( 'aioseo_breadcrumbs_trail', [ $this, 'filter_aioseo_breadcrumbs' ] );
  }

  /**
   * The current view's root page trail, or null when there's nothing to change.
   *
   * @param string $plugin Integration name, for the on/off filter.
   *
   * @return array{view: string, post_type: string, root: int, trail: int[]}|null
   */
  protected function get_seo_root_trail_context( $plugin ) {
    if ( ! $this->seo_integration_enabled( $plugin ) ) {
      return null;
    }

    $context = $this->get_seo_context();
    $root = $this->get_seo_root_page( $context['post_type'] );

    if ( $root < 1 || '' === $context['view'] ) {
      return null;
    }

    return array_merge( $context, [ 'root' => $root, 'trail' => $this->get_seo_root_trail( $root ) ] );
  }

  /**
   * Swap a crumb list's archive crumb for the root page trail.
   *
   * On a single post, the archive crumb is replaced (or the trail goes after Home when
   * there's none). On the archive itself, which is the last crumb and lives at the root
   * page's URL, the root's ancestors go before it.
   *
   * @param array    $crumbs     Crumbs.
   * @param array    $context    From get_seo_root_trail_context().
   * @param callable $is_archive Whether a crumb is the archive crumb.
   * @param callable $make       Builds a crumb from a page ID.
   *
   * @return array
   */
  protected function splice_root_trail( array $crumbs, array $context, callable $is_archive, callable $make ) {
    $crumbs = array_values( $crumbs );
    $trail = $context['trail'];

    if ( 'archive' === $context['view'] ) {
      array_pop( $trail );
      $last = count( $crumbs ) - 1;

      return $last >= 0 && $is_archive( $crumbs[ $last ] ) ? $this->splice_crumbs( $crumbs, $last, 0, array_map( $make, $trail ) ) : $crumbs;
    }

    foreach ( $crumbs as $index => $crumb ) {
      if ( $is_archive( $crumb ) ) {
        return $this->splice_crumbs( $crumbs, $index, 1, array_map( $make, $trail ) );
      }
    }

    return $this->splice_crumbs( $crumbs, empty( $crumbs ) ? 0 : 1, 0, array_map( $make, $trail ) );
  }

  /**
   * Rank Math: crumbs are `[ name, link, 'hide_in_schema' => bool ]`; the archive crumb
   * links to the post type archive.
   *
   * @param array $crumbs Crumbs.
   *
   * @return array
   */
  public function filter_rank_math_breadcrumbs( $crumbs ) {
    $context = is_array( $crumbs ) ? $this->get_seo_root_trail_context( 'rank-math' ) : null;

    if ( null === $context ) {
      return $crumbs;
    }

    $archive = (string) get_post_type_archive_link( $context['post_type'] );

    return $this->splice_root_trail( $crumbs, $context, static function( $crumb ) use ( $archive ) {
      return is_array( $crumb ) && isset( $crumb[1] ) && '' !== $archive && untrailingslashit( (string) $crumb[1] ) === untrailingslashit( $archive );
    }, static function( $id ) {
      return [ html_entity_decode( wp_strip_all_tags( get_the_title( $id ) ), ENT_QUOTES, get_bloginfo( 'charset' ) ), (string) get_permalink( $id ), 'hide_in_schema' => false ];
    } );
  }

  /**
   * Rank Math: a root post type archive uses the root page's SEO title, when it has one.
   *
   * @param string $title Title.
   *
   * @return string
   */
  public function filter_rank_math_archive_title( $title ) {
    return $this->rank_math_archive_meta( $title, 'rank_math_title' );
  }

  /**
   * Rank Math: a root post type archive uses the root page's description, when it has one.
   *
   * @param string $description Description.
   *
   * @return string
   */
  public function filter_rank_math_archive_description( $description ) {
    return $this->rank_math_archive_meta( $description, 'rank_math_description' );
  }

  /**
   * Use the root page's Rank Math field on its archive, with variables replaced.
   *
   * @param string $value Current value.
   * @param string $key   Root page meta key.
   *
   * @return string
   */
  protected function rank_math_archive_meta( $value, $key ) {
    if ( ! $this->seo_integration_enabled( 'rank-math' ) ) {
      return $value;
    }

    $context = $this->get_seo_context();
    $root = 'archive' === $context['view'] ? $this->get_seo_archive_root_page( $context['post_type'] ) : 0;
    $meta = $root > 0 ? (string) get_post_meta( $root, $key, true ) : '';

    if ( '' === $meta ) {
      return $value;
    }

    return is_callable( [ '\RankMath\Helper', 'replace_vars' ] ) ? (string) call_user_func( [ '\RankMath\Helper', 'replace_vars' ], $meta, get_post( $root ) ) : $meta;
  }

  /**
   * All in One SEO: crumbs are `{ label, link, type, subType, reference }`; the archive
   * crumb's type is `postTypeArchive`.
   *
   * @param array $crumbs Crumbs.
   *
   * @return array
   */
  public function filter_aioseo_breadcrumbs( $crumbs ) {
    $context = is_array( $crumbs ) ? $this->get_seo_root_trail_context( 'aioseo' ) : null;

    if ( null === $context ) {
      return $crumbs;
    }

    return $this->splice_root_trail( $crumbs, $context, static function( $crumb ) {
      return is_array( $crumb ) && isset( $crumb['type'] ) && 'postTypeArchive' === $crumb['type'];
    }, static function( $id ) {
      return [
        'label' => html_entity_decode( wp_strip_all_tags( get_the_title( $id ) ), ENT_QUOTES, get_bloginfo( 'charset' ) ),
        'link' => (string) get_permalink( $id ),
        'type' => 'single',
        'subType' => 'page',
        'reference' => get_post( $id ),
      ];
    } );
  }

  /**
   * Whether an integration is on.
   *
   * @param string $plugin `yoast`, `the-seo-framework`, `rank-math`, or `aioseo`.
   *
   * @return bool
   */
  protected function seo_integration_enabled( $plugin ) {
    /**
     * Filter whether root pages are added to an SEO plugin's breadcrumbs and archive meta.
     *
     * @param bool   $enabled Whether the integration is on. Default true.
     * @param string $plugin  `yoast`, `the-seo-framework`, `rank-math`, or `aioseo`.
     */
    return (bool) apply_filters( PWSS::FILTER_SEO_INTEGRATION, true, $plugin );
  }

  /**
   * The root page of a custom post type, or 0 (always 0 for posts and pages).
   *
   * @param string $post_type Post type name.
   *
   * @return int
   */
  protected function get_seo_root_page( $post_type ) {
    if ( '' === (string) $post_type || in_array( $post_type, [ 'post', 'page' ], true ) ) {
      return 0;
    }

    return $this->get_post_type_root( (string) $post_type );
  }

  /**
   * The root page whose SEO title and description an archive takes: only when the archive
   * is served at the root page's URL ("Archive at page URL"). Otherwise the archive is a
   * page of its own, and copying the root page's title would give two pages one title.
   *
   * @param string $post_type Post type name.
   *
   * @return int
   */
  protected function get_seo_archive_root_page( $post_type ) {
    $config = $this->get_post_type_roots_service()->get_root_config( (string) $post_type );

    return null !== $config && ! empty( $config['archive'] ) ? $this->get_seo_root_page( $post_type ) : 0;
  }

  /**
   * A root page and its viewable ancestors, top first, leaving out the front page.
   *
   * @param int $root_id Root page ID.
   *
   * @return int[]
   */
  protected function get_seo_root_trail( $root_id ) {
    $front = (int) get_option( 'page_on_front' );
    $ids = [];

    foreach ( array_merge( array_reverse( get_post_ancestors( $root_id ) ), [ (int) $root_id ] ) as $id ) {
      if ( (int) $id !== $front && 'publish' === get_post_status( $id ) ) {
        $ids[] = (int) $id;
      }
    }

    return $ids;
  }

  /**
   * The post type and kind of view a breadcrumb or meta request is for.
   *
   * @param array|null $args TSF query arguments, or null for the current query.
   *
   * @return array{post_type: string, view: string} View is `single`, `archive`, or ''.
   */
  protected function get_seo_context( $args = null ) {
    if ( is_array( $args ) ) {
      if ( ! empty( $args['pta'] ) ) {
        return [ 'post_type' => (string) $args['pta'], 'view' => 'archive' ];
      }

      if ( ! empty( $args['id'] ) && empty( $args['tax'] ) && empty( $args['uid'] ) ) {
        return [ 'post_type' => (string) get_post_type( (int) $args['id'] ), 'view' => 'single' ];
      }

      return [ 'post_type' => '', 'view' => '' ];
    }

    if ( is_singular() ) {
      return [ 'post_type' => (string) get_post_type( get_queried_object_id() ), 'view' => 'single' ];
    }

    if ( is_post_type_archive() ) {
      $post_type = get_query_var( 'post_type' );

      return [ 'post_type' => is_array( $post_type ) ? (string) reset( $post_type ) : (string) $post_type, 'view' => 'archive' ];
    }

    return [ 'post_type' => '', 'view' => '' ];
  }

  /**
   * The SEO Framework: put the root page trail where the post type archive was.
   *
   * @param array      $list Crumbs: `{ url, name, role }`.
   * @param array|null $args Query arguments, or null for the current query.
   *
   * @return array
   */
  public function filter_tsf_breadcrumbs( $list, $args = null ) {
    if ( ! is_array( $list ) || ! $this->seo_integration_enabled( 'the-seo-framework' ) ) {
      return $list;
    }

    $context = $this->get_seo_context( $args );
    $root = $this->get_seo_root_page( $context['post_type'] );

    if ( $root < 1 ) {
      return $list;
    }

    $trail = $this->get_seo_root_trail( $root );
    $crumbs = [];

    foreach ( $trail as $index => $id ) {
      $crumbs[] = [
        'url' => (string) get_permalink( $id ),
        'name' => html_entity_decode( wp_strip_all_tags( get_the_title( $id ) ), ENT_QUOTES, get_bloginfo( 'charset' ) ),
        'role' => $id === $root ? 'pta' : 'page-root-' . $index,
      ];
    }

    $roles = array_map( static function( $crumb ) {
      return isset( $crumb['role'] ) ? (string) $crumb['role'] : '';
    }, $list );

    if ( 'archive' === $context['view'] ) {
      // The archive is the current crumb; its URL is the root page's. Add the ancestors.
      array_pop( $crumbs );
      $at = array_search( 'current', $roles, true );

      return false === $at ? $list : $this->splice_crumbs( $list, (int) $at, 0, $crumbs );
    }

    $at = array_search( 'pta', $roles, true );

    if ( false !== $at ) {
      return $this->splice_crumbs( $list, (int) $at, 1, $crumbs );
    }

    $home = array_search( 'home', $roles, true );

    return $this->splice_crumbs( $list, false === $home ? 0 : (int) $home + 1, 0, $crumbs );
  }

  /**
   * Replace part of a crumb list.
   *
   * @param array $list    Crumbs.
   * @param int   $offset  Where to start.
   * @param int   $length  How many to remove.
   * @param array $crumbs  Crumbs to insert.
   *
   * @return array
   */
  protected function splice_crumbs( array $list, $offset, $length, array $crumbs ) {
    array_splice( $list, $offset, $length, $crumbs );

    return array_values( $list );
  }

  /**
   * The SEO Framework: a root post type archive without its own title uses the root
   * page's custom title.
   *
   * @param string     $title Custom title.
   * @param array|null $args  Query arguments.
   *
   * @return string
   */
  public function filter_tsf_archive_title( $title, $args = null ) {
    return $this->tsf_archive_meta( $title, $args, '_genesis_title' );
  }

  /**
   * The SEO Framework: a root post type archive without its own description uses the
   * root page's custom description.
   *
   * @param string     $description Custom description.
   * @param array|null $args        Query arguments.
   *
   * @return string
   */
  public function filter_tsf_archive_description( $description, $args = null ) {
    return $this->tsf_archive_meta( $description, $args, '_genesis_description' );
  }

  /**
   * Fill an empty archive field from the root page's TSF meta.
   *
   * @param string     $value Current value.
   * @param array|null $args  Query arguments.
   * @param string     $key   Root page meta key.
   *
   * @return string
   */
  protected function tsf_archive_meta( $value, $args, $key ) {
    if ( '' !== trim( (string) $value ) || ! $this->seo_integration_enabled( 'the-seo-framework' ) ) {
      return $value;
    }

    $context = $this->get_seo_context( $args );
    $root = 'archive' === $context['view'] ? $this->get_seo_archive_root_page( $context['post_type'] ) : 0;

    return $root > 0 ? (string) get_post_meta( $root, $key, true ) : $value;
  }

  /**
   * Yoast SEO: put the root page trail where the post type archive was.
   *
   * Yoast crumbs are `{ url, text }` plus `id`, `term_id`, or `ptarchive` (the archive crumb).
   *
   * @param array $crumbs Crumbs.
   *
   * @return array
   */
  public function filter_yoast_breadcrumbs( $crumbs ) {
    if ( ! is_array( $crumbs ) || ! $this->seo_integration_enabled( 'yoast' ) ) {
      return $crumbs;
    }

    $context = $this->get_seo_context();
    $root = $this->get_seo_root_page( $context['post_type'] );

    if ( $root < 1 ) {
      return $crumbs;
    }

    // Yoast 20+ renders `url` and `text`, and drops crumbs without them; `id` marks a post.
    $trail = array_map( static function( $id ) {
      return [
        'url' => (string) get_permalink( $id ),
        'text' => html_entity_decode( wp_strip_all_tags( get_the_title( $id ) ), ENT_QUOTES, get_bloginfo( 'charset' ) ),
        'id' => $id,
      ];
    }, $this->get_seo_root_trail( $root ) );

    foreach ( $crumbs as $index => $crumb ) {
      if ( is_array( $crumb ) && isset( $crumb['ptarchive'] ) && $context['post_type'] === $crumb['ptarchive'] ) {
        return $this->splice_crumbs( $crumbs, $index, 1, $trail );
      }
    }

    // No archive crumb (Yoast's setting is off): add the trail after Home.
    return 'single' === $context['view'] ? $this->splice_crumbs( $crumbs, empty( $crumbs ) ? 0 : 1, 0, $trail ) : $crumbs;
  }

  /**
   * Yoast SEO: a root post type archive uses the root page's SEO title, when it has one.
   *
   * @param string $title Title.
   *
   * @return string
   */
  public function filter_yoast_archive_title( $title ) {
    return $this->yoast_archive_meta( $title, '_yoast_wpseo_title' );
  }

  /**
   * Yoast SEO: a root post type archive uses the root page's meta description, when it
   * has one.
   *
   * @param string $description Description.
   *
   * @return string
   */
  public function filter_yoast_archive_description( $description ) {
    return $this->yoast_archive_meta( $description, '_yoast_wpseo_metadesc' );
  }

  /**
   * Use the root page's Yoast field on its archive, with Yoast's variables replaced.
   *
   * @param string $value Current value.
   * @param string $key   Root page meta key.
   *
   * @return string
   */
  protected function yoast_archive_meta( $value, $key ) {
    if ( ! $this->seo_integration_enabled( 'yoast' ) ) {
      return $value;
    }

    $context = $this->get_seo_context();
    $root = 'archive' === $context['view'] ? $this->get_seo_archive_root_page( $context['post_type'] ) : 0;
    $meta = $root > 0 ? (string) get_post_meta( $root, $key, true ) : '';

    if ( '' === $meta ) {
      return $value;
    }

    return function_exists( 'wpseo_replace_vars' ) ? (string) wpseo_replace_vars( $meta, get_post( $root ) ) : $meta;
  }
}
