<?php
/**
 * Term reorder screen shell. pwss-tree.js renders the rows into #pwss-tree.
 */
if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

// Included from render_view(), so these variables are local to that method.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
?>
<div class="wrap pwss-tree-wrap pwss-term-tree-wrap">
  <h1 class="wp-heading-inline">
    <?php
    /* translators: %s: taxonomy name, e.g. "Categories". */
    echo esc_html( sprintf( __( 'Reorder %s', 'presswell-site-structure' ), $taxonomy_object->labels->name ) );
    ?>
  </h1>
  <a href="<?php echo esc_url( $list_url ); ?>" class="page-title-action pwss-list-view-link"><?php echo esc_html__( 'List view', 'presswell-site-structure' ); ?></a>
  <hr class="wp-header-end">

  <div class="pwss-tree-toolbar">
    <label class="screen-reader-text" for="pwss-tree-search"><?php echo esc_html__( 'Search names', 'presswell-site-structure' ); ?></label>
    <input type="search" id="pwss-tree-search" class="pwss-tree-search" placeholder="<?php echo esc_attr__( 'Search names…', 'presswell-site-structure' ); ?>" autocomplete="off">

    <select id="pwss-tree-status" class="pwss-tree-status" hidden>
      <option value=""></option>
    </select>

    <span class="pwss-tree-status-text" aria-hidden="true"></span>
  </div>

  <div class="pwss-tree-notice notice inline hidden" role="alert"><p></p></div>

  <div class="pwss-bulk-bar is-plain">
    <span class="pwss-bulk-count" aria-live="polite"></span>

    <span class="pwss-tree-expand-tools">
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

  <?php $this->render_view( 'partials/term-dialogs.php' ); ?>
</div>
