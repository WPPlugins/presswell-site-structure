<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

/**
 * Central location for plugin-wide slugs, keys, and identifiers.
 */
class PWSS {

  const KEY = 'pwss';
  const SETTINGS_KEY = 'pwss_settings';
  const TEXT_DOMAIN = 'presswell-site-structure';
  const VERSION = '1.0.0';

  const SETTINGS_PAGE_SLUG = 'presswell-site-structure-settings';
  const SETTINGS_PAGE_URL = 'options-general.php?page=' . self::SETTINGS_PAGE_SLUG;
  const SETTINGS_PAGE_SCREEN_ID = 'settings_page_' . self::SETTINGS_PAGE_SLUG;
  const SETTINGS_TABS = [ 'settings', 'post-types', 'taxonomies', 'menu', 'breadcrumbs', 'featured', 'tools', 'debug' ];
  // Tabs whose content is one settings form, saved section by section.
  const SETTINGS_FORM_TABS = [ 'settings', 'post-types', 'taxonomies', 'menu', 'breadcrumbs', 'featured' ];
  // Features that can be turned off on the Settings tab, with their default, and the tab each one owns.
  const FEATURES = [ 'breadcrumbs' => true, 'featured' => false ];
  const FEATURE_TABS = [ 'breadcrumbs' => 'breadcrumbs', 'featured' => 'featured' ];

  const OPTION_VERSION = 'pwss_version';
  const OPTION_ROOT_PATHS = 'pwss_root_paths';
  const OPTION_FLUSH_REWRITES = 'pwss_flush_rewrites';

  const ACTION_UPDATE_SETTINGS = 'pwss_update_settings';

  const NONCE_UPDATE_SETTINGS = 'pwss_update_settings';
  const NONCE_TREE = 'pwss_tree';
  const NONCE_POST = 'pwss_post';
  const NONCE_MENU = 'pwss_menu';

  const HANDLE_SETTINGS_CSS = 'presswell-site-structure-settings-css';
  const HANDLE_TREE_CSS = 'presswell-site-structure-tree-css';
  const HANDLE_TREE_JS = 'presswell-site-structure-tree-js';
  const HANDLE_TREE_POSTS_JS = 'presswell-site-structure-tree-posts-js';
  const HANDLE_TREE_LINKS_JS = 'presswell-site-structure-tree-links-js';
  const HANDLE_MENU_LOCK_CSS = 'presswell-site-structure-menu-lock-css';
  const HANDLE_ADMIN_INLINE_CSS = 'presswell-site-structure-admin-inline-css';
  const HANDLE_EDITOR_NAV_JS = 'presswell-site-structure-editor-nav-js';
  const JS_EDITOR_NAV_OBJECT = 'PWSS_EDITOR_NAV';
  const REST_NAV_FIELD = 'pwss_nav';

  const JS_TREE_OBJECT = 'PWSS_TREE_DATA';

  const NOTICE_SETTINGS_UPDATED = 'settings-updated';
  const NOTICE_ROOT_MISSING = 'root-missing';

