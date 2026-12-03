/**
 * Page tree: renders the skeleton, handles expand/collapse, search, drag and keyboard
 * moves, and saves one move at a time.
 */
(function() {
  'use strict';

  const data = window.PWSS_TREE_DATA;
  const container = document.getElementById('pwss-tree');

  if (!data || !container) {
    return;
  }

  const i18n = data.i18n || {};
  const wrap = container.closest('.pwss-tree-wrap');
  const searchInput = wrap.querySelector('.pwss-tree-search');
  const statusSelect = wrap.querySelector('.pwss-tree-status');
  const statusText = wrap.querySelector('.pwss-tree-status-text');
  const noticeBox = wrap.querySelector('.pwss-tree-notice');
  const moveDialog = wrap.querySelector('.pwss-move-dialog');
  const showHiddenLabel = wrap.querySelector('.pwss-tree-show-hidden');
  const showHiddenToggle = wrap.querySelector('.pwss-tree-show-hidden-toggle');

  const FLAGS = Object.assign({ password: 1, link: 2, navHidden: 4, orphan: 8, treeHidden: 16 }, data.flags || {});
  const INDENT = 24;
  const DRAG_THRESHOLD = 4;
  const HOVER_EXPAND_MS = 600;
  const SCROLL_EDGE = 48;

  const nodes = new Map();
  const childrenOf = new Map();
  const details = new Map();
  const pendingDetails = new Set();
  let expanded = new Set((data.expanded || []).map(Number));
  let visible = [];
  let matches = null;
  let focusedId = 0;
  let saveQueue = Promise.resolve();
  let toggleTimer = 0;
  let detailsTimer = 0;
  let noticeTimer = 0;
  let list = null;
  let indicator = null;
  // Rendered row elements by ID, with the signature they were built from, so a render
  // only rebuilds rows that changed and leaves the rest of the list alone.
  const rowCache = new Map();
  let drag = null;
  let actionsMenu = null;
  let actionsFor = 0;
  const actionProviders = [];
  // Row buttons from row details (`info.buttons`), handled by companion scripts by key.
  const buttonHandlers = new Map();
  const selected = new Set();
  const selectionListeners = [];
  let lastSelected = 0;
  // Rows hidden in the tree (and their branches) stay out of view unless this is on.
  let showHidden = false;

  // ---------------------------------------------------------------------------
  // Helpers

  function format(template) {
    const args = Array.prototype.slice.call(arguments, 1);
    let index = 0;

    return String(template).replace(/%(\d+\$)?[sd]/g, function(match, position) {
      const value = position ? args[parseInt(position, 10) - 1] : args[index++];
      return value === undefined ? '' : String(value);
    });
  }

  function speak(message) {
    if (window.wp && wp.a11y && typeof wp.a11y.speak === 'function') {
      wp.a11y.speak(message);
    }
  }

  function el(tag, className, text) {
    const node = document.createElement(tag);

    if (className) {
      node.className = className;
    }

    if (text !== undefined && text !== null) {
      node.textContent = text;
    }

    return node;
  }

  function isLink(id) {
    const node = nodes.get(id);

    return Boolean(node && (node.flags & FLAGS.link));
  }

  // Whether a node, or one of its ancestors, is hidden in the tree.
  function isTreeHidden(id) {
    let current = nodes.get(id);

    while (current) {
      if (current.flags & FLAGS.treeHidden) {
        return true;
      }
      current = current.parent ? nodes.get(current.parent) : null;
    }

    return false;
  }

  function countTreeHidden() {
    let count = 0;
    nodes.forEach(function(node) {
      if (node.flags & FLAGS.treeHidden) {
        count++;
      }
    });

    return count;
  }

  function updateShowHidden() {
    if (!showHiddenLabel) {
      return;
    }

    const count = countTreeHidden();
    showHiddenLabel.hidden = count === 0 && !showHidden;
    showHiddenLabel.querySelector('.pwss-tree-show-hidden-label').textContent = format(i18n.showHidden || 'Show hidden (%d)', count);
  }

  function openRow(id) {
    container.dispatchEvent(new CustomEvent('pwss:open', { bubbles: true, detail: { id: id } }));
  }

  // Titles can hold entities (`&quot;`, `&amp;`) that core's list table lets the browser
  // decode; the tree sets text, so decode them here.
  const entityDecoder = document.createElement('textarea');

  function decodeEntities(text) {
    if (text.indexOf('&') === -1) {
      return text;
    }

    entityDecoder.innerHTML = text;
    return entityDecoder.value;
  }

  function titleOf(id) {
    const node = nodes.get(id);
    const title = node ? decodeEntities(node.title).trim() : '';

    return title === '' ? i18n.noTitle : title;
  }

  function getChildren(id) {
    return childrenOf.get(id) || [];
  }

  function depthOf(id) {
    let depth = 0;
    let current = nodes.get(id);

    while (current && current.parent !== 0) {
      depth++;
      current = nodes.get(current.parent);
    }

    return depth;
  }

  function subtreeHeight(id) {
    let height = 0;
    let level = [id];

    while (level.length) {
      height++;
      let next = [];
      level.forEach(function(current) {
        next = next.concat(getChildren(current));
      });
      level = next;
    }

    return height;
  }

  function isInside(id, ancestorId) {
    let current = nodes.get(id);

    while (current) {
      if (current.id === ancestorId) {
        return true;
      }
      current = current.parent ? nodes.get(current.parent) : null;
    }

    return false;
  }

  function showNotice(message, type, action) {
    window.clearTimeout(noticeTimer);
    noticeBox.classList.remove('hidden', 'notice-error', 'notice-success', 'notice-warning');
    noticeBox.classList.add(type === 'success' ? 'notice-success' : (type === 'warning' ? 'notice-warning' : 'notice-error'));

    const paragraph = noticeBox.querySelector('p');
    paragraph.textContent = message;

    if (action) {
      const button = el('button', 'button-link pwss-notice-action', action.label);
      button.type = 'button';
      button.addEventListener('click', function() {
        hideNotice();
        action.run();
      });
      paragraph.appendChild(document.createTextNode(' '));
      paragraph.appendChild(button);
    }

    speak(message);

    if (type === 'success') {
      noticeTimer = window.setTimeout(hideNotice, action ? 10000 : 4000);
    }
  }

  function hideNotice() {
    noticeBox.classList.add('hidden');
  }

  function setStatus(message) {
    statusText.textContent = message || '';
  }

  // ---------------------------------------------------------------------------
  // Requests

  function request(action, params, payload, nonce) {
    const body = new URLSearchParams();
    body.set('action', action);
    body.set('nonce', nonce || data.nonce);
    // The post type, or for term trees the taxonomy.
    const context = data.context || { post_type: data.postType };
    Object.keys(context).forEach(function(key) {
      body.set(key, context[key]);
    });

    Object.keys(params || {}).forEach(function(key) {
      body.set(key, params[key]);
    });

    let url = data.ajaxUrl;
    const options = { credentials: 'same-origin' };

    if (payload !== undefined) {
      body.set('payload', JSON.stringify(payload));
      options.method = 'POST';
      options.body = body;
    } else {
      url += (url.indexOf('?') === -1 ? '?' : '&') + body.toString();
    }

    return fetch(url, options).then(function(response) {
      return response.json().catch(function() {
        return { success: false, data: { message: response.statusText } };
      }).then(function(json) {
        json = json || {};
        json.status = response.status;

        if (!json.success) {
          const error = new Error((json.data && json.data.message) || i18n.saveFailed);
          error.status = response.status;
          error.data = json.data || {};
          throw error;
        }

        return json.data;
      });
    });
  }

  // ---------------------------------------------------------------------------
  // Model

  function build(skeleton) {
    const columns = skeleton.columns;
    const index = {};
    columns.forEach(function(name, position) {
      index[name] = position;
    });

    nodes.clear();
    childrenOf.clear();
    childrenOf.set(0, []);

    skeleton.rows.forEach(function(row) {
      const node = {
        id: row[index.id],
        parent: row[index.parent],
        order: row[index.order],
        title: row[index.title],
        status: row[index.status],
        author: row[index.author],
        flags: row[index.flags]
      };

      nodes.set(node.id, node);
    });

    // Rows arrive in display order, so pushing keeps each sibling list sorted.
    skeleton.rows.forEach(function(row) {
      const id = row[index.id];
      const parent = nodes.get(id).parent;

      if (!childrenOf.has(parent)) {
        childrenOf.set(parent, []);
      }
      childrenOf.get(parent).push(id);
    });

    expanded.forEach(function(id) {
      if (!nodes.has(id)) {
        expanded.delete(id);
      }
    });

    let pruned = false;
    selected.forEach(function(id) {
      if (!nodes.has(id)) {
        selected.delete(id);
        pruned = true;
      }
    });

    if (pruned) {
      notifySelection();
    }
  }

  function load() {
    container.setAttribute('aria-busy', 'true');

    return request(data.actions.load, {}).then(function(skeleton) {
      build(skeleton);
      container.setAttribute('aria-busy', 'false');
      render();
    }).catch(function(error) {
      container.setAttribute('aria-busy', 'false');
      container.textContent = '';
      container.appendChild(el('p', 'pwss-tree-empty', i18n.loadFailed + ' ' + error.message));
    });
  }

  function computeMatches() {
    const query = searchInput.value.trim().toLowerCase();
    const status = statusSelect.value;

    if (query === '' && status === '') {
      return null;
    }

    const found = new Set();
    const include = new Set();

    nodes.forEach(function(node) {
      if (status !== '' && node.status !== status) {
        return;
      }

      if (!showHidden && isTreeHidden(node.id)) {
        return;
      }

      if (query !== '' && titleOf(node.id).toLowerCase().indexOf(query) === -1) {
        return;
      }

      found.add(node.id);

      let current = node;
      while (current && !include.has(current.id)) {
        include.add(current.id);
        current = current.parent ? nodes.get(current.parent) : null;
      }
    });

    return { query: query, found: found, include: include };
  }

  function computeVisible() {
    const rows = [];

    function walk(parent, level) {
      getChildren(parent).forEach(function(id) {
        if (matches && !matches.include.has(id)) {
          return;
        }

        if (!showHidden && (nodes.get(id).flags & FLAGS.treeHidden)) {
          return;
        }

        rows.push({ id: id, level: level });

        const open = matches ? true : expanded.has(id);
        if (open && getChildren(id).length) {
          walk(id, level + 1);
        }
      });
    }

    walk(0, 0);

    return rows;
  }

  // ---------------------------------------------------------------------------
  // Rendering

  function appendHighlighted(target, text) {
    const query = matches ? matches.query : '';

    if (query === '') {
      target.appendChild(document.createTextNode(text));
      return;
    }

    const lower = text.toLowerCase();
    let position = 0;
    let found = lower.indexOf(query);

    while (found !== -1) {
      target.appendChild(document.createTextNode(text.slice(position, found)));
      target.appendChild(el('mark', '', text.slice(found, found + query.length)));
      position = found + query.length;
      found = lower.indexOf(query, position);
    }

    target.appendChild(document.createTextNode(text.slice(position)));
  }

  function renderRow(row) {
    const node = nodes.get(row.id);
    const kids = getChildren(row.id);
    const siblings = getChildren(node.parent);
    const open = matches ? true : expanded.has(row.id);
    const item = el('li', 'pwss-row');

    item.setAttribute('role', 'treeitem');
    item.setAttribute('aria-level', String(row.level + 1));
    item.setAttribute('aria-setsize', String(siblings.length));
    item.setAttribute('aria-posinset', String(siblings.indexOf(row.id) + 1));
    item.tabIndex = row.id === focusedId ? 0 : -1;
    item.dataset.id = String(row.id);
    item.style.setProperty('--pwss-level', String(row.level));

    if (kids.length) {
      item.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    item.classList.add('is-' + node.status);

    if (node.flags & FLAGS.link) {
      item.classList.add('is-link');
    }

    if (node.flags & (FLAGS.navHidden | FLAGS.orphan)) {
      item.classList.add('is-nav-hidden');
    }

    if (node.flags & FLAGS.treeHidden) {
      item.classList.add('is-tree-hidden');
    }

    if (matches && matches.found.has(row.id)) {
      item.classList.add('is-match');
    }

    if (drag && drag.active && drag.subtree.has(row.id)) {
      item.classList.add('is-dragging');
    }

    // The select column; link rows keep an empty cell so the column stays continuous.
    if (data.selectable !== false) {
      const selectCell = el('span', 'pwss-row-select');
      if (!(node.flags & FLAGS.link)) {
        const check = el('input', 'pwss-row-check');
        check.type = 'checkbox';
        check.tabIndex = -1;
        check.checked = selected.has(row.id);
        check.setAttribute('aria-label', format(i18n.select, titleOf(row.id)));
        selectCell.appendChild(check);
        item.setAttribute('aria-selected', selected.has(row.id) ? 'true' : 'false');
      }
      item.appendChild(selectCell);
    }

    const indentFrom = item.children.length;

    if (kids.length) {
      const toggle = el('button', 'pwss-row-toggle dashicons ' + (open ? 'dashicons-arrow-down-alt2' : 'dashicons-arrow-right-alt2'));
      toggle.type = 'button';
      toggle.tabIndex = -1;
      toggle.setAttribute('aria-label', (open ? i18n.collapse : i18n.expand) + ' ' + titleOf(row.id));
      toggle.disabled = Boolean(matches);
      item.appendChild(toggle);
    } else if (data.hierarchical !== false) {
      // Keeps rows aligned with siblings that have a caret; flat lists never do.
      item.appendChild(el('span', 'pwss-row-toggle-spacer'));
    }

    if (data.canReorder) {
      // A div: core admin CSS disables pointer events on span[aria-hidden] inside tree items.
      const handle = el('div', 'pwss-row-handle dashicons dashicons-menu');
      handle.title = i18n.dragHandle;
      handle.setAttribute('aria-hidden', 'true');
      item.appendChild(handle);
    }

    const main = el('span', 'pwss-row-main');

    // Indentation starts at the first element after the select column.
    if (item.children[indentFrom]) {
      item.children[indentFrom].classList.add('pwss-row-indent');
    } else {
      main.classList.add('pwss-row-indent');
    }

    if (data.thumbnails && !(node.flags & FLAGS.link)) {
      main.appendChild(el('span', 'pwss-row-thumb'));
    }

    const title = el('a', 'pwss-row-title');
    title.tabIndex = -1;

    if (!(node.flags & FLAGS.link)) {
      title.href = data.editUrl + row.id;
    }
    appendHighlighted(title, titleOf(row.id));
    main.appendChild(title);

    // After the title, so link titles line up with page titles.
    if (node.flags & FLAGS.link) {
      const icon = el('span', 'pwss-row-icon dashicons dashicons-admin-links');
      icon.title = i18n.link;
      main.appendChild(icon);
    }

    if (node.flags & FLAGS.navHidden) {
      const hiddenIcon = el('span', 'pwss-row-icon pwss-row-nav-hidden dashicons dashicons-hidden');
      hiddenIcon.title = i18n.navHidden;
      main.appendChild(hiddenIcon);
    }

    const states = el('span', 'pwss-row-states');
    main.appendChild(states);
    item.appendChild(main);

    if (kids.length) {
      item.appendChild(el('span', 'pwss-row-count', String(kids.length)));
    }

    const actions = el('span', 'pwss-row-actions');
    const view = el('a', 'pwss-row-view');
    view.tabIndex = -1;
    view.hidden = true;
    actions.appendChild(view);
    actions.appendChild(el('span', 'pwss-row-buttons'));

    const more = el('button', 'pwss-row-more');
    more.type = 'button';
    more.tabIndex = -1;
    more.setAttribute('aria-haspopup', 'menu');
    more.setAttribute('aria-label', i18n.actions + ': ' + titleOf(row.id));
    more.appendChild(el('span', 'dashicons dashicons-ellipsis'));
    actions.appendChild(more);
    item.appendChild(actions);

    applyDetails(item, row.id);

    return item;
  }

  function applyDetails(item, id) {
    const node = nodes.get(id);
    const info = details.get(id);
    const states = item.querySelector('.pwss-row-states');
    const view = item.querySelector('.pwss-row-view');
    const labels = [];

    states.textContent = '';

    // Icons from row details (a featured post's star), ahead of the state badges.
    ((info && info.icons) || []).forEach(function(entry) {
      const icon = el('span', 'pwss-row-icon pwss-row-icon-' + entry.icon + ' dashicons dashicons-' + entry.icon);
      icon.title = entry.label;
      states.appendChild(icon);
      states.appendChild(el('span', 'screen-reader-text', entry.label));
    });

    if (info) {
      info.states.forEach(function(state) {
        labels.push(state);
      });
    } else if (node.status !== 'publish' && data.statuses[node.status]) {
      labels.push(data.statuses[node.status]);
    }

    // Link details already list "Hidden in menu" among their states.
    if ((node.flags & FLAGS.navHidden) && !((node.flags & FLAGS.link) && info)) {
      labels.push(i18n.navHidden);
    }

    if (node.flags & FLAGS.orphan) {
      labels.push(i18n.orphan);
    }

    if (node.flags & FLAGS.treeHidden) {
      labels.push(i18n.treeHidden);
    }

    labels.forEach(function(label) {
      states.appendChild(el('span', 'pwss-badge', label));
    });

    // Buttons beside the actions menu (a featured post's star), when a script handles them.
    const buttonBox = item.querySelector('.pwss-row-buttons');
    buttonBox.textContent = '';

    ((info && info.buttons) || []).forEach(function(entry) {
      if (!buttonHandlers.has(entry.key)) {
        return;
      }

      const button = el('button', 'pwss-row-button pwss-row-button-' + entry.key);
      button.type = 'button';
      button.tabIndex = -1;
      button.dataset.key = entry.key;
      button.title = entry.label;
      button.setAttribute('aria-label', entry.label + ': ' + titleOf(id));

      if (entry.pressed !== undefined) {
        button.setAttribute('aria-pressed', entry.pressed ? 'true' : 'false');
      }

      button.appendChild(el('span', 'dashicons dashicons-' + entry.icon));
      buttonBox.appendChild(button);
    });

    if (node.flags & FLAGS.password) {
      const lock = el('span', 'pwss-row-icon dashicons dashicons-lock');
      lock.title = i18n.password;
      states.appendChild(lock);
    }

    if (!info) {
      return;
    }

    const thumb = item.querySelector('.pwss-row-thumb');
    if (thumb && info.thumbnail && !thumb.firstChild) {
      const image = el('img');
      image.src = info.thumbnail;
      image.alt = '';
      image.loading = 'lazy';
      image.decoding = 'async';
      thumb.appendChild(image);
    }

    if (info.locked_by) {
      states.appendChild(el('span', 'pwss-badge is-warning', format(i18n.lockedBy, info.locked_by)));
    }

    const title = item.querySelector('.pwss-row-title');
    if (node.flags & FLAGS.link) {
      title.removeAttribute('href');
    } else if (info.edit_url) {
      title.href = info.edit_url;
    } else {
      title.removeAttribute('href');
    }

    // An icon beside the row buttons, opening the post (or its preview) in a new tab.
    if (info.view_url) {
      view.href = info.view_url;
      view.target = '_blank';
      view.rel = 'noopener';
      view.title = info.view_label;
      view.setAttribute('aria-label', info.view_label + ': ' + titleOf(id));

      if (!view.firstChild) {
        view.appendChild(el('span', 'dashicons dashicons-external'));
      }

      view.hidden = false;
    }
  }

  function render() {
    hideActions();
    updateShowHidden();
    matches = computeMatches();
    visible = computeVisible();

    const scrollY = window.scrollY;
    const hadFocus = list && list.contains(document.activeElement);

    if (!visible.some(function(row) { return row.id === focusedId; })) {
      focusedId = visible.length ? visible[0].id : 0;
    }

    if (!visible.length) {
      container.textContent = '';
      container.appendChild(el('p', 'pwss-tree-empty', matches ? i18n.noMatches : i18n.empty));
      list = null;
      rowCache.clear();
      setStatus('');
      return;
    }

    if (!list || !list.isConnected) {
      container.textContent = '';
      rowCache.clear();

      list = el('ul', 'pwss-tree-list');
      list.setAttribute('role', 'tree');
      list.setAttribute('aria-label', document.title);
      container.appendChild(list);

      indicator = el('div', 'pwss-drop-indicator');
      indicator.hidden = true;
      container.appendChild(indicator);
    }

    reconcileRows();

    window.scrollTo(window.scrollX, scrollY);

    if (hadFocus) {
      focusRow(focusedId);
    }

    queueDetails();

    // Visible rows changed, so the counts and "select all" may change.
    notifySelection();
  }

  /**
   * Everything a row's markup depends on, apart from state that is patched in place
   * (focus, selection, drag). Details are compared by reference: a fresh details object
   * means the row is rebuilt.
   */
  function rowSignature(row) {
    const node = nodes.get(row.id);
    const siblings = getChildren(node.parent);

    return [
      row.level,
      node.title,
      node.status,
      node.flags,
      getChildren(row.id).length,
      siblings.length,
      siblings.indexOf(row.id),
      matches ? 1 : 0,
      matches ? matches.query : '',
      matches && matches.found.has(row.id) ? 1 : 0,
      !matches && expanded.has(row.id) ? 1 : 0
    ].join('|');
  }

  /**
   * Bring the list in line with `visible`, reusing unchanged rows and moving only the
   * elements that are out of place. Expanded 20,000-row trees re-render in a fraction
   * of the time a full rebuild takes.
   */
  function reconcileRows() {
    const keep = new Set();
    let cursor = list.firstChild;

    visible.forEach(function(row) {
      const signature = rowSignature(row);
      const info = details.get(row.id) || null;
      let cached = rowCache.get(row.id);

      if (!cached || cached.signature !== signature || cached.info !== info) {
        const item = renderRow(row);

        if (cached && cached.element.parentNode === list) {
          if (cursor === cached.element) {
            cursor = item;
          }
          list.replaceChild(item, cached.element);
        }

        cached = { element: item, signature: signature, info: info };
        rowCache.set(row.id, cached);
      } else {
        syncRowState(cached.element, row.id);
      }

      keep.add(row.id);

      if (cursor === cached.element) {
        cursor = cursor.nextSibling;
      } else {
        list.insertBefore(cached.element, cursor);
      }
    });

    while (cursor) {
      const next = cursor.nextSibling;
      list.removeChild(cursor);
      cursor = next;
    }

    rowCache.forEach(function(cached, id) {
      if (!keep.has(id)) {
        rowCache.delete(id);
      }
    });
  }

  function syncRowState(item, id) {
    item.tabIndex = id === focusedId ? 0 : -1;
    item.classList.toggle('is-dragging', Boolean(drag && drag.active && drag.subtree.has(id)));

    const check = item.querySelector('.pwss-row-check');
    if (check) {
      check.checked = selected.has(id);
      item.setAttribute('aria-selected', check.checked ? 'true' : 'false');
    }
  }

  function rowElement(id) {
    const cached = rowCache.get(id);

    return list && cached ? cached.element : null;
  }

  function focusRow(id) {
    const item = rowElement(id);

    if (!item) {
      return;
    }

    if (focusedId !== id) {
      const previous = rowElement(focusedId);
      if (previous) {
        previous.tabIndex = -1;
      }
    }

    focusedId = id;
    item.tabIndex = 0;
    item.focus({ preventScroll: false });
  }

  function queueDetails() {
    window.clearTimeout(detailsTimer);
    detailsTimer = window.setTimeout(loadDetails, 80);
  }

  function loadDetails() {
    const missing = visible.map(function(row) { return row.id; }).filter(function(id) {
      return !details.has(id) && !pendingDetails.has(id);
    });

    for (let start = 0; start < missing.length; start += data.rowsBatch) {
      const batch = missing.slice(start, start + data.rowsBatch);
      batch.forEach(function(id) { pendingDetails.add(id); });

      request(data.actions.rows, { ids: batch.join(',') }).then(function(response) {
        Object.keys(response.rows || {}).forEach(function(key) {
          const info = response.rows[key];
          details.set(Number(key), info);

          const item = rowElement(Number(key));
          if (item) {
            applyDetails(item, Number(key));
            rowCache.get(Number(key)).info = info;
          }
        });
      }).catch(function() {
        // Rows still work without details; they keep the generic edit link.
      }).then(function() {
        batch.forEach(function(id) { pendingDetails.delete(id); });
      });
    }
  }

  // ---------------------------------------------------------------------------
  // Selection

  function notifySelection() {
    updateBulkBar();

    const ids = Array.from(selected);
    selectionListeners.forEach(function(listener) {
      listener(ids);
    });
  }

  function setSelected(id, on) {
    if (isLink(id) || !nodes.has(id)) {
      return;
    }

    if (on) {
      selected.add(id);
    } else {
      selected.delete(id);
    }

    const item = rowElement(id);
    if (item) {
      item.setAttribute('aria-selected', on ? 'true' : 'false');
      const check = item.querySelector('.pwss-row-check');
      if (check) {
        check.checked = on;
      }
    }
  }

  function toggleSelection(id, range) {
    const on = !selected.has(id);

    if (range && lastSelected && lastSelected !== id) {
      const from = visible.findIndex(function(row) { return row.id === lastSelected; });
      const to = visible.findIndex(function(row) { return row.id === id; });

      if (from !== -1 && to !== -1) {
        visible.slice(Math.min(from, to), Math.max(from, to) + 1).forEach(function(row) {
          setSelected(row.id, on);
        });
      }
    } else {
      setSelected(id, on);
    }

    lastSelected = id;
    notifySelection();
  }

  // Item counts for the bulk bar: links aren't items of the post type.
  function getCounts() {
    let total = 0;
    nodes.forEach(function(node) {
      if (!(node.flags & FLAGS.link)) {
        total++;
      }
    });

    let found = null;
    if (matches) {
      found = 0;
      matches.found.forEach(function(id) {
        if (!isLink(id)) {
          found++;
        }
      });
    }

    return { total: total, found: found };
  }

  // The bar above the tree: the item count when nothing is selected; the selected count,
  // the screen's bulk actions, and "Clear selection" when something is.
  function updateBulkBar() {
    const bar = wrap.querySelector('.pwss-bulk-bar');

    if (!bar) {
      return;
    }

    const ids = Array.from(selected);
    const count = bar.querySelector('.pwss-bulk-count');
    const selectAll = bar.querySelector('.pwss-bulk-select-all');

    if (ids.length) {
      count.textContent = format(i18n.selectedCount, ids.length);
    } else {
      const counts = getCounts();
      const label = counts.total === 1 ? data.labels.singular : data.labels.plural;
      count.textContent = null === counts.found ? format(i18n.itemCount, counts.total, label) : format(i18n.itemCountFiltered, counts.found, counts.total, data.labels.plural);
    }

    bar.querySelectorAll('.pwss-bulk-action, .pwss-bulk-clear').forEach(function(button) {
      button.hidden = ids.length === 0;
    });

    if (selectAll) {
      const selectable = getSelectableVisible();
      const visibleChosen = selectable.filter(function(id) { return selected.has(id); }).length;

      selectAll.disabled = selectable.length === 0;
      selectAll.checked = selectable.length > 0 && visibleChosen === selectable.length;
      selectAll.indeterminate = visibleChosen > 0 && visibleChosen < selectable.length;
    }
  }

  function getSelectableVisible() {
    return visible.map(function(row) { return row.id; }).filter(function(id) { return !isLink(id); });
  }

  function selectAllVisible(on) {
    getSelectableVisible().forEach(function(id) {
      setSelected(id, on);
    });
    notifySelection();
  }

  function clearSelection() {
    Array.from(selected).forEach(function(id) {
      setSelected(id, false);
    });
    lastSelected = 0;
    notifySelection();
  }

  // ---------------------------------------------------------------------------
  // Expand / collapse

  function setExpanded(id, open) {
    if (open) {
      expanded.add(id);
    } else {
      expanded.delete(id);
    }

    saveExpanded();
  }

  function saveExpanded() {
    window.clearTimeout(toggleTimer);
    toggleTimer = window.setTimeout(function() {
      request(data.actions.toggle, {}, { expanded: Array.from(expanded).slice(0, data.expandAllLimit) }).catch(function() {});
    }, 500);
  }

  function expandAll() {
    const parents = [];
    nodes.forEach(function(node) {
      if (getChildren(node.id).length) {
        parents.push(node.id);
      }
    });

    if (nodes.size > data.expandAllLimit && !window.confirm(format(i18n.expandAllConfirm, nodes.size))) {
      return;
    }

    expanded = new Set(parents);
    saveExpanded();
    render();
  }

  function collapseAll() {
    expanded = new Set();
    saveExpanded();
    render();
  }

  // ---------------------------------------------------------------------------
  // Moves

  function canPlace(id, parent) {
    if (parent !== 0 && !data.nesting) {
      return false;
    }

    // Page hierarchy is URL hierarchy, so pages can't sit under a link.
    if (parent !== 0 && !isLink(id) && isLink(parent)) {
      return false;
    }

    if (parent !== 0 && isInside(parent, id)) {
      return false;
    }

    if (data.maxDepth > 0) {
      const depth = (parent === 0 ? 0 : depthOf(parent) + 1) + subtreeHeight(id);
      if (depth > data.maxDepth) {
        return false;
      }
    }

    return true;
  }

  function moveNode(id, parent, index) {
    const node = nodes.get(id);

    if (!node || !data.canReorder) {
      return;
    }

    if (!canPlace(id, parent)) {
      showNotice(i18n.maxDepth, 'warning');
      return;
    }

    const oldParent = node.parent;
    const oldSiblings = getChildren(oldParent).slice();
    const target = getChildren(parent).filter(function(sibling) { return sibling !== id; });

    index = Math.max(0, Math.min(index, target.length));
    target.splice(index, 0, id);

    if (oldParent === parent && oldSiblings.join(',') === target.join(',')) {
      return;
    }

    const newParentSiblingsBefore = getChildren(parent).slice();

    // Optimistic update.
    childrenOf.set(oldParent, oldSiblings.filter(function(sibling) { return sibling !== id; }));
    childrenOf.set(parent, target);
    node.parent = parent;

    if (parent !== 0 && !expanded.has(parent)) {
      expanded.add(parent);
      saveExpanded();
    }

    focusedId = id;
    render();
    focusRow(id);
    announceMove(id, parent, index, target.length);

    const undo = function() {
      childrenOf.set(parent, newParentSiblingsBefore);
      childrenOf.set(oldParent, oldSiblings);
      node.parent = oldParent;
      render();
      focusRow(id);
    };

    saveQueue = saveQueue.then(function() {
      setStatus(i18n.saving);

      return request(data.actions.move, {}, { node: id, parent: parent, siblings: target }).then(function(response) {
        applyChildren(response.children);
        setStatus(i18n.saved);
      }).catch(function(error) {
        if (error.status === 409) {
          showNotice(error.message, 'warning');
          return load();
        }

        undo();
        showNotice(i18n.saveFailed + ' ' + error.message, 'error');
        setStatus('');
      });
    });
  }

  function applyChildren(children) {
    if (!children) {
      return;
    }

    let changed = false;

    Object.keys(children).forEach(function(key) {
      const parent = Number(key);
      const ids = children[key].map(Number);

      if (getChildren(parent).join(',') !== ids.join(',')) {
        changed = true;
      }

      childrenOf.set(parent, ids);
      ids.forEach(function(id) {
        const node = nodes.get(id);
        if (!node) {
          return;
        }

        // A node listed under a new parent leaves its old list, so it never shows twice.
        if (node.parent !== parent) {
          childrenOf.set(node.parent, getChildren(node.parent).filter(function(sibling) { return sibling !== id; }));
          changed = true;
        }

        node.parent = parent;
      });
    });

    if (changed) {
      render();
    }
  }

  function announceMove(id, parent, index, size) {
    const where = parent === 0 ? format(i18n.movedTop, titleOf(id)) : format(i18n.movedUnder, titleOf(id), titleOf(parent));
    speak(where + ' ' + format(i18n.position_of, index + 1, size));
  }

  function moveBy(id, action) {
    const node = nodes.get(id);
    const siblings = getChildren(node.parent);
    const index = siblings.indexOf(id);

    switch (action) {
      case 'up':
        if (index > 0) {
          moveNode(id, node.parent, index - 1);
        }
        break;
      case 'down':
        if (index < siblings.length - 1) {
          moveNode(id, node.parent, index + 1);
        }
        break;
      case 'top':
        moveNode(id, node.parent, 0);
        break;
      case 'bottom':
        moveNode(id, node.parent, siblings.length - 1);
        break;
      case 'indent':
        if (index > 0) {
          const newParent = siblings[index - 1];
          moveNode(id, newParent, getChildren(newParent).length);
        }
        break;
      case 'outdent':
        if (node.parent !== 0) {
          const parentNode = nodes.get(node.parent);
          moveNode(id, parentNode.parent, getChildren(parentNode.parent).indexOf(parentNode.id) + 1);
        }
        break;
    }
  }

  // ---------------------------------------------------------------------------
  // Keyboard

  function onKeyDown(event) {
    const item = event.target.closest('.pwss-row');

    if (!item || event.target !== item) {
      return;
    }

    const id = Number(item.dataset.id);
    const position = visible.findIndex(function(row) { return row.id === id; });
    const kids = getChildren(id);
    const open = matches ? true : expanded.has(id);

    if (event.altKey && data.canReorder) {
      const moves = { ArrowUp: 'up', ArrowDown: 'down', ArrowRight: 'indent', ArrowLeft: 'outdent' };

      if (moves[event.key]) {
        event.preventDefault();
        moveBy(id, moves[event.key]);
      }
      return;
    }

    switch (event.key) {
      case 'ArrowDown':
        event.preventDefault();
        if (position < visible.length - 1) {
          focusRow(visible[position + 1].id);
        }
        break;
      case 'ArrowUp':
        event.preventDefault();
        if (position > 0) {
          focusRow(visible[position - 1].id);
        }
        break;
      case 'ArrowRight':
        event.preventDefault();
        if (kids.length && !open) {
          setExpanded(id, true);
          render();
          focusRow(id);
        } else if (kids.length) {
          focusRow(kids[0]);
        }
        break;
      case 'ArrowLeft':
        event.preventDefault();
        if (kids.length && open && !matches) {
          setExpanded(id, false);
          render();
          focusRow(id);
        } else if (nodes.get(id).parent !== 0) {
          focusRow(nodes.get(id).parent);
        }
        break;
      case ' ':
        if (!isLink(id)) {
          event.preventDefault();
          toggleSelection(id, event.shiftKey);
        }
        break;
      case 'Home':
        event.preventDefault();
        focusRow(visible[0].id);
        break;
      case 'End':
        event.preventDefault();
        focusRow(visible[visible.length - 1].id);
        break;
      case 'Enter': {
        const link = item.querySelector('.pwss-row-title');
        event.preventDefault();

        if (link && link.href) {
          window.location.href = link.href;
        } else {
          openRow(id);
        }
        break;
      }
      case 'ContextMenu':
        event.preventDefault();
        showActions(id, item.querySelector('.pwss-row-more'));
        break;
      case 'F10':
        if (event.shiftKey) {
          event.preventDefault();
          showActions(id, item.querySelector('.pwss-row-more'));
        }
        break;
    }
  }

  // ---------------------------------------------------------------------------
  // Actions menu

  function hideActions() {
    if (actionsMenu) {
      actionsMenu.remove();
      actionsMenu = null;
      actionsFor = 0;
    }
  }

  function showActions(id, anchor) {
    hideActions();

    const info = details.get(id) || {};
    const node = nodes.get(id);
    const siblings = getChildren(node.parent);
    const index = siblings.indexOf(id);
    const items = [];

    if (!isLink(id)) {
      items.push({ label: i18n.edit, href: info.edit_url || (data.editUrl + id) });
    }

    if (info.view_url) {
      items.push({ label: info.view_label, href: info.view_url });
    }

    const extra = { primary: [], danger: [] };
    actionProviders.forEach(function(provider) {
      const provided = provider(id, info) || {};
      extra.primary = extra.primary.concat(provided.primary || []);
      extra.danger = extra.danger.concat(provided.danger || []);
    });

    // An item with `after` sits right after the item with that `key` (from any provider).
    extra.primary.forEach(function(item) {
      const target = item.after ? items.findIndex(function(other) { return other.key === item.after; }) : -1;

      if (target < 0) {
        items.push(item);
      } else {
        items.splice(target + 1, 0, item);
      }
    });

    // Links other plugins and themes add to the core list's rows get their own group,
    // so it's clear they don't come from the tree.
    if ((info.row_actions || []).length) {
      items.push({ separator: true });
      info.row_actions.forEach(function(action) {
        items.push({ label: action.label, href: action.href, target: action.target, external: true });
      });
    }

    if (data.canReorder) {
      items.push({ separator: true });
      items.push({ label: i18n.moveTo, run: function() { openMoveDialog(id); } });
      items.push({ label: i18n.moveUp, disabled: index <= 0, run: function() { moveBy(id, 'up'); } });
      items.push({ label: i18n.moveDown, disabled: index >= siblings.length - 1, run: function() { moveBy(id, 'down'); } });
      items.push({ label: i18n.moveTop, disabled: index <= 0, run: function() { moveBy(id, 'top'); } });
      items.push({ label: i18n.moveBottom, disabled: index >= siblings.length - 1, run: function() { moveBy(id, 'bottom'); } });

      if (data.nesting) {
        items.push({ label: i18n.indent, disabled: index <= 0, run: function() { moveBy(id, 'indent'); } });
        items.push({ label: i18n.outdent, disabled: node.parent === 0, run: function() { moveBy(id, 'outdent'); } });
      }
    }

    if (extra.danger.length) {
      items.push({ separator: true });
      Array.prototype.push.apply(items, extra.danger);
    }

    actionsMenu = el('div', 'pwss-actions-menu');
    actionsMenu.setAttribute('role', 'menu');
    actionsFor = id;

    items.forEach(function(entry) {
      if (entry.separator) {
        const separator = el('div', 'pwss-actions-separator');
        separator.setAttribute('role', 'separator');
        actionsMenu.appendChild(separator);
        return;
      }

      const button = el(entry.href ? 'a' : 'button', 'pwss-actions-item' + (entry.danger ? ' is-danger' : '') + (entry.external ? ' is-external' : ''), entry.label);
      button.setAttribute('role', 'menuitem');
      button.tabIndex = -1;

      if (entry.href) {
        button.href = entry.href;

        if (entry.target === '_blank') {
          button.target = '_blank';
          button.rel = 'noopener noreferrer';
        }
      } else {
        button.type = 'button';
        button.disabled = Boolean(entry.disabled);
        button.addEventListener('click', function() {
          hideActions();
          entry.run();
        });
      }

      actionsMenu.appendChild(button);
    });

    actionsMenu.addEventListener('keydown', onActionsKeyDown);
    document.body.appendChild(actionsMenu);

    const rect = anchor.getBoundingClientRect();
    const width = actionsMenu.offsetWidth;
    actionsMenu.style.top = (window.scrollY + rect.bottom + 4) + 'px';
    actionsMenu.style.left = Math.max(8, window.scrollX + rect.right - width) + 'px';

    const first = actionsMenu.querySelector('.pwss-actions-item:not([disabled])');
    if (first) {
      first.focus();
    }
  }

  function onActionsKeyDown(event) {
    const items = Array.prototype.slice.call(actionsMenu.querySelectorAll('.pwss-actions-item:not([disabled])'));
    const position = items.indexOf(document.activeElement);

    if (event.key === 'Escape' || event.key === 'Tab') {
      event.preventDefault();
      const id = actionsFor;
      hideActions();
      focusRow(id);
    } else if (event.key === 'ArrowDown') {
      event.preventDefault();
      items[(position + 1) % items.length].focus();
    } else if (event.key === 'ArrowUp') {
      event.preventDefault();
      items[(position - 1 + items.length) % items.length].focus();
    }
  }

  // ---------------------------------------------------------------------------
  // Move dialog

  let moveDialogNode = 0;
  let moveDialogParent = null;

  function pathOf(id) {
    const parts = [];
    let current = nodes.get(id);

    while (current) {
      parts.unshift(titleOf(current.id));
      current = current.parent ? nodes.get(current.parent) : null;
    }

    return parts.join(' › ');
  }

  function renderMoveResults() {
    const results = moveDialog.querySelector('.pwss-move-results');
    const query = moveDialog.querySelector('.pwss-move-search').value.trim().toLowerCase();
    const options = [{ id: 0, label: i18n.topLevel }];

    if (data.nesting) {
      nodes.forEach(function(node) {
        if (options.length > 50 || node.id === moveDialogNode || isInside(node.id, moveDialogNode)) {
          return;
        }

        if (query === '' && node.parent !== 0) {
          return;
        }

        if (query !== '' && titleOf(node.id).toLowerCase().indexOf(query) === -1) {
          return;
        }

        options.push({ id: node.id, label: pathOf(node.id) });
      });
    }

    results.textContent = '';

    options.forEach(function(option) {
      const item = el('li', 'pwss-move-option', option.label);
      item.setAttribute('role', 'option');
      item.tabIndex = 0;
      item.dataset.id = String(option.id);
      item.setAttribute('aria-selected', option.id === moveDialogParent ? 'true' : 'false');
      results.appendChild(item);
    });
  }

  function openMoveDialog(id) {
    if (!moveDialog || typeof moveDialog.showModal !== 'function') {
      return;
    }

    moveDialogNode = id;
    moveDialogParent = nodes.get(id).parent;
    moveDialog.querySelector('.pwss-move-title').textContent = format(i18n.moveToTitle, titleOf(id));
    moveDialog.querySelector('.pwss-move-search').value = '';
    moveDialog.querySelector('.pwss-move-error').textContent = '';
    renderMoveResults();
    moveDialog.showModal();
    moveDialog.querySelector('.pwss-move-search').focus();
  }

  function selectMoveOption(option) {
    moveDialogParent = Number(option.dataset.id);
    moveDialog.querySelectorAll('.pwss-move-option').forEach(function(item) {
      item.setAttribute('aria-selected', item === option ? 'true' : 'false');
    });
  }

  if (moveDialog) {
    moveDialog.querySelector('.pwss-move-search').addEventListener('input', renderMoveResults);

    moveDialog.querySelector('.pwss-move-results').addEventListener('click', function(event) {
      const option = event.target.closest('.pwss-move-option');
      if (option) {
        selectMoveOption(option);
      }
    });

    moveDialog.querySelector('.pwss-move-results').addEventListener('keydown', function(event) {
      const option = event.target.closest('.pwss-move-option');
      if (option && (event.key === 'Enter' || event.key === ' ')) {
        event.preventDefault();
        selectMoveOption(option);
      }
    });

    moveDialog.querySelector('.pwss-move-form').addEventListener('submit', function(event) {
      const submitter = event.submitter;

      if (!submitter || submitter.value !== 'move') {
        return;
      }

      if (moveDialogParent === null || !canPlace(moveDialogNode, moveDialogParent)) {
        event.preventDefault();
        moveDialog.querySelector('.pwss-move-error').textContent = i18n.maxDepth;
        return;
      }

      const position = moveDialog.querySelector('input[name="pwss-move-position"]:checked').value;
      const siblings = getChildren(moveDialogParent).filter(function(sibling) { return sibling !== moveDialogNode; });
      const index = position === 'first' ? 0 : siblings.length;
      const id = moveDialogNode;
      const parent = moveDialogParent;

      window.setTimeout(function() {
        moveNode(id, parent, index);
      }, 0);
    });

    moveDialog.addEventListener('close', function() {
      if (moveDialogNode) {
        focusRow(moveDialogNode);
      }
    });
  }

  // ---------------------------------------------------------------------------
  // Pointer drag

  function rowAtIndex(index) {
    return visible[index] || null;
  }

  function findTarget(event) {
    const rows = list.querySelectorAll('.pwss-row');

    if (!rows.length) {
      return null;
    }

    const listRect = list.getBoundingClientRect();
    const rowHeight = rows[0].offsetHeight || 1;
    const offset = event.clientY - listRect.top;
    let gap = Math.round(offset / rowHeight);
    gap = Math.max(0, Math.min(gap, visible.length));

    // The gap sits between visible[gap - 1] and visible[gap]; skip the dragged subtree.
    let prevIndex = gap - 1;
    while (prevIndex >= 0 && drag.subtree.has(visible[prevIndex].id)) {
      prevIndex--;
    }

    let nextIndex = gap;
    while (nextIndex < visible.length && drag.subtree.has(visible[nextIndex].id)) {
      nextIndex++;
    }

    const prev = rowAtIndex(prevIndex);
    const next = rowAtIndex(nextIndex);
    const minLevel = next ? next.level : 0;
    const maxLevel = data.nesting ? (prev ? prev.level + 1 : 0) : 0;
    const wanted = drag.level + Math.round((event.clientX - drag.startX) / INDENT);
    let level = Math.max(minLevel, Math.min(wanted, maxLevel));

    if (!data.nesting) {
      level = 0;
    }

    // Find the parent: the ancestor-or-self of prev at level - 1.
    let parent = 0;
    let index = 0;

    if (level > 0 && prev) {
      let ancestor = prev.id;
      while (ancestor && depthOf(ancestor) > level - 1) {
        ancestor = nodes.get(ancestor).parent;
      }
      parent = ancestor;
    }

    if (prev) {
      if (parent === prev.id) {
        index = 0;
      } else {
        let sibling = prev.id;
        while (sibling && depthOf(sibling) > level) {
          sibling = nodes.get(sibling).parent;
        }

        const siblings = getChildren(parent).filter(function(id) { return id !== drag.id; });
        index = siblings.indexOf(sibling) + 1;
      }
    }

    const valid = (minLevel <= maxLevel || !data.nesting) && canPlace(drag.id, parent);
    const lineRow = prevIndex >= 0 ? rows[prevIndex] : null;
    const top = lineRow ? lineRow.offsetTop + lineRow.offsetHeight : (nextIndex < rows.length ? rows[nextIndex].offsetTop : 0);

    return { parent: parent, index: index, level: level, top: top, valid: valid };
  }

  function showIndicator(target) {
    if (!indicator) {
      return;
    }

    indicator.hidden = !target;

    if (!target) {
      return;
    }

    // Rows are positioned relative to the container, like the indicator. Level 0 starts
    // just after the select column.
    const selectCell = list.querySelector('.pwss-row-select');
    const base = selectCell ? selectCell.offsetLeft + selectCell.offsetWidth + 8 : 12;
    indicator.style.top = (target.top - 1) + 'px';
    indicator.style.left = (base + target.level * INDENT) + 'px';
    indicator.classList.toggle('is-invalid', !target.valid);
  }

  function startDrag(event, item) {
    const id = Number(item.dataset.id);
    const subtree = new Set([id]);
    let level = [id];

    while (level.length) {
      let next = [];
      level.forEach(function(current) {
        getChildren(current).forEach(function(child) {
          subtree.add(child);
          next.push(child);
        });
      });
      level = next;
    }

    drag = {
      id: id,
      subtree: subtree,
      level: depthOf(id),
      startX: event.clientX,
      startY: event.clientY,
      active: false,
      target: null,
      hoverId: 0,
      hoverTimer: 0,
      scrollFrame: 0,
      pointerY: event.clientY,
      ghost: null
    };
  }

  function activateDrag() {
    drag.active = true;
    document.body.classList.add('pwss-is-dragging');
    hideActions();

    list.querySelectorAll('.pwss-row').forEach(function(item) {
      if (drag.subtree.has(Number(item.dataset.id))) {
        item.classList.add('is-dragging');
      }
    });

    drag.ghost = el('div', 'pwss-drag-ghost', titleOf(drag.id));
    document.body.appendChild(drag.ghost);
    autoScroll();
  }

  function autoScroll() {
    if (!drag || !drag.active) {
      return;
    }

    if (drag.pointerY < SCROLL_EDGE) {
      window.scrollBy(0, -12);
    } else if (drag.pointerY > window.innerHeight - SCROLL_EDGE) {
      window.scrollBy(0, 12);
    }

    drag.scrollFrame = window.requestAnimationFrame(autoScroll);
  }

  function onPointerMove(event) {
    if (!drag) {
      return;
    }

    drag.pointerY = event.clientY;

    if (!drag.active) {
      if (Math.abs(event.clientY - drag.startY) < DRAG_THRESHOLD && Math.abs(event.clientX - drag.startX) < DRAG_THRESHOLD) {
        return;
      }
      activateDrag();
    }

    drag.ghost.style.top = (event.clientY + 8) + 'px';
    drag.ghost.style.left = (event.clientX + 12) + 'px';

    drag.target = findTarget(event);
    showIndicator(drag.target);
    hoverExpand(event);
  }

  function hoverExpand(event) {
    const under = document.elementFromPoint(event.clientX, event.clientY);
    const item = under ? under.closest('.pwss-row') : null;
    const id = item ? Number(item.dataset.id) : 0;

    if (id === drag.hoverId) {
      return;
    }

    window.clearTimeout(drag.hoverTimer);
    drag.hoverId = id;

    if (!id || drag.subtree.has(id) || matches || expanded.has(id) || !getChildren(id).length) {
      return;
    }

    drag.hoverTimer = window.setTimeout(function() {
      if (drag && drag.active && drag.hoverId === id) {
        setExpanded(id, true);
        render();
      }
    }, HOVER_EXPAND_MS);
  }

  function endDrag(commit) {
    if (!drag) {
      return;
    }

    const finished = drag;
    drag = null;

    window.clearTimeout(finished.hoverTimer);
    window.cancelAnimationFrame(finished.scrollFrame);
    document.body.classList.remove('pwss-is-dragging');

    if (finished.ghost) {
      finished.ghost.remove();
    }

    showIndicator(null);

    if (list) {
      list.querySelectorAll('.is-dragging').forEach(function(item) {
        item.classList.remove('is-dragging');
      });
    }

    if (commit && finished.active && finished.target && finished.target.valid) {
      moveNode(finished.id, finished.target.parent, finished.target.index);
    }
  }

  // ---------------------------------------------------------------------------
  // Events

  container.addEventListener('pointerdown', function(event) {
    const handle = event.target.closest('.pwss-row-handle');

    if (!handle || event.button !== 0 || !data.canReorder) {
      return;
    }

    event.preventDefault();
    startDrag(event, handle.closest('.pwss-row'));
  });

  document.addEventListener('pointermove', onPointerMove);
  document.addEventListener('pointerup', function() {
    endDrag(true);
  });
  document.addEventListener('pointercancel', function() {
    endDrag(false);
  });

  document.addEventListener('keydown', function(event) {
    if (event.key === 'Escape' && drag) {
      endDrag(false);
    }
  });

  container.addEventListener('click', function(event) {
    const check = event.target.closest('.pwss-row-check');

    if (check) {
      const checkRow = check.closest('.pwss-row');
      // The click already flipped the box; let toggleSelection own the state.
      check.checked = !check.checked;
      toggleSelection(Number(checkRow.dataset.id), event.shiftKey);
      focusRow(Number(checkRow.dataset.id));
      return;
    }

    const toggle = event.target.closest('.pwss-row-toggle');
    const more = event.target.closest('.pwss-row-more');
    const rowButton = event.target.closest('.pwss-row-button');
    const item = event.target.closest('.pwss-row');

    if (!item) {
      return;
    }

    const id = Number(item.dataset.id);

    if (rowButton) {
      event.stopPropagation();
      focusedId = id;
      buttonHandlers.get(rowButton.dataset.key)(id, details.get(id) || null, rowButton);
    } else if (toggle) {
      setExpanded(id, !expanded.has(id));
      focusedId = id;
      render();
      focusRow(id);
    } else if (more) {
      event.stopPropagation();
      if (actionsFor === id) {
        hideActions();
      } else {
        focusedId = id;
        showActions(id, more);
      }
    } else if (event.target.closest('.pwss-row-title') && !event.target.closest('.pwss-row-title').href) {
      event.preventDefault();
      focusRow(id);
      openRow(id);
    } else if (!event.target.closest('a')) {
      focusRow(id);
    }
  });

  container.addEventListener('keydown', onKeyDown);

  document.addEventListener('click', function(event) {
    if (actionsMenu && !actionsMenu.contains(event.target)) {
      hideActions();
    }
  });

  let searchTimer = 0;
  searchInput.addEventListener('input', function() {
    window.clearTimeout(searchTimer);
    searchTimer = window.setTimeout(render, 150);
  });

  Object.keys(data.statuses || {}).forEach(function(status) {
    const option = document.createElement('option');
    option.value = status;
    option.textContent = data.statuses[status];
    statusSelect.appendChild(option);
  });

  statusSelect.addEventListener('change', render);

  if (showHiddenToggle) {
    showHiddenToggle.addEventListener('change', function() {
      showHidden = showHiddenToggle.checked;
      render();
    });
  }
  const bulkBar = wrap.querySelector('.pwss-bulk-bar');
  if (bulkBar) {
    const selectAll = bulkBar.querySelector('.pwss-bulk-select-all');
    const clear = bulkBar.querySelector('.pwss-bulk-clear');

    if (selectAll) {
      selectAll.addEventListener('change', function(event) {
        selectAllVisible(event.target.checked);
      });
    }

    if (clear) {
      clear.addEventListener('click', clearSelection);
    }
  }

  wrap.querySelector('.pwss-tree-expand-all').addEventListener('click', expandAll);
  wrap.querySelector('.pwss-tree-collapse-all').addEventListener('click', collapseAll);

  // Without nesting (flat post types) there's nothing to expand.
  wrap.querySelector('.pwss-tree-expand-tools').hidden = !data.nesting;

  // ---------------------------------------------------------------------------
  // API for companion scripts (quick edit, creation, trash).

  window.pwssTree = {
    data: data,
    request: request,
    load: load,
    render: render,
    focusRow: focusRow,
    showNotice: showNotice,
    titleOf: titleOf,
    depthOf: depthOf,
    isLink: isLink,
    isTreeHidden: isTreeHidden,
    flags: FLAGS,
    getChildren: getChildren,
    getNode: function(id) {
      return nodes.get(id) || null;
    },
    getDetails: function(id) {
      return details.get(id) || null;
    },
    setDetails: function(id, info) {
      details.set(Number(id), info);
    },
    expand: function(id) {
      if (id && !expanded.has(id)) {
        expanded.add(id);
        saveExpanded();
      }
    },
    mergeNodes: function(rows) {
      (rows || []).forEach(function(row) {
        const id = row[0];
        const existing = nodes.get(id);
        const node = existing || { id: id, parent: row[1] };

        node.order = row[2];
        node.title = row[3];
        node.status = row[4];
        node.author = row[5];
        node.flags = row[6];

        if (!existing) {
          nodes.set(id, node);
        }
      });
    },
    applyChildren: function(children) {
      applyChildren(children);
    },
    removeNode: function(id) {
      const node = nodes.get(id);

      if (!node) {
        return;
      }

      childrenOf.set(node.parent, getChildren(node.parent).filter(function(sibling) { return sibling !== id; }));
      nodes.delete(id);
      details.delete(id);
    },
    addActionProvider: function(provider) {
      actionProviders.push(provider);
    },
    addRowButton: function(key, handler) {
      buttonHandlers.set(key, handler);
    },
    // Reload the tree, fetching fresh details for these rows (after another plugin
    // changed them, say), and keep its expanded and selected rows.
    refresh: function(ids) {
      (ids || []).forEach(function(id) {
        details.delete(Number(id));
      });

      return load();
    },
    getSelected: function() {
      return Array.from(selected);
    },
    clearSelection: clearSelection,
    getSelectableVisible: getSelectableVisible,
    getCounts: getCounts,
    selectAllVisible: selectAllVisible,
    onSelectionChange: function(listener) {
      selectionListeners.push(listener);
    }
  };

  load();
})();
