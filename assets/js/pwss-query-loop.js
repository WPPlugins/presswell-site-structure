/**
 * Query Loop panel: "Order" (the tree order, or the post order within one term) and
 * "Featured posts" (include, only, or leave out).
 *
 * Choices are stored in the block's query as `pwssOrder` and `pwssFeatured`. The editor
 * passes extra query keys to the REST API, so the preview uses them too.
 */
(function(wp) {
  'use strict';

  const data = window.PWSS_QUERY_LOOP;

  if (!data || !wp || !wp.hooks || !wp.compose || !wp.blockEditor || !wp.element) {
    return;
  }

  const el = wp.element.createElement;
  const components = wp.components;
  const i18n = data.i18n;
  const termTaxonomies = data.termTaxonomies || {};

  // The one term the loop is limited to, in a taxonomy with a post order: or null.
  function singleOrderedTerm(query) {
    const include = (query.taxQuery && (query.taxQuery.include || query.taxQuery)) || {};
    const exclude = (query.taxQuery && query.taxQuery.exclude) || {};
    const chosen = Object.keys(include).filter(function(taxonomy) {
      return Array.isArray(include[taxonomy]) && include[taxonomy].length;
    });
    const excluded = Object.keys(exclude).some(function(taxonomy) {
      return Array.isArray(exclude[taxonomy]) && exclude[taxonomy].length;
    });

    if (excluded || chosen.length !== 1 || include[chosen[0]].length !== 1) {
      return null;
    }

    const types = termTaxonomies[chosen[0]];

    return types && types.indexOf(query.postType || 'post') !== -1 ? chosen[0] : null;
  }

  const withSiteStructureControls = wp.compose.createHigherOrderComponent(function(BlockEdit) {
    return function(props) {
      const query = props.attributes && props.attributes.query;

      if (props.name !== 'core/query' || !query || query.inherit) {
        return el(BlockEdit, props);
      }

      const postType = query.postType || 'post';
      const featuredOn = (data.featuredTypes || []).indexOf(postType) !== -1;
      const featured = featuredOn ? (query[data.featuredParam] || '') : '';
      const treeOn = (data.treeTypes || []).indexOf(postType) !== -1;
      const termTaxonomy = singleOrderedTerm(query);
      const termPossible = Object.keys(termTaxonomies).some(function(taxonomy) {
        return termTaxonomies[taxonomy].indexOf(postType) !== -1;
      });
      const order = query[data.orderParam] || '';

      function setQuery(key, value) {
        const next = Object.assign({}, query);

        if (value) {
          next[key] = value;
        } else {
          delete next[key];
        }

        props.setAttributes({ query: next });
      }

      const controls = [];

      // Featured posts come in their own order, so "Order" is hidden for them.
      if ((treeOn || termPossible) && featured !== 'only') {
        const options = [{ value: '', label: i18n.orderDefault }];
        let help = '';

        if (treeOn) {
          options.push({ value: 'tree', label: i18n.orderTree });
        }

        if (termPossible) {
          options.push({ value: 'term', label: i18n.orderTerm });
        }

        if (order === 'tree') {
          help = i18n.orderTreeHelp;
        } else if (order === 'term') {
          help = termTaxonomy ? i18n.orderTermHelp : i18n.orderTermNeedsTerm;
        }

        controls.push(el(components.SelectControl, {
          key: 'order',
          label: i18n.order,
          value: order,
          options: options,
          help: help,
          onChange: function(value) { setQuery(data.orderParam, value); },
          __nextHasNoMarginBottom: true,
          __next40pxDefaultSize: true
        }));
      }

      if (featuredOn) {
        controls.push(el(components.SelectControl, {
          key: 'featured',
          label: i18n.featured,
          value: featured,
          options: [
            { value: '', label: i18n.include },
            { value: 'only', label: i18n.only },
            { value: 'exclude', label: i18n.leaveOut }
          ],
          help: featured === 'only' ? i18n.onlyHelp : '',
          onChange: function(value) { setQuery(data.featuredParam, value); },
          __nextHasNoMarginBottom: true,
          __next40pxDefaultSize: true
        }));
      }

      if (!controls.length) {
        return el(BlockEdit, props);
      }

      return el(wp.element.Fragment, {},
        el(BlockEdit, props),
        el(wp.blockEditor.InspectorControls, {},
          el(components.PanelBody, { title: i18n.panel, initialOpen: Boolean(order || featured) },
            el(components.__experimentalVStack || 'div', { spacing: 4 }, controls)
          )
        )
      );
    };
  }, 'withPwssQueryLoopControls');

  wp.hooks.addFilter('editor.BlockEdit', 'pwss/query-loop-controls', withSiteStructureControls);
})(window.wp);