  // Page tree.
  const TREE_PAGE_SLUG_PREFIX = 'pwss-tree-';
  const LIST_VIEW_QUERY_ARG = 'pwss_list';
  const AJAX_TREE_LOAD = 'pwss_tree_load';
  const AJAX_TREE_ROWS = 'pwss_tree_rows';
  const AJAX_TREE_MOVE = 'pwss_tree_move';
  const AJAX_TREE_TOGGLE = 'pwss_tree_toggle';
  const AJAX_POST_GET = 'pwss_post_get';
  const AJAX_POST_SAVE = 'pwss_post_save';
  const AJAX_POST_CREATE = 'pwss_post_create';
  const AJAX_POST_TRASH = 'pwss_post_trash';
  const AJAX_POST_RESTORE = 'pwss_post_restore';
  const AJAX_POST_BULK_EDIT = 'pwss_post_bulk_edit';
  const AJAX_POST_BULK_TRASH = 'pwss_post_bulk_trash';
  const AJAX_POST_CLONE = 'pwss_post_clone';
  const AJAX_POST_TREE_HIDE = 'pwss_post_tree_hide';
  const META_USER_EXPANDED = 'pwss_expanded';
  const EXPANDED_LIMIT = 2000;
  const ROWS_BATCH_LIMIT = 100;
  const ORDER_BATCH_SIZE = 500;
  const CACHE_GROUP = 'pwss';
  const FILTER_TREE_POST_STATUSES = 'pwss_tree_post_statuses';
  const FILTER_REORDER_CAPABILITY = 'pwss_reorder_capability';
  const FILTER_TREE_NODE = 'pwss_tree_node';
  const FILTER_STATUS_ROWS = 'pwss_status_rows';
  const FILTER_SETTINGS = 'pwss_filter_settings';
  const FILTER_ROW_ACTIONS = 'pwss_row_actions';
  const FILTER_QUICK_EDIT_FIELDS = 'pwss_quick_edit_fields';
  const FILTER_BREADCRUMB_ITEMS = 'pwss_breadcrumb_items';
  const FILTER_BREADCRUMB_ARGS = 'pwss_breadcrumb_args';
  const FILTER_BREADCRUMB_TERM = 'pwss_breadcrumb_term';
  const FILTER_BREADCRUMB_ITEM_HTML = 'pwss_breadcrumb_item_html';
  const FILTER_BREADCRUMB_HTML = 'pwss_breadcrumb_html';
  const FILTER_BREADCRUMB_SCHEMA = 'pwss_breadcrumb_schema';
  const OPTION_NAVXT_IMPORT_REPORT = 'pwss_navxt_import_report';
  const FILTER_SEO_INTEGRATION = 'pwss_seo_integration';
  const SHORTCODE_BREADCRUMBS = 'pwss_breadcrumbs';
  const QUICK_EDIT_FIELD_TYPES = [ 'text', 'textarea', 'url', 'number', 'date', 'select', 'checkbox' ];
  const QUICK_EDIT_TERMS_LIMIT = 1000;
  const HOOK_TREE_MOVED = 'pwss_tree_moved';
  const HOOK_TREE_ENQUEUE_SCRIPTS = 'pwss_tree_enqueue_scripts';
  const FILTER_APPLY_POST_ORDER = 'pwss_apply_post_order';
  // Tree flags packed into each skeleton row.
  const TREE_FLAG_PASSWORD = 1;
  const TREE_FLAG_LINK = 2;
  const TREE_FLAG_NAV_HIDDEN = 4;
  // Parent is trashed or missing: shown at the top level of the tree, left out of the menu.
  const TREE_FLAG_ORPHAN = 8;
  // Hidden from the tree view itself (Nested Pages' "hide in tree"); the page still works.
  const TREE_FLAG_TREE_HIDDEN = 16;
  // Status reported for link rows, which have no post status of their own in the tree.
  const LINK_STATUS = 'pwss_link';

  // Navigation menu.
  const AJAX_LINK_SAVE = 'pwss_link_save';
  const AJAX_LINK_DELETE = 'pwss_link_delete';
  const AJAX_LINK_SEARCH = 'pwss_link_search';
  const AJAX_NAV_SAVE = 'pwss_nav_save';
  const AJAX_MENU_SYNC = 'pwss_menu_sync';
  const ACTION_MENU_SYNC = 'pwss_menu_sync_now';
  const OPTION_MENU_SYNC_STATE = 'pwss_menu_sync_state';
  const OPTION_MENU_SYNC_LOCK = 'pwss_menu_sync_lock';
  const OPTION_MENU_DIRTY = 'pwss_menu_dirty';
  const CRON_MENU_SYNC = 'pwss_menu_sync_event';
  const MENU_SYNC_LOCK_TTL = 60;
  const META_NAV_HIDDEN = '_pwss_nav_hidden';
  const META_NAV_LABEL = '_pwss_nav_label';
  const META_NAV_ATTR_TITLE = '_pwss_nav_attr_title';
  const META_NAV_CLASSES = '_pwss_nav_classes';
  const META_NAV_TARGET = '_pwss_nav_target';
  const META_NAV_URL = '_pwss_nav_url';
  const META_ITEM_ROLE = '_pwss_role';
  const META_ITEM_SOURCE = '_pwss_source';
  const META_ITEM_PARENT = '_pwss_parent';
  const META_ITEM_ORDER = '_pwss_order';
  const META_TREE_HIDDEN = '_pwss_tree_hidden';

