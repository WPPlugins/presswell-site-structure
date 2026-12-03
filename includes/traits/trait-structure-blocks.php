<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Structure blocks: Root Page (the current view's root page, shown with core blocks),
 * Page Tree (a section menu or site map), and Previous / Next Page (in tree order).
 */
trait PWSS_Structure_Blocks_Trait {

  /**
   * Lazily constructed structure blocks service.
   *
   * @var PWSS_Structure_Blocks_Service|null
   */
  protected $structure_blocks_service = null;

  /**
   * Register the blocks.
   */
  protected function construct_structure_blocks_trait() {
    add_action( 'init', [ $this, 'register_structure_blocks' ] );
  }

  /**
   * Return the structure blocks service.
   *
   * @return PWSS_Structure_Blocks_Service
   */
  public function get_structure_blocks_service() {
    if ( null === $this->structure_blocks_service ) {
      $this->structure_blocks_service = new PWSS_Structure_Blocks_Service( $this );
    }

    return $this->structure_blocks_service;
  }

  /**
   * Register the three blocks, and give their editor scripts the post types they offer.
   */
  public function register_structure_blocks() {
    $dir = dirname( Presswell_Site_Structure::PLUGIN_FILE ) . '/blocks/';

    $blocks = [
      register_block_type( $dir . 'root-page', [ 'render_callback' => [ $this, 'render_root_page_block' ] ] ),
      register_block_type( $dir . 'page-tree', [ 'render_callback' => [ $this, 'render_page_tree_block' ] ] ),
      register_block_type( $dir . 'page-navigation', [ 'render_callback' => [ $this, 'render_page_navigation_block' ] ] ),
    ];

    // Shared data, on each editor script: their load order isn't fixed. Built only when an
    // editor loads, since it reads every root page.
    add_action( 'enqueue_block_editor_assets', function() use ( $blocks ) {
      $script = 'window.PWSS_STRUCTURE_BLOCKS = window.PWSS_STRUCTURE_BLOCKS || ' . wp_json_encode( $this->get_structure_blocks_editor_data() ) . ';';

      foreach ( $blocks as $block ) {
        if ( $block && ! empty( $block->editor_script_handles ) ) {
          wp_add_inline_script( $block->editor_script_handles[0], $script, 'before' );
        }
      }
    } );
  }

  /**
   * Post types with a root page (for the Root Page block's preview and choice) and with
   * a tree (for Page Tree and Previous / Next Page).
   *
   * @return array
   */
  protected function get_structure_blocks_editor_data() {
    $roots = [];
    $posts_page = (int) get_option( 'page_for_posts' );

    if ( $posts_page ) {
      $roots[] = [ 'postType' => 'post', 'label' => __( 'Posts', 'presswell-site-structure' ), 'pageId' => $posts_page, 'pageTitle' => get_the_title( $posts_page ) ];
    }

    foreach ( (array) $this->get_setting( 'roots', [] ) as $post_type => $config ) {
      $page_id = $this->get_post_type_root( $post_type );
      $object = get_post_type_object( $post_type );

      if ( $page_id && $object ) {
        $roots[] = [ 'postType' => (string) $post_type, 'label' => $object->labels->name, 'pageId' => $page_id, 'pageTitle' => get_the_title( $page_id ) ];
      }
    }

    $trees = [];

    foreach ( $this->get_tree_post_types() as $post_type ) {
      $object = get_post_type_object( $post_type );

      if ( $object && is_post_type_hierarchical( $post_type ) ) {
        $trees[] = [ 'postType' => $post_type, 'label' => $object->labels->name ];
      }
    }

    return [ 'roots' => $roots, 'trees' => $trees ];
  }

  /**
   * Root Page: render the inner blocks (Post Title, Post Content, Featured Image…) for
   * the root page, as the Query Loop's Post Template does for each post. Nothing when
   * the view has no root page.
   *
   * @param array    $attributes Block attributes.
   * @param string   $content    Saved inner HTML (unused: inner blocks are re-rendered).
   * @param WP_Block $block      Block.
   *
   * @return string
   */
  public function render_root_page_block( $attributes, $content, $block ) {
    $post_type = isset( $attributes['postType'] ) && is_string( $attributes['postType'] ) ? sanitize_key( $attributes['postType'] ) : '';
    $page_id = $this->get_structure_blocks_service()->get_root_page_id( $post_type );

    if ( ! $page_id || ! $block instanceof WP_Block ) {
      return '';
    }

    global $post;

    // Post Content reads the global post, so it's swapped while the inner blocks render.
    $previous = $post;
    $post = get_post( $page_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below, as core's Post Template does.
    setup_postdata( $post );

    $inner = '';

    foreach ( $block->parsed_block['innerBlocks'] as $inner_block ) {
      $inner .= ( new WP_Block( $inner_block, [ 'postId' => $page_id, 'postType' => 'page' ] ) )->render();
    }

    $post = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the global post.

    if ( $previous instanceof WP_Post ) {
      setup_postdata( $previous );
    }

    $tag = isset( $attributes['tagName'] ) && in_array( $attributes['tagName'], [ 'div', 'section', 'header', 'aside' ], true ) ? $attributes['tagName'] : 'div';

    return sprintf( '<%1$s %2$s>%3$s</%1$s>', $tag, get_block_wrapper_attributes( [ 'class' => 'pwss-root-page' ] ), $inner );
  }

  /**
   * Page Tree: a section menu, a page's children, or a site map.
   *
   * @param array $attributes Block attributes.
   *
   * @return string
   */
  public function render_page_tree_block( $attributes ) {
    $attributes = is_array( $attributes ) ? $attributes : [];

    return $this->get_structure_blocks_service()->render_page_tree( [
      'post_type' => isset( $attributes['postType'] ) ? $attributes['postType'] : 'page',
      'source' => isset( $attributes['source'] ) ? $attributes['source'] : 'section',
      'page_id' => isset( $attributes['pageId'] ) ? $attributes['pageId'] : 0,
      'depth' => isset( $attributes['depth'] ) ? $attributes['depth'] : 0,
      'show_parent' => ! isset( $attributes['showParent'] ) || ! empty( $attributes['showParent'] ),
      'use_nav_labels' => ! isset( $attributes['useNavLabels'] ) || ! empty( $attributes['useNavLabels'] ),
      'exclude_nav_hidden' => ! isset( $attributes['excludeNavHidden'] ) || ! empty( $attributes['excludeNavHidden'] ),
      'expand' => isset( $attributes['expand'] ) ? $attributes['expand'] : 'all',
      'label' => isset( $attributes['label'] ) ? $attributes['label'] : '',
    ], get_block_wrapper_attributes( [ 'class' => 'pwss-page-tree' ] ) );
  }

  /**
   * Previous / Next Page, in tree order.
   *
   * @param array    $attributes Block attributes.
   * @param string   $content    Unused.
   * @param WP_Block $block      Block (its postId context, inside a Query Loop).
   *
   * @return string
   */
  public function render_page_navigation_block( $attributes, $content = '', $block = null ) {
    $attributes = is_array( $attributes ) ? $attributes : [];

    return $this->get_structure_blocks_service()->render_page_navigation( [
      'post_id' => $block instanceof WP_Block && ! empty( $block->context['postId'] ) ? (int) $block->context['postId'] : 0,
      'scope' => isset( $attributes['scope'] ) ? $attributes['scope'] : 'siblings',
      'exclude_nav_hidden' => ! isset( $attributes['excludeNavHidden'] ) || ! empty( $attributes['excludeNavHidden'] ),
      'use_nav_labels' => ! isset( $attributes['useNavLabels'] ) || ! empty( $attributes['useNavLabels'] ),
      'show_titles' => ! isset( $attributes['showTitles'] ) || ! empty( $attributes['showTitles'] ),
      'previous_label' => isset( $attributes['previousLabel'] ) ? $attributes['previousLabel'] : '',
      'next_label' => isset( $attributes['nextLabel'] ) ? $attributes['nextLabel'] : '',
    ], get_block_wrapper_attributes( [ 'class' => 'pwss-page-navigation' ] ) );
  }
}
