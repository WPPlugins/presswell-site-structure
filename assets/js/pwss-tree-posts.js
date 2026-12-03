/**
 * Tree row actions for posts: quick edit, adding pages, and trash with undo.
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
  const editDialog = wrap.querySelector('.pwss-edit-dialog');
  const createDialog = wrap.querySelector('.pwss-create-dialog');
  const trashDialog = wrap.querySelector('.pwss-trash-dialog');
  const bulkDialog = wrap.querySelector('.pwss-bulk-dialog');
  const cloneDialog = wrap.querySelector('.pwss-clone-dialog');
  const bulkBar = wrap.querySelector('.pwss-bulk-bar');

  function format(template) {
    const args = Array.prototype.slice.call(arguments, 1);
    let index = 0;

    return String(template).replace(/%(\d+\$)?[sd]/g, function(match, position) {
      const value = position ? args[parseInt(position, 10) - 1] : args[index++];
      return value === undefined ? '' : String(value);
    });
  }

  function post(action, payload) {
    return tree.request(action, {}, payload, data.postNonce);
  }

  function fillSelect(select, pairs, selected) {
    select.textContent = '';

    pairs.forEach(function(pair) {
      const option = document.createElement('option');
      option.value = String(pair[0]);
      option.textContent = pair[1];
      option.selected = String(pair[0]) === String(selected);
      select.appendChild(option);
    });
  }

  function toggleField(dialog, name, show) {
    const field = dialog.querySelector('[data-field="' + name + '"]');

    if (field) {
      field.hidden = !show;
    }
  }

  function setError(dialog, message) {
    dialog.querySelector('.pwss-dialog-error').textContent = message || '';
  }

  function setBusy(dialog, busy) {
    dialog.querySelectorAll('button[type="submit"]').forEach(function(button) {
      if (button.value !== 'cancel') {
        button.disabled = busy;
      }
    });
  }

  // Pages only: links under a trashed page stay, hidden with it.
  function countDescendants(id) {
    let count = 0;
    let level = tree.getChildren(id).filter(function(child) { return !tree.isLink(child); });

    while (level.length) {
      count += level.length;
      let next = [];
      level.forEach(function(child) {
        next = next.concat(tree.getChildren(child).filter(function(grandchild) { return !tree.isLink(grandchild); }));
      });
      level = next;
    }

    return count;
  }

  // ---------------------------------------------------------------------------
  // Quick edit: taxonomies and custom fields, built from the form data

  let editTaxonomies = [];
  let editCustom = [];

  function makeField(labelText, control, id) {
    const field = document.createElement('p');
    const label = document.createElement('label');

    field.className = 'pwss-field';
    label.textContent = labelText;
    label.htmlFor = id;
    control.id = id;
    field.appendChild(label);
    field.appendChild(control);

    return field;
  }

  function renderTaxonomyFields(taxonomies) {
    const list = editDialog.querySelector('.pwss-tax-list');
    list.textContent = '';
    editTaxonomies = taxonomies || [];

    editTaxonomies.forEach(function(taxonomy) {
      const id = 'pwss-edit-tax-' + taxonomy.name;

      if (!taxonomy.hierarchical) {
        const input = document.createElement('input');
        input.type = 'text';
        input.className = 'widefat';
        input.dataset.taxonomy = taxonomy.name;
        input.value = taxonomy.value;
        input.autocomplete = 'off';

        const field = makeField(taxonomy.label, input, id);
        const hint = document.createElement('span');
        hint.className = 'pwss-field-description';
        hint.textContent = i18n.termSeparatorHint;
        field.appendChild(hint);
        list.appendChild(field);
        return;
      }

      const field = document.createElement('div');
      const label = document.createElement('span');
      const checklist = document.createElement('ul');
      const chosen = new Set(taxonomy.value.map(Number));

      field.className = 'pwss-field';
      label.className = 'pwss-field-label';
      label.id = id + '-label';
      label.textContent = taxonomy.label;
      checklist.className = 'pwss-term-checklist';
      checklist.dataset.taxonomy = taxonomy.name;
      checklist.setAttribute('role', 'group');
      checklist.setAttribute('aria-labelledby', label.id);

      taxonomy.terms.forEach(function(term) {
        const item = document.createElement('li');
        const termLabel = document.createElement('label');
        const box = document.createElement('input');

        box.type = 'checkbox';
        box.value = String(term[0]);
        box.checked = chosen.has(Number(term[0]));
        item.style.setProperty('--pwss-depth', String(term[2]));
        termLabel.appendChild(box);
        termLabel.appendChild(document.createTextNode(' ' + term[1]));
        item.appendChild(termLabel);
        checklist.appendChild(item);
      });

      field.appendChild(label);

      if (taxonomy.terms.length) {
        field.appendChild(checklist);
      } else {
        const none = document.createElement('span');
        none.className = 'pwss-field-description';
        none.textContent = taxonomy.empty;
        field.appendChild(none);
      }

      if (taxonomy.truncated) {
        const note = document.createElement('span');
        note.className = 'pwss-field-description';
        note.textContent = i18n.termsTruncated;
        field.appendChild(note);
      }

      list.appendChild(field);
    });

    toggleField(editDialog, 'taxonomies', editTaxonomies.length > 0);
  }

  function renderCustomFields(fields) {
    const list = editDialog.querySelector('.pwss-custom-list');
    list.textContent = '';
    editCustom = fields || [];

    editCustom.forEach(function(definition) {
      const id = 'pwss-edit-custom-' + definition.key;
      let control;
      let field;

      if (definition.type === 'checkbox') {
        const label = document.createElement('label');
        control = document.createElement('input');
        control.type = 'checkbox';
        control.id = id;
        control.checked = Boolean(definition.value);
        label.appendChild(control);
        label.appendChild(document.createTextNode(' ' + definition.label));
        field = document.createElement('p');
        field.className = 'pwss-field pwss-field-check';
        field.appendChild(label);
      } else {
        if (definition.type === 'select') {
          control = document.createElement('select');
          fillSelect(control, [['', i18n.noChoice]].concat(definition.options), definition.value);
        } else if (definition.type === 'textarea') {
          control = document.createElement('textarea');
          control.rows = 3;
          control.value = definition.value;
        } else {
          control = document.createElement('input');
          control.type = definition.type === 'url' ? 'url' : (definition.type === 'number' ? 'number' : (definition.type === 'date' ? 'date' : 'text'));
          control.value = definition.value;
          if (definition.type !== 'date' && definition.type !== 'number') {
            control.className = 'widefat';
          }
          if (definition.type === 'number') {
            control.step = 'any';
          }
        }
        field = makeField(definition.label, control, id);
      }

      control.dataset.customKey = definition.key;

      if (definition.description) {
        const description = document.createElement('span');
        description.className = 'pwss-field-description';
        description.textContent = definition.description;
        field.appendChild(description);
      }

      list.appendChild(field);
    });

    toggleField(editDialog, 'custom', editCustom.length > 0);
  }

  function readTaxonomyFields() {
    const values = {};

    editTaxonomies.forEach(function(taxonomy) {
      if (taxonomy.hierarchical) {
        const boxes = editDialog.querySelectorAll('.pwss-term-checklist[data-taxonomy="' + taxonomy.name + '"] input:checked');
        values[taxonomy.name] = Array.prototype.map.call(boxes, function(box) { return Number(box.value); }).sort(function(a, b) { return a - b; });
      } else {
        values[taxonomy.name] = editDialog.querySelector('input[data-taxonomy="' + taxonomy.name + '"]').value.trim();
      }
    });

    return values;
  }

  function readCustomFields() {
    const values = {};

    editDialog.querySelectorAll('[data-custom-key]').forEach(function(control) {
      values[control.dataset.customKey] = control.type === 'checkbox' ? (control.checked ? '1' : '') : control.value;
    });

    return values;
  }

  // Keys of `current` whose values differ from `original`, compared as JSON.
  function changedValues(current, original) {
    const changed = {};

    Object.keys(current).forEach(function(key) {
      if (JSON.stringify(current[key]) !== JSON.stringify(original[key])) {
        changed[key] = current[key];
      }
    });

    return changed;
  }

  const NAV_FIELDS = { nav_hidden: 'hidden', nav_target: 'target', nav_label: 'label', nav_attr_title: 'attr_title', nav_classes: 'classes', nav_url: 'url' };
  let editHasNav = false;

  // ---------------------------------------------------------------------------
  // Quick edit

  let editId = 0;
  let editOriginal = null;

  function readEditFields() {
    const form = editDialog.querySelector('form');
    const nav = {};

    if (editHasNav) {
      Object.keys(NAV_FIELDS).forEach(function(name) {
        const input = form.elements[name];
        nav[NAV_FIELDS[name]] = input.type === 'checkbox' ? input.checked : input.value;
      });
    }

    return {
      nav: nav,
      terms: readTaxonomyFields(),
      custom: readCustomFields(),
      title: form.elements.title.value,
      slug: form.elements.slug.value,
      status: form.elements.status.value,
      date: form.elements.date.value,
      author: form.elements.author.value,
      template: form.elements.template.value,
      password: form.elements.password.value,
      comments: form.elements.comments.checked
    };
  }

  function openQuickEdit(id) {
    if (typeof editDialog.showModal !== 'function') {
      return;
    }

    editId = id;
    editOriginal = null;
    editDialog.querySelector('.pwss-dialog-title').textContent = format(i18n.quickEditTitle, tree.titleOf(id));
    editDialog.querySelector('.pwss-dialog-loading').hidden = false;
    editDialog.querySelector('.pwss-edit-fields').hidden = true;
    setError(editDialog, '');
    setBusy(editDialog, true);
    editDialog.showModal();

    tree.request(data.actions.postGet, { id: id }, undefined, data.postNonce).then(function(form) {
      const elements = editDialog.querySelector('form').elements;
      const fields = form.fields;

      elements.title.value = fields.title;
      elements.slug.value = fields.slug;
      elements.date.value = fields.date;
      elements.password.value = fields.password;
      elements.comments.checked = Boolean(fields.comments);
      fillSelect(elements.status, form.options.statuses, fields.status);
      fillSelect(elements.author, form.options.authors, fields.author);
      fillSelect(elements.template, form.options.templates, fields.template);

      toggleField(editDialog, 'author', form.can.author && form.options.authors.length > 0);
      toggleField(editDialog, 'template', form.options.templates.length > 1);
      toggleField(editDialog, 'password', form.can.publish);
      toggleField(editDialog, 'comments', form.can.comments);

      renderTaxonomyFields(form.taxonomies);
      renderCustomFields(form.custom);

      editHasNav = Boolean(form.nav);
      toggleField(editDialog, 'nav', editHasNav);

      if (editHasNav) {
        elements.nav_hidden.checked = Boolean(form.nav.hidden);
        elements.nav_target.checked = Boolean(form.nav.target);
        elements.nav_label.value = form.nav.label;
        elements.nav_attr_title.value = form.nav.attr_title;
        elements.nav_classes.value = form.nav.classes;
        elements.nav_url.value = form.nav.url;
      }

      editOriginal = readEditFields();
      editDialog.querySelector('.pwss-dialog-loading').hidden = true;
      editDialog.querySelector('.pwss-edit-fields').hidden = false;
      setBusy(editDialog, false);
      elements.title.focus();
    }).catch(function(error) {
      editDialog.querySelector('.pwss-dialog-loading').hidden = true;
      setError(editDialog, error.message);
    });
  }

  function saveQuickEdit() {
    const current = readEditFields();
    const changed = {};

    Object.keys(current).forEach(function(key) {
      // Grouped fields send only the members that changed.
      if (key === 'nav' || key === 'terms' || key === 'custom') {
        const group = changedValues(current[key], editOriginal[key]);

        if (Object.keys(group).length) {
          changed[key] = group;
        }
        return;
      }

      if (current[key] !== editOriginal[key]) {
        changed[key] = current[key];
      }
    });

    if (!Object.keys(changed).length) {
      editDialog.close();
      return;
    }

    setBusy(editDialog, true);
    setError(editDialog, '');

    post(data.actions.postSave, { id: editId, fields: changed }).then(function(response) {
      tree.mergeNodes(response.nodes);
      Object.keys(response.details || {}).forEach(function(key) {
        tree.setDetails(key, response.details[key]);
      });
      editDialog.close();
      tree.render();
      tree.focusRow(editId);
      tree.showNotice(i18n.saved, 'success');
    }).catch(function(error) {
      setBusy(editDialog, false);
      setError(editDialog, error.message);
    });
  }

  editDialog.querySelector('form').addEventListener('submit', function(event) {
    if (!event.submitter || event.submitter.value !== 'save') {
      return;
    }

    event.preventDefault();

    if (editOriginal) {
      saveQuickEdit();
    }
  });

  editDialog.addEventListener('close', function() {
    if (editId) {
      tree.focusRow(editId);
    }
  });

  // ---------------------------------------------------------------------------
  // Add pages

  let createMode = 'top';
  let createRef = 0;

  function addTitleRow(value) {
    const list = createDialog.querySelector('.pwss-create-title-list');
    const item = document.createElement('li');
    const input = document.createElement('input');

    input.type = 'text';
    input.className = 'widefat pwss-create-title';
    input.value = value || '';
    input.setAttribute('aria-label', i18n.titleLabel);
    item.appendChild(input);
    list.appendChild(item);

    return input;
  }

  function openCreate(mode, ref) {
    if (typeof createDialog.showModal !== 'function') {
      return;
    }

    createMode = mode;
    createRef = ref;

    const titles = {
      top: i18n.addTopTitle,
      child: format(i18n.addChildTitle, ref ? tree.titleOf(ref) : ''),
      before: format(i18n.insertBeforeTitle, ref ? tree.titleOf(ref) : ''),
      after: format(i18n.insertAfterTitle, ref ? tree.titleOf(ref) : '')
    };

    createDialog.querySelector('.pwss-dialog-title').textContent = titles[mode];
    createDialog.querySelector('.pwss-create-title-list').textContent = '';
    setError(createDialog, '');
    setBusy(createDialog, false);

    const elements = createDialog.querySelector('form').elements;
    const statusPairs = Object.keys(data.createStatuses).map(function(key) { return [key, data.createStatuses[key]]; });
    const templatePairs = Object.keys(data.templates).map(function(key) { return [key, data.templates[key]]; });

    fillSelect(elements.status, statusPairs, 'draft');
    fillSelect(elements.template, templatePairs, 'default');
    toggleField(createDialog, 'template', templatePairs.length > 1);

    const first = addTitleRow('');
    createDialog.showModal();
    first.focus();
  }

  function submitCreate(andEdit) {
    const titles = Array.prototype.map.call(createDialog.querySelectorAll('.pwss-create-title'), function(input) {
      return input.value.trim();
    }).filter(function(title) {
      return title !== '';
    });

    if (!titles.length) {
      setError(createDialog, i18n.enterTitle);
      return;
    }

    const elements = createDialog.querySelector('form').elements;
    setBusy(createDialog, true);
    setError(createDialog, '');

    post(data.actions.postCreate, {
      titles: titles,
      mode: createMode,
      ref: createRef,
      status: elements.status.value,
      template: elements.template.value
    }).then(function(response) {
      tree.mergeNodes(response.nodes);
      Object.keys(response.details || {}).forEach(function(key) {
        tree.setDetails(key, response.details[key]);
      });
      tree.applyChildren(response.children);

      if (createMode === 'child') {
        tree.expand(createRef);
      }

      createDialog.close();

      const firstId = response.ids[0];
      const firstDetails = tree.getDetails(firstId);

      if (andEdit && firstDetails && firstDetails.edit_url) {
        window.location.href = firstDetails.edit_url;
        return;
      }

      tree.render();
      tree.focusRow(firstId);
      tree.showNotice(format(i18n.added, response.ids.length), 'success');
    }).catch(function(error) {
      setBusy(createDialog, false);
      setError(createDialog, error.message);
    });
  }

  createDialog.querySelector('.pwss-create-add-row').addEventListener('click', function() {
    addTitleRow('').focus();
  });

  createDialog.querySelector('.pwss-create-title-list').addEventListener('keydown', function(event) {
    // Enter in a title adds the next row, so a list of pages can be typed quickly.
    if (event.key === 'Enter' && event.target.classList.contains('pwss-create-title') && !event.shiftKey) {
      event.preventDefault();
      addTitleRow('').focus();
    }
  });

  createDialog.querySelector('form').addEventListener('submit', function(event) {
    if (!event.submitter || event.submitter.value === 'cancel') {
      return;
    }

    event.preventDefault();
    submitCreate(event.submitter.value === 'edit');
  });

  const addPagesButton = wrap.querySelector('.pwss-add-pages');
  if (addPagesButton) {
    addPagesButton.addEventListener('click', function() {
      openCreate('top', 0);
    });
  }

  // ---------------------------------------------------------------------------
  // Trash

  let trashIds = [];
  const trashLink = wrap.querySelector('.pwss-trash-link');

  // Keep the header's Trash count current without reloading the page.
  function adjustTrashCount(delta) {
    if (!trashLink) {
      return;
    }

    const count = Math.max(0, (parseInt(trashLink.dataset.count, 10) || 0) + delta);
    trashLink.dataset.count = String(count);
    trashLink.querySelector('.pwss-trash-count').textContent = count.toLocaleString();
    trashLink.hidden = count === 0;
  }

  function trash(ids, withChildren) {
    const request = ids.length === 1
      ? post(data.actions.postTrash, { id: ids[0], children: withChildren })
      : post(data.actions.postBulkTrash, { ids: ids, children: withChildren });

    request.then(function(response) {
      const trashed = response.trashed || [];
      adjustTrashCount(trashed.length);

      if (ids.length > 1) {
        tree.clearSelection();
      }

      return tree.load().then(function() {
        tree.showNotice(format(i18n.trashed, trashed.length), 'success', {
          label: i18n.undo,
          run: function() {
            post(data.actions.postRestore, { ids: trashed }).then(function(restoreResponse) {
              adjustTrashCount(-((restoreResponse.restored || []).length));
              return tree.load();
            }).then(function() {
              tree.showNotice(i18n.restored, 'success');
              tree.focusRow(ids[0]);
            }).catch(function(error) {
              tree.showNotice(error.message, 'error');
            });
          }
        });
      });
    }).catch(function(error) {
      tree.showNotice(error.message, 'error');
    });
  }

  // Descendants of the given items that aren't themselves in the list.
  function countOtherDescendants(ids) {
    const listed = new Set(ids);
    const counted = new Set();
    let level = [];

    ids.forEach(function(id) {
      level = level.concat(tree.getChildren(id));
    });

    while (level.length) {
      let next = [];
      level.forEach(function(child) {
        if (tree.isLink(child) || counted.has(child)) {
          return;
        }
        if (!listed.has(child)) {
          counted.add(child);
        }
        next = next.concat(tree.getChildren(child));
      });
      level = next;
    }

    return counted.size;
  }

  function openTrash(ids) {
    const descendants = ids.length === 1 ? countDescendants(ids[0]) : countOtherDescendants(ids);

    if (!descendants) {
      trash(ids, false);
      return;
    }

    if (typeof trashDialog.showModal !== 'function') {
      return;
    }

    trashIds = ids;
    const single = ids.length === 1;

    trashDialog.querySelector('.pwss-dialog-title').textContent = single ? format(i18n.trashTitle, tree.titleOf(ids[0])) : format(i18n.bulkTrashTitle, ids.length);
    trashDialog.querySelector('.pwss-trash-item-label').textContent = format(single ? i18n.trashOnly : i18n.bulkTrashOnly, descendants);
    trashDialog.querySelector('.pwss-trash-children-label').textContent = format(single ? i18n.trashWithChildren : i18n.bulkTrashWithChildren, descendants);
    trashDialog.querySelector('input[value="item"]').checked = true;
    setError(trashDialog, '');
    trashDialog.showModal();
  }

  trashDialog.querySelector('form').addEventListener('submit', function(event) {
    if (!event.submitter || event.submitter.value !== 'trash') {
      return;
    }

    const scope = trashDialog.querySelector('input[name="scope"]:checked').value;
    trash(trashIds, scope === 'children');
  });

  // ---------------------------------------------------------------------------
  // Bulk actions

  function withNoChange(pairs) {
    return [['', i18n.noChange]].concat(pairs);
  }

  function openBulkEdit() {
    const ids = tree.getSelected();

    if (!ids.length || typeof bulkDialog.showModal !== 'function') {
      return;
    }

    const elements = bulkDialog.querySelector('form').elements;
    const statuses = Object.keys(data.bulkStatuses || {}).map(function(key) { return [key, data.bulkStatuses[key]]; });
    const templates = Object.keys(data.templates || {}).map(function(key) { return [key, data.templates[key]]; });

    bulkDialog.querySelector('.pwss-dialog-title').textContent = format(i18n.bulkEditTitle, ids.length);
    fillSelect(elements.status, withNoChange(statuses), '');
    fillSelect(elements.author, withNoChange(data.authors || []), '');
    fillSelect(elements.template, withNoChange(templates), '');
    elements.nav_hidden.value = '';
    toggleField(bulkDialog, 'author', (data.authors || []).length > 0);
    toggleField(bulkDialog, 'template', templates.length > 1);
    toggleField(bulkDialog, 'nav_hidden', Boolean(data.menu && data.menu.enabled && data.menu.canEdit));
    setError(bulkDialog, '');
    setBusy(bulkDialog, false);
    bulkDialog.showModal();
  }

  function submitBulkEdit() {
    const ids = tree.getSelected();
    const elements = bulkDialog.querySelector('form').elements;
    const fields = {};

    ['status', 'author', 'template', 'nav_hidden'].forEach(function(name) {
      if (elements[name] && elements[name].value !== '') {
        fields[name] = elements[name].value;
      }
    });

    if (!Object.keys(fields).length) {
      bulkDialog.close();
      return;
    }

    setBusy(bulkDialog, true);

    post(data.actions.postBulkEdit, { ids: ids, fields: fields }).then(function(response) {
      tree.mergeNodes(response.nodes);
      Object.keys(response.details || {}).forEach(function(key) {
        tree.setDetails(key, response.details[key]);
      });
      bulkDialog.close();
      tree.render();

      const failed = Object.keys(response.failed || {});
      if (failed.length) {
        tree.showNotice(format(i18n.bulkUpdated, response.updated.length) + ' ' + format(i18n.bulkFailed, failed.length, response.failed[failed[0]]), 'warning');
      } else {
        tree.showNotice(format(i18n.bulkUpdated, response.updated.length), 'success');
      }
    }).catch(function(error) {
      setBusy(bulkDialog, false);
      setError(bulkDialog, error.message);
    });
  }

  if (bulkBar) {
    bulkBar.querySelector('.pwss-bulk-edit').addEventListener('click', openBulkEdit);
    bulkBar.querySelector('.pwss-bulk-trash').addEventListener('click', function() {
      const ids = tree.getSelected();
      if (ids.length) {
        openTrash(ids);
      }
    });

    bulkDialog.querySelector('form').addEventListener('submit', function(event) {
      if (!event.submitter || event.submitter.value !== 'save') {
        return;
      }

      event.preventDefault();
      submitBulkEdit();
    });
  }

  // ---------------------------------------------------------------------------
  // Clone

  let cloneId = 0;

  function openClone(id) {
    if (typeof cloneDialog.showModal !== 'function') {
      return;
    }

    cloneId = id;
    const elements = cloneDialog.querySelector('form').elements;
    const descendants = countDescendants(id);
    const statusPairs = Object.keys(data.createStatuses).map(function(key) { return [key, data.createStatuses[key]]; });

    cloneDialog.querySelector('.pwss-dialog-title').textContent = format(i18n.cloneTitle, tree.titleOf(id));
    elements.count.value = '1';
    fillSelect(elements.status, statusPairs, 'draft');
    elements.children.checked = false;
    cloneDialog.querySelector('.pwss-clone-children-label').textContent = format(i18n.cloneChildren, descendants);
    toggleField(cloneDialog, 'children', descendants > 0);
    setError(cloneDialog, '');
    setBusy(cloneDialog, false);
    cloneDialog.showModal();
  }

  cloneDialog.querySelector('form').addEventListener('submit', function(event) {
    if (!event.submitter || event.submitter.value !== 'clone') {
      return;
    }

    event.preventDefault();
    const elements = cloneDialog.querySelector('form').elements;
    setBusy(cloneDialog, true);

    post(data.actions.postClone, {
      id: cloneId,
      count: parseInt(elements.count.value, 10) || 1,
      status: elements.status.value,
      children: elements.children.checked
    }).then(function(response) {
      cloneDialog.close();

      return tree.load().then(function() {
        tree.focusRow(response.ids[0]);
        tree.showNotice(format(i18n.cloned, response.total), 'success');
      });
    }).catch(function(error) {
      setBusy(cloneDialog, false);
      setError(cloneDialog, error.message);
    });
  });

  // ---------------------------------------------------------------------------
  // Row actions

  // ---------------------------------------------------------------------------
  // Hide in tree

  function setTreeHidden(id, hidden) {
    post(data.actions.postTreeHide, { ids: [id], hidden: hidden }).then(function(response) {
      tree.mergeNodes(response.nodes);
      Object.keys(response.details || {}).forEach(function(key) {
        tree.setDetails(key, response.details[key]);
      });
      tree.render();

      if (hidden) {
        tree.showNotice(format(i18n.treeHiddenNotice, tree.titleOf(id)), 'success');
      } else {
        tree.focusRow(id);
        tree.showNotice(i18n.saved, 'success');
      }
    }).catch(function(error) {
      tree.showNotice(error.message, 'error');
    });
  }

  tree.addActionProvider(function(id, info) {
    const primary = [];
    const danger = [];
    const node = tree.getNode(id);

    if (tree.isLink(id)) {
      return {};
    }

    const canEdit = !info || info.can_edit !== false;
    const childDepth = tree.depthOf(id) + 2;
    const childAllowed = data.nesting && (!data.maxDepth || childDepth <= data.maxDepth);

    if (canEdit) {
      primary.push({ label: i18n.quickEdit, run: function() { openQuickEdit(id); } });
    }

    if (data.canCreate) {
      if (childAllowed) {
        primary.push({ key: 'addChild', label: i18n.addChild, run: function() { openCreate('child', id); } });
      }

      if (data.canReorder) {
        primary.push({ label: i18n.insertBefore, run: function() { openCreate('before', id); } });
        primary.push({ label: i18n.insertAfter, run: function() { openCreate('after', id); } });
      }
    }

    if (data.canCreate && canEdit) {
      primary.push({ label: i18n.clone, run: function() { openClone(id); } });
    }

    if (canEdit && node && data.actions.postTreeHide) {
      const hidden = Boolean(node.flags & tree.flags.treeHidden);
      primary.push({ label: hidden ? i18n.showInTree : i18n.hideInTree, run: function() { setTreeHidden(id, !hidden); } });
    }

    if (node && (!info || info.can_delete)) {
      danger.push({ label: i18n.trash, danger: true, run: function() { openTrash([id]); } });
    }

    return { primary: primary, danger: danger };
  });
})();