  // Term ordering.
  const META_TERM_ORDER = '_pwss_order';
  const TERM_PAGE_SLUG_PREFIX = 'pwss-terms-';
  const NONCE_TERMS = 'pwss_terms';
  const AJAX_TERMS_LOAD = 'pwss_terms_load';
  const AJAX_TERMS_ROWS = 'pwss_terms_rows';
  const AJAX_TERMS_MOVE = 'pwss_terms_move';
  const AJAX_TERMS_TOGGLE = 'pwss_terms_toggle';
  const AJAX_TERMS_GET = 'pwss_terms_get';
  const AJAX_TERMS_SAVE = 'pwss_terms_save';
  const AJAX_TERMS_DELETE = 'pwss_terms_delete';
  const HANDLE_TREE_TERMS_JS = 'presswell-site-structure-tree-terms-js';
  const EXPANDED_TAXONOMY_PREFIX = 'taxonomy:';
  const HOOK_TERMS_MOVED = 'pwss_terms_moved';
  const FILTER_APPLY_TERM_ORDER = 'pwss_apply_term_order';

  // Posts within a term
  const TERM_POSTS_PAGE_SLUG_PREFIX = 'pwss-term-posts-';
  const TERM_POSTS_TABLE_SLUG = 'pwss_term_order';
  const TERM_POSTS_SCHEMA_KEY = 'pwss_term_order_schema';
  const TERM_POSTS_SCHEMA_VERSION = '1';
  const NONCE_TERM_POSTS = 'pwss_term_posts';
  const AJAX_TERM_POSTS_LOAD = 'pwss_term_posts_load';
  const AJAX_TERM_POSTS_ROWS = 'pwss_term_posts_rows';
  const AJAX_TERM_POSTS_MOVE = 'pwss_term_posts_move';
  const TERM_POSTS_ORDERBY = 'pwss_term_order';
  const QUERY_VAR_POST_ORDER_APPLIED = 'pwss_post_order_applied';
  const FILTER_APPLY_TERM_POSTS_ORDER = 'pwss_apply_term_posts_order';
  const HOOK_TERM_POSTS_MOVED = 'pwss_term_posts_moved';
  const RBT_META_PREFIX = '_reorder_term_';
  const OPTION_RBT_IMPORT_REPORT = 'pwss_rbt_import_report';

  // Featured posts.
  const META_FEATURED = '_pwss_featured';
  const QUERY_VAR_FEATURED = 'pwss_featured';
  const FEATURED_ORDERBY = 'pwss_featured';
  const REST_FEATURED_FIELD = 'pwss_featured';
  const REST_FEATURED_PARAM = 'pwssFeatured';
  // Query Loop panel (both the order and the featured choice).
  const REST_ORDER_PARAM = 'pwssOrder';
  const HANDLE_QUERY_LOOP_JS = 'presswell-site-structure-query-loop-js';
  const JS_QUERY_LOOP_OBJECT = 'PWSS_QUERY_LOOP';
  const NONCE_FEATURED = 'pwss_featured';
  const AJAX_FEATURED_TOGGLE = 'pwss_featured_toggle';
  const AJAX_FEATURED_BULK = 'pwss_featured_bulk';
  const BULK_FEATURE = 'pwss_feature';
  const BULK_UNFEATURE = 'pwss_unfeature';
  const FEATURED_BULK_NOTICE_ARG = 'pwss_featured_bulk';
  const AJAX_FEATURED_LOAD = 'pwss_featured_load';
  const AJAX_FEATURED_ROWS = 'pwss_featured_rows';
  const AJAX_FEATURED_MOVE = 'pwss_featured_move';
  const FEATURED_PAGE_SLUG_PREFIX = 'pwss-featured-';
  const FEATURED_LIST_ARG = 'pwss_featured';
  const HANDLE_FEATURED_CSS = 'presswell-site-structure-featured-css';
  const HANDLE_FEATURED_JS = 'presswell-site-structure-featured-js';
  const HANDLE_FEATURED_EDITOR_JS = 'presswell-site-structure-featured-editor-js';
  const JS_FEATURED_OBJECT = 'PWSS_FEATURED';
  const JS_FEATURED_EDITOR_OBJECT = 'PWSS_FEATURED_EDITOR';
  const NONCE_FEATURED_CLASSIC = 'pwss_featured_classic';
  const FILTER_FEATURED_CAPABILITY = 'pwss_featured_capability';
  const HOOK_FEATURED_CHANGED = 'pwss_featured_changed';
  const HOOK_FEATURED_MOVED = 'pwss_featured_moved';
  const NSFP_META_KEY = '_is_ns_featured_post';
  const ACTION_IMPORT_NSFP = 'pwss_import_ns_featured_posts';
  const OPTION_NSFP_IMPORT_REPORT = 'pwss_nsfp_import_report';

