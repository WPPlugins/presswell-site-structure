<?php
/**
 * Settings tab: Settings. Plugin-wide options, as in every Presswell plugin.
 */
if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

// Included from render_view(), so these variables are local to that method.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
?>
<h2><?php echo esc_html__( 'General', 'presswell-site-structure' ); ?></h2>
<p><?php echo esc_html__( 'Plugin-wide options. Trees, the menu, root pages, and each feature are set on their own tabs.', 'presswell-site-structure' ); ?></p>

<table class="form-table" role="presentation">
  <tr>
    <th scope="row"><?php echo esc_html__( 'Features', 'presswell-site-structure' ); ?></th>
    <td>
      <fieldset>
        <legend class="screen-reader-text"><?php echo esc_html__( 'Features', 'presswell-site-structure' ); ?></legend>
        <label>
          <input type="checkbox" name="pwss_features[breadcrumbs]" value="1" <?php checked( ! empty( $features['breadcrumbs'] ) ); ?>>
          <?php echo esc_html__( 'Breadcrumbs', 'presswell-site-structure' ); ?>
        </label>
        <p class="description pwss-feature-description"><?php echo esc_html__( 'The Breadcrumbs block, shortcode, and template functions, and breadcrumb trails for SEO plugins.', 'presswell-site-structure' ); ?></p>
        <label>
          <input type="checkbox" name="pwss_features[featured]" value="1" <?php checked( ! empty( $features['featured'] ) ); ?>>
          <?php echo esc_html__( 'Featured Posts', 'presswell-site-structure' ); ?>
        </label>
        <p class="description pwss-feature-description"><?php echo esc_html__( 'Mark posts as featured from the list or the editor, arrange them, and show them with the Featured Posts block or a query.', 'presswell-site-structure' ); ?></p>
      </fieldset>
      <p class="description"><?php echo esc_html__( 'A feature that is off has no tab, block, or screens, and adds nothing to the site. Its settings and data are kept.', 'presswell-site-structure' ); ?></p>
    </td>
  </tr>

  <tr>
    <th scope="row">
      <label for="pwss_debug_logging"><?php echo esc_html__( 'Debug Logging', 'presswell-site-structure' ); ?></label>
    </th>
    <td>
      <label>
        <input type="checkbox" name="pwss_debug_logging" id="pwss_debug_logging" value="1" <?php checked( $debug_logging ); ?>>
        <?php echo esc_html__( 'Log plugin activity', 'presswell-site-structure' ); ?>
        <?php if ( $debug_logging ) : ?>
          <a href="<?php echo esc_url( $this->get_settings_tab_url( 'debug', 'pwss-debug-log' ) ); ?>"><?php echo esc_html__( 'View logs', 'presswell-site-structure' ); ?></a>
        <?php endif; ?>
      </label>
      <p class="description">
        <?php
        if ( $debug_logging && $logging_until ) {
          /* translators: %s: date and time. */
          echo esc_html( sprintf( __( 'Turns off automatically on %s. Logs are private and viewed from the Debug tab.', 'presswell-site-structure' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $logging_until ) ) );
        } else {
          echo esc_html__( 'Records menu syncs, imports, tools and fixes, refused tree moves, and refused edits to the locked menu. Turns off automatically after 7 days.', 'presswell-site-structure' );
        }
        ?>
      </p>
    </td>
  </tr>

  <tr>
    <th scope="row">
      <label for="pwss_remove_data_on_uninstall"><?php echo esc_html__( 'Remove Data', 'presswell-site-structure' ); ?></label>
    </th>
    <td>
      <label>
        <input type="checkbox" name="pwss_remove_data_on_uninstall" id="pwss_remove_data_on_uninstall" value="1" <?php checked( $remove_data ); ?>>
        <?php echo esc_html__( 'Remove settings, menu labels, and custom orders when the plugin is deleted', 'presswell-site-structure' ); ?>
      </label>
      <p class="description"><?php echo esc_html__( 'Page order, page parents, and the menu itself always stay: they are your site\'s content. Caches, logs, and saved screen state are always removed.', 'presswell-site-structure' ); ?></p>
    </td>
  </tr>
</table>
