<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Breadcrumbs_Service' ) ) {
  /**
   * Builds and renders breadcrumb trails from the site structure.
   *
   * Trails follow the page tree, which is also what the managed menu is built from, so
   * a page's trail matches its place in the menu. Posts of a type with a root page sit
   * under that page (posts under the posts page), and terms sit under the root page of
   * their post type.
   */
  class PWSS_Breadcrumbs_Service {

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
     * Default arguments for building and rendering a trail.
     *
     * @return array
     */
    public function get_default_args() {
      $settings = $this->get_settings();

      return [
        'show_home' => $settings['show_home'],
        'home_label' => '' !== $settings['home_label'] ? $settings['home_label'] : __( 'Home', 'presswell-site-structure' ),
        'show_current' => true,
        'link_current' => $settings['link_current'],
        'use_nav_labels' => $settings['use_nav_labels'],
        'show_paged' => $settings['show_paged'],
        'post_terms' => true,
        'separator' => $settings['separator'],
        'class' => '',
        'aria_label' => __( 'Breadcrumb', 'presswell-site-structure' ),
        'wrapper_attributes' => '',
        'schema' => $settings['schema'],
        'styles' => true,
      ];
    }

    /**
     * Arguments for one trail: defaults from the settings, the caller's overrides, then
     * the `pwss_breadcrumb_args` filter.
     *
     * @param array $args Caller's arguments.
     *
     * @return array
     */
    public function prepare_args( array $args = [] ) {
      /**
       * Filter breadcrumb arguments after the settings and the caller's arguments apply.
       *
       * @param array $args Arguments.
       */
      return (array) apply_filters( PWSS::FILTER_BREADCRUMB_ARGS, array_merge( $this->get_default_args(), $args ) );
    }

    /**
     * Saved breadcrumb settings, filled in with defaults.
     *
     * @return array
     */
    public function get_settings() {
      return array_merge( $this->plugin->get_default_breadcrumb_settings(), (array) $this->plugin->get_setting( 'breadcrumbs', [] ) );
    }

    /**
     * Which taxonomy's term a post type's single posts show, and whether its parents
     * show too. Posts use categories unless set otherwise.
     *
     * @param string $post_type Post type name.
     *
     * @return array{taxonomy: string, term_parents: bool}
     */
    public function get_post_type_settings( $post_type ) {
      $settings = $this->get_settings();

      if ( isset( $settings['post_types'][ $post_type ] ) ) {
        return array_merge( [ 'taxonomy' => '', 'term_parents' => true ], $settings['post_types'][ $post_type ] );
      }

      return [ 'taxonomy' => 'post' === $post_type ? 'category' : '', 'term_parents' => true ];
    }

    /**
     * Whether a taxonomy's term archives show parent terms (on unless turned off).
     *
     * @param string $taxonomy Taxonomy name.
     *
     * @return bool
     */
    public function shows_term_parents( $taxonomy ) {
      $settings = $this->get_settings();

      return ! isset( $settings['taxonomies'][ $taxonomy ] ) || ! empty( $settings['taxonomies'][ $taxonomy ]['term_parents'] );
    }

    /**
     * The trail for the current request, or for one post when `post` is given.
     *
     * @param array $args See get_default_args(), plus `post` (int|WP_Post): build the
     *                    trail for this post instead of the current request.
     *
     * @return array[] `{ title, url, type, id, current }` items, home first.
     */
    public function get_items( array $args = [] ) {
      $args = array_merge( $this->get_default_args(), $args );
      $post = isset( $args['post'] ) ? get_post( $args['post'] ) : null;
      $items = [];

      if ( $args['show_home'] ) {
        $items[] = $this->item( (string) $args['home_label'], home_url( '/' ), 'home', (int) get_option( 'page_on_front' ) );
      }

      $items = array_merge( $items, $post instanceof WP_Post ? $this->get_post_items( $post, $args ) : $this->get_query_items( $args ) );

      if ( ! $post instanceof WP_Post && $args['show_paged'] && is_paged() && ! is_singular() ) {
        /* translators: %d: page number. */
        $items[] = $this->item( sprintf( __( 'Page %d', 'presswell-site-structure' ), (int) get_query_var( 'paged' ) ), '', 'paged' );
      }

      if ( ! empty( $items ) ) {
        $items[ count( $items ) - 1 ]['current'] = true;
      }

      // A paged listing links back to its first page.
      if ( count( $items ) > 1 && 'paged' === $items[ count( $items ) - 1 ]['type'] && '' === $items[ count( $items ) - 2 ]['url'] ) {
        $items[ count( $items ) - 2 ]['url'] = (string) get_pagenum_link( 1 );
      }

      if ( ! $args['show_current'] && count( $items ) > 1 ) {
        array_pop( $items );
      }

      /**
       * Filter the breadcrumb trail before it is rendered.
       *
       * @param array[] $items `{ title, url, type, id, current }` items, home first.
       * @param array   $args  Arguments.
       */
      $items = apply_filters( PWSS::FILTER_BREADCRUMB_ITEMS, $items, $args );

      return array_values( array_filter( (array) $items, static function( $item ) {
        return is_array( $item ) && isset( $item['title'] ) && '' !== (string) $item['title'];
      } ) );
    }

    /**
     * Items after "Home" for the current query.
     *
     * @param array $args Arguments.
     *
     * @return array[]
     */
    protected function get_query_items( array $args ) {
      if ( is_front_page() ) {
        return [];
      }

      if ( is_home() ) {
        $posts_page = (int) get_option( 'page_for_posts' );

        return $posts_page > 0 ? $this->page_trail( $posts_page, $args ) : [];
      }

      if ( is_page() ) {
        return $this->page_trail( get_queried_object_id(), $args );
      }

      if ( is_singular() ) {
        $post = get_queried_object();

        return $post instanceof WP_Post ? $this->singular_trail( $post, $args ) : [];
      }

      if ( is_post_type_archive() ) {
        $post_type = get_query_var( 'post_type' );
        $post_type = is_array( $post_type ) ? (string) reset( $post_type ) : (string) $post_type;

        return $this->post_type_trail( $post_type, $args, false );
      }

      if ( is_category() || is_tag() || is_tax() ) {
        $term = get_queried_object();

        if ( ! $term instanceof WP_Term ) {
          return [];
        }

        $taxonomy = get_taxonomy( $term->taxonomy );
        $types = $taxonomy ? (array) $taxonomy->object_type : [];
        $items = empty( $types ) ? [] : $this->post_type_trail( (string) reset( $types ), $args );

        if ( $this->shows_term_parents( $term->taxonomy ) ) {
          foreach ( array_reverse( get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) ) as $ancestor ) {
            $items[] = $this->term_item( get_term( (int) $ancestor, $term->taxonomy ) );
          }
        }

        $items[] = $this->term_item( $term );

        return $items;
      }

      if ( is_author() ) {
        $author = get_queried_object();
        $items = $this->post_type_trail( 'post', $args );
        $items[] = $this->item( $author instanceof WP_User ? $author->display_name : '', $author instanceof WP_User ? get_author_posts_url( $author->ID ) : '', 'author', $author instanceof WP_User ? (int) $author->ID : 0 );

        return $items;
      }

      if ( is_date() ) {
        $items = $this->post_type_trail( 'post', $args );
        $year = (int) get_query_var( 'year' );
        $month = (int) get_query_var( 'monthnum' );
        $day = (int) get_query_var( 'day' );

        if ( $year ) {
          $items[] = $this->item( (string) $year, get_year_link( $year ), 'date' );
        }

        if ( $year && $month ) {
          $items[] = $this->item( date_i18n( 'F', mktime( 0, 0, 0, $month, 1, $year ) ), get_month_link( $year, $month ), 'date' );
        }

        if ( $year && $month && $day ) {
          $items[] = $this->item( (string) $day, get_day_link( $year, $month, $day ), 'date' );
        }

        return $items;
      }

      if ( is_search() ) {
        /* translators: %s: search terms. */
        return [ $this->item( sprintf( __( 'Search results for “%s”', 'presswell-site-structure' ), get_search_query( false ) ), '', 'search' ) ];
      }

      if ( is_404() ) {
        return [ $this->item( __( 'Page not found', 'presswell-site-structure' ), '', '404' ) ];
      }

      return [];
    }

    /**
     * Items after "Home" for one post, as its own page's trail would show them.
     *
     * @param WP_Post $post Post.
     * @param array   $args Arguments.
     *
     * @return array[]
     */
    protected function get_post_items( WP_Post $post, array $args ) {
      if ( (int) get_option( 'page_on_front' ) === (int) $post->ID ) {
        return [];
      }

      if ( 'page' === $post->post_type ) {
        return $this->page_trail( (int) $post->ID, $args );
      }

      return $this->singular_trail( $post, $args );
    }

    /**
     * A single post's trail: its post type's place, its term, its ancestors, and itself.
     *
     * @param WP_Post $post Post.
     * @param array   $args Arguments.
     *
     * @return array[]
     */
    protected function singular_trail( WP_Post $post, array $args ) {
      $items = $this->post_type_trail( $post->post_type, $args );

      if ( $args['post_terms'] ) {
        $items = array_merge( $items, $this->post_term_trail( $post ) );
      }

      if ( is_post_type_hierarchical( $post->post_type ) ) {
        foreach ( array_reverse( get_post_ancestors( $post ) ) as $ancestor ) {
          $items[] = $this->post_item( (int) $ancestor, $args );
        }
      }

      $items[] = $this->post_item( (int) $post->ID, $args );

      return $items;
    }

    /**
     * The term (and its parents) a single post shows, per its post type's setting.
     *
     * @param WP_Post $post Post.
     *
     * @return array[]
     */
    protected function post_term_trail( WP_Post $post ) {
      $settings = $this->get_post_type_settings( $post->post_type );
      $taxonomy = $settings['taxonomy'];

      if ( '' === $taxonomy || ! is_object_in_taxonomy( $post->post_type, $taxonomy ) ) {
        return [];
      }

      $term = $this->pick_term( $post, $taxonomy );

      if ( ! $term ) {
        return [];
      }

      $items = [];

      if ( $settings['term_parents'] ) {
        foreach ( array_reverse( get_ancestors( $term->term_id, $taxonomy, 'taxonomy' ) ) as $ancestor ) {
          $items[] = $this->term_item( get_term( (int) $ancestor, $taxonomy ) );
        }
      }

      $items[] = $this->term_item( $term );

      return $items;
    }

    /**
     * The term a post's trail goes through: the primary term set in Yoast SEO or The SEO
     * Framework, otherwise the deepest of its terms (as Breadcrumb NavXT does).
     *
     * @param WP_Post $post     Post.
     * @param string  $taxonomy Taxonomy name.
     *
     * @return WP_Term|null
     */
    protected function pick_term( WP_Post $post, $taxonomy ) {
      $terms = get_the_terms( $post, $taxonomy );
      $terms = is_array( $terms ) ? array_values( $terms ) : [];
      $picked = null;

      if ( ! empty( $terms ) ) {
        $ids = array_map( 'intval', wp_list_pluck( $terms, 'term_id' ) );

        foreach ( [ '_yoast_wpseo_primary_' . $taxonomy, '_primary_term_' . $taxonomy ] as $key ) {
          $primary = (int) get_post_meta( $post->ID, $key, true );

          if ( $primary > 0 && in_array( $primary, $ids, true ) ) {
            $picked = $terms[ array_search( $primary, $ids, true ) ];
            break;
          }
        }

        if ( null === $picked ) {
          $depth = -1;

          foreach ( $terms as $term ) {
            $term_depth = count( get_ancestors( $term->term_id, $taxonomy, 'taxonomy' ) );

            if ( $term_depth > $depth ) {
              $depth = $term_depth;
              $picked = $term;
            }
          }
        }
      }

      /**
       * Filter the term a single post's breadcrumb trail goes through.
       *
       * @param WP_Term|null $picked   Term, or null for none.
       * @param WP_Post      $post     Post.
       * @param string       $taxonomy Taxonomy name.
       */
      $picked = apply_filters( PWSS::FILTER_BREADCRUMB_TERM, $picked, $post, $taxonomy );

      return $picked instanceof WP_Term ? $picked : null;
    }

    /**
     * Items for a post type's place in the structure: its root page's trail, or its
     * archive when it has no root page.
     *
     * @param string $post_type     Post type name.
     * @param array  $args          Arguments.
     * @param bool   $archive_link  Whether the archive item links (false on the archive itself).
     *
     * @return array[]
     */
    protected function post_type_trail( $post_type, array $args, $archive_link = true ) {
      if ( 'page' === $post_type ) {
        return [];
      }

      $root = $this->plugin->get_post_type_root( $post_type );

      if ( $root > 0 && (int) get_option( 'page_on_front' ) !== $root ) {
        return $this->page_trail( $root, $args );
      }

      $object = get_post_type_object( $post_type );

      if ( $object && $object->has_archive ) {
        return [ $this->item( $object->labels->name, $archive_link ? (string) get_post_type_archive_link( $post_type ) : '', 'archive' ) ];
      }

      return [];
    }

    /**
     * A page and its ancestors, top first. The front page is left out: it is "Home".
     *
     * @param int   $page_id Page ID.
     * @param array $args    Arguments.
     *
     * @return array[]
     */
    protected function page_trail( $page_id, array $args ) {
      $front = (int) get_option( 'page_on_front' );
      $items = [];

      foreach ( array_merge( array_reverse( get_post_ancestors( $page_id ) ), [ (int) $page_id ] ) as $id ) {
        if ( (int) $id === $front || ! $this->is_viewable( (int) $id ) ) {
          continue;
        }

        $items[] = $this->post_item( (int) $id, $args );
      }

      return $items;
    }

    /**
     * Whether a post belongs in a visitor's trail.
     *
     * @param int $post_id Post ID.
     *
     * @return bool
     */
    protected function is_viewable( $post_id ) {
      $status = get_post_status( $post_id );

      return 'publish' === $status || ( 'private' === $status && current_user_can( 'read_post', $post_id ) );
    }

    /**
     * A post's item: its menu label when set and wanted, otherwise its title.
     *
     * @param int   $post_id Post ID.
     * @param array $args    Arguments.
     *
     * @return array
     */
    protected function post_item( $post_id, array $args ) {
      $label = $args['use_nav_labels'] ? (string) get_post_meta( $post_id, PWSS::META_NAV_LABEL, true ) : '';
      $title = '' !== $label ? $label : $this->plain( get_the_title( $post_id ) );

      return $this->item( $title, (string) get_permalink( $post_id ), get_post_type( $post_id ), $post_id );
    }

    /**
     * A term's item.
     *
     * @param WP_Term|mixed $term Term.
     *
     * @return array
     */
    protected function term_item( $term ) {
      if ( ! $term instanceof WP_Term ) {
        return $this->item( '', '', 'term' );
      }

      $link = get_term_link( $term );

      return $this->item( $term->name, is_wp_error( $link ) ? '' : (string) $link, 'term', (int) $term->term_id );
    }

    /**
     * Build an item.
     *
     * @param string $title Plain-text title.
     * @param string $url   URL, or '' for no link.
     * @param string $type  Item type.
     * @param int    $id    Object ID, when there is one.
     *
     * @return array
     */
    protected function item( $title, $url, $type, $id = 0 ) {
      return [
        'title' => (string) $title,
        'url' => (string) $url,
        'type' => (string) $type,
        'id' => (int) $id,
        'current' => false,
      ];
    }

    /**
     * Plain text from a filtered title (entities decoded, tags removed).
     *
     * @param string $title Title.
     *
     * @return string
     */
    protected function plain( $title ) {
      return html_entity_decode( wp_strip_all_tags( (string) $title ), ENT_QUOTES, get_bloginfo( 'charset' ) );
    }

    /**
     * Render a trail as an accessible ordered list, with optional JSON-LD.
     *
     * @param array[] $items Items from get_items().
     * @param array   $args  Arguments.
     *
     * @return string HTML, or '' for an empty trail.
     */
    public function render( array $items, array $args = [] ) {
      $args = array_merge( $this->get_default_args(), $args );

      if ( empty( $items ) ) {
        return '';
      }

      $class = trim( 'pwss-breadcrumbs ' . (string) $args['class'] );
      $last = count( $items ) - 1;
      $html = '';

      if ( $args['styles'] ) {
        $this->enqueue_styles();
      }

      // The block passes its wrapper attributes (classes, styles) already escaped.
      $attributes = '' !== (string) $args['wrapper_attributes']
        ? (string) $args['wrapper_attributes']
        : 'class="' . esc_attr( $class ) . '" aria-label="' . esc_attr( (string) $args['aria_label'] ) . '"';
      $list = '';

      foreach ( $items as $index => $item ) {
        $is_current = ! empty( $item['current'] );
        $type = sanitize_html_class( (string) $item['type'] );
        $li = '<li class="pwss-breadcrumbs__item' . ( '' !== $type ? ' pwss-breadcrumbs__item--' . $type : '' ) . ( $is_current ? ' is-current' : '' ) . '">';

        if ( '' !== $item['url'] && ( ! $is_current || $args['link_current'] ) ) {
          $li .= '<a href="' . esc_url( $item['url'] ) . '"' . ( $is_current ? ' aria-current="page"' : '' ) . '>' . esc_html( $item['title'] ) . '</a>';
        } else {
          $li .= '<span' . ( $is_current ? ' aria-current="page"' : '' ) . '>' . esc_html( $item['title'] ) . '</span>';
        }

        if ( $index < $last && '' !== (string) $args['separator'] ) {
          $li .= '<span class="pwss-breadcrumbs__separator" aria-hidden="true">' . esc_html( (string) $args['separator'] ) . '</span>';
        }

        $li .= '</li>';

        /**
         * Filter one breadcrumb's list item HTML.
         *
         * @param string $li    `<li>` markup.
         * @param array  $item  `{ title, url, type, id, current }`.
         * @param int    $index Position in the trail, from 0.
         * @param array  $args  Arguments.
         */
        $list .= (string) apply_filters( PWSS::FILTER_BREADCRUMB_ITEM_HTML, $li, $item, $index, $args );
      }

      $html .= '<nav ' . $attributes . '><ol>' . $list . '</ol></nav>';

      if ( $args['schema'] ) {
        $html .= $this->render_schema( $items );
      }

      /**
       * Filter the whole breadcrumb output (the `<nav>`, and the JSON-LD when on).
       *
       * @param string  $html  HTML.
       * @param array[] $items Items.
       * @param array   $args  Arguments.
       */
      return (string) apply_filters( PWSS::FILTER_BREADCRUMB_HTML, $html, $items, $args );
    }

    /**
     * Schema.org BreadcrumbList JSON-LD for a trail. Items without a URL are left out,
     * except the current page.
     *
     * @param array[] $items Items.
     *
     * @return string
     */
    protected function render_schema( array $items ) {
      $list = [];
      $position = 1;

      foreach ( $items as $item ) {
        if ( '' === $item['url'] && empty( $item['current'] ) ) {
          continue;
        }

        $entry = [
          '@type' => 'ListItem',
          'position' => $position++,
          'name' => $item['title'],
        ];

        // The current page may leave out `item`; it's the page being read.
        if ( '' !== $item['url'] ) {
          $entry['item'] = $item['url'];
        }

        $list[] = $entry;
      }

      if ( empty( $list ) ) {
        return '';
      }

      $data = [
        '@context' => 'https://schema.org',
        '@type' => 'BreadcrumbList',
        'itemListElement' => $list,
      ];

      /**
       * Filter the breadcrumb JSON-LD data. Return an empty value to leave it out.
       *
       * @param array   $data  Schema.org BreadcrumbList.
       * @param array[] $items Items.
       */
      $data = apply_filters( PWSS::FILTER_BREADCRUMB_SCHEMA, $data, $items );

      if ( empty( $data ) ) {
        return '';
      }

      return wp_get_inline_script_tag( (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ), [ 'type' => 'application/ld+json' ] );
    }

    /**
     * Enqueue the Breadcrumbs block's stylesheet for a trail printed by a template tag or
     * shortcode. Enqueued after the head, it prints in the footer.
     */
    protected function enqueue_styles() {
      $handle = generate_block_asset_handle( 'presswell/breadcrumbs', 'style' );

      if ( ! wp_style_is( $handle, 'registered' ) ) {
        wp_register_style( $handle, plugins_url( 'blocks/breadcrumbs/style.css', Presswell_Site_Structure::PLUGIN_FILE ), [], PWSS::VERSION );
      }

      wp_enqueue_style( $handle );
    }

    /**
     * The tags and attributes breadcrumb HTML may contain, for printing it with wp_kses().
     *
     * @return array
     */
    public static function get_allowed_html() {
      $allowed = wp_kses_allowed_html( 'post' );
      $allowed['script'] = [ 'type' => true ];

      return $allowed;
    }
  }
}
