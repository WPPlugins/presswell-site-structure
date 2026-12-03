/**
 * Block editor "Navigation" panel: the page's menu settings, saved with the post through
 * the `pwss_nav` REST field.
 */
(function(wp) {
  'use strict';

  const data = window.PWSS_EDITOR_NAV;

  if (!data || !wp || !wp.plugins || !wp.data) {
    return;
  }

  const el = wp.element.createElement;
  const components = wp.components;
  const Panel = wp.editor && wp.editor.PluginDocumentSettingPanel;
  const i18n = data.i18n;

  if (!Panel) {
    return;
  }

  function format(template, value) {
    return String(template).replace('%s', value);
  }

  function NavigationPanel() {
    const nav = wp.data.useSelect(function(select) {
      return select('core/editor').getEditedPostAttribute(data.field);
    }, []);
    const editPost = wp.data.useDispatch('core/editor').editPost;

    // Null when the user can't edit navigation, or the post type isn't the menu's source.
    if (!nav) {
      return null;
    }

    function update(key, value) {
      const next = Object.assign({}, nav);
      next[key] = value;
      const edit = {};
      edit[data.field] = next;
      editPost(edit);
    }

    function text(key, label, placeholder) {
      return el(components.TextControl, {
        label: label,
        value: nav[key] || '',
        placeholder: placeholder || '',
        onChange: function(value) { update(key, value); },
        __nextHasNoMarginBottom: true,
        __next40pxDefaultSize: true
      });
    }

    return el(Panel, { name: 'pwss-navigation', title: i18n.title, className: 'pwss-editor-nav' },
      el('p', { className: 'components-base-control__help' }, format(i18n.help, data.menuName)),
      el(components.__experimentalVStack || 'div', { spacing: 4 },
        el(components.ToggleControl, {
          label: i18n.hidden,
          help: nav.hidden ? i18n.hiddenHelp : '',
          checked: Boolean(nav.hidden),
          onChange: function(value) { update('hidden', value); },
          __nextHasNoMarginBottom: true
        }),
        text('label', i18n.label, i18n.labelPlaceholder),
        text('attr_title', i18n.attrTitle),
        text('classes', i18n.classes),
        text('url', i18n.url, i18n.urlPlaceholder),
        el(components.ToggleControl, {
          label: i18n.target,
          checked: Boolean(nav.target),
          onChange: function(value) { update('target', value); },
          __nextHasNoMarginBottom: true
        })
      )
    );
  }

  wp.plugins.registerPlugin('pwss-navigation', { render: NavigationPanel });
})(window.wp);
