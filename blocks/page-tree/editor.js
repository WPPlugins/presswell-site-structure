/**
 * Page Tree block editor: options in the sidebar and a preview rendered on the server
 * for the page being edited (a template has no current page, so it shows the top level).
 */
(function(wp) {
  'use strict';

  const el = wp.element.createElement;
  const __ = wp.i18n.__;
  const blockEditor = wp.blockEditor;
  const components = wp.components;
  const ServerSideRender = wp.serverSideRender;
  const data = window.PWSS_STRUCTURE_BLOCKS || { roots: [], trees: [] };

  const icon = el('svg', { xmlns: 'http://www.w3.org/2000/svg', viewBox: '0 0 24 24', width: 24, height: 24 },
    el('path', { d: 'M4 4h6v4H4zm4 6h6v4H8zm0 6h6v4H8zM6 8h1v10h2v1H6z' })
  );

  function toggle(label, checked, onChange, help) {
    return el(components.ToggleControl, { label: label, help: help || '', checked: checked, onChange: onChange, __nextHasNoMarginBottom: true });
  }

  function Edit(props) {
    const attributes = props.attributes;
    const setAttributes = props.setAttributes;
    const postType = attributes.postType || 'page';
    const editor = wp.data.useSelect(function(select) {
      const store = select('core/editor');

      return {
        postId: store && store.getCurrentPostId ? store.getCurrentPostId() : 0,
        pages: attributes.source === 'children' ? select('core').getEntityRecords('postType', postType, { per_page: 100, orderby: 'title', order: 'asc', _fields: 'id,title,parent' }) : null
      };
    }, [attributes.source, postType]);
    const blockProps = blockEditor.useBlockProps();
    const urlQueryArgs = typeof editor.postId === 'number' && editor.postId > 0 ? { post_id: editor.postId } : {};

    const pageOptions = [{ value: 0, label: __('The current page', 'presswell-site-structure') }].concat((editor.pages || []).map(function(page) {
      return { value: page.id, label: (page.title && page.title.rendered) || ('#' + page.id) };
    }));

    const controls = [
      data.trees.length > 1 ? el(components.SelectControl, {
        key: 'postType',
        label: __('Tree', 'presswell-site-structure'),
        value: postType,
        options: data.trees.map(function(tree) { return { value: tree.postType, label: tree.label }; }),
        onChange: function(next) { setAttributes({ postType: next, pageId: 0 }); },
        __nextHasNoMarginBottom: true,
        __next40pxDefaultSize: true
      }) : null,
      el(components.SelectControl, {
        key: 'source',
        label: __('Show', 'presswell-site-structure'),
        value: attributes.source,
        options: [
          { value: 'section', label: __('The current section', 'presswell-site-structure') },
          { value: 'children', label: __('A page’s children', 'presswell-site-structure') },
          { value: 'site', label: __('The whole tree (site map)', 'presswell-site-structure') }
        ],
        help: attributes.source === 'section' ? __('The branch under the current page’s top-level page. People, events, and other types with a root page use its branch.', 'presswell-site-structure') : '',
        onChange: function(next) { setAttributes({ source: next }); },
        __nextHasNoMarginBottom: true,
        __next40pxDefaultSize: true
      }),
      attributes.source === 'children' ? el(components.SelectControl, {
        key: 'pageId',
        label: __('Page', 'presswell-site-structure'),
        value: attributes.pageId,
        options: pageOptions,
        onChange: function(next) { setAttributes({ pageId: parseInt(next, 10) || 0 }); },
        __nextHasNoMarginBottom: true,
        __next40pxDefaultSize: true
      }) : null,
      el(components.RangeControl, {
        key: 'depth',
        label: __('Levels', 'presswell-site-structure'),
        help: __('0 shows every level.', 'presswell-site-structure'),
        value: attributes.depth,
        min: 0,
        max: 6,
        onChange: function(next) { setAttributes({ depth: next || 0 }); },
        __nextHasNoMarginBottom: true,
        __next40pxDefaultSize: true
      }),
      el(components.SelectControl, {
        key: 'expand',
        label: __('Open branches', 'presswell-site-structure'),
        value: attributes.expand,
        options: [
          { value: 'all', label: __('All', 'presswell-site-structure') },
          { value: 'current', label: __('Only the current page’s', 'presswell-site-structure') }
        ],
        onChange: function(next) { setAttributes({ expand: next }); },
        __nextHasNoMarginBottom: true,
        __next40pxDefaultSize: true
      }),
      attributes.source !== 'site' ? toggle(__('Show the parent page above the list', 'presswell-site-structure'), attributes.showParent, function(next) { setAttributes({ showParent: next }); }) : null,
      toggle(__('Use menu labels', 'presswell-site-structure'), attributes.useNavLabels, function(next) { setAttributes({ useNavLabels: next }); }),
      toggle(__('Leave out pages hidden in the menu', 'presswell-site-structure'), attributes.excludeNavHidden, function(next) { setAttributes({ excludeNavHidden: next }); }),
      el(components.TextControl, {
        key: 'label',
        label: __('Accessible name', 'presswell-site-structure'),
        help: __('Read by screen readers. Defaults to the parent page’s title.', 'presswell-site-structure'),
        value: attributes.label,
        onChange: function(next) { setAttributes({ label: next }); },
        __nextHasNoMarginBottom: true,
        __next40pxDefaultSize: true
      })
    ];

    return el(wp.element.Fragment, {},
      el(blockEditor.InspectorControls, {},
        el(components.PanelBody, { title: __('Pages', 'presswell-site-structure') },
          el(components.__experimentalVStack || 'div', { spacing: 4 }, controls)
        )
      ),
      el('div', blockProps,
        el(components.Disabled, {},
          el(ServerSideRender, {
            block: 'presswell/page-tree',
            attributes: attributes,
            urlQueryArgs: urlQueryArgs,
            skipBlockSupportAttributes: true,
            EmptyResponsePlaceholder: function() {
              return el('p', { className: 'pwss-page-tree__empty' }, __('No pages to show here. With “A page’s children”, choose a page that has children.', 'presswell-site-structure'));
            }
          })
        )
      )
    );
  }

  wp.blocks.registerBlockType('presswell/page-tree', {
    icon: icon,
    edit: Edit,
    save: function() {
      return null;
    }
  });
})(window.wp);