  // Nested Pages import.
  const IMPORT_PAGE_SLUG = 'presswell-site-structure-import';
  // The importers' old Tools page; its URL redirects to the Import tab.
  const ACTION_IMPORT = 'pwss_import';
  const ACTION_IMPORT_CLEANUP = 'pwss_import_cleanup';
  const ACTION_IMPORT_UNDO = 'pwss_import_undo';
  const ACTION_IMPORT_RBT = 'pwss_import_reorder_by_term';
  const ACTION_IMPORT_NAVXT = 'pwss_import_navxt';
  const ACTION_IMPORT_ORDER_PLUGINS = 'pwss_import_order_plugins';
  const OPTION_ORDER_PLUGINS_IMPORT_REPORT = 'pwss_order_plugins_import_report';

  // Debug tab
  const NONCE_DEBUG = 'pwss_debug';
  const ACTION_DEBUG_TOOL = 'pwss_debug_tool';
  const ACTION_DEBUG_FIX = 'pwss_debug_fix';
  const ACTION_DEBUG_DOWNLOAD_LOG = 'pwss_debug_download_log';
  const AJAX_DEBUG_READ_LOG = 'pwss_debug_read_log';
  const AJAX_DEBUG_CLEAR_LOG = 'pwss_debug_clear_log';
  const DEBUG_LOG_DIR = 'pwss-logs';
  const DEBUG_LOG_MAX_BYTES = 5242880;
  const DEBUG_LOG_TTL = 604800;
  const OPTION_DEBUG_LOG_TOKEN = 'pwss_debug_log_token';
  const OPTION_DEBUG_LOG_ENABLED_AT = 'pwss_debug_log_enabled_at';
  const HANDLE_DEBUG_LOG_JS = 'presswell-site-structure-debug-log-js';
  const JS_OBJECT_DEBUG_LOG = 'PWSS_DEBUG_LOG';
  const SETTINGS_EXPORT_FORMAT = 'presswell-site-structure-settings';
  const NONCE_IMPORT = 'pwss_import';
  const OPTION_IMPORT_REPORT = 'pwss_import_report';
  const OPTION_CLEANUP_REPORT = 'pwss_import_cleanup_report';
  // The menu, settings, and copied meta from before the Nested Pages import, for Undo.
  const OPTION_IMPORT_BACKUP = 'pwss_import_backup';
  const META_IMPORTED_ITEM = '_pwss_imported_item';
  const ITEM_ROLE_PAGE = 'page';
  const ITEM_ROLE_LINK = 'link';
  const FILTER_MENU_CAPABILITY = 'pwss_menu_capability';
  const FILTER_MENU_LOCKED = 'pwss_menu_locked';
  const FILTER_MENU_SYNC_DEFERRED = 'pwss_menu_sync_deferred';
  const FILTER_MENU_ITEM_ARGS = 'pwss_menu_item_args';
  const HOOK_MENU_SYNCED = 'pwss_menu_synced';
  const META_NAVIGATION_HASH = '_pwss_navigation_hash';
  const FILTER_NAVIGATION_BLOCK_MARKUP = 'pwss_navigation_block_markup';
  const HOOK_LINK_SAVED = 'pwss_link_saved';
  const HOOK_LINK_DELETED = 'pwss_link_deleted';

  // Post type root pages.
  const FILTER_ROOT_POST_TYPES = 'pwss_root_post_types';
  const FILTER_ROOT_REWRITE = 'pwss_post_type_root_rewrite';
  const FILTER_ROOT_MENU_CLASSES = 'pwss_post_type_root_menu_classes';
  const HOOK_ROOT_PATHS_CHANGED = 'pwss_root_paths_changed';

  // Default priority, so a theme or plugin filter added later at a higher priority can still override the slug.
  const ROOT_ARGS_PRIORITY = 10;
  // Root page picker on the settings screen: searches pages by title.
  const AJAX_ROOT_PAGE_SEARCH = 'pwss_root_page_search';
  const NONCE_ROOT_PAGE_SEARCH = 'pwss_root_page_search';
  const HANDLE_SETTINGS_JS = 'presswell-site-structure-settings-js';
  const JS_OBJECT_SETTINGS = 'PWSS_SETTINGS';
  const ROOT_PAGE_SEARCH_LIMIT = 20;
  // Title matches ranked before the limit is applied, so top-level pages aren't cut off.
  const ROOT_PAGE_SEARCH_CANDIDATES = 200;
}
