/**
 * Block editor: the Featured Posts block (a Query Loop variation) and the "Featured"
 * checkbox in the post's summary. The "Featured posts" choice on every Query Loop is in
 * pwss-query-loop.js.
 *
 * The Query Loop stores the choice as `query.pwssFeatured` ('only' or 'exclude'). The
 * editor preview passes it to the REST API, and the front end reads it from the block.
 */
(function(wp) {
  'use strict';

  const data = window.PWSS_FEATURED_EDITOR;

  if (!data || !wp || !wp.blocks || !wp.element) {
    return;
  }

  const el = wp.element.createElement;
  const components = wp.components;
  const i18n = data.i18n;
  const param = data.param;
  const types = data.postTypes || [];
  const VARIATION = 'pwss/featured-posts';

  // ---------------------------------------------------------------------------
  // Featured Posts: a Query Loop limited to featured posts, in their order.

  wp.blocks.registerBlockVariation('core/query', {
    name: VARIATION,
    title: i18n.variationTitle,
    description: i18n.variationDescription,
    icon: 'star-filled',
    category: 'theme',
    keywords: ['featured', 'highlight', 'pinned'],
    isActive: ['namespace'],
    scope: ['inserter', 'transform'],
    attributes: {
      namespace: VARIATION,
      query: (function() {
        const query = {
          perPage: 3,
          pages: 0,
          offset: 0,
          postType: types.length ? types[0].name : 'post',
          order: 'desc',
          orderBy: 'date',
          author: '',
          search: '',
          exclude: [],
          sticky: '',
          inherit: false
        };
        query[param] = 'only';
        return query;
      })()
    },
    // The order comes from the Featured screen, so the Query Loop's order control is hidden.
    allowedControls: ['postType', 'taxQuery', 'author'],
    innerBlocks: [
      ['core/post-template', {}, [
        ['core/post-featured-image', { isLink: true }],
        ['core/post-title', { isLink: true }],
        ['core/post-excerpt']
      ]],
      ['core/query-no-results', {}, [
        ['core/paragraph', { content: i18n.noResults }]
      ]]
    ]
  });

  // ---------------------------------------------------------------------------
  // "Featured" checkbox in the post's summary, saved with the post (`pwss_featured`).

  const StatusInfo = wp.editor && wp.editor.PluginPostStatusInfo;

  if (!data.editing || !StatusInfo || !wp.plugins || !wp.data) {
    return;
  }

  function FeaturedCheckbox() {
    const featured = wp.data.useSelect(function(select) {
      return select('core/editor').getEditedPostAttribute(data.field);
    }, []);
    const editPost = wp.data.useDispatch('core/editor').editPost;

    // Null when the user can't feature this post.
    if (featured === null || featured === undefined) {
      return null;
    }

    return el(StatusInfo, { className: 'pwss-featured-status' },
      el(components.CheckboxControl, {
        label: i18n.checkbox,
        help: data.limit === 1 && !featured ? i18n.replaceHelp : '',
        checked: Boolean(featured),
        onChange: function(value) {
          const edit = {};
          edit[data.field] = value;
          editPost(edit);
        },
        __nextHasNoMarginBottom: true
      })
    );
  }

  wp.plugins.registerPlugin('pwss-featured', { render: FeaturedCheckbox });
})(window.wp);
