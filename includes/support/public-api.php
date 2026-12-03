<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Public template-level helper functions.
 */

if ( ! function_exists( 'pwss_get_post_type_root' ) ) {
  /**
   * Return the root page assigned to a post type.
   *
   * For `post` this is the Reading settings posts page.
   *
   * @param string $post_type Post type name.
   *
   * @return int Page ID, or 0 when none is assigned.
   */
  function pwss_get_post_type_root( $post_type ) {
    return presswell_site_structure()->get_post_type_root( $post_type );
  }
}

if ( ! function_exists( 'pwss_get_root_post_type' ) ) {
  /**
   * Return the post type a page is the root page for.
   *
   * @param int $page_id Page ID.
   *
   * @return string Post type name, or an empty string.
   */
  function pwss_get_root_post_type( $page_id ) {
    return presswell_site_structure()->get_root_post_type( $page_id );
  }
}

if ( ! function_exists( 'pwss_get_archive_page' ) ) {
  /**
   * Return the root page for the current post type archive or blog home.
   *
   * Templates use it to render the page's content on the archive.
   *
   * @return int Page ID, or 0.
   */
  function pwss_get_archive_page() {
    return presswell_site_structure()->get_archive_page();
  }
}

if ( ! function_exists( 'pwss_get_managed_menu_id' ) ) {
  /**
   * Return the menu kept in sync with the tree.
   *
   * @return int Menu (term) ID, or 0 when menu sync is off.
   */
  function pwss_get_managed_menu_id() {
    return presswell_site_structure()->get_managed_menu_id();
  }
}

if ( ! function_exists( 'pwss_is_nav_hidden' ) ) {
  /**
   * Whether a page is hidden in the managed menu. Its descendants are hidden with it.
   *
   * @param int $post_id Post ID.
   *
   * @return bool
   */
  function pwss_is_nav_hidden( $post_id ) {
    return '1' === (string) get_post_meta( (int) $post_id, PWSS::META_NAV_HIDDEN, true );
  }
}

if ( ! function_exists( 'pwss_get_nav_label' ) ) {
  /**
   * Return a page's menu label, or its title when no label is set.
   *
   * @param int $post_id Post ID.
   *
   * @return string
   */
  function pwss_get_nav_label( $post_id ) {
    $label = (string) get_post_meta( (int) $post_id, PWSS::META_NAV_LABEL, true );

    return '' !== $label ? $label : get_the_title( (int) $post_id );
  }
}

if ( ! function_exists( 'pwss_sync_menu' ) ) {
  /**
   * Sync the managed menu with the tree now, instead of at the end of the request.
   *
   * @return array|WP_Error Counts of created, updated, moved, deleted, and adopted items.
   */
  function pwss_sync_menu() {
    return presswell_site_structure()->run_menu_sync();
  }
}

if ( ! function_exists( 'pwss_get_tree' ) ) {
  /**
   * Return a post type's tree as nested arrays: `{ id, title, type, url?, children }`.
   *
   * By default only published posts are included; a post that's left out takes its
   * branch with it. See Presswell_Site_Structure::get_tree() for the arguments
   * (`statuses`, `parent`, `depth`, `exclude_nav_hidden`, `include_links`).
   *
   * @param string $post_type Post type name.
   * @param array  $args      Arguments.
   *
   * @return array[]
   */
  function pwss_get_tree( $post_type = 'page', $args = [] ) {
    return presswell_site_structure()->get_tree( $post_type, (array) $args );
  }
}

if ( ! function_exists( 'pwss_get_breadcrumbs' ) ) {
  /**
   * Return the breadcrumb trail for the current request, or for one post.
   *
   * Pages follow the page tree (and so the managed menu), using menu labels when set.
   * Posts of a type with a root page sit under that page; posts sit under the posts
   * page; terms sit under their post type's root page.
   *
   * @param array $args {
   *   @type bool        $show_home      Start with a home item. Default true.
   *   @type string      $home_label     Default "Home".
   *   @type bool        $show_current   End with the current item. Default true.
   *   @type bool        $use_nav_labels Use pages' menu labels. Default true.
   *   @type int|WP_Post $post           Build the trail for this post instead of the
   *                                     current request, e.g. outside the loop.
   * }
   *
   * @return array[] `{ title, url, type, id, current }` items.
   */
  function pwss_get_breadcrumbs( $args = [] ) {
    return presswell_site_structure()->get_breadcrumbs( (array) $args );
  }
}

if ( ! function_exists( 'pwss_breadcrumbs' ) ) {
  /**
   * Print (or return) the breadcrumb trail as an accessible `<nav><ol>` list.
   *
   * Takes pwss_get_breadcrumbs()'s arguments, plus `separator` (default "›"; '' for none,
   * to add one with CSS), `link_current`, `class`, `aria_label`, `schema` (add
   * schema.org BreadcrumbList JSON-LD; default false, as SEO plugins often add their
   * own), `styles` (load the Breadcrumbs block's layout stylesheet; default true), and `echo` (default true).
   *
   * @param array $args Arguments.
   *
   * @return string HTML.
   */
  function pwss_breadcrumbs( $args = [] ) {
    $args = (array) $args;
    $echo = ! array_key_exists( 'echo', $args ) || ! empty( $args['echo'] );
    unset( $args['echo'] );

    $html = presswell_site_structure()->render_breadcrumbs( $args );

    if ( $echo ) {
      echo wp_kses( $html, PWSS_Breadcrumbs_Service::get_allowed_html() );
    }

    return $html;
  }
}

if ( ! function_exists( 'pwss_is_featured' ) ) {
  /**
   * Whether a post is featured (Settings › Site Structure › Featured).
   *
   * @param int|WP_Post|null $post Post; default the current post.
   *
   * @return bool
   */
  function pwss_is_featured( $post = null ) {
    $post = get_post( $post );

    return $post instanceof WP_Post && presswell_site_structure()->get_featured_service()->is_featured( $post->ID );
  }
}

if ( ! function_exists( 'pwss_get_featured_posts' ) ) {
  /**
   * Return featured posts in their featured order.
   *
   * Takes get_posts() arguments; defaults to all published featured posts. In your own
   * WP_Query, `'pwss_featured' => true` limits it to featured posts (in their order unless
   * it sets `orderby`), `'orderby' => 'pwss_featured'` sorts by that order, and
   * `'pwss_featured' => 'exclude'` leaves them out.
   *
   * @param array $args get_posts() arguments. `post_type` defaults to 'post'.
   *
   * @return WP_Post[]|int[]
   */
  function pwss_get_featured_posts( $args = [] ) {
    $args = array_merge( [
      'post_type' => 'post',
      'numberposts' => -1,
      // get_posts() would otherwise sort by date.
      'orderby' => PWSS::FEATURED_ORDERBY,
    ], (array) $args, [
      PWSS::QUERY_VAR_FEATURED => true,
    ] );

    return presswell_site_structure()->is_feature_enabled( 'featured' ) ? get_posts( $args ) : [];
  }
}
