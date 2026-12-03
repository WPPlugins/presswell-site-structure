/**
 * Term tree actions: quick edit, delete (one or many), and refreshing after core's Add
 * form creates a term.
 */
(function() {
  'use strict';

  const tree = window.pwssTree;

  if (!tree) {
    return;
  }

  const data = tree.data;
  const i18n = data.i18n || {};
  const wrap = document.querySelector('.pwss-tree-wrap');
  const editDialog = wrap.querySelector('.pwss-term-edit-dialog');
  const bulkDelete = wrap.querySelector('.pwss-bulk-delete');

  function format(template) {
    const args = Array.prototype.slice.call(arguments, 1);
    let index = 0;

    return String(template).replace(/%(\d+\$)?[sd]/g, function(match, position) {
      const value = position ? args[parseInt(position, 10) - 1] : args[index++];
      return value === undefined ? '' : String(value);
    });
  }

  function post(action, payload) {
    return tree.request(action, {}, payload);
  }

  function setError(message) {
    editDialog.querySelector('.pwss-dialog-error').textContent = message || '';
  }

  // ---------------------------------------------------------------------------
  // Quick edit

  let editId = 0;
  let original = null;

  function readFields() {
    const elements = editDialog.querySelector('form').elements;

    return {
      name: elements.name.value,
      slug: elements.slug.value,
      description: elements.description.value
    };
  }

  function openQuickEdit(id) {
    if (!editDialog || typeof editDialog.showModal !== 'function') {
      return;
    }

    editId = id;
    original = null;
    editDialog.querySelector('.pwss-dialog-title').textContent = format(i18n.quickEditTitle, tree.titleOf(id));
    editDialog.querySelector('.pwss-dialog-loading').hidden = false;
    editDialog.querySelector('.pwss-edit-fields').hidden = true;
    setError('');
    editDialog.showModal();

    tree.request(data.actions.termGet, { id: id }).then(function(response) {
      const elements = editDialog.querySelector('form').elements;

      elements.name.value = response.fields.name;
      elements.slug.value = response.fields.slug;
      elements.description.value = response.fields.description;
      original = readFields();

      editDialog.querySelector('.pwss-dialog-loading').hidden = true;
      editDialog.querySelector('.pwss-edit-fields').hidden = false;
      elements.name.focus();
    }).catch(function(error) {
      editDialog.querySelector('.pwss-dialog-loading').hidden = true;
      setError(error.message);
    });
  }

  function saveQuickEdit() {
    const current = readFields();
    const changed = {};

    Object.keys(current).forEach(function(key) {
      if (current[key] !== original[key]) {
        changed[key] = current[key];
      }
    });

    if (!Object.keys(changed).length) {
      editDialog.close();
      return;
    }

    setError('');

    post(data.actions.termSave, { id: editId, fields: changed }).then(function(response) {
      tree.mergeNodes(response.nodes);
      Object.keys(response.details || {}).forEach(function(key) {
        tree.setDetails(key, response.details[key]);
      });
      editDialog.close();
      tree.render();
      tree.focusRow(editId);
      tree.showNotice(i18n.saved, 'success');
    }).catch(function(error) {
      setError(error.message);
    });
  }

  if (editDialog) {
    editDialog.querySelector('form').addEventListener('submit', function(event) {
      if (!event.submitter || event.submitter.value !== 'save') {
        return;
      }

      event.preventDefault();

      if (original) {
        saveQuickEdit();
      }
    });

    editDialog.addEventListener('close', function() {
      if (editId) {
        tree.focusRow(editId);
      }
    });
  }

  // ---------------------------------------------------------------------------
  // Delete

  function deleteTerms(ids) {
    const message = ids.length === 1 ? format(i18n.deleteTermConfirm, tree.titleOf(ids[0])) : format(i18n.deleteTermsConfirm, ids.length);

    if (!window.confirm(message)) {
      return;
    }

    post(data.actions.termDelete, { ids: ids }).then(function(response) {
      const failed = Object.keys(response.failed || {});
      const deleted = response.deleted || [];

      if (ids.length > 1) {
        tree.clearSelection();
      }

      return tree.load().then(function() {
        if (failed.length) {
          tree.showNotice(format(i18n.termsDeleted, deleted.length) + ' ' + format(i18n.termsDeleteFailed, failed.length, response.failed[failed[0]]), 'warning');
        } else {
          tree.showNotice(format(i18n.termsDeleted, deleted.length), 'success');
        }
      });
    }).catch(function(error) {
      tree.showNotice(error.message, 'error');
    });
  }

  if (bulkDelete) {
    bulkDelete.addEventListener('click', function() {
      const ids = tree.getSelected();

      if (ids.length) {
        deleteTerms(ids);
      }
    });
  }

  // ---------------------------------------------------------------------------
  // Row actions

  tree.addActionProvider(function(id, info) {
    const primary = [];
    const danger = [];

    if (!info || info.can_edit !== false) {
      primary.push({ label: i18n.quickEdit, run: function() { openQuickEdit(id); } });
    }

    if (info && info.order_posts_url) {
      primary.push({ label: i18n.orderPosts, href: info.order_posts_url });
    }

    if (info && info.can_delete) {
      danger.push({ label: i18n.deleteTerm, danger: true, run: function() { deleteTerms([id]); } });
    }

    return { primary: primary, danger: danger };
  });

  // ---------------------------------------------------------------------------
  // Core's Add form adds terms over AJAX (action=add-tag); show them in the tree.

  if (window.jQuery) {
    window.jQuery(document).ajaxSuccess(function(event, xhr, settings) {
      if (settings && typeof settings.data === 'string' && settings.data.indexOf('action=add-tag') !== -1) {
        tree.load();
      }
    });
  }
})();
