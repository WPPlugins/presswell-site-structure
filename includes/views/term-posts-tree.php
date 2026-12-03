<?php
/**
 * "Order posts" screen shell: a term picker, then the term's posts as a flat tree that
 * pwss-tree.js renders into #pwss-tree.
 */
if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

// Included from render_view(), so these variables are local to that method.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
?>
<div class="wrap pwss-tree-wrap pwss-term-posts-wrap">
  <h1 class="wp-heading-inline">
    <?php
    if ( $term ) {
      /* translators: %s: term name. */
      echo esc_html( sprintf( __( 'Order posts in “%s”', 'presswell-site-structure' ), $term->name ) );
    } else {
      /* translators: %s: taxonomy name, e.g. "Categories". */
      echo esc_html( sprintf( __( 'Order posts in %s', 'presswell-site-structure' ), $taxonomy_object->labels->name ) );
    }
    ?>
  </h1>
  <a href="<?php echo esc_url( $terms_url ); ?>" class="page-title-action"><?php echo esc_html( $taxonomy_object->labels->back_to_items ? wp_strip_all_tags( $taxonomy_object->labels->back_to_items ) : $taxonomy_object->labels->name ); ?></a>
  <hr class="wp-header-end">

  <form method="get" action="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>" class="pwss-term-posts-picker">
    <?php if ( '' !== $menu_post_type ) : ?>
      <input type="hidden" name="post_type" value="<?php echo esc_attr( $menu_post_type ); ?>">
    <?php endif; ?>
    <input type="hidden" name="page" value="<?php echo esc_attr( $page_slug ); ?>">

    <label for="pwss-term-posts-term"><?php echo esc_html( $taxonomy_object->labels->singular_name ); ?></label>
    <select id="pwss-term-posts-term" name="term_id">
      <option value=""><?php echo esc_html__( '— Choose —', 'presswell-site-structure' ); ?></option>
      <?php foreach ( $terms as $choice ) : ?>
        <option value="<?php echo esc_attr( (string) $choice->term_id ); ?>" <?php selected( $term && (int) $term->term_id === (int) $choice->term_id ); ?>>
          <?php echo esc_html( sprintf( '%s (%s)', $choice->name, number_format_i18n( (int) $choice->count ) ) ); ?>
        </option>
      <?php endforeach; ?>
    </select>

    <?php if ( count( $types ) > 1 ) : ?>
      <label for="pwss-term-posts-type"><?php echo esc_html__( 'Post type', 'presswell-site-structure' ); ?></label>
      <select id="pwss-term-posts-type" name="object_type">
        <?php foreach ( $types as $type_name => $type ) : ?>
          <option value="<?php echo esc_attr( $type_name ); ?>" <?php selected( $post_type, $type_name ); ?>><?php echo esc_html( $type->labels->name ); ?></option>
        <?php endforeach; ?>
      </select>
    <?php endif; ?>

    <button type="submit" class="button"><?php echo esc_html__( 'Show', 'presswell-site-structure' ); ?></button>
  </form>

  <?php if ( empty( $types ) ) : ?>
    <div class="notice notice-warning inline"><p><?php echo esc_html__( 'You are not allowed to order the posts in this taxonomy.', 'presswell-site-structure' ); ?></p></div>
  <?php elseif ( ! $term ) : ?>
    <p class="pwss-muted"><?php echo esc_html__( 'Choose a term to arrange its posts. The order applies only within that term.', 'presswell-site-structure' ); ?></p>
  <?php else : ?>
    <p class="pwss-muted"><?php echo esc_html__( 'Drag to set the order of posts in this term. Posts you haven’t placed follow, newest first.', 'presswell-site-structure' ); ?></p>

    <div class="pwss-tree-toolbar">
      <label class="screen-reader-text" for="pwss-tree-search"><?php echo esc_html__( 'Search titles', 'presswell-site-structure' ); ?></label>
      <input type="search" id="pwss-tree-search" class="pwss-tree-search" placeholder="<?php echo esc_attr__( 'Search titles…', 'presswell-site-structure' ); ?>" autocomplete="off">

      <label class="screen-reader-text" for="pwss-tree-status"><?php echo esc_html__( 'Filter by status', 'presswell-site-structure' ); ?></label>
      <select id="pwss-tree-status" class="pwss-tree-status">
        <option value=""><?php echo esc_html__( 'All statuses', 'presswell-site-structure' ); ?></option>
      </select>

      <span class="pwss-tree-status-text" aria-hidden="true"></span>
    </div>

    <div class="pwss-tree-notice notice inline hidden" role="alert"><p></p></div>

    <div class="pwss-bulk-bar is-plain">
      <span class="pwss-bulk-count" aria-live="polite"></span>

      <span class="pwss-tree-expand-tools" hidden>
        <button type="button" class="page-title-action pwss-tree-expand-all"><?php echo esc_html__( 'Expand all', 'presswell-site-structure' ); ?></button>
        <button type="button" class="page-title-action pwss-tree-collapse-all"><?php echo esc_html__( 'Collapse all', 'presswell-site-structure' ); ?></button>
      </span>
    </div>

    <div id="pwss-tree" class="pwss-tree is-not-selectable" aria-busy="true">
      <p class="pwss-tree-loading"><span class="spinner is-active"></span><?php echo esc_html__( 'Loading…', 'presswell-site-structure' ); ?></p>
    </div>

    <dialog class="pwss-move-dialog" aria-labelledby="pwss-move-dialog-title">
      <form method="dialog" class="pwss-move-form">
        <h2 id="pwss-move-dialog-title" class="pwss-move-title"></h2>

        <p>
          <label for="pwss-move-search"><?php echo esc_html__( 'New parent', 'presswell-site-structure' ); ?></label>
          <input type="search" id="pwss-move-search" class="widefat pwss-move-search" autocomplete="off">
        </p>

        <ul class="pwss-move-results" role="listbox" aria-label="<?php echo esc_attr__( 'Parents', 'presswell-site-structure' ); ?>"></ul>

        <fieldset class="pwss-move-position">
          <legend><?php echo esc_html__( 'Position', 'presswell-site-structure' ); ?></legend>
          <label><input type="radio" name="pwss-move-position" value="first"> <?php echo esc_html__( 'First item', 'presswell-site-structure' ); ?></label>
          <label><input type="radio" name="pwss-move-position" value="last" checked> <?php echo esc_html__( 'Last item', 'presswell-site-structure' ); ?></label>
        </fieldset>

        <p class="pwss-move-error" role="alert"></p>

        <div class="pwss-move-buttons">
          <button type="submit" value="cancel" class="button"><?php echo esc_html__( 'Cancel', 'presswell-site-structure' ); ?></button>
          <button type="submit" value="move" class="button button-primary pwss-move-submit"><?php echo esc_html__( 'Move', 'presswell-site-structure' ); ?></button>
        </div>
      </form>
    </dialog>
  <?php endif; ?>
</div>
