/**
 * Previous / Next Page block editor: options in the sidebar and a preview rendered on
 * the server for the page being edited, or a sample in templates.
 */
(function(wp) {
  'use strict';

  const el = wp.element.createElement;
  const __ = wp.i18n.__;
  const blockEditor = wp.blockEditor;
  const components = wp.components;
  const ServerSideRender = wp.serverSideRender;

  const icon = el('svg', { xmlns: 'http://www.w3.org/2000/svg', viewBox: '0 0 24 24', width: 24, height: 24 },
    el('path', { d: 'M3 12l5-5v3h4v4H8v3zm18 0l-5 5v-3h-4v-4h4V7z' })
  );

  function Sample(props) {
    const attributes = props.attributes;
    const link = function(className, label, title) {
      return el('a', { className: className, href: '#', onClick: function(event) { event.preventDefault(); } },
        el('span', { className: 'pwss-page-navigation__label' }, label),
        attributes.showTitles ? el('span', { className: 'pwss-page-navigation__title' }, title) : null
      );
    };

    return el('nav', { className: 'pwss-page-navigation' },
      link('pwss-page-navigation__previous', attributes.previousLabel || __('Previous', 'presswell-site-structure'), __('Previous page', 'presswell-site-structure')),
      link('pwss-page-navigation__next', attributes.nextLabel || __('Next', 'presswell-site-structure'), __('Next page', 'presswell-site-structure'))
    );
  }

  function Edit(props) {
    const attributes = props.attributes;
    const setAttributes = props.setAttributes;
    const editedId = wp.data.useSelect(function(select) {
      const store = select('core/editor');
      return store && store.getCurrentPostId ? store.getCurrentPostId() : 0;
    }, []);
    // Inside a Query Loop, the loop's post; otherwise the post being edited.
    const postId = props.context.postId || (typeof editedId === 'number' ? editedId : 0);
    const blockProps = blockEditor.useBlockProps();

    function text(key, label) {
      return el(components.TextControl, {
        label: label,
        value: attributes[key],
        placeholder: key === 'previousLabel' ? __('Previous', 'presswell-site-structure') : __('Next', 'presswell-site-structure'),
        onChange: function(next) { const change = {}; change[key] = next; setAttributes(change); },
        __nextHasNoMarginBottom: true,
        __next40pxDefaultSize: true
      });
    }

    return el(wp.element.Fragment, {},
      el(blockEditor.InspectorControls, {},
        el(components.PanelBody, { title: __('Links', 'presswell-site-structure') },
          el(components.__experimentalVStack || 'div', { spacing: 4 },
            el(components.SelectControl, {
              label: __('Go through', 'presswell-site-structure'),
              value: attributes.scope,
              options: [
                { value: 'siblings', label: __('Pages with the same parent', 'presswell-site-structure') },
                { value: 'tree', label: __('The whole tree, top to bottom', 'presswell-site-structure') }
              ],
              help: attributes.scope === 'tree' ? __('Like a book: a page, then its children, then its next sibling.', 'presswell-site-structure') : '',
              onChange: function(next) { setAttributes({ scope: next }); },
              __nextHasNoMarginBottom: true,
              __next40pxDefaultSize: true
            }),
            text('previousLabel', __('Previous label', 'presswell-site-structure')),
            text('nextLabel', __('Next label', 'presswell-site-structure')),
            el(components.ToggleControl, { label: __('Show page titles', 'presswell-site-structure'), checked: attributes.showTitles, onChange: function(next) { setAttributes({ showTitles: next }); }, __nextHasNoMarginBottom: true }),
            el(components.ToggleControl, { label: __('Use menu labels', 'presswell-site-structure'), checked: attributes.useNavLabels, onChange: function(next) { setAttributes({ useNavLabels: next }); }, __nextHasNoMarginBottom: true }),
            el(components.ToggleControl, { label: __('Skip pages hidden in the menu', 'presswell-site-structure'), checked: attributes.excludeNavHidden, onChange: function(next) { setAttributes({ excludeNavHidden: next }); }, __nextHasNoMarginBottom: true })
          )
        )
      ),
      el('div', blockProps,
        postId ? el(components.Disabled, {},
          el(ServerSideRender, {
            block: 'presswell/page-navigation',
            attributes: attributes,
            urlQueryArgs: { post_id: postId },
            skipBlockSupportAttributes: true,
            EmptyResponsePlaceholder: function() { return el(Sample, { attributes: attributes }); }
          })
        ) : el(Sample, { attributes: attributes })
      )
    );
  }

  wp.blocks.registerBlockType('presswell/page-navigation', {
    icon: icon,
    edit: Edit,
    save: function() {
      return null;
    }
  });
})(window.wp);
