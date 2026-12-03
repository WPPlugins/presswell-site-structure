/**
 * Tree actions for the managed menu: links, hiding items in the menu, and sync status.
 */
(function() {
  'use strict';

  const tree = window.pwssTree;

  if (!tree || !tree.data.menu || !tree.data.menu.enabled) {
    return;
  }

  const data = tree.data;
  const i18n = data.i18n || {};
  const wrap = document.querySelector('.pwss-tree-wrap');
  const dialog = wrap.querySelector('.pwss-link-dialog');
  const syncLabel = wrap.querySelector('.pwss-menu-sync-label');
  const syncButton = wrap.querySelector('.pwss-menu-sync-now');
  const canEdit = Boolean(data.menu.canEdit);

  function format(template) {
    const args = Array.prototype.slice.call(arguments, 1);
    let index = 0;

    return String(template).replace(/%(\d+\$)?[sd]/g, function(match, position) {
      const value = position ? args[parseInt(position, 10) - 1] : args[index++];
      return value === undefined ? '' : String(value);
    });
  }

  function post(action, payload) {
    return tree.request(action, {}, payload, data.menuNonce);
  }

  function mergeRows(response) {
    tree.mergeNodes(response.nodes);
    Object.keys(response.details || {}).forEach(function(key) {
      tree.setDetails(key, response.details[key]);
    });
  }

  function setSyncLabel(summary) {
    if (syncLabel && summary) {
      syncLabel.textContent = summary.label;
      syncLabel.classList.toggle('is-error', !summary.ok);
    }
  }

  // ---------------------------------------------------------------------------
  // Link dialog

  let linkId = 0;
  let linkParent = 0;
  let linkTarget = null;
  let searchTimer = 0;

  function field(name) {
    return dialog.querySelector('form').elements[name];
  }

  function setKind(kind) {
    dialog.querySelector('input[name="link_kind"][value="' + kind + '"]').checked = true;
    dialog.querySelector('[data-field="url"]').hidden = kind !== 'custom';
    dialog.querySelector('[data-field="search"]').hidden = kind !== 'object';
  }

  function showCurrentTarget(text) {
    const current = dialog.querySelector('.pwss-link-current');
    current.hidden = !text;
    current.textContent = text || '';
  }

  function setError(message) {
    dialog.querySelector('.pwss-dialog-error').textContent = message || '';
  }

  function openLinkDialog(id, parent) {
    if (!dialog || typeof dialog.showModal !== 'function') {
      return;
    }

    linkId = id || 0;
    linkParent = parent || 0;
    linkTarget = null;
    setError('');
    dialog.querySelector('.pwss-link-results').textContent = '';

    const info = linkId ? tree.getDetails(linkId) : null;
    const link = info && info.link ? info.link : null;
    const targetFieldset = dialog.querySelector('.pwss-link-target');

    if (linkId) {
      dialog.querySelector('.pwss-dialog-title').textContent = format(i18n.editLinkTitle, tree.titleOf(linkId));
    } else {
      dialog.querySelector('.pwss-dialog-title').textContent = linkParent ? format(i18n.addLinkUnderTitle, tree.titleOf(linkParent)) : i18n.addLinkTitle;
    }

    // An existing object link keeps its target; only custom links can change their URL.
    const editingObject = link && link.type !== 'custom';
    targetFieldset.querySelector('.pwss-field-inline').hidden = Boolean(link);
    setKind('custom');
    dialog.querySelector('[data-field="url"]').hidden = Boolean(editingObject);
    dialog.querySelector('[data-field="search"]').hidden = true;
    showCurrentTarget(editingObject ? link.original_title + ' — ' + link.url : '');

    field('url').value = link ? link.url : '';
    field('title').value = link ? link.label : '';
    field('attr_title').value = link ? link.attr_title : '';
    field('classes').value = link ? link.classes : '';
    field('target').checked = Boolean(link && link.target === '_blank');
    field('hidden').checked = Boolean(link && link.hidden);
    dialog.querySelector('#pwss-link-search').value = '';

    dialog.showModal();
    (editingObject ? field('title') : field('url')).focus();
  }

  function renderResults(results) {
    const list = dialog.querySelector('.pwss-link-results');
    list.textContent = '';

    if (!results.length) {
      const empty = document.createElement('li');
      empty.className = 'pwss-link-result is-empty';
      empty.textContent = i18n.noResults;
      list.appendChild(empty);
      return;
    }

    results.forEach(function(result) {
      const item = document.createElement('li');
      item.className = 'pwss-link-result';
      item.setAttribute('role', 'option');
      item.tabIndex = 0;
      item.dataset.result = JSON.stringify(result);

      const title = document.createElement('span');
      title.textContent = result.title;
      const label = document.createElement('span');
      label.className = 'pwss-badge';
      label.textContent = result.label;

      item.appendChild(title);
      item.appendChild(label);
      list.appendChild(item);
    });
  }

  function search() {
    const query = dialog.querySelector('#pwss-link-search').value.trim();

    tree.request(data.actions.linkSearch, { q: query }, undefined, data.menuNonce).then(function(response) {
      renderResults(response.results || []);
    }).catch(function(error) {
      setError(error.message);
    });
  }

  function chooseResult(item) {
    linkTarget = JSON.parse(item.dataset.result);
    dialog.querySelectorAll('.pwss-link-result').forEach(function(other) {
      other.setAttribute('aria-selected', other === item ? 'true' : 'false');
    });

    if (!field('title').value) {
      field('title').placeholder = linkTarget.title;
    }
  }

  function saveLink() {
    const payload = {
      id: linkId,
      title: field('title').value,
      attr_title: field('attr_title').value,
      classes: field('classes').value,
      target: field('target').checked ? '_blank' : '',
      hidden: field('hidden').checked
    };

    if (!linkId) {
      const kind = dialog.querySelector('input[name="link_kind"]:checked').value;
      payload.parent = linkParent;

      if (kind === 'custom') {
        payload.type = 'custom';
        payload.url = field('url').value.trim();
      } else if (linkTarget) {
        payload.type = linkTarget.type;
        payload.object = linkTarget.object;
        payload.object_id = linkTarget.object_id;
      } else {
        setError(i18n.chooseTarget);
        return;
      }
    } else if (!dialog.querySelector('[data-field="url"]').hidden) {
      payload.url = field('url').value.trim();
    }

    setError('');

    post(data.actions.linkSave, payload).then(function(response) {
      mergeRows(response);

      if (response.children) {
        tree.applyChildren(response.children);
        tree.expand(linkParent);
      }

      dialog.close();
      tree.render();
      tree.focusRow(response.id);
      tree.showNotice(i18n.linkSaved, 'success');
    }).catch(function(error) {
      setError(error.message);
    });
  }

  if (dialog) {
    dialog.querySelectorAll('input[name="link_kind"]').forEach(function(radio) {
      radio.addEventListener('change', function() {
        setKind(radio.value);

        if (radio.value === 'object') {
          dialog.querySelector('#pwss-link-search').focus();
          search();
        }
      });
    });

    dialog.querySelector('#pwss-link-search').addEventListener('input', function() {
      window.clearTimeout(searchTimer);
      searchTimer = window.setTimeout(search, 250);
    });

    dialog.querySelector('.pwss-link-results').addEventListener('click', function(event) {
      const item = event.target.closest('.pwss-link-result:not(.is-empty)');
      if (item) {
        chooseResult(item);
      }
    });

    dialog.querySelector('.pwss-link-results').addEventListener('keydown', function(event) {
      const item = event.target.closest('.pwss-link-result:not(.is-empty)');
      if (item && (event.key === 'Enter' || event.key === ' ')) {
        event.preventDefault();
        chooseResult(item);
      }
    });

    dialog.querySelector('form').addEventListener('submit', function(event) {
      if (!event.submitter || event.submitter.value !== 'save') {
        return;
      }

      event.preventDefault();
      saveLink();
    });

    dialog.addEventListener('close', function() {
      if (linkId) {
        tree.focusRow(linkId);
      }
    });
  }

  // ---------------------------------------------------------------------------
  // Row actions

  function setHidden(id, hidden) {
    const request = tree.isLink(id)
      ? post(data.actions.linkSave, { id: id, hidden: hidden })
      : post(data.actions.navSave, { id: id, nav: { hidden: hidden } });

    request.then(function(response) {
      mergeRows(response);
      tree.render();
      tree.focusRow(id);
    }).catch(function(error) {
      tree.showNotice(error.message, 'error');
    });
  }

  function deleteLink(id) {
    if (!window.confirm(format(i18n.deleteLinkConfirm, tree.titleOf(id)))) {
      return;
    }

    post(data.actions.linkDelete, { id: id }).then(function() {
      return tree.load();
    }).then(function() {
      tree.showNotice(i18n.linkDeleted, 'success');
    }).catch(function(error) {
      tree.showNotice(error.message, 'error');
    });
  }

  if (canEdit) {
    tree.addActionProvider(function(id) {
      const node = tree.getNode(id);
      const primary = [];
      const danger = [];

      if (!node) {
        return {};
      }

      const hidden = Boolean(node.flags & tree.flags.navHidden);

      if (tree.isLink(id)) {
        primary.push({ label: i18n.editLink, run: function() { openLinkDialog(id, 0); } });
        danger.push({ label: i18n.deleteLink, danger: true, run: function() { deleteLink(id); } });
      }

      primary.push({ label: hidden ? i18n.showInMenu : i18n.hideInMenu, run: function() { setHidden(id, !hidden); } });

      if (data.nesting) {
        primary.push({ after: 'addChild', label: i18n.addLink, run: function() { openLinkDialog(0, id); } });
      }

      return { primary: primary, danger: danger };
    });

    wrap.addEventListener('pwss:open', function(event) {
      if (tree.isLink(event.detail.id)) {
        openLinkDialog(event.detail.id, 0);
      }
    });

    const addLinkButton = wrap.querySelector('.pwss-add-link');
    if (addLinkButton) {
      addLinkButton.addEventListener('click', function() {
        openLinkDialog(0, 0);
      });
    }
  }

  // ---------------------------------------------------------------------------
  // Sync status

  if (syncButton) {
    syncButton.hidden = !canEdit;
    syncButton.addEventListener('click', function() {
      syncLabel.textContent = i18n.syncing;

      post(data.actions.menuSync, {}).then(function(response) {
        setSyncLabel(response.summary);
      }).catch(function(error) {
        setSyncLabel({ label: error.message, ok: false });
      });
    });
  }
})();
