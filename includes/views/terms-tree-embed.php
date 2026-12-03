<?php
/**
 * The tree in place of core's term table, beside the Add form (edit-tags.php).
 */
if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

// Included from render_view(), so these variables are local to that method.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
?>
<div class="pwss-tree-wrap pwss-term-tree-embed">
  <div class="pwss-tree-toolbar">
    <label class="screen-reader-text" for="pwss-tree-search"><?php echo esc_html__( 'Search names', 'presswell-site-structure' ); ?></label>
    <input type="search" id="pwss-tree-search" class="pwss-tree-search" placeholder="<?php echo esc_attr__( 'Search names…', 'presswell-site-structure' ); ?>" autocomplete="off">

    <select id="pwss-tree-status" class="pwss-tree-status" hidden>
      <option value=""></option>
    </select>

    <span class="pwss-tree-status-text" aria-hidden="true"></span>
  </div>

  <div class="pwss-tree-notice notice inline hidden" role="alert"><p></p></div>

  <div class="pwss-bulk-bar">
    <span class="pwss-bulk-select">
      <input type="checkbox" class="pwss-bulk-select-all" aria-label="<?php echo esc_attr__( 'Select all visible items', 'presswell-site-structure' ); ?>">
    </span>
    <span class="pwss-bulk-count" aria-live="polite"></span>
    <?php if ( $can_delete ) : ?>
      <button type="button" class="page-title-action pwss-bulk-action pwss-bulk-delete" hidden><?php echo esc_html__( 'Delete', 'presswell-site-structure' ); ?></button>
    <?php endif; ?>
    <button type="button" class="button-link pwss-bulk-clear" hidden><?php echo esc_html__( 'Clear selection', 'presswell-site-structure' ); ?></button>

    <span class="pwss-tree-expand-tools">
      <button type="button" class="page-title-action pwss-tree-expand-all"><?php echo esc_html__( 'Expand all', 'presswell-site-structure' ); ?></button>
      <button type="button" class="page-title-action pwss-tree-collapse-all"><?php echo esc_html__( 'Collapse all', 'presswell-site-structure' ); ?></button>
    </span>
  </div>

  <div id="pwss-tree" class="pwss-tree" aria-busy="true">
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
