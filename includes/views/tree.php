<?php
/**
 * Tree screen shell. pwss-tree.js renders the rows into #pwss-tree.
 */
if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

// Included from render_view(), so these variables are local to that method.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
?>
<div class="wrap pwss-tree-wrap">
  <h1 class="wp-heading-inline"><?php echo esc_html( $post_type_object->labels->name ); ?></h1>
  <?php if ( '' !== $add_new_url ) : ?>
    <a href="<?php echo esc_url( $add_new_url ); ?>" class="page-title-action"><?php echo esc_html( $post_type_object->labels->add_new_item ); ?></a>
    <button type="button" class="page-title-action pwss-add-pages"><?php echo esc_html__( 'Add Multiple', 'presswell-site-structure' ); ?></button>
  <?php endif; ?>
  <?php if ( $menu_enabled ) : ?>
    <button type="button" class="page-title-action pwss-add-link"><?php echo esc_html__( 'Add Link', 'presswell-site-structure' ); ?></button>
  <?php endif; ?>
  <?php // Both float right; the first one sits furthest right. ?>
  <a href="<?php echo esc_url( $list_url ); ?>" class="page-title-action pwss-list-view-link"><?php echo esc_html__( 'List view', 'presswell-site-structure' ); ?></a>
  <a href="<?php echo esc_url( $trash_url ); ?>" class="page-title-action pwss-trash-link" data-count="<?php echo esc_attr( (string) $trash_count ); ?>" <?php echo $trash_count > 0 ? '' : 'hidden'; ?>>
    <?php echo esc_html__( 'Trash', 'presswell-site-structure' ); ?> <span class="count">(<span class="pwss-trash-count"><?php echo esc_html( number_format_i18n( $trash_count ) ); ?></span>)</span>
  </a>
  <hr class="wp-header-end">

  <div class="pwss-tree-toolbar">
    <label class="screen-reader-text" for="pwss-tree-search"><?php echo esc_html__( 'Search titles', 'presswell-site-structure' ); ?></label>
    <input type="search" id="pwss-tree-search" class="pwss-tree-search" placeholder="<?php echo esc_attr__( 'Search titles…', 'presswell-site-structure' ); ?>" autocomplete="off">

    <label class="screen-reader-text" for="pwss-tree-status"><?php echo esc_html__( 'Filter by status', 'presswell-site-structure' ); ?></label>
    <select id="pwss-tree-status" class="pwss-tree-status">
      <option value=""><?php echo esc_html__( 'All statuses', 'presswell-site-structure' ); ?></option>
    </select>

    <label class="pwss-tree-show-hidden" hidden>
      <input type="checkbox" class="pwss-tree-show-hidden-toggle">
      <span class="pwss-tree-show-hidden-label"></span>
    </label>


    <span class="pwss-tree-status-text" aria-hidden="true"></span>

    <?php if ( $menu_enabled ) : ?>
      <span class="pwss-menu-sync">
        <span class="pwss-menu-sync-label <?php echo $menu_sync['ok'] ? '' : 'is-error'; ?>"><?php echo esc_html( $menu_sync['label'] ); ?></span>
        <button type="button" class="button-link pwss-menu-sync-now"><?php echo esc_html__( 'Sync now', 'presswell-site-structure' ); ?></button>
      </span>
    <?php endif; ?>
  </div>

  <div class="pwss-tree-notice notice inline hidden" role="alert"><p></p></div>

  <div class="pwss-bulk-bar">
    <span class="pwss-bulk-select">
      <input type="checkbox" class="pwss-bulk-select-all" aria-label="<?php echo esc_attr__( 'Select all visible items', 'presswell-site-structure' ); ?>">
    </span>
    <span class="pwss-bulk-count" aria-live="polite"></span>
    <button type="button" class="page-title-action pwss-bulk-action pwss-bulk-edit" hidden><?php echo esc_html__( 'Edit', 'presswell-site-structure' ); ?></button>
    <button type="button" class="page-title-action pwss-bulk-action pwss-bulk-trash" hidden><?php echo esc_html__( 'Move to Trash', 'presswell-site-structure' ); ?></button>
    <button type="button" class="button-link pwss-bulk-clear" hidden><?php echo esc_html__( 'Clear selection', 'presswell-site-structure' ); ?></button>

    <span class="pwss-tree-expand-tools">
      <button type="button" class="page-title-action pwss-tree-expand-all"><?php echo esc_html__( 'Expand all', 'presswell-site-structure' ); ?></button>
      <button type="button" class="page-title-action pwss-tree-collapse-all"><?php echo esc_html__( 'Collapse all', 'presswell-site-structure' ); ?></button>
    </span>
  </div>

  <div id="pwss-tree" class="pwss-tree" aria-busy="true">
    <p class="pwss-tree-loading"><span class="spinner is-active"></span><?php echo esc_html__( 'Loading…', 'presswell-site-structure' ); ?></p>
  </div>

  <noscript>
    <p>
      <?php
      printf(
        /* translators: %s: link to the list view. */
        esc_html__( 'The tree needs JavaScript. Use the %s instead.', 'presswell-site-structure' ),
        '<a href="' . esc_url( $list_url ) . '">' . esc_html__( 'list view', 'presswell-site-structure' ) . '</a>'
      );
      ?>
    </p>
  </noscript>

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

  <dialog class="pwss-dialog pwss-edit-dialog" aria-labelledby="pwss-edit-dialog-title">
    <form method="dialog" class="pwss-edit-form">
      <h2 id="pwss-edit-dialog-title" class="pwss-dialog-title"></h2>
      <p class="pwss-dialog-loading"><span class="spinner is-active"></span></p>

      <div class="pwss-edit-fields" hidden>
        <p class="pwss-field">
          <label for="pwss-edit-title"><?php echo esc_html__( 'Title', 'presswell-site-structure' ); ?></label>
          <input type="text" id="pwss-edit-title" name="title" class="widefat">
        </p>
        <p class="pwss-field">
          <label for="pwss-edit-slug"><?php echo esc_html__( 'Slug', 'presswell-site-structure' ); ?></label>
          <input type="text" id="pwss-edit-slug" name="slug" class="widefat">
        </p>
        <div class="pwss-field-row">
          <p class="pwss-field">
            <label for="pwss-edit-status"><?php echo esc_html__( 'Status', 'presswell-site-structure' ); ?></label>
            <select id="pwss-edit-status" name="status"></select>
          </p>
          <p class="pwss-field">
            <label for="pwss-edit-date"><?php echo esc_html__( 'Date', 'presswell-site-structure' ); ?></label>
            <input type="datetime-local" id="pwss-edit-date" name="date">
          </p>
        </div>
        <div class="pwss-field-row">
          <p class="pwss-field" data-field="author">
            <label for="pwss-edit-author"><?php echo esc_html__( 'Author', 'presswell-site-structure' ); ?></label>
            <select id="pwss-edit-author" name="author"></select>
          </p>
          <p class="pwss-field" data-field="template">
            <label for="pwss-edit-template"><?php echo esc_html__( 'Template', 'presswell-site-structure' ); ?></label>
            <select id="pwss-edit-template" name="template"></select>
          </p>
        </div>
        <div class="pwss-field-row">
          <p class="pwss-field" data-field="password">
            <label for="pwss-edit-password"><?php echo esc_html__( 'Password', 'presswell-site-structure' ); ?></label>
            <input type="text" id="pwss-edit-password" name="password" autocomplete="off">
          </p>
          <p class="pwss-field pwss-field-check" data-field="comments">
            <label><input type="checkbox" name="comments" value="1"> <?php echo esc_html__( 'Allow comments', 'presswell-site-structure' ); ?></label>
          </p>
        </div>

        <div class="pwss-edit-section pwss-tax-fields" data-field="taxonomies" role="group" aria-labelledby="pwss-edit-tax-heading" hidden>
          <hr>
          <h3 id="pwss-edit-tax-heading" class="pwss-edit-section-title"><?php echo esc_html__( 'Categories and tags', 'presswell-site-structure' ); ?></h3>
          <div class="pwss-tax-list"></div>
        </div>

        <div class="pwss-edit-section pwss-custom-fields" data-field="custom" role="group" aria-labelledby="pwss-edit-custom-heading" hidden>
          <hr>
          <h3 id="pwss-edit-custom-heading" class="pwss-edit-section-title"><?php echo esc_html__( 'More fields', 'presswell-site-structure' ); ?></h3>
          <div class="pwss-custom-list"></div>
        </div>

        <div class="pwss-edit-section pwss-nav-fields" data-field="nav" role="group" aria-labelledby="pwss-edit-nav-heading" hidden>
          <hr>
          <h3 id="pwss-edit-nav-heading" class="pwss-edit-section-title"><?php echo esc_html__( 'Navigation', 'presswell-site-structure' ); ?></h3>
          <p class="pwss-field pwss-field-inline">
            <label><input type="checkbox" name="nav_hidden" value="1"> <?php echo esc_html__( 'Hide in menu', 'presswell-site-structure' ); ?></label>
            <label><input type="checkbox" name="nav_target" value="1"> <?php echo esc_html__( 'Open in a new tab', 'presswell-site-structure' ); ?></label>
          </p>
          <div class="pwss-field-row">
            <p class="pwss-field">
              <label for="pwss-edit-nav-label"><?php echo esc_html__( 'Menu label', 'presswell-site-structure' ); ?></label>
              <input type="text" id="pwss-edit-nav-label" name="nav_label" placeholder="<?php echo esc_attr__( 'Same as the title', 'presswell-site-structure' ); ?>">
            </p>
            <p class="pwss-field">
              <label for="pwss-edit-nav-attr"><?php echo esc_html__( 'Title attribute', 'presswell-site-structure' ); ?></label>
              <input type="text" id="pwss-edit-nav-attr" name="nav_attr_title">
            </p>
          </div>
          <div class="pwss-field-row">
            <p class="pwss-field">
              <label for="pwss-edit-nav-classes"><?php echo esc_html__( 'CSS classes', 'presswell-site-structure' ); ?></label>
              <input type="text" id="pwss-edit-nav-classes" name="nav_classes">
            </p>
            <p class="pwss-field">
              <label for="pwss-edit-nav-url"><?php echo esc_html__( 'Custom URL', 'presswell-site-structure' ); ?></label>
              <input type="text" id="pwss-edit-nav-url" name="nav_url" placeholder="<?php echo esc_attr__( 'Link to the page', 'presswell-site-structure' ); ?>">
            </p>
          </div>
        </div>
      </div>

      <p class="pwss-dialog-error" role="alert"></p>

      <div class="pwss-dialog-buttons">
        <button type="submit" value="cancel" class="button"><?php echo esc_html__( 'Cancel', 'presswell-site-structure' ); ?></button>
        <button type="submit" value="save" class="button button-primary pwss-edit-submit"><?php echo esc_html__( 'Save', 'presswell-site-structure' ); ?></button>
      </div>
    </form>
  </dialog>

  <dialog class="pwss-dialog pwss-create-dialog" aria-labelledby="pwss-create-dialog-title">
    <form method="dialog" class="pwss-create-form">
      <h2 id="pwss-create-dialog-title" class="pwss-dialog-title"></h2>

      <div class="pwss-create-titles" role="group" aria-labelledby="pwss-create-titles-heading">
        <h3 id="pwss-create-titles-heading" class="pwss-edit-section-title"><?php echo esc_html__( 'Titles', 'presswell-site-structure' ); ?></h3>
        <ol class="pwss-create-title-list"></ol>
        <button type="button" class="button-link pwss-create-add-row"><?php echo esc_html__( '+ Add another', 'presswell-site-structure' ); ?></button>
      </div>

      <div class="pwss-field-row">
        <p class="pwss-field">
          <label for="pwss-create-status"><?php echo esc_html__( 'Status', 'presswell-site-structure' ); ?></label>
          <select id="pwss-create-status" name="status"></select>
        </p>
        <p class="pwss-field" data-field="template">
          <label for="pwss-create-template"><?php echo esc_html__( 'Template', 'presswell-site-structure' ); ?></label>
          <select id="pwss-create-template" name="template"></select>
        </p>
      </div>

      <p class="pwss-dialog-error" role="alert"></p>

      <div class="pwss-dialog-buttons">
        <button type="submit" value="cancel" class="button"><?php echo esc_html__( 'Cancel', 'presswell-site-structure' ); ?></button>
        <button type="submit" value="edit" class="button pwss-create-edit"><?php echo esc_html__( 'Add and edit', 'presswell-site-structure' ); ?></button>
        <button type="submit" value="add" class="button button-primary"><?php echo esc_html__( 'Add', 'presswell-site-structure' ); ?></button>
      </div>
    </form>
  </dialog>

  <?php if ( $menu_enabled ) : ?>
    <dialog class="pwss-dialog pwss-link-dialog" aria-labelledby="pwss-link-dialog-title">
      <form method="dialog" class="pwss-link-form">
        <h2 id="pwss-link-dialog-title" class="pwss-dialog-title"></h2>

        <fieldset class="pwss-link-target">
          <legend><?php echo esc_html__( 'Links to', 'presswell-site-structure' ); ?></legend>
          <p class="pwss-field-inline">
            <label><input type="radio" name="link_kind" value="custom" checked> <?php echo esc_html__( 'A URL', 'presswell-site-structure' ); ?></label>
            <label><input type="radio" name="link_kind" value="object"> <?php echo esc_html__( 'Site content', 'presswell-site-structure' ); ?></label>
          </p>
          <p class="pwss-field" data-field="url">
            <label for="pwss-link-url"><?php echo esc_html__( 'URL', 'presswell-site-structure' ); ?></label>
            <input type="text" id="pwss-link-url" name="url" class="widefat" placeholder="https://">
          </p>
          <div class="pwss-field" data-field="search" hidden>
            <label for="pwss-link-search"><?php echo esc_html__( 'Search posts, terms, and archives', 'presswell-site-structure' ); ?></label>
            <input type="search" id="pwss-link-search" class="widefat" autocomplete="off">
            <ul class="pwss-link-results" role="listbox" aria-label="<?php echo esc_attr__( 'Results', 'presswell-site-structure' ); ?>"></ul>
          </div>
          <p class="pwss-link-current" hidden></p>
        </fieldset>

        <div class="pwss-field-row">
          <p class="pwss-field">
            <label for="pwss-link-title"><?php echo esc_html__( 'Menu label', 'presswell-site-structure' ); ?></label>
            <input type="text" id="pwss-link-title" name="title">
          </p>
          <p class="pwss-field">
            <label for="pwss-link-attr"><?php echo esc_html__( 'Title attribute', 'presswell-site-structure' ); ?></label>
            <input type="text" id="pwss-link-attr" name="attr_title">
          </p>
        </div>
        <div class="pwss-field-row">
          <p class="pwss-field">
            <label for="pwss-link-classes"><?php echo esc_html__( 'CSS classes', 'presswell-site-structure' ); ?></label>
            <input type="text" id="pwss-link-classes" name="classes">
          </p>
          <p class="pwss-field pwss-field-check">
            <label><input type="checkbox" name="target" value="1"> <?php echo esc_html__( 'Open in a new tab', 'presswell-site-structure' ); ?></label>
            <label><input type="checkbox" name="hidden" value="1"> <?php echo esc_html__( 'Hide in menu', 'presswell-site-structure' ); ?></label>
          </p>
        </div>

        <p class="pwss-dialog-error" role="alert"></p>

        <div class="pwss-dialog-buttons">
          <button type="submit" value="cancel" class="button"><?php echo esc_html__( 'Cancel', 'presswell-site-structure' ); ?></button>
          <button type="submit" value="save" class="button button-primary"><?php echo esc_html__( 'Save link', 'presswell-site-structure' ); ?></button>
        </div>
      </form>
    </dialog>
  <?php endif; ?>

  <dialog class="pwss-dialog pwss-bulk-dialog" aria-labelledby="pwss-bulk-dialog-title">
    <form method="dialog" class="pwss-bulk-form">
      <h2 id="pwss-bulk-dialog-title" class="pwss-dialog-title"></h2>
      <p class="pwss-muted"><?php echo esc_html__( 'Fields left at “No change” stay as they are.', 'presswell-site-structure' ); ?></p>

      <div class="pwss-field-row">
        <p class="pwss-field">
          <label for="pwss-bulk-status"><?php echo esc_html__( 'Status', 'presswell-site-structure' ); ?></label>
          <select id="pwss-bulk-status" name="status"></select>
        </p>
        <p class="pwss-field" data-field="author">
          <label for="pwss-bulk-author"><?php echo esc_html__( 'Author', 'presswell-site-structure' ); ?></label>
          <select id="pwss-bulk-author" name="author"></select>
        </p>
      </div>
      <div class="pwss-field-row">
        <p class="pwss-field" data-field="template">
          <label for="pwss-bulk-template"><?php echo esc_html__( 'Template', 'presswell-site-structure' ); ?></label>
          <select id="pwss-bulk-template" name="template"></select>
        </p>
        <p class="pwss-field" data-field="nav_hidden">
          <label for="pwss-bulk-nav"><?php echo esc_html__( 'Menu', 'presswell-site-structure' ); ?></label>
          <select id="pwss-bulk-nav" name="nav_hidden">
            <option value=""><?php echo esc_html__( '— No change —', 'presswell-site-structure' ); ?></option>
            <option value="show"><?php echo esc_html__( 'Show in menu', 'presswell-site-structure' ); ?></option>
            <option value="hide"><?php echo esc_html__( 'Hide in menu', 'presswell-site-structure' ); ?></option>
          </select>
        </p>
      </div>

      <p class="pwss-dialog-error" role="alert"></p>

      <div class="pwss-dialog-buttons">
        <button type="submit" value="cancel" class="button"><?php echo esc_html__( 'Cancel', 'presswell-site-structure' ); ?></button>
        <button type="submit" value="save" class="button button-primary"><?php echo esc_html__( 'Update', 'presswell-site-structure' ); ?></button>
      </div>
    </form>
  </dialog>

  <dialog class="pwss-dialog pwss-clone-dialog" aria-labelledby="pwss-clone-dialog-title">
    <form method="dialog" class="pwss-clone-form">
      <h2 id="pwss-clone-dialog-title" class="pwss-dialog-title"></h2>

      <div class="pwss-field-row">
        <p class="pwss-field">
          <label for="pwss-clone-count"><?php echo esc_html__( 'Copies', 'presswell-site-structure' ); ?></label>
          <input type="number" id="pwss-clone-count" name="count" min="1" max="10" value="1" class="small-text">
        </p>
        <p class="pwss-field">
          <label for="pwss-clone-status"><?php echo esc_html__( 'Status', 'presswell-site-structure' ); ?></label>
          <select id="pwss-clone-status" name="status"></select>
        </p>
      </div>
      <p class="pwss-field pwss-field-inline" data-field="children">
        <label><input type="checkbox" name="children" value="1"> <span class="pwss-clone-children-label"></span></label>
      </p>

      <p class="pwss-dialog-error" role="alert"></p>

      <div class="pwss-dialog-buttons">
        <button type="submit" value="cancel" class="button"><?php echo esc_html__( 'Cancel', 'presswell-site-structure' ); ?></button>
        <button type="submit" value="clone" class="button button-primary"><?php echo esc_html__( 'Clone', 'presswell-site-structure' ); ?></button>
      </div>
    </form>
  </dialog>

  <dialog class="pwss-dialog pwss-trash-dialog" aria-labelledby="pwss-trash-dialog-title">
    <form method="dialog" class="pwss-trash-form">
      <h2 id="pwss-trash-dialog-title" class="pwss-dialog-title"></h2>

      <fieldset>
        <legend class="screen-reader-text"><?php echo esc_html__( 'What to trash', 'presswell-site-structure' ); ?></legend>
        <p class="pwss-trash-intro" hidden></p>
        <p><label><input type="radio" name="scope" value="item" checked> <span class="pwss-trash-item-label"></span></label></p>
        <p><label><input type="radio" name="scope" value="children"> <span class="pwss-trash-children-label"></span></label></p>
      </fieldset>

      <p class="pwss-dialog-error" role="alert"></p>

      <div class="pwss-dialog-buttons">
        <button type="submit" value="cancel" class="button"><?php echo esc_html__( 'Cancel', 'presswell-site-structure' ); ?></button>
        <button type="submit" value="trash" class="button button-primary"><?php echo esc_html__( 'Move to Trash', 'presswell-site-structure' ); ?></button>
      </div>
    </form>
  </dialog>
</div>
