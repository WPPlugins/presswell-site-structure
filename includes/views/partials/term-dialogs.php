<?php
/**
 * Term quick edit dialog, shared by the term screens.
 */
if ( ! defined( 'ABSPATH' ) ) {
  exit;
}
?>
<dialog class="pwss-dialog pwss-term-edit-dialog" aria-labelledby="pwss-term-edit-title">
  <form method="dialog" class="pwss-term-edit-form">
    <h2 id="pwss-term-edit-title" class="pwss-dialog-title"></h2>
    <p class="pwss-dialog-loading"><span class="spinner is-active"></span></p>

    <div class="pwss-edit-fields" hidden>
      <p class="pwss-field">
        <label for="pwss-term-name"><?php echo esc_html__( 'Name', 'presswell-site-structure' ); ?></label>
        <input type="text" id="pwss-term-name" name="name" class="widefat">
      </p>
      <p class="pwss-field">
        <label for="pwss-term-slug"><?php echo esc_html__( 'Slug', 'presswell-site-structure' ); ?></label>
        <input type="text" id="pwss-term-slug" name="slug" class="widefat">
      </p>
      <p class="pwss-field">
        <label for="pwss-term-description"><?php echo esc_html__( 'Description', 'presswell-site-structure' ); ?></label>
        <textarea id="pwss-term-description" name="description" class="widefat" rows="3"></textarea>
      </p>
    </div>

    <p class="pwss-dialog-error" role="alert"></p>

    <div class="pwss-dialog-buttons">
      <button type="submit" value="cancel" class="button"><?php echo esc_html__( 'Cancel', 'presswell-site-structure' ); ?></button>
      <button type="submit" value="save" class="button button-primary"><?php echo esc_html__( 'Save', 'presswell-site-structure' ); ?></button>
    </div>
  </form>
</dialog>
