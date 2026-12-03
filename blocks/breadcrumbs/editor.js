/**
 * Breadcrumbs block editor: options in the sidebar and a sample trail. The real trail
 * depends on the page a visitor is on, so it's rendered on the server.
 */
(function(wp) {
  'use strict';

  const el = wp.element.createElement;
  const __ = wp.i18n.__;
  const blockEditor = wp.blockEditor;
  const components = wp.components;
  const defaults = window.PWSS_BREADCRUMBS_BLOCK || { separator: '›', showHome: true, homeLabel: 'Home', linkCurrent: false };

  const icon = el('svg', { xmlns: 'http://www.w3.org/2000/svg', viewBox: '0 0 24 24', width: 24, height: 24 },
    el('path', { d: 'M3 11h4v2H3zm7 0h4v2h-4zm7 0h4v2h-4zM8.5 9l2 3-2 3H7l2-3-2-3zm7 0l2 3-2 3H14l2-3-2-3z' })
  );

  function value(attribute, fallback) {
    return attribute === undefined || attribute === null ? fallback : attribute;
  }

  function Edit(props) {
    const attributes = props.attributes;
    const setAttributes = props.setAttributes;
    const separator = value(attributes.separator, defaults.separator);
    const showHome = value(attributes.showHome, defaults.showHome);
    const linkCurrent = value(attributes.linkCurrent, defaults.linkCurrent);
    const labels = [];

    if (showHome) {
      labels.push(attributes.homeLabel || defaults.homeLabel);
    }

    labels.push(__('Parent page', 'presswell-site-structure'));

    if (attributes.showCurrent) {
      labels.push(__('Current page', 'presswell-site-structure'));
    }

    const items = labels.map(function(label, index) {
      const isLast = index === labels.length - 1;
      const isCurrent = attributes.showCurrent && isLast;
      const content = isCurrent && !linkCurrent
        ? el('span', { 'aria-current': 'page' }, label)
        : el('a', { href: '#', onClick: function(event) { event.preventDefault(); } }, label);

      return el('li', { key: index, className: 'pwss-breadcrumbs__item' + (isCurrent ? ' is-current' : '') },
        content,
        !isLast && separator !== '' ? el('span', { className: 'pwss-breadcrumbs__separator', 'aria-hidden': 'true' }, separator) : null
      );
    });

    return el(wp.element.Fragment, {},
      el(blockEditor.InspectorControls, {},
        el(components.PanelBody, { title: __('Trail', 'presswell-site-structure') },
          el(components.TextControl, {
            label: __('Separator', 'presswell-site-structure'),
            help: __('Leave empty to use the site setting. Use a space for none, and add one with CSS.', 'presswell-site-structure'),
            value: attributes.separator === undefined ? '' : attributes.separator,
            placeholder: defaults.separator,
            onChange: function(next) { setAttributes({ separator: next === '' ? undefined : next }); },
            __nextHasNoMarginBottom: true,
            __next40pxDefaultSize: true
          }),
          el(components.ToggleControl, {
            label: __('Start with Home', 'presswell-site-structure'),
            checked: showHome,
            onChange: function(next) { setAttributes({ showHome: next }); },
            __nextHasNoMarginBottom: true
          }),
          showHome ? el(components.TextControl, {
            label: __('Home label', 'presswell-site-structure'),
            value: attributes.homeLabel,
            placeholder: defaults.homeLabel,
            onChange: function(next) { setAttributes({ homeLabel: next }); },
            __nextHasNoMarginBottom: true,
            __next40pxDefaultSize: true
          }) : null,
          el(components.ToggleControl, {
            label: __('End with the current page', 'presswell-site-structure'),
            checked: attributes.showCurrent,
            onChange: function(next) { setAttributes({ showCurrent: next }); },
            __nextHasNoMarginBottom: true
          }),
          attributes.showCurrent ? el(components.ToggleControl, {
            label: __('Link the current page', 'presswell-site-structure'),
            checked: linkCurrent,
            onChange: function(next) { setAttributes({ linkCurrent: next }); },
            __nextHasNoMarginBottom: true
          }) : null
        )
      ),
      el('nav', blockEditor.useBlockProps({ className: 'pwss-breadcrumbs', 'aria-label': __('Breadcrumb', 'presswell-site-structure') }),
        el('ol', {}, items)
      )
    );
  }

  wp.blocks.registerBlockType('presswell/breadcrumbs', {
    icon: icon,
    edit: Edit,
    save: function() {
      return null;
    }
  });
})(window.wp);
