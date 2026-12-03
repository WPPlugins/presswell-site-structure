<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Breadcrumbs: the template functions' backing methods and the shortcode.
 */
trait PWSS_Breadcrumbs_Trait {

  /**
   * Lazily constructed breadcrumbs service.
   *
   * @var PWSS_Breadcrumbs_Service|null
   */
  protected $breadcrumbs_service = null;

  /**
   * Register breadcrumb hooks.
   */
  protected function construct_breadcrumbs_trait() {
    // Registered even when the feature is off, so content using it prints nothing rather than the tag.
    add_shortcode( PWSS::SHORTCODE_BREADCRUMBS, [ $this, 'render_breadcrumbs_shortcode' ] );

    if ( $this->is_feature_enabled( 'breadcrumbs' ) ) {
      add_action( 'init', [ $this, 'register_breadcrumbs_block' ] );
    }
  }

  /**
   * Register the Breadcrumbs block (rendered on the server, like core's Navigation).
   */
  public function register_breadcrumbs_block() {
    $block = register_block_type( dirname( Presswell_Site_Structure::PLUGIN_FILE ) . '/blocks/breadcrumbs', [
      'render_callback' => [ $this, 'render_breadcrumbs_block' ],
    ] );

    if ( ! $block || empty( $block->editor_script_handles ) ) {
      return;
    }

    $defaults = $this->get_breadcrumbs_service()->get_default_args();

    wp_add_inline_script( $block->editor_script_handles[0], 'window.PWSS_BREADCRUMBS_BLOCK = ' . wp_json_encode( [
      'separator' => (string) $defaults['separator'],
      'showHome' => (bool) $defaults['show_home'],
      'homeLabel' => (string) $defaults['home_label'],
      'linkCurrent' => (bool) $defaults['link_current'],
    ] ) . ';', 'before' );
  }

  /**
   * Render the Breadcrumbs block. Attributes left unset use the breadcrumb settings.
   *
   * @param array $attributes Block attributes.
   *
   * @return string
   */
  public function render_breadcrumbs_block( $attributes ) {
    $attributes = is_array( $attributes ) ? $attributes : [];
    $args = [
      'styles' => false,
      'show_current' => ! isset( $attributes['showCurrent'] ) || ! empty( $attributes['showCurrent'] ),
      'wrapper_attributes' => get_block_wrapper_attributes( [
        'class' => 'pwss-breadcrumbs',
        'aria-label' => __( 'Breadcrumb', 'presswell-site-structure' ),
      ] ),
    ];

    if ( isset( $attributes['separator'] ) && is_string( $attributes['separator'] ) ) {
      // A single space means "no separator" (add one with CSS).
      $args['separator'] = '' === trim( $attributes['separator'] ) ? '' : $attributes['separator'];
    }

    if ( isset( $attributes['showHome'] ) ) {
      $args['show_home'] = (bool) $attributes['showHome'];
    }

    if ( ! empty( $attributes['homeLabel'] ) && is_string( $attributes['homeLabel'] ) ) {
      $args['home_label'] = $attributes['homeLabel'];
    }

    if ( isset( $attributes['linkCurrent'] ) ) {
      $args['link_current'] = (bool) $attributes['linkCurrent'];
    }

    return $this->render_breadcrumbs( $args );
  }

  /**
   * Return the breadcrumbs service.
   *
   * @return PWSS_Breadcrumbs_Service
   */
  public function get_breadcrumbs_service() {
    if ( null === $this->breadcrumbs_service ) {
      $this->breadcrumbs_service = new PWSS_Breadcrumbs_Service( $this );
    }

    return $this->breadcrumbs_service;
  }

  /**
   * Rows for the settings screen: public post types (except pages) with the
   * taxonomies they could show, and hierarchical public taxonomies.
   *
   * @return array{types: array[], taxonomies: array[]}
   */
  public function get_breadcrumb_settings_rows() {
    $service = $this->get_breadcrumbs_service();
    $types = [];
    $taxonomies = [];

    foreach ( get_post_types( [ 'public' => true ], 'objects' ) as $post_type => $object ) {
      if ( in_array( $post_type, [ 'page', 'attachment' ], true ) ) {
        continue;
      }

      $choices = [];
      foreach ( get_object_taxonomies( $post_type, 'objects' ) as $taxonomy => $taxonomy_object ) {
        if ( $taxonomy_object->public && $taxonomy_object->show_ui && 'post_format' !== $taxonomy ) {
          $choices[ $taxonomy ] = $taxonomy_object->labels->name;
        }
      }

      $types[] = array_merge( $service->get_post_type_settings( $post_type ), [
        'post_type' => (string) $post_type,
        'label' => $object->labels->name,
        'taxonomies' => $choices,
      ] );
    }

    foreach ( get_taxonomies( [ 'public' => true, 'hierarchical' => true ], 'objects' ) as $taxonomy => $object ) {
      if ( $object->show_ui ) {
        $taxonomies[] = [
          'taxonomy' => (string) $taxonomy,
          'label' => $object->labels->name,
          'term_parents' => $service->shows_term_parents( $taxonomy ),
        ];
      }
    }

    return [ 'types' => $types, 'taxonomies' => $taxonomies ];
  }

  /**
   * The trail for the current request.
   *
   * @param array $args Arguments (see PWSS_Breadcrumbs_Service::get_default_args()).
   *
   * @return array[]
   */
  public function get_breadcrumbs( array $args = [] ) {
    if ( ! $this->is_feature_enabled( 'breadcrumbs' ) ) {
      return [];
    }

    $service = $this->get_breadcrumbs_service();

    return $service->get_items( $service->prepare_args( $args ) );
  }

  /**
   * The trail for the current request as HTML.
   *
   * @param array $args Arguments.
   *
   * @return string
   */
  public function render_breadcrumbs( array $args = [] ) {
    if ( ! $this->is_feature_enabled( 'breadcrumbs' ) ) {
      return '';
    }

    $service = $this->get_breadcrumbs_service();
    $args = $service->prepare_args( $args );

    return $service->render( $service->get_items( $args ), $args );
  }

  /**
   * `[pwss_breadcrumbs]`, with the same arguments as pwss_breadcrumbs().
   *
   * @param array|string $atts Shortcode attributes.
   *
   * @return string
   */
  public function render_breadcrumbs_shortcode( $atts ) {
    $defaults = $this->get_breadcrumbs_service()->get_default_args();
    // Printed unescaped (the block escapes it), so never taken from post content.
    unset( $defaults['wrapper_attributes'] );
    $atts = shortcode_atts( $defaults, is_array( $atts ) ? $atts : [], PWSS::SHORTCODE_BREADCRUMBS );

    foreach ( $defaults as $key => $default ) {
      if ( is_bool( $default ) ) {
        $atts[ $key ] = filter_var( $atts[ $key ], FILTER_VALIDATE_BOOLEAN );
      }
    }

    return $this->render_breadcrumbs( $atts );
  }
}
