<?php
/**
 * Plugin Name: Presswell Site Structure
 * Description: Manage the page tree, the main navigation menu, and post type root pages from one place.
 * Author: Presswell
 * Version: 1.0.0
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * Plugin URI: https://wordpress.org/plugins/presswell-site-structure
 * Author URI: https://presswell.co
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: presswell-site-structure
 *
 * @package Presswell Site Structure
 * @author Presswell
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

require_once __DIR__ . '/includes/helpers/class-constants.php';
require_once __DIR__ . '/includes/support/cli.php';
require_once __DIR__ . '/includes/support/lifecycle-hooks.php';
require_once __DIR__ . '/includes/support/public-api.php';
require_once __DIR__ . '/includes/services/class-breadcrumbs-service.php';
require_once __DIR__ . '/includes/services/class-clone-service.php';
require_once __DIR__ . '/includes/services/class-debug-service.php';
require_once __DIR__ . '/includes/services/class-importer-service.php';
require_once __DIR__ . '/includes/services/class-reorder-by-term-importer-service.php';
require_once __DIR__ . '/includes/services/class-link-service.php';
require_once __DIR__ . '/includes/services/class-menu-diff-service.php';
require_once __DIR__ . '/includes/services/class-menu-sync-service.php';
require_once __DIR__ . '/includes/services/class-navigation-block-service.php';
require_once __DIR__ . '/includes/services/class-navxt-importer-service.php';
require_once __DIR__ . '/includes/services/class-order-service.php';
require_once __DIR__ . '/includes/services/class-order-plugins-importer-service.php';
require_once __DIR__ . '/includes/services/class-post-actions-service.php';
require_once __DIR__ . '/includes/services/class-post-type-roots-service.php';
require_once __DIR__ . '/includes/services/class-tree-query-service.php';
require_once __DIR__ . '/includes/services/class-term-tree-query-service.php';
require_once __DIR__ . '/includes/services/class-theme-scan-service.php';
require_once __DIR__ . '/includes/services/class-term-order-service.php';
require_once __DIR__ . '/includes/services/class-term-posts-query-service.php';
require_once __DIR__ . '/includes/services/class-term-posts-order-service.php';
require_once __DIR__ . '/includes/services/class-featured-service.php';
require_once __DIR__ . '/includes/services/class-featured-query-service.php';
require_once __DIR__ . '/includes/services/class-featured-order-service.php';
require_once __DIR__ . '/includes/services/class-nsfp-importer-service.php';
require_once __DIR__ . '/includes/services/class-structure-blocks-service.php';
require_once __DIR__ . '/includes/traits/trait-assets.php';
require_once __DIR__ . '/includes/traits/trait-breadcrumbs.php';
require_once __DIR__ . '/includes/traits/trait-debug.php';
require_once __DIR__ . '/includes/traits/trait-editor-panel.php';
require_once __DIR__ . '/includes/traits/trait-featured.php';
require_once __DIR__ . '/includes/traits/trait-query-loop.php';
require_once __DIR__ . '/includes/traits/trait-structure-blocks.php';
require_once __DIR__ . '/includes/traits/trait-helpers.php';
require_once __DIR__ . '/includes/traits/trait-import.php';
require_once __DIR__ . '/includes/traits/trait-lifecycle.php';
require_once __DIR__ . '/includes/traits/trait-menu.php';
require_once __DIR__ . '/includes/traits/trait-menu-lock.php';
require_once __DIR__ . '/includes/traits/trait-pages.php';
require_once __DIR__ . '/includes/traits/trait-post-order.php';
require_once __DIR__ . '/includes/traits/trait-post-type-roots.php';
require_once __DIR__ . '/includes/traits/trait-seo-integrations.php';
require_once __DIR__ . '/includes/traits/trait-settings.php';
require_once __DIR__ . '/includes/traits/trait-term-order.php';
require_once __DIR__ . '/includes/traits/trait-term-posts-order.php';
require_once __DIR__ . '/includes/traits/trait-term-posts-schema.php';
require_once __DIR__ . '/includes/traits/trait-tree.php';
require_once __DIR__ . '/includes/traits/trait-tree-posts.php';
require_once __DIR__ . '/includes/traits/trait-tree-tools.php';

if ( ! class_exists( 'Presswell_Site_Structure' ) ) {
  /**
   * Bootstrap container for all Presswell Site Structure features.
   */
  class Presswell_Site_Structure {
    use PWSS_Assets_Trait;
    use PWSS_Breadcrumbs_Trait;
    use PWSS_Debug_Trait;
    use PWSS_Editor_Panel_Trait;
    use PWSS_Featured_Trait;
    use PWSS_Query_Loop_Trait;
    use PWSS_Structure_Blocks_Trait;
    use PWSS_Helpers_Trait;
    use PWSS_Import_Trait;
    use PWSS_Lifecycle_Trait;
    use PWSS_Menu_Trait;
    use PWSS_Menu_Lock_Trait;
    use PWSS_Pages_Trait;
    use PWSS_Post_Order_Trait;
    use PWSS_Post_Type_Roots_Trait;
    use PWSS_Seo_Integrations_Trait;
    use PWSS_Settings_Trait;
    use PWSS_Term_Order_Trait;
    use PWSS_Term_Posts_Order_Trait;
    use PWSS_Term_Posts_Schema_Trait;
    use PWSS_Tree_Trait;
    use PWSS_Tree_Posts_Trait;
    use PWSS_Tree_Tools_Trait;

    const PLUGIN_FILE = __FILE__;

    /**
     * Cached singleton instance.
     *
     * @var Presswell_Site_Structure|null
     */
    private static $instance = null;

    /**
     * Wire trait constructors and boot runtime hooks.
     */
    protected function __construct() {
      $this->construct_settings_trait();
      $this->construct_lifecycle_trait();
      $this->construct_post_type_roots_trait();
      $this->construct_breadcrumbs_trait();
      $this->construct_seo_integrations_trait();
      $this->construct_tree_trait();
      $this->construct_post_order_trait();
      $this->construct_term_order_trait();
      $this->construct_term_posts_order_trait();
      $this->construct_featured_trait();
      $this->construct_query_loop_trait();
      $this->construct_structure_blocks_trait();
      $this->construct_tree_posts_trait();
      $this->construct_menu_trait();
      $this->construct_menu_lock_trait();
      $this->construct_editor_panel_trait();
      $this->construct_import_trait();
      $this->construct_debug_trait();
      $this->construct_pages_trait();
      $this->construct_assets_trait();
    }

    /**
     * Prevent cloning the singleton.
     */
    public function __clone() {}

    /**
     * Prevent unserializing the singleton.
     */
    public function __wakeup() {}

    /**
     * Return the shared plugin instance.
     *
     * @return Presswell_Site_Structure
     */
    public static function instance() {
      if ( null === self::$instance ) {
        self::$instance = new self();
      }

      return self::$instance;
    }

  }
}

// Lifecycle Hooks

pwss_register_lifecycle_hooks( __FILE__ );

// Instance

if ( ! function_exists( 'presswell_site_structure' ) ) {
  /**
   * Helper to access the singleton instance from procedural code.
   *
   * @return Presswell_Site_Structure
   */
  // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Public plugin helper function intentionally mirrors plugin slug.
  function presswell_site_structure() {
    return Presswell_Site_Structure::instance();
  }
}

presswell_site_structure();
