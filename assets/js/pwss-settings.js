/**
 * Settings screen. Every tab: forms and buttons with `data-pwss-confirm` ask before
 * submitting. Post Types tab: the root page picker. Typing searches pages by title (or
 * ID); choosing one sets the hidden page ID. Clearing the box sets no root page.
 */
(function() {
  'use strict';

  document.addEventListener('submit', function(event) {
    const button = event.submitter;
    const message = (button && button.getAttribute('data-pwss-confirm')) || event.target.getAttribute('data-pwss-confirm');

    if (message && !window.confirm(message)) {
      event.preventDefault();
    }
  });

  const data = window.PWSS_SETTINGS || {};
  const i18n = data.i18n || {};

  if (!data.ajaxUrl) {
    return;
  }

  function format(text, value) {
    return String(text).replace('%d', value);
  }

  function speak(message) {
    if (window.wp && window.wp.a11y && message) {
      window.wp.a11y.speak(message);
    }
  }

  function search(term) {
    const params = new URLSearchParams({ action: data.action, nonce: data.nonce || '', search: term });

    return fetch(data.ajaxUrl + (data.ajaxUrl.indexOf('?') === -1 ? '?' : '&') + params.toString(), { credentials: 'same-origin' })
      .then(function(response) {
        return response.json();
      })
      .then(function(json) {
        if (!json || !json.success) {
          throw new Error('search');
        }

        return json.data.results || [];
      });
  }

  function describe(page) {
    return page.path + (page.status ? ' — ' + page.status : '');
  }

  function setup(picker) {
    const value = picker.querySelector('.pwss-page-picker-value');
    const input = picker.querySelector('.pwss-page-picker-search');
    const list = picker.querySelector('.pwss-page-picker-results');
    const pathText = picker.querySelector('.pwss-page-picker-path');
    let chosenTitle = input.value;
    let results = [];
    let active = -1;
    let timer = 0;
    let latest = 0;

    function close() {
      list.hidden = true;
      list.textContent = '';
      input.setAttribute('aria-expanded', 'false');
      input.removeAttribute('aria-activedescendant');
      results = [];
      active = -1;
    }

    function highlight(index) {
      const items = list.querySelectorAll('[role="option"]');

      active = index;
      items.forEach(function(item, i) {
        item.setAttribute('aria-selected', i === index ? 'true' : 'false');
      });

      if (items[index]) {
        input.setAttribute('aria-activedescendant', items[index].id);
        items[index].scrollIntoView({ block: 'nearest' });
      } else {
        input.removeAttribute('aria-activedescendant');
      }
    }

    function choose(page) {
      value.value = String(page.id);
      input.value = page.title;
      chosenTitle = page.title;
      pathText.textContent = describe(page);
      close();
    }

    function clear() {
      value.value = '0';
      chosenTitle = '';
      pathText.textContent = '';
    }

    function show(pages) {
      results = pages;
      list.textContent = '';

      if (!pages.length) {
        const empty = document.createElement('li');
        empty.className = 'pwss-page-picker-empty';
        empty.textContent = i18n.noResults || 'No pages found.';
        list.appendChild(empty);
      }

      pages.forEach(function(page, index) {
        const item = document.createElement('li');
        const title = document.createElement('span');
        const path = document.createElement('span');

        item.id = input.id + '-option-' + index;
        item.setAttribute('role', 'option');
        item.setAttribute('aria-selected', 'false');
        title.textContent = page.title;
        path.className = 'pwss-page-picker-result-path';
        path.textContent = describe(page);
        item.appendChild(title);
        item.appendChild(path);
        // mousedown, so the choice lands before the input's blur closes the list.
        item.addEventListener('mousedown', function(event) {
          event.preventDefault();
          choose(page);
        });
        list.appendChild(item);
      });

      list.hidden = false;
      input.setAttribute('aria-expanded', 'true');
      highlight(pages.length ? 0 : -1);
      speak(pages.length ? format(i18n.resultCount || '%d pages found.', pages.length) : i18n.noResults);
    }

    function run() {
      const term = input.value.trim();
      const request = ++latest;

      if (term === '') {
        close();
        return;
      }

      search(term).then(function(pages) {
        if (request === latest && document.activeElement === input) {
          show(pages);
        }
      }).catch(function() {
        if (request === latest) {
          close();
          speak(i18n.searchFailed);
        }
      });
    }

    input.addEventListener('input', function() {
      window.clearTimeout(timer);

      if (input.value.trim() === '') {
        latest++;
        clear();
        close();
        return;
      }

      timer = window.setTimeout(run, 250);
    });

    input.addEventListener('keydown', function(event) {
      if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        if (list.hidden) {
          run();
        } else if (results.length) {
          const step = event.key === 'ArrowDown' ? 1 : -1;
          highlight((active + step + results.length) % results.length);
        }
        event.preventDefault();
      } else if (event.key === 'Enter') {
        // Never submit the settings form from the search box.
        event.preventDefault();

        if (!list.hidden && results[active]) {
          choose(results[active]);
        }
      } else if (event.key === 'Escape' && !list.hidden) {
        event.preventDefault();
        input.value = chosenTitle;
        close();
      }
    });

    // Leaving with a half-typed search keeps the chosen page.
    input.addEventListener('blur', function() {
      window.clearTimeout(timer);
      latest++;
      close();

      if (input.value.trim() !== '') {
        input.value = chosenTitle;
      }
    });
  }

  document.querySelectorAll('.pwss-page-picker').forEach(setup);
})();
