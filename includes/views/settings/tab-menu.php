<?php
/**
 * Settings tab: navigation menu. Included inside the tab's form from settings.php.
 */
if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

// Included from render_view(), so these variables are local to that method.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
?>
<h2><?php echo esc_html__( 'Navigation Menu', 'presswell-site-structure' ); ?></h2>
<p>
  <?php echo esc_html__( 'Keep one menu in sync with the page tree. Pages, links, labels, and hidden items are edited in the tree; the menu follows.', 'presswell-site-structure' ); ?>
</p>

<table class="form-table pwss-menu-settings" role="presentation">
  <tr>
    <th scope="row"><?php echo esc_html__( 'Sync', 'presswell-site-structure' ); ?></th>
    <td>
      <input type="hidden" name="pwss_menu[enabled]" value="0">
      <label><input type="checkbox" name="pwss_menu[enabled]" value="1" <?php checked( ! empty( $menu_settings['enabled'] ) ); ?>> <?php echo esc_html__( 'Keep a menu in sync with the tree', 'presswell-site-structure' ); ?></label>
      <?php if ( ! empty( $menu_settings['enabled'] ) && ! empty( $menu_settings['menu_id'] ) ) : ?>
        <p class="description">
          <span class="pwss-badge <?php echo $menu_sync['ok'] ? '' : 'is-error'; ?>"><?php echo esc_html( $menu_sync['label'] ); ?></span>
          <button type="submit" class="button" form="pwss-menu-sync-form"><?php echo esc_html__( 'Sync now', 'presswell-site-structure' ); ?></button>
        </p>
      <?php endif; ?>
    </td>
  </tr>
  <tr>
    <th scope="row"><label for="pwss-menu-id"><?php echo esc_html__( 'Menu', 'presswell-site-structure' ); ?></label></th>
    <td>
      <select id="pwss-menu-id" name="pwss_menu[menu_id]">
        <option value="0"><?php echo esc_html__( '— Select —', 'presswell-site-structure' ); ?></option>
        <option value="new"><?php echo esc_html__( 'Create a new menu', 'presswell-site-structure' ); ?></option>
        <?php foreach ( $menus as $menu ) : ?>
          <option value="<?php echo esc_attr( (string) $menu->term_id ); ?>" <?php selected( (int) $menu_settings['menu_id'], (int) $menu->term_id ); ?>><?php echo esc_html( $menu->name ); ?></option>
        <?php endforeach; ?>
      </select>
      <p class="description"><?php echo esc_html__( 'Choosing a menu that already has items takes them over: pages stay where they are, other items become links in the tree, and pages not in the menu are marked hidden.', 'presswell-site-structure' ); ?></p>
    </td>
  </tr>
  <tr>
    <th scope="row"><label for="pwss-menu-source"><?php echo esc_html__( 'Built from', 'presswell-site-structure' ); ?></label></th>
    <td>
      <select id="pwss-menu-source" name="pwss_menu[source_post_type]">
        <?php foreach ( $menu_source_types as $source_type ) : ?>
          <option value="<?php echo esc_attr( $source_type->name ); ?>" <?php selected( $menu_settings['source_post_type'], $source_type->name ); ?>><?php echo esc_html( $source_type->labels->name ); ?></option>
        <?php endforeach; ?>
      </select>
    </td>
  </tr>
  <tr>
    <th scope="row"><?php echo esc_html__( 'Options', 'presswell-site-structure' ); ?></th>
    <td>
      <?php
      $menu_options = [
        'lock' => __( 'Lock the menu in Appearance › Menus and the Customizer', 'presswell-site-structure' ),
        'editors_can_edit' => __( 'Editors can edit navigation (labels, hidden items, links)', 'presswell-site-structure' ),
        'include_private' => __( 'Include private pages', 'presswell-site-structure' ),
        'new_pages_hidden' => __( 'Hide new pages in the menu until shown', 'presswell-site-structure' ),
        'block_target' => __( 'Also keep a Navigation block menu in sync (block themes)', 'presswell-site-structure' ),
      ];
      foreach ( $menu_options as $key => $label ) :
        ?>
        <input type="hidden" name="pwss_menu[<?php echo esc_attr( $key ); ?>]" value="0">
        <label class="pwss-menu-option"><input type="checkbox" name="pwss_menu[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( ! empty( $menu_settings[ $key ] ) ); ?>> <?php echo esc_html( $label ); ?></label><br>
      <?php endforeach; ?>
      <?php if ( ! empty( $menu_settings['block_target'] ) && ! empty( $menu_settings['navigation_id'] ) && get_post( (int) $menu_settings['navigation_id'] ) ) : ?>
        <p class="description">
          <?php
          printf(
            /* translators: %s: navigation menu title. */
            esc_html__( 'Select the “%s” menu in your Navigation block.', 'presswell-site-structure' ),
            esc_html( get_the_title( (int) $menu_settings['navigation_id'] ) )
          );
          ?>
        </p>
      <?php endif; ?>
    </td>
  </tr>
</table>
