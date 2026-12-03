<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_NavXT_Importer_Service' ) ) {
  /**
   * Imports Breadcrumb NavXT settings into the breadcrumb settings, and reports where
   * the theme and content still use NavXT.
   *
   * NavXT keeps its settings in `bcn_options`, and only saved settings are stored, so
   * missing keys fall back to NavXT's own defaults: what the site showed is what gets
   * imported. Templates aren't imported (markup is changed with filters here), and
   * NavXT's data is never changed.
   */
  class PWSS_NavXT_Importer_Service {

    /**
     * Plugin instance.
     *
     * @var Presswell_Site_Structure
     */
    protected $plugin;

    /**
     * Saved NavXT options.
     *
     * @var array
     */
    protected $options = [];

    /**
     * Create the service.
     *
     * @param Presswell_Site_Structure $plugin Plugin instance.
     */
    public function __construct( $plugin ) {
      $this->plugin = $plugin;
    }

    /**
     * Whether Breadcrumb NavXT is active.
     *
     * @return bool
     */
    public function is_active() {
      return class_exists( 'breadcrumb_navxt' ) || function_exists( 'bcn_display' );
    }

    /**
     * Import, or report what an import would do.
     *
     * @param bool $dry_run Only report.
     *
     * @return array Report: `ok`, `dry_run`, `breadcrumbs`, `post_types`, `roots`,
     *               `theme_calls`, `blocks`, `widgets`, `warnings`.
     */
    public function import( $dry_run = true ) {
      $stored = get_option( 'bcn_options', null );

      if ( ! is_array( $stored ) && ! $this->is_active() ) {
        return [ 'ok' => false, 'error' => __( 'No Breadcrumb NavXT settings were found.', 'presswell-site-structure' ) ];
      }

      $this->options = is_array( $stored ) ? $stored : [];
      $warnings = [];

      if ( $this->is_active() ) {
        $warnings[] = __( 'Breadcrumb NavXT is still active. Replace its breadcrumbs in the theme (listed below), then deactivate it.', 'presswell-site-structure' );
      }

      $settings = $this->plugin->get_breadcrumbs_service()->get_settings();
      $settings['show_home'] = (bool) $this->opt( 'bhome_display', true );
      $settings['home_label'] = $this->home_label();
      $settings['separator'] = trim( html_entity_decode( wp_strip_all_tags( (string) $this->opt( 'hseparator', ' &gt; ' ) ), ENT_QUOTES, get_bloginfo( 'charset' ) ) );
      $settings['link_current'] = (bool) $this->opt( 'bcurrent_item_linked', false );
      $settings['show_paged'] = (bool) $this->opt( 'bpaged_display', false );
      // NavXT's default templates carry schema.org breadcrumb data, so keep providing it.
      $settings['schema'] = $this->templates_have_schema();

      if ( $settings['schema'] ) {
        $warnings[] = __( 'Schema.org breadcrumb data is turned on, as NavXT\'s templates provided it. Turn it off if your SEO plugin adds its own.', 'presswell-site-structure' );
      }

      if ( ! $this->opt( 'bblog_display', true ) ) {
        $warnings[] = __( 'NavXT hid the posts page in post trails; here posts always sit under the posts page. Use the pwss_breadcrumb_items filter to remove it.', 'presswell-site-structure' );
      }

      $post_types = [];
      $roots = [];
      $current_roots = (array) $this->plugin->get_setting( 'roots', [] );

      foreach ( get_post_types( [ 'public' => true ], 'objects' ) as $post_type => $object ) {
        if ( in_array( $post_type, [ 'page', 'attachment' ], true ) ) {
          continue;
        }

        $mapped = $this->map_post_type( $object, $warnings );
        $post_types[ $post_type ] = $mapped;
        $settings['post_types'][ $post_type ] = $mapped;

        if ( 'post' === $post_type ) {
          continue;
        }

        $root = absint( $this->opt( 'apost_' . $post_type . '_root', 0 ) );

        if ( $root < 1 || 'page' !== get_post_type( $root ) || 'publish' !== get_post_status( $root ) ) {
          continue;
        }

        $taken = array_search( $root, array_merge( array_map( static function( $config ) {
          return isset( $config['page_id'] ) ? (int) $config['page_id'] : 0;
        }, $current_roots ), $roots ), true );

        if ( empty( $current_roots[ $post_type ]['page_id'] ) && false !== $taken && $taken !== $post_type ) {
          /* translators: 1: page title, 2: post type label, 3: post type name. */
          $warnings[] = sprintf( __( '“%1$s” was NavXT\'s root page for %2$s, but it is already the root page of %3$s here; a page can be the root of one post type only.', 'presswell-site-structure' ), get_the_title( $root ), $object->labels->name, $taken );
        } elseif ( empty( $current_roots[ $post_type ]['page_id'] ) ) {
          $roots[ $post_type ] = $root;
        } elseif ( (int) $current_roots[ $post_type ]['page_id'] !== $root ) {
          /* translators: 1: post type label, 2: page title, 3: page title. */
          $warnings[] = sprintf( __( '%1$s: NavXT used “%2$s” as the root page, but “%3$s” is already assigned here. The assignment here was kept.', 'presswell-site-structure' ), $object->labels->name, get_the_title( $root ), get_the_title( (int) $current_roots[ $post_type ]['page_id'] ) );
        }
      }

      if ( $this->has_custom_templates() ) {
        $warnings[] = __( 'NavXT templates are not imported. Change breadcrumb markup with the pwss_breadcrumb_item_html and pwss_breadcrumb_html filters.', 'presswell-site-structure' );
      }

      $report = [
        'ok' => true,
        'dry_run' => (bool) $dry_run,
        'breadcrumbs' => array_diff_key( $settings, [ 'post_types' => true, 'taxonomies' => true ] ),
        'post_types' => $post_types,
        'roots' => array_map( 'get_the_title', $roots ),
        'theme_calls' => $this->find_theme_calls(),
        'blocks' => $this->find_blocks(),
        'widgets' => $this->count_widgets(),
        'warnings' => $warnings,
      ];

      if ( $report['theme_calls'] ) {
        $report['warnings'][] = __( 'Replace bcn_display() and bcn_display_list() in the theme with pwss_breadcrumbs().', 'presswell-site-structure' );
      }

      if ( $report['blocks'] ) {
        $report['warnings'][] = __( 'Replace the Breadcrumb NavXT block with the Breadcrumbs block in the listed content and templates.', 'presswell-site-structure' );
      }

      if ( $report['widgets'] ) {
        $report['warnings'][] = __( 'Breadcrumb NavXT widgets are in use; replace them with a Breadcrumbs block or the shortcode.', 'presswell-site-structure' );
      }

      if ( $dry_run ) {
        return $report;
      }

      $all = get_option( PWSS::SETTINGS_KEY, [] );
      $all = is_array( $all ) ? $all : [];
      $all['breadcrumbs'] = $settings;
      $all['features']['breadcrumbs'] = true;

      foreach ( $roots as $post_type => $page_id ) {
        // NavXT roots only shaped breadcrumbs, so URLs and archives stay as they are.
        $all['roots'][ $post_type ] = [ 'page_id' => $page_id, 'rewrite' => false, 'archive' => false ];
      }

      $this->plugin->replace_settings( $all );
      update_option( PWSS::OPTION_NAVXT_IMPORT_REPORT, array_merge( $report, [ 'time' => time() ] ), false );

      return $report;
    }

    /**
     * A NavXT option, or its default when it was never saved.
     *
     * @param string $key     Option key.
     * @param mixed  $default NavXT's default.
     *
     * @return mixed
     */
    protected function opt( $key, $default ) {
      return array_key_exists( $key, $this->options ) ? $this->options[ $key ] : $default;
    }

    /**
     * The home label NavXT showed: literal text in its home template, or the site title
     * (its `%htitle%` placeholder, the default).
     *
     * @return string
     */
    protected function home_label() {
      $template = (string) $this->opt( 'Hhome_template', '%htitle%' );
      $text = trim( html_entity_decode( wp_strip_all_tags( preg_replace( '/%[a-z_]+%/', '', $template ) ), ENT_QUOTES, get_bloginfo( 'charset' ) ) );

      // The site title is stored encoded (`&amp;`); the setting is plain text.
      return '' !== $text ? $text : html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES, get_bloginfo( 'charset' ) );
    }

    /**
     * Whether NavXT's templates output schema.org data (its defaults do).
     *
     * @return bool
     */
    protected function templates_have_schema() {
      $templates = array_filter( $this->options, static function( $value, $key ) {
        return is_string( $key ) && 0 === strpos( $key, 'H' ) && is_string( $value ) && false !== strpos( $key, '_template' );
      }, ARRAY_FILTER_USE_BOTH );

      if ( empty( $templates ) ) {
        return true;
      }

      foreach ( $templates as $template ) {
        if ( false !== strpos( $template, 'itemListElement' ) ) {
          return true;
        }
      }

      return false;
    }

    /**
     * Whether any stored NavXT template differs from its standard shape.
     *
     * @return bool
     */
    protected function has_custom_templates() {
      foreach ( $this->options as $key => $value ) {
        if ( is_string( $key ) && 0 === strpos( $key, 'H' ) && false !== strpos( $key, '_template' ) && is_string( $value ) && false === strpos( $value, '%htitle%' ) && false === strpos( $value, 'Page %' ) ) {
          return true;
        }
      }

      return false;
    }

    /**
     * Map a post type's NavXT hierarchy to a term setting.
     *
     * NavXT's defaults: hierarchical types follow post parents; other types use their
     * first public taxonomy.
     *
     * @param WP_Post_Type $object   Post type.
     * @param array        $warnings Warnings, added to.
     *
     * @return array{taxonomy: string, term_parents: bool}
     */
    protected function map_post_type( WP_Post_Type $object, array &$warnings ) {
      $post_type = $object->name;
      $default_type = 'BCN_POST_PARENT';
      $default_display = (bool) $object->hierarchical;

      if ( ! $object->hierarchical ) {
        foreach ( get_object_taxonomies( $post_type, 'objects' ) as $taxonomy ) {
          if ( $taxonomy->public ) {
            $default_type = $taxonomy->name;
            $default_display = true;
            break;
          }
        }
      }

      $display = (bool) $this->opt( 'bpost_' . $post_type . '_hierarchy_display', $default_display );
      $type = (string) $this->opt( 'Epost_' . $post_type . '_hierarchy_type', $default_type );

      if ( $display && 'BCN_DATE' === $type ) {
        /* translators: %s: post type label. */
        $warnings[] = sprintf( __( '%s: NavXT showed a date trail (year › month › day), which isn\'t supported here; no term is shown.', 'presswell-site-structure' ), $object->labels->name );
      }

      if ( $display && taxonomy_exists( $type ) && is_object_in_taxonomy( $post_type, $type ) ) {
        return [ 'taxonomy' => $type, 'term_parents' => true ];
      }

      return [ 'taxonomy' => '', 'term_parents' => true ];
    }

    /**
     * Theme files that call NavXT's template functions.
     *
     * @return string[] `path:line` entries, relative to the themes directory. Guarded
     *                  calls count; commented-out ones don't.
     */
    protected function find_theme_calls() {
      // A guard like function_exists( 'bcn_display' ) doesn't match (a quote follows the name).
      return ( new PWSS_Theme_Scan_Service() )->find( '/\bbcn_display(_list|_json_ld)?\s*\(/' );
    }

    /**
     * Content, templates, and template parts that use the NavXT block.
     *
     * @return string[] `#ID Title (type)` entries.
     */
    protected function find_blocks() {
      global $wpdb;

      // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time import scan.
      $rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_type FROM {$wpdb->posts} WHERE post_content LIKE %s AND post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) LIMIT 50", '%' . $wpdb->esc_like( '<!-- wp:bcn/' ) . '%' ) );

      return array_map( static function( $row ) {
        return '#' . $row->ID . ' ' . $row->post_title . ' (' . $row->post_type . ')';
      }, (array) $rows );
    }

    /**
     * Active NavXT widgets.
     *
     * @return int
     */
    protected function count_widgets() {
      $widgets = get_option( 'widget_bcn_widget', [] );

      return is_array( $widgets ) ? count( array_filter( array_keys( $widgets ), 'is_int' ) ) : 0;
    }
  }
}
