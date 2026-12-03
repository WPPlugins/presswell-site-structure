<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Post_Actions_Service' ) ) {
  /**
   * Quick edit, inline creation, and trash for tree rows.
   *
   * Every method checks the capabilities for what it changes, field by field, the way
   * core's quick edit does. Callers still verify the request's nonce.
   */
  class PWSS_Post_Actions_Service {

    /**
     * Plugin instance.
     *
     * @var Presswell_Site_Structure
     */
    protected $plugin;

    /**
     * Tree query service.
     *
     * @var PWSS_Tree_Query_Service
     */
    protected $tree_query;

    /**
     * Order service.
     *
     * @var PWSS_Order_Service
     */
    protected $order;

    /**
     * Create the service.
     *
     * @param Presswell_Site_Structure $plugin     Plugin instance.
     * @param PWSS_Tree_Query_Service  $tree_query Tree query service.
     * @param PWSS_Order_Service       $order      Order service.
     */
    public function __construct( $plugin, $tree_query, $order ) {
      $this->plugin = $plugin;
      $this->tree_query = $tree_query;
      $this->order = $order;
    }

    /**
     * A title as plain text: entities such as `&quot;` and `&amp;` decoded.
     *
     * @param string $title Stored title.
     *
     * @return string
     */
    protected function decode_title( $title ) {
      return html_entity_decode( (string) $title, ENT_QUOTES, get_bloginfo( 'charset' ) );
    }

    /**
     * Load a post's quick edit fields and the choices the current user may pick from.
     *
     * @param int $post_id Post ID.
     *
     * @return array|WP_Error
     */
    public function get_edit_form( $post_id ) {
      $post = get_post( (int) $post_id );

      if ( ! $post instanceof WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
        return $this->error( 'pwss_forbidden', __( 'You are not allowed to edit this item.', 'presswell-site-structure' ), 403 );
      }

      $object = get_post_type_object( $post->post_type );
      $can_publish = current_user_can( $object->cap->publish_posts );
      $can_author = current_user_can( $object->cap->edit_others_posts );

      return [
        'id' => (int) $post->ID,
        'fields' => [
          // Plain text in the field; save_edit_form() encodes it again to match.
          'title' => $this->decode_title( $post->post_title ),
          'slug' => $post->post_name,
          'date' => mysql2date( 'Y-m-d\TH:i', $post->post_date, false ),
          'status' => $post->post_status,
          'author' => (int) $post->post_author,
          'template' => $this->get_template( $post ),
          'password' => $can_publish ? $post->post_password : '',
          'comments' => 'open' === $post->comment_status,
        ],
        'options' => [
          'statuses' => $this->pairs( $this->get_allowed_statuses( $post->post_type, $post->post_status ) ),
          'authors' => $can_author ? $this->pairs( $this->get_author_choices( $post->post_type, (int) $post->post_author ) ) : [],
          'templates' => $this->pairs( $this->get_template_choices( $post->post_type, $post ) ),
        ],
        'nav' => $this->plugin->can_edit_nav_fields( $post->ID ) ? $this->plugin->get_nav_fields( $post->ID ) : null,
        'taxonomies' => $this->get_taxonomy_fields( $post ),
        'custom' => $this->get_custom_field_values( $post ),
        'can' => [
          'publish' => $can_publish,
          'author' => $can_author,
          'comments' => post_type_supports( $post->post_type, 'comments' ),
        ],
      ];
    }

    /**
     * Save quick edit fields.
     *
     * Only fields present in `$fields` change. Unknown fields are ignored.
     *
     * @param int   $post_id Post ID.
     * @param array $fields  Raw field values.
     *
     * @return int|WP_Error Post ID.
     */
    public function save_edit_form( $post_id, array $fields ) {
      $post = get_post( (int) $post_id );

      if ( ! $post instanceof WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
        return $this->error( 'pwss_forbidden', __( 'You are not allowed to edit this item.', 'presswell-site-structure' ), 403 );
      }

      if ( ! function_exists( 'wp_check_post_lock' ) ) {
        require_once ABSPATH . 'wp-admin/includes/post.php';
      }

      $lock_user = wp_check_post_lock( $post->ID );
      if ( $lock_user ) {
        $user = get_userdata( $lock_user );

        /* translators: %s: user display name. */
        return $this->error( 'pwss_locked', sprintf( __( '%s is editing this item right now. Try again when they are done.', 'presswell-site-structure' ), $user ? $user->display_name : __( 'Someone', 'presswell-site-structure' ) ), 409 );
      }

      $object = get_post_type_object( $post->post_type );
      $can_publish = current_user_can( $object->cap->publish_posts );
      $update = [ 'ID' => (int) $post->ID ];

      // Check terms and custom fields before writing anything, so a bad value saves nothing.
      $terms = isset( $fields['terms'] ) && is_array( $fields['terms'] ) ? $this->prepare_terms( $post, $fields['terms'] ) : [];
      if ( is_wp_error( $terms ) ) {
        return $terms;
      }

      $custom = isset( $fields['custom'] ) && is_array( $fields['custom'] ) ? $this->prepare_custom_fields( $post, $fields['custom'] ) : [];
      if ( is_wp_error( $custom ) ) {
        return $custom;
      }

      if ( isset( $fields['title'] ) && is_scalar( $fields['title'] ) ) {
        $title = sanitize_text_field( (string) $fields['title'] );

        // The field shows the title decoded. An unchanged title keeps its stored form, and
        // a title stored with entities (`&quot;`) is encoded the same way again.
        if ( $title !== $this->decode_title( $post->post_title ) ) {
          $update['post_title'] = $post->post_title !== $this->decode_title( $post->post_title ) ? _wp_specialchars( $title, ENT_QUOTES, false, false ) : $title;
        }
      }

      if ( isset( $fields['slug'] ) && is_scalar( $fields['slug'] ) ) {
        $update['post_name'] = sanitize_title( (string) $fields['slug'] );
      }

      if ( isset( $fields['status'] ) && is_scalar( $fields['status'] ) ) {
        $status = sanitize_key( (string) $fields['status'] );

        if ( ! array_key_exists( $status, $this->get_allowed_statuses( $post->post_type, $post->post_status ) ) ) {
          return $this->error( 'pwss_invalid_status', __( 'That status is not available.', 'presswell-site-structure' ), 422 );
        }

        $update['post_status'] = $status;
      }

      if ( isset( $fields['date'] ) && is_scalar( $fields['date'] ) && '' !== (string) $fields['date'] ) {
        $date = $this->parse_local_date( (string) $fields['date'] );

        if ( null === $date ) {
          return $this->error( 'pwss_invalid_date', __( 'That date is not valid.', 'presswell-site-structure' ), 422 );
        }

        if ( $date !== $post->post_date ) {
          $update['post_date'] = $date;
          $update['post_date_gmt'] = get_gmt_from_date( $date );
          $update['edit_date'] = true;
        }
      }

      if ( isset( $fields['author'] ) && is_scalar( $fields['author'] ) && (int) $fields['author'] !== (int) $post->post_author ) {
        $author = absint( $fields['author'] );

        if ( ! current_user_can( $object->cap->edit_others_posts ) || ! array_key_exists( $author, $this->get_author_choices( $post->post_type, (int) $post->post_author ) ) ) {
          return $this->error( 'pwss_invalid_author', __( 'You cannot assign that author.', 'presswell-site-structure' ), 422 );
        }

        $update['post_author'] = $author;
      }

      if ( isset( $fields['template'] ) && is_scalar( $fields['template'] ) ) {
        $template = (string) $fields['template'];

        if ( ! array_key_exists( $template, $this->get_template_choices( $post->post_type, $post ) ) ) {
          return $this->error( 'pwss_invalid_template', __( 'That template is not available.', 'presswell-site-structure' ), 422 );
        }

        $update['page_template'] = $template;
      }

      if ( isset( $fields['password'] ) && is_scalar( $fields['password'] ) && $can_publish ) {
        $update['post_password'] = substr( sanitize_text_field( (string) $fields['password'] ), 0, 255 );
      }

      if ( isset( $fields['comments'] ) && post_type_supports( $post->post_type, 'comments' ) ) {
        $update['comment_status'] = ! empty( $fields['comments'] ) ? 'open' : 'closed';
      }

      // Private posts can't also be password protected, matching core.
      $final_status = isset( $update['post_status'] ) ? $update['post_status'] : $post->post_status;
      if ( 'private' === $final_status ) {
        $update['post_password'] = '';
      }

      if ( isset( $fields['nav'] ) && is_array( $fields['nav'] ) ) {
        $nav = $this->plugin->save_nav_fields( $post->ID, $fields['nav'] );

        if ( is_wp_error( $nav ) ) {
          return $nav;
        }
      }

      if ( count( $update ) > 1 ) {
        $result = wp_update_post( wp_slash( $update ), true );

        if ( is_wp_error( $result ) ) {
          return $this->error( 'pwss_save_failed', $result->get_error_message(), 500 );
        }
      }

      foreach ( $terms as $taxonomy => $value ) {
        $result = wp_set_post_terms( $post->ID, $value, $taxonomy );

        if ( is_wp_error( $result ) ) {
          return $this->error( 'pwss_save_failed', $result->get_error_message(), 500 );
        }
      }

      $this->save_custom_fields( $post, $custom );

      return (int) $post->ID;
    }

    /**
     * Taxonomies the current user can set on a post from quick edit, with their terms.
     *
     * Follows core's quick edit: taxonomies with a UI and `show_in_quick_edit`, where the
     * user can assign terms. Hierarchical taxonomies list their terms as a checklist; flat
     * ones are a comma-separated list of names.
     *
     * @param WP_Post $post Post.
     *
     * @return array[] `{ name, label, hierarchical, terms, value, truncated, empty }` rows.
     */
    public function get_taxonomy_fields( WP_Post $post ) {
      $rows = [];

      foreach ( $this->get_quick_edit_taxonomies( $post->post_type ) as $taxonomy => $object ) {
        $assigned = wp_get_object_terms( $post->ID, $taxonomy, [ 'orderby' => 'name' ] );
        $assigned = is_wp_error( $assigned ) ? [] : $assigned;

        if ( $object->hierarchical ) {
          $terms = get_terms( [ 'taxonomy' => $taxonomy, 'hide_empty' => false, 'orderby' => 'name', 'number' => PWSS::QUICK_EDIT_TERMS_LIMIT + 1 ] );
          $terms = is_wp_error( $terms ) ? [] : $terms;
          $truncated = count( $terms ) > PWSS::QUICK_EDIT_TERMS_LIMIT;

          $rows[] = [
            'name' => $taxonomy,
            'label' => $object->labels->name,
            'hierarchical' => true,
            'terms' => $this->order_terms_as_tree( array_slice( $terms, 0, PWSS::QUICK_EDIT_TERMS_LIMIT ) ),
            'value' => array_map( 'intval', wp_list_pluck( $assigned, 'term_id' ) ),
            'truncated' => $truncated,
            'empty' => $object->labels->no_terms,
          ];
        } else {
          $rows[] = [
            'name' => $taxonomy,
            'label' => $object->labels->name,
            'hierarchical' => false,
            'terms' => [],
            'value' => implode( $this->get_term_separator() . ' ', wp_list_pluck( $assigned, 'name' ) ),
            'truncated' => false,
            'empty' => '',
          ];
        }
      }

      return $rows;
    }

    /**
     * Taxonomies shown in quick edit for a post type.
     *
     * @param string $post_type Post type name.
     *
     * @return WP_Taxonomy[] Keyed by name.
     */
    protected function get_quick_edit_taxonomies( $post_type ) {
      $taxonomies = [];

      foreach ( get_object_taxonomies( $post_type, 'objects' ) as $taxonomy => $object ) {
        if ( 'post_format' === $taxonomy || ! $object->show_ui || ! $object->show_in_quick_edit || ! current_user_can( $object->cap->assign_terms ) ) {
          continue;
        }

        $taxonomies[ $taxonomy ] = $object;
      }

      return $taxonomies;
    }

    /**
     * Order terms parent-first for a checklist.
     *
     * @param WP_Term[] $terms Terms, sorted by name.
     *
     * @return array[] `[ id, name, depth ]` rows.
     */
    protected function order_terms_as_tree( array $terms ) {
      $children = [];
      $ids = [];

      foreach ( $terms as $term ) {
        $ids[ (int) $term->term_id ] = true;
      }

      foreach ( $terms as $term ) {
        // A parent outside the loaded set shows its children at the top level.
        $parent = isset( $ids[ (int) $term->parent ] ) ? (int) $term->parent : 0;
        $children[ $parent ][] = $term;
      }

      $rows = [];
      $walk = static function( $parent, $depth ) use ( &$walk, &$rows, $children ) {
        if ( empty( $children[ $parent ] ) || $depth > 20 ) {
          return;
        }

        foreach ( $children[ $parent ] as $term ) {
          $rows[] = [ (int) $term->term_id, $term->name, $depth ];
          $walk( (int) $term->term_id, $depth + 1 );
        }
      };
      $walk( 0, 0 );

      return $rows;
    }

    /**
     * The separator core uses between tag names, from core's loaded translation, so the
     * fields split names the way core's tag box does in every language.
     *
     * @return string
     */
    protected function get_term_separator() {
      $separator = get_translations_for_domain( 'default' )->translate( ',', 'tag delimiter' );

      return is_string( $separator ) && '' !== $separator ? $separator : ',';
    }

    /**
     * Check submitted terms against the taxonomies the user may set.
     *
     * @param WP_Post $post  Post.
     * @param array   $terms Taxonomy => term IDs (hierarchical) or a name list (flat).
     *
     * @return array|WP_Error Taxonomy => value for wp_set_post_terms().
     */
    protected function prepare_terms( WP_Post $post, array $terms ) {
      $allowed = $this->get_quick_edit_taxonomies( $post->post_type );
      $prepared = [];

      foreach ( $terms as $taxonomy => $value ) {
        $taxonomy = sanitize_key( (string) $taxonomy );

        if ( ! isset( $allowed[ $taxonomy ] ) ) {
          return $this->error( 'pwss_invalid_taxonomy', __( 'You cannot set terms for that taxonomy.', 'presswell-site-structure' ), 422 );
        }

        if ( $allowed[ $taxonomy ]->hierarchical ) {
          $ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $value ) ) ) );

          if ( ! empty( $ids ) ) {
            $found = get_terms( [ 'taxonomy' => $taxonomy, 'include' => $ids, 'hide_empty' => false, 'fields' => 'ids' ] );
            $ids = is_wp_error( $found ) ? [] : array_map( 'intval', $found );
          }

          $prepared[ $taxonomy ] = $ids;
        } else {
          $names = is_array( $value ) ? $value : explode( $this->get_term_separator(), (string) $value );
          $names = array_map( static function( $name ) {
            return trim( sanitize_text_field( (string) $name ) );
          }, $names );

          $prepared[ $taxonomy ] = array_values( array_unique( array_filter( $names, 'strlen' ) ) );
        }
      }

      return $prepared;
    }

    /**
     * Custom fields registered for quick edit on a post, after checks.
     *
     * Plugins register fields with the `pwss_quick_edit_fields` filter:
     *
     *     add_filter( 'pwss_quick_edit_fields', function( $fields, $post_type, $post ) {
     *       $fields['subtitle'] = [ 'label' => 'Subtitle', 'type' => 'text' ];
     *       return $fields;
     *     }, 10, 3 );
     *
     * Each key is a post meta key. Options: `label`, `type` (text, textarea, url, number,
     * date, select, checkbox), `options` (select: value => label), `description`,
     * `capability` (checked against the post, default `edit_post`), and callbacks
     * `sanitize_callback( $value, $post_id )`, `value_callback( $post_id )`, and
     * `save_callback( $post_id, $value )` for fields not stored as plain meta (such as ACF).
     *
     * @param WP_Post $post Post.
     *
     * @return array<string, array> Normalized definitions keyed by meta key.
     */
    public function get_custom_fields( WP_Post $post ) {
      /**
       * Filter the custom fields shown in a post's quick edit.
       *
       * @param array   $fields    Definitions keyed by meta key.
       * @param string  $post_type Post type name.
       * @param WP_Post $post      Post being edited.
       */
      $fields = apply_filters( PWSS::FILTER_QUICK_EDIT_FIELDS, [], $post->post_type, $post );
      $clean = [];

      foreach ( is_array( $fields ) ? $fields : [] as $key => $field ) {
        if ( ! is_string( $key ) || ! preg_match( '/^[A-Za-z0-9_\-]{1,191}$/', $key ) || ! is_array( $field ) ) {
          continue;
        }

        $type = isset( $field['type'] ) && in_array( $field['type'], PWSS::QUICK_EDIT_FIELD_TYPES, true ) ? $field['type'] : 'text';
        $capability = isset( $field['capability'] ) && is_string( $field['capability'] ) ? $field['capability'] : 'edit_post';

        if ( ! current_user_can( $capability, $post->ID ) ) {
          continue;
        }

        $options = [];
        if ( 'select' === $type && isset( $field['options'] ) && is_array( $field['options'] ) ) {
          foreach ( $field['options'] as $value => $label ) {
            $options[ (string) $value ] = wp_strip_all_tags( (string) $label );
          }
        }

        $clean[ $key ] = [
          'label' => isset( $field['label'] ) ? wp_strip_all_tags( (string) $field['label'] ) : $key,
          'type' => $type,
          'options' => $options,
          'description' => isset( $field['description'] ) ? wp_strip_all_tags( (string) $field['description'] ) : '',
          'sanitize_callback' => isset( $field['sanitize_callback'] ) && is_callable( $field['sanitize_callback'] ) ? $field['sanitize_callback'] : null,
          'value_callback' => isset( $field['value_callback'] ) && is_callable( $field['value_callback'] ) ? $field['value_callback'] : null,
          'save_callback' => isset( $field['save_callback'] ) && is_callable( $field['save_callback'] ) ? $field['save_callback'] : null,
        ];
      }

      return $clean;
    }

    /**
     * Custom fields with their current values, for the quick edit form.
     *
     * @param WP_Post $post Post.
     *
     * @return array[] `{ key, label, type, options, description, value }` rows.
     */
    protected function get_custom_field_values( WP_Post $post ) {
      $rows = [];

      foreach ( $this->get_custom_fields( $post ) as $key => $field ) {
        $value = $field['value_callback'] ? call_user_func( $field['value_callback'], $post->ID ) : get_post_meta( $post->ID, $key, true );

        if ( 'checkbox' === $field['type'] ) {
          $value = ! empty( $value );
        } else {
          $value = is_scalar( $value ) ? (string) $value : '';
        }

        $rows[] = [
          'key' => $key,
          'label' => $field['label'],
          'type' => $field['type'],
          'options' => $this->pairs( $field['options'] ),
          'description' => $field['description'],
          'value' => $value,
        ];
      }

      return $rows;
    }

    /**
     * Check and clean submitted custom field values. Unregistered keys are refused.
     *
     * @param WP_Post $post   Post.
     * @param array   $values Meta key => raw value.
     *
     * @return array|WP_Error Meta key => clean value ('' deletes).
     */
    protected function prepare_custom_fields( WP_Post $post, array $values ) {
      $fields = $this->get_custom_fields( $post );
      $prepared = [];

      foreach ( $values as $key => $value ) {
        if ( ! is_string( $key ) || ! isset( $fields[ $key ] ) || ! ( is_scalar( $value ) || null === $value ) ) {
          return $this->error( 'pwss_invalid_field', __( 'One of the fields cannot be saved here.', 'presswell-site-structure' ), 422 );
        }

        $field = $fields[ $key ];
        $value = (string) $value;

        switch ( $field['type'] ) {
          case 'checkbox':
            $value = in_array( $value, [ '1', 'true' ], true ) ? '1' : '';
            break;
          case 'textarea':
            $value = sanitize_textarea_field( $value );
            break;
          case 'url':
            $value = '' === trim( $value ) ? '' : esc_url_raw( trim( $value ) );
            break;
          case 'number':
            $value = trim( $value );
            if ( '' !== $value && ! is_numeric( $value ) ) {
              /* translators: %s: field label. */
              return $this->error( 'pwss_invalid_field', sprintf( __( '%s must be a number.', 'presswell-site-structure' ), $field['label'] ), 422 );
            }
            break;
          case 'date':
            $value = trim( $value );
            $date = '' === $value ? null : DateTime::createFromFormat( '!Y-m-d', $value );
            if ( '' !== $value && ( ! $date || $date->format( 'Y-m-d' ) !== $value ) ) {
              /* translators: %s: field label. */
              return $this->error( 'pwss_invalid_field', sprintf( __( '%s is not a valid date.', 'presswell-site-structure' ), $field['label'] ), 422 );
            }
            break;
          case 'select':
            if ( '' !== $value && ! array_key_exists( $value, $field['options'] ) ) {
              /* translators: %s: field label. */
              return $this->error( 'pwss_invalid_field', sprintf( __( 'Choose a listed option for %s.', 'presswell-site-structure' ), $field['label'] ), 422 );
            }
            break;
          default:
            $value = sanitize_text_field( $value );
        }

        if ( $field['sanitize_callback'] ) {
          $value = call_user_func( $field['sanitize_callback'], $value, $post->ID );
        }

        $prepared[ $key ] = $value;
      }

      return $prepared;
    }

    /**
     * Write prepared custom field values. An empty value deletes plain meta.
     *
     * @param WP_Post $post     Post.
     * @param array   $prepared Meta key => clean value.
     */
    protected function save_custom_fields( WP_Post $post, array $prepared ) {
      if ( empty( $prepared ) ) {
        return;
      }

      $fields = $this->get_custom_fields( $post );

      foreach ( $prepared as $key => $value ) {
        if ( ! empty( $fields[ $key ]['save_callback'] ) ) {
          call_user_func( $fields[ $key ]['save_callback'], $post->ID, $value );
        } elseif ( '' === $value || null === $value ) {
          delete_post_meta( $post->ID, $key );
        } else {
          update_post_meta( $post->ID, $key, wp_slash( $value ) );
        }
      }
    }

    /**
     * Create one or more posts in the tree.
     *
     * @param string $post_type Post type name.
     * @param array  $args      `titles` (string[]), `mode` (child, before, after, top),
     *                          `ref` (reference post ID), `status`, `template`.
     *
     * @return array|WP_Error `ids` of the new posts and `children` (parent => IDs).
     */
    public function create_posts( $post_type, array $args ) {
      $object = get_post_type_object( $post_type );

      if ( ! $object || ! current_user_can( $object->cap->create_posts ) ) {
        return $this->error( 'pwss_forbidden', __( 'You are not allowed to add items here.', 'presswell-site-structure' ), 403 );
      }

      $titles = isset( $args['titles'] ) && is_array( $args['titles'] ) ? $args['titles'] : [];
      $titles = array_values( array_filter( array_map( static function( $title ) {
        return is_scalar( $title ) ? trim( sanitize_text_field( (string) $title ) ) : '';
      }, $titles ), 'strlen' ) );
      $titles = array_slice( $titles, 0, 50 );

      if ( empty( $titles ) ) {
        return $this->error( 'pwss_no_titles', __( 'Enter at least one title.', 'presswell-site-structure' ), 422 );
      }

      $mode = isset( $args['mode'] ) && in_array( $args['mode'], [ 'child', 'before', 'after', 'top' ], true ) ? $args['mode'] : 'top';
      $ref = isset( $args['ref'] ) && is_scalar( $args['ref'] ) ? absint( $args['ref'] ) : 0;
      $nodes = $this->tree_query->load_nodes( $post_type, false );

      if ( 'top' !== $mode && ! isset( $nodes[ $ref ] ) ) {
        return $this->error( 'pwss_invalid_parent', __( 'That item no longer exists.', 'presswell-site-structure' ), 422 );
      }

      $settings = $this->plugin->get_tree_settings( $post_type );
      $parent = 0;

      if ( 'child' === $mode ) {
        $parent = $ref;
      } elseif ( 'before' === $mode || 'after' === $mode ) {
        $parent = $nodes[ $ref ]['parent'];
      }

      if ( $parent > 0 && ( $nodes[ $parent ]['flags'] & PWSS::TREE_FLAG_LINK ) ) {
        return $this->error( 'pwss_invalid_parent', __( 'Pages cannot be placed under a link.', 'presswell-site-structure' ), 422 );
      }

      if ( $parent > 0 && empty( $settings['nesting'] ) ) {
        return $this->error( 'pwss_invalid_parent', __( 'Nesting is turned off for this post type.', 'presswell-site-structure' ), 422 );
      }

      if ( $parent > 0 && ! empty( $settings['max_depth'] ) ) {
        $depth = 1;
        for ( $current = $parent; $current > 0; $current = $nodes[ $current ]['parent'] ) {
          $depth++;
        }

        if ( $depth > (int) $settings['max_depth'] ) {
          /* translators: %d: maximum number of levels. */
          return $this->error( 'pwss_invalid_parent', sprintf( __( 'This post type allows at most %d levels.', 'presswell-site-structure' ), (int) $settings['max_depth'] ), 422 );
        }
      }

      // Placing new posts between existing ones renumbers siblings, which is reordering.
      $positioned = in_array( $mode, [ 'before', 'after' ], true );
      if ( $positioned && ! current_user_can( $this->plugin->get_reorder_capability( $post_type ) ) ) {
        return $this->error( 'pwss_forbidden', __( 'You are not allowed to reorder these items.', 'presswell-site-structure' ), 403 );
      }

      $statuses = $this->get_allowed_statuses( $post_type, 'draft' );
      $status = isset( $args['status'] ) && is_scalar( $args['status'] ) ? sanitize_key( (string) $args['status'] ) : 'draft';
      if ( ! array_key_exists( $status, $statuses ) || 'future' === $status ) {
        $status = 'draft';
      }

      $template = isset( $args['template'] ) && is_scalar( $args['template'] ) ? (string) $args['template'] : 'default';
      if ( ! array_key_exists( $template, $this->get_template_choices( $post_type, null ) ) ) {
        $template = 'default';
      }

      $children = $this->tree_query->get_children_map( $nodes );
      $siblings = isset( $children[ $parent ] ) ? $children[ $parent ] : [];
      $ids = [];

      foreach ( $titles as $index => $title ) {
        $postarr = [
          'post_type' => $post_type,
          'post_title' => $title,
          'post_status' => $status,
          'post_parent' => $parent,
          'menu_order' => count( $siblings ) + $index,
        ];

        if ( 'default' !== $template ) {
          $postarr['page_template'] = $template;
        }

        $id = wp_insert_post( wp_slash( $postarr ), true );

        if ( is_wp_error( $id ) ) {
          return $this->error( 'pwss_save_failed', $id->get_error_message(), 500 );
        }

        $ids[] = (int) $id;
      }

      if ( 'child' === $mode || 'top' === $mode ) {
        $order = array_merge( $siblings, $ids );
      } else {
        $position = array_search( $ref, $siblings, true );
        $position = 'after' === $mode ? $position + 1 : $position;
        $order = $siblings;
        array_splice( $order, (int) $position, 0, $ids );
      }

      $this->renumber( $order, $nodes );

      return [
        'ids' => $ids,
        'children' => [ (string) $parent => array_values( array_map( 'intval', $order ) ) ],
      ];
    }

    /**
     * Move posts to the trash, optionally with every descendant.
     *
     * @param string $post_type     Post type name.
     * @param int    $post_id       Post ID.
     * @param bool   $with_children Whether to trash descendants too.
     *
     * @return int[]|WP_Error Trashed IDs.
     */
    public function trash( $post_type, $post_id, $with_children ) {
      $nodes = $this->tree_query->load_nodes( $post_type, false );
      $post_id = (int) $post_id;

      if ( ! isset( $nodes[ $post_id ] ) || ( $nodes[ $post_id ]['flags'] & PWSS::TREE_FLAG_LINK ) ) {
        return $this->error( 'pwss_invalid_item', __( 'That item no longer exists.', 'presswell-site-structure' ), 422 );
      }

      $ids = [ $post_id ];

      if ( $with_children ) {
        $children = $this->tree_query->get_children_map( $nodes );
        $queue = [ $post_id ];

        while ( ! empty( $queue ) ) {
          $current = array_shift( $queue );

          foreach ( isset( $children[ $current ] ) ? $children[ $current ] : [] as $child ) {
            // Links under the branch stay; the sync hides them with their trashed parent.
            if ( $nodes[ $child ]['flags'] & PWSS::TREE_FLAG_LINK ) {
              continue;
            }

            $ids[] = $child;
            $queue[] = $child;
          }
        }
      }

      // Check everything first, so a refusal halfway doesn't leave part of a branch trashed.
      foreach ( $ids as $id ) {
        if ( ! current_user_can( 'delete_post', $id ) ) {
          return $this->error( 'pwss_forbidden', __( 'You are not allowed to trash one or more of these items.', 'presswell-site-structure' ), 403 );
        }
      }

      $trashed = [];
      foreach ( $ids as $id ) {
        if ( wp_trash_post( $id ) ) {
          $trashed[] = $id;
        }
      }

      return $trashed;
    }

    /**
     * Apply the same changes to several posts. Each post is checked and saved on its own,
     * so one refusal (no permission, someone editing it) doesn't stop the rest.
     *
     * @param string $post_type Post type name.
     * @param int[]  $ids       Post IDs.
     * @param array  $fields    `status`, `author`, `template`, `comments`, `nav_hidden`;
     *                          a missing field (or empty string) means "no change".
     *
     * @return array{updated: int[], failed: array<int, string>}
     */
    public function bulk_edit( $post_type, array $ids, array $fields ) {
      $changes = [];

      foreach ( [ 'status', 'author', 'template' ] as $key ) {
        if ( isset( $fields[ $key ] ) && is_scalar( $fields[ $key ] ) && '' !== (string) $fields[ $key ] ) {
          $changes[ $key ] = (string) $fields[ $key ];
        }
      }

      if ( isset( $fields['comments'] ) && in_array( (string) $fields['comments'], [ 'open', 'closed' ], true ) ) {
        $changes['comments'] = 'open' === $fields['comments'];
      }

      if ( isset( $fields['nav_hidden'] ) && in_array( (string) $fields['nav_hidden'], [ 'hide', 'show' ], true ) ) {
        $changes['nav'] = [ 'hidden' => 'hide' === $fields['nav_hidden'] ];
      }

      $result = [ 'updated' => [], 'failed' => [] ];

      foreach ( array_slice( array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) ), 0, 500 ) as $id ) {
        if ( get_post_type( $id ) !== $post_type ) {
          $result['failed'][ $id ] = __( 'That item no longer exists.', 'presswell-site-structure' );
          continue;
        }

        $item_changes = $changes;

        // A template change only applies where that template exists.
        if ( isset( $item_changes['template'] ) && ! array_key_exists( $item_changes['template'], $this->get_template_choices( $post_type, get_post( $id ) ) ) ) {
          unset( $item_changes['template'] );
        }

        if ( empty( $item_changes ) ) {
          continue;
        }

        $saved = $this->save_edit_form( $id, $item_changes );

        if ( is_wp_error( $saved ) ) {
          $result['failed'][ $id ] = $saved->get_error_message();
        } else {
          $result['updated'][] = $id;
        }
      }

      return $result;
    }

    /**
     * Trash several posts, optionally with their descendants. Every post is checked before
     * any is trashed.
     *
     * @param string $post_type     Post type name.
     * @param int[]  $ids           Post IDs.
     * @param bool   $with_children Whether to trash descendants too.
     *
     * @return int[]|WP_Error Trashed IDs.
     */
    public function bulk_trash( $post_type, array $ids, $with_children ) {
      $nodes = $this->tree_query->load_nodes( $post_type, false );
      $children = $this->tree_query->get_children_map( $nodes );
      $targets = [];
      $queue = [];

      foreach ( array_unique( array_filter( array_map( 'absint', $ids ) ) ) as $id ) {
        if ( isset( $nodes[ $id ] ) && ! ( $nodes[ $id ]['flags'] & PWSS::TREE_FLAG_LINK ) ) {
          $targets[ $id ] = true;
          $queue[] = $id;
        }
      }

      while ( $with_children && ! empty( $queue ) ) {
        $current = array_shift( $queue );

        foreach ( isset( $children[ $current ] ) ? $children[ $current ] : [] as $child ) {
          if ( ! isset( $targets[ $child ] ) && ! ( $nodes[ $child ]['flags'] & PWSS::TREE_FLAG_LINK ) ) {
            $targets[ $child ] = true;
            $queue[] = $child;
          }
        }
      }

      if ( empty( $targets ) ) {
        return $this->error( 'pwss_invalid_item', __( 'Those items no longer exist.', 'presswell-site-structure' ), 422 );
      }

      foreach ( array_keys( $targets ) as $id ) {
        if ( ! current_user_can( 'delete_post', $id ) ) {
          return $this->error( 'pwss_forbidden', __( 'You are not allowed to trash one or more of these items.', 'presswell-site-structure' ), 403 );
        }
      }

      $trashed = [];
      foreach ( array_keys( $targets ) as $id ) {
        if ( wp_trash_post( $id ) ) {
          $trashed[] = $id;
        }
      }

      return $trashed;
    }

    /**
     * Restore trashed posts to the status they had before.
     *
     * @param int[] $ids Post IDs.
     *
     * @return int[]|WP_Error Restored IDs.
     */
    public function restore( array $ids ) {
      $ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );

      foreach ( $ids as $id ) {
        if ( 'trash' !== get_post_status( $id ) || ! current_user_can( 'delete_post', $id ) ) {
          return $this->error( 'pwss_forbidden', __( 'You are not allowed to restore one or more of these items.', 'presswell-site-structure' ), 403 );
        }
      }

      // Undo means putting things back as they were, not as drafts (core's default since 5.6).
      add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );

      $restored = [];
      foreach ( $ids as $id ) {
        if ( wp_untrash_post( $id ) ) {
          $restored[] = $id;
        }
      }

      remove_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10 );

      return $restored;
    }

    /**
     * Statuses the current user can set, keyed by status with labels.
     *
     * @param string $post_type      Post type name.
     * @param string $current_status Status the post has now; always offered.
     *
     * @return array<string, string>
     */
    public function get_allowed_statuses( $post_type, $current_status ) {
      $object = get_post_type_object( $post_type );
      $statuses = [];
      $names = [ 'draft', 'pending' ];

      if ( $object && current_user_can( $object->cap->publish_posts ) ) {
        $names = [ 'publish', 'private', 'pending', 'draft' ];
      }

      if ( '' !== $current_status && ! in_array( $current_status, $names, true ) && 'trash' !== $current_status && 'auto-draft' !== $current_status ) {
        $names[] = $current_status;
      }

      foreach ( $names as $name ) {
        $status = get_post_status_object( $name );
        $statuses[ $name ] = $status ? $status->label : $name;
      }

      return $statuses;
    }

    /**
     * Users who can be assigned as author, keyed by ID.
     *
     * @param string $post_type Post type name.
     * @param int    $current   Current author; always offered.
     *
     * @return array<int, string>
     */
    public function get_author_choices( $post_type, $current ) {
      $object = get_post_type_object( $post_type );
      $users = get_users( [
        'capability' => [ $object ? $object->cap->edit_posts : 'edit_posts' ],
        'fields' => [ 'ID', 'display_name' ],
        'orderby' => 'display_name',
        'number' => 500,
      ] );

      $choices = [];
      foreach ( $users as $user ) {
        $choices[ (int) $user->ID ] = $user->display_name;
      }

      if ( $current > 0 && ! isset( $choices[ $current ] ) ) {
        $user = get_userdata( $current );
        $choices[ $current ] = $user ? $user->display_name : (string) $current;
      }

      return $choices;
    }

    /**
     * Templates available to a post type, keyed by file, with "default" first.
     *
     * @param string       $post_type Post type name.
     * @param WP_Post|null $post      Post, for themes that filter templates per post.
     *
     * @return array<string, string>
     */
    public function get_template_choices( $post_type, $post ) {
      if ( ! function_exists( 'get_page_templates' ) ) {
        require_once ABSPATH . 'wp-admin/includes/theme.php';
      }

      $choices = [ 'default' => __( 'Default template', 'presswell-site-structure' ) ];

      foreach ( get_page_templates( $post, $post_type ) as $name => $file ) {
        $choices[ (string) $file ] = (string) $name;
      }

      return $choices;
    }

    /**
     * Current template file of a post, or "default".
     *
     * @param WP_Post $post Post.
     *
     * @return string
     */
    protected function get_template( WP_Post $post ) {
      $template = get_page_template_slug( $post );

      return '' === $template ? 'default' : $template;
    }

    /**
     * Turn a datetime-local value into a MySQL date in site time.
     *
     * @param string $value `Y-m-d\TH:i` or `Y-m-d\TH:i:s`.
     *
     * @return string|null
     */
    protected function parse_local_date( $value ) {
      foreach ( [ 'Y-m-d\TH:i', 'Y-m-d\TH:i:s' ] as $format ) {
        $date = DateTime::createFromFormat( '!' . $format, $value );

        if ( $date && $date->format( $format ) === $value ) {
          return $date->format( 'Y-m-d H:i:s' );
        }
      }

      return null;
    }

    /**
     * Write contiguous menu_order for a sibling list.
     *
     * @param int[] $order Sibling IDs in their new order.
     * @param array $nodes Nodes loaded before the change, keyed by ID.
     */
    protected function renumber( array $order, array $nodes ) {
      $updates = [];
      $link_updates = [];

      foreach ( array_values( $order ) as $index => $id ) {
        if ( isset( $nodes[ $id ] ) && $nodes[ $id ]['order'] === $index ) {
          continue;
        }

        if ( isset( $nodes[ $id ] ) && ( $nodes[ $id ]['flags'] & PWSS::TREE_FLAG_LINK ) ) {
          $link_updates[ (int) $id ] = $index;
        } else {
          $updates[ (int) $id ] = $index;
        }
      }

      $this->order->write_orders( $updates );
      $this->order->write_link_orders( $link_updates );
    }

    /**
     * Turn a keyed list into `[ value, label ]` pairs, which keep their order in JSON.
     *
     * @param array $choices Value => label.
     *
     * @return array[]
     */
    protected function pairs( array $choices ) {
      $pairs = [];

      foreach ( $choices as $value => $label ) {
        $pairs[] = [ $value, $label ];
      }

      return $pairs;
    }

    /**
     * Build an error with an HTTP status.
     *
     * @param string $code    Error code.
     * @param string $message Message.
     * @param int    $status  HTTP status.
     *
     * @return WP_Error
     */
    protected function error( $code, $message, $status ) {
      return new WP_Error( $code, $message, [ 'status' => (int) $status ] );
    }
  }
}
