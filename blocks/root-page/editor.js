/**
 * Root Page block editor: inner blocks shown with the root page as their post, so Post
 * Title and Post Content preview the page an archive will show.
 *
 * Which page: the post type chosen in the sidebar, or the one the template is for
 * (archive-person, home, single-person), or the post type being edited.
 */
(function(wp) {
  'use strict';

  const el = wp.element.createElement;
  const __ = wp.i18n.__;
  const sprintf = wp.i18n.sprintf;
  const blockEditor = wp.blockEditor;
  const components = wp.components;
  const data = window.PWSS_STRUCTURE_BLOCKS || { roots: [], trees: [] };
  const TEMPLATE = [['core/post-title', { level: 1 }], ['core/post-content']];

  const icon = el('svg', { xmlns: 'http://www.w3.org/2000/svg', viewBox: '0 0 24 24', width: 24, height: 24 },
    el('path', { d: 'M4 4h16v6H4zm2 2v2h12V6zM4 12h7v8H4zm9 0h7v2h-7zm0 4h7v2h-7z' })
  );

  // archive-person → person, home or index → post, single-person → person.
  function postTypeFromTemplate(slug) {
    if (!slug) {
      return '';
    }

    if (slug === 'home' || slug === 'index' || slug === 'archive') {
      return 'post';
    }

    const match = /^(?:archive|single)-(.+)$/.exec(slug);

    return match ? match[1] : '';
  }

  function Edit(props) {
    const attributes = props.attributes;
    const setAttributes = props.setAttributes;
    const editedType = wp.data.useSelect(function(select) {
      const editor = select('core/editor');
      return editor && editor.getCurrentPostType ? editor.getCurrentPostType() : '';
    }, []);
    const previewType = attributes.postType || postTypeFromTemplate(props.context.templateSlug) || editedType;
    const root = data.roots.filter(function(entry) { return entry.postType === previewType; })[0] || null;
    const Tag = attributes.tagName || 'div';
    const innerProps = blockEditor.useInnerBlocksProps(blockEditor.useBlockProps({ className: 'pwss-root-page' }), { template: TEMPLATE });

    const options = [{ value: '', label: __('The post type being shown', 'presswell-site-structure') }].concat(data.roots.map(function(entry) {
      /* translators: 1: post type label, 2: root page title. */
      return { value: entry.postType, label: sprintf(__('%1$s (%2$s)', 'presswell-site-structure'), entry.label, entry.pageTitle) };
    }));

    const content = root
      ? el(blockEditor.BlockContextProvider, { value: { postId: root.pageId, postType: 'page' } }, el(Tag, innerProps))
      : el(Tag, innerProps);

    return el(wp.element.Fragment, {},
      el(blockEditor.InspectorControls, {},
        el(components.PanelBody, { title: __('Root page', 'presswell-site-structure') },
          el(components.SelectControl, {
            label: __('Show the root page of', 'presswell-site-structure'),
            value: attributes.postType,
            options: options,
            help: root
              /* translators: %s: page title. */
              ? sprintf(__('Previewing “%s”. On the site, it shows the root page of the archive or post being viewed, and nothing where there is none.', 'presswell-site-structure'), root.pageTitle)
              : __('On the site, it shows the root page of the archive or post being viewed, and nothing where there is none. Assign root pages under Settings › Site Structure › Post Types.', 'presswell-site-structure'),
            onChange: function(next) { setAttributes({ postType: next }); },
            __nextHasNoMarginBottom: true,
            __next40pxDefaultSize: true
          })
        )
      ),
      el(blockEditor.InspectorControls, { group: 'advanced' },
        el(components.SelectControl, {
          label: __('HTML element', 'presswell-site-structure'),
          value: attributes.tagName,
          options: ['div', 'section', 'header', 'aside'].map(function(tag) { return { value: tag, label: '<' + tag + '>' }; }),
          onChange: function(next) { setAttributes({ tagName: next }); },
          __nextHasNoMarginBottom: true,
          __next40pxDefaultSize: true
        })
      ),
      content
    );
  }

  wp.blocks.registerBlockType('presswell/root-page', {
    icon: icon,
    edit: Edit,
    save: function() {
      return el(blockEditor.InnerBlocks.Content);
    }
  });
})(window.wp);
