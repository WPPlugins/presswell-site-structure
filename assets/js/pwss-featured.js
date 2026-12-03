/**
 * Featured posts: the star toggle in post lists, the "Feature" row action in trees, and
 * "Remove from featured" on the Featured screen.
 */
(function() {
  'use strict';

  const data = window.PWSS_FEATURED;

  if (!data) {
    return;
  }

  const i18n = data.i18n || {};

  function format(template, value) {
    return String(template).replace('%s', value);
  }

  function speak(message) {
    if (window.wp && window.wp.a11y && window.wp.a11y.speak) {
      window.wp.a11y.speak(message);
    }
  }

  function toggle(id, featured) {
    const body = new URLSearchParams();
    body.set('action', data.action);
    body.set('nonce', data.nonce);
    body.set('post_id', String(id));
    body.set('featured', featured ? '1' : '0');

    return fetch(data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body }).then(function(response) {
      return response.json().catch(function() {
        return { success: false, data: { message: i18n.failed } };
      });
    }).then(function(json) {
      if (!json || !json.success) {
        throw new Error((json && json.data && json.data.message) || i18n.failed);
      }

      return json.data;
    });
  }

  // ---------------------------------------------------------------------------
  // List table: a star button per row.

  function initList() {
    const header = document.querySelector('.wp-header-end');
    let notice = null;

    function showError(message) {
      if (!notice) {
        notice = document.createElement('div');
        notice.className = 'notice notice-error inline pwss-featured-notice';
        notice.setAttribute('role', 'alert');
        notice.appendChild(document.createElement('p'));

        if (header && header.parentNode) {
          header.parentNode.insertBefore(notice, header.nextSibling);
        }
      }

      notice.hidden = false;
      notice.firstChild.textContent = message;
      speak(message);
    }

    function setButton(button, featured) {
      const icon = button.querySelector('.dashicons');
      button.setAttribute('aria-pressed', featured ? 'true' : 'false');
      icon.classList.toggle('dashicons-star-filled', featured);
      icon.classList.toggle('dashicons-star-empty', !featured);
    }

    function titleOf(button) {
      const row = button.closest('tr');
      const title = row && row.querySelector('.row-title');

      return title ? title.textContent.trim() : '';
    }

    document.addEventListener('click', function(event) {
      const button = event.target.closest('.pwss-featured-toggle');

      if (!button || button.disabled) {
        return;
      }

      const featured = button.getAttribute('aria-pressed') !== 'true';
      button.disabled = true;

      if (notice) {
        notice.hidden = true;
      }

      toggle(button.dataset.id, featured).then(function(result) {
        setButton(button, result.featured);

        (result.replaced || []).forEach(function(id) {
          const other = document.querySelector('.pwss-featured-toggle[data-id="' + id + '"]');

          if (other) {
            setButton(other, false);
          }
        });

        speak(format(result.featured ? i18n.nowFeatured : i18n.noLongerFeatured, titleOf(button)));
      }).catch(function(error) {
        showError(error.message);
      }).then(function() {
        button.disabled = false;
      });
    });
  }

  // ---------------------------------------------------------------------------
  // Trees and the Featured screen: a row action, and the star from row details.

  function initTree() {
    const tree = window.pwssTree;

    if (!tree) {
      return;
    }

    const star = { icon: 'star-filled', label: i18n.featured };

    function starButton(featured) {
      return { key: 'featured', icon: featured ? 'star-filled' : 'star-empty', label: featured ? i18n.unfeature : i18n.feature, pressed: featured };
    }

    function setFeatured(id, featured) {
      const info = tree.getDetails(id);

      if (!info) {
        return;
      }

      // A new object: the tree rebuilds a row when its details object changes.
      const next = Object.assign({}, info, { featured: featured });
      next.icons = (info.icons || []).filter(function(entry) { return entry.icon !== star.icon; });
      next.buttons = (info.buttons || []).filter(function(entry) { return entry.key !== 'featured'; });

      if (info.can_feature) {
        next.buttons.push(starButton(featured));
      } else if (featured) {
        next.icons.unshift(star);
      }

      tree.setDetails(id, next);
    }

    function run(id, featured) {
      toggle(id, featured).then(function(result) {
        if (data.mode === 'featured' && !result.featured) {
          // The Featured screen lists only featured posts.
          tree.removeNode(id);
        } else {
          setFeatured(id, result.featured);
        }

        (result.replaced || []).forEach(function(other) {
          if (data.mode === 'featured') {
            tree.removeNode(other);
          } else {
            setFeatured(other, false);
          }
        });

        tree.render();
        tree.showNotice(format(result.featured ? i18n.nowFeatured : i18n.noLongerFeatured, tree.titleOf(id)), 'success');
      }).catch(function(error) {
        tree.showNotice(error.message, 'error');
      });
    }

    // Bulk bar: "Feature" and "Remove from featured" for the selected rows. The tree shows
    // and hides every .pwss-bulk-action with the selection.
    const trash = data.mode === 'tree' ? document.querySelector('.pwss-bulk-bar .pwss-bulk-trash') : null;

    function bulk(featured) {
      const ids = tree.getSelected();

      if (!ids.length) {
        return;
      }

      const body = new URLSearchParams();
      body.set('action', data.bulkAction);
      body.set('nonce', data.nonce);
      body.set('ids', ids.join(','));
      body.set('featured', featured ? '1' : '0');

      fetch(data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body }).then(function(response) {
        return response.json();
      }).then(function(json) {
        if (!json || !json.success) {
          throw new Error((json && json.data && json.data.message) || i18n.failed);
        }

        const result = json.data;
        result.changed.forEach(function(id) { setFeatured(id, featured); });
        result.replaced.forEach(function(id) { setFeatured(id, false); });
        tree.render();
        tree.showNotice(result.message, result.refused.length ? 'warning' : 'success');
      }).catch(function(error) {
        tree.showNotice(error.message || i18n.failed, 'error');
      });
    }

    if (trash) {
      [[true, i18n.bulkFeature], [false, i18n.bulkUnfeature]].reduce(function(after, entry) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'page-title-action pwss-bulk-action pwss-bulk-featured';
        button.hidden = trash.hidden;
        button.textContent = entry[1];
        button.addEventListener('click', function() { bulk(entry[0]); });
        after.insertAdjacentElement('afterend', button);

        return button;
      }, trash);
    }

    // The star beside each row's actions menu.
    tree.addRowButton('featured', function(id, info) {
      if (info && info.can_feature) {
        run(id, data.mode === 'featured' ? false : !info.featured);
      }
    });

    tree.addActionProvider(function(id, info) {
      if (tree.isLink(id) || !info || !info.can_feature) {
        return {};
      }

      const featured = data.mode === 'featured' || Boolean(info.featured);

      return {
        primary: [{
          label: featured ? i18n.unfeature : i18n.feature,
          run: function() { run(id, !featured); }
        }]
      };
    });
  }

  if (data.mode === 'list') {
    initList();
  } else {
    initTree();
  }
})();
