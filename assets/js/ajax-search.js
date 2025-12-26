/* Файл:2 modules/sphinxsearch/assets/js/ajax-search.js */
document.addEventListener('DOMContentLoaded', () => {
  const widget  = document.getElementById('search_widget');
  if (!widget) return;

  const ajaxUrl = widget.dataset.searchControllerUrl;
  const input   = widget.querySelector('#search_query_top');
  const results = widget.querySelector('#ajax-search-results');

  // Store the current search query for highlighting across renders
  let currentQuery = '';

  /**
   * Escape special characters in a string for use in a regular expression.
   * @param {string} str
   * @returns {string}
   */
  const escapeRegExp = (str) => {
    // Escape characters that have special meaning in regex
    return str.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  };

  /**
   * Highlight all occurrences of query tokens inside the given text.
   * Tokens are case-insensitive and matched separately. Longer tokens
   * are processed first to avoid nested replacements.
   * @param {string} text The original text to highlight within
   * @param {string} query The full search query from the user
   * @returns {string} The HTML string with <mark> tags around matches
   */
  const highlightText = (text, query) => {
    if (!query || typeof text !== 'string') return text;
    // Normalize and split query into distinct tokens
    const tokens = query
      .trim()
      .split(/\s+/u)
      .filter(Boolean)
      // Unique tokens only
      .filter((tok, idx, arr) => arr.indexOf(tok) === idx)
      // Sort by length descending to handle nested tokens
      .sort((a, b) => b.length - a.length);
    let result = text;
    tokens.forEach(token => {
      const re = new RegExp(escapeRegExp(token), 'gi');
      result = result.replace(re, match => `<mark>${match}</mark>`);
    });
    return result;
  };

  // debounce-функция для задержки запроса
  const debounce = (fn, wait = 300) => {
    let t;
    return (...args) => {
      clearTimeout(t);
      t = setTimeout(() => fn(...args), wait);
    };
  };

  // очистка контейнера
  const clearResults = () => {
    results.innerHTML     = '';
    results.style.display = 'none';
  };

  // Рендер списка товаров — точно так же, как было
  const renderProducts = products => {
    products.forEach(p => {
      const name    = p.name;
      const ref     = p.reference;
      // Highlight matching tokens in product name and reference
      const nameHL  = highlightText(name, currentQuery);
      const refHL   = highlightText(ref, currentQuery);
      const url     = (() => {
        try { return new URL(p.url).pathname; }
        catch { return p.url; }
      })();
      const inStock = p.quantity > 0;
      const statCls = inStock ? 'status-success' : 'status-error';
      const statTxt = inStock ? 'В наличии' : 'Под заказ';
      const imgTag  = p.image
        ? `<img src="${p.image}" alt="${name}">`
        : `<img class="empty-img" src="/img/p/ru-default-small_default.svg" alt="no image">`;
      const priceStr = Number(p.price).toLocaleString('ru-RU', {
        style    : 'currency',
        currency : prestashop.currency.iso_code,
      });

      const el = document.createElement('div');
      el.className = 'item';
      el.innerHTML = `
        <a href="${url}" class="item__picture">${imgTag}</a>

        <a href="${url}" class="item__header">
          <span class="d_title js--search-text">${nameHL} | ${refHL}</span>
          <span class="d_label">
            Код производителя: <span>${ref}</span>
          </span>
        </a>

        <div class="item__sm">
          <div class="control_cart">
            <span class="btn-main">Купить</span>
            <span class="${statCls}">${statTxt}</span>
          </div>
        </div>

        <div class="item__price">
          <div class="price">
            <div class="price__default">${priceStr}<span> </span></div>
          </div>
        </div>

        <div class="item__buy">
          <div class="control_cart">
            <form action="${prestashop.urls.pages.cart}"
                  method="post"
                  class="add-to-cart-form control__bottom">
              <input type="hidden" name="id_product" value="${p.id_product}">
              <input type="hidden" name="token"       value="${prestashop.static_token}">
              <button type="submit"
                      data-button-action="add-to-cart"
                      data-id-product="${p.id_product}"
                      class="btn-main add-to-cart">
                Купить
              </button>
            </form>
            <span class="${statCls}">${statTxt}</span>
          </div>
        </div>
      `;
      results.appendChild(el);
    });
  };

  // Рендер уникальных категорий и брендов после списка товаров
  const renderFacets = products => {
    const categoryMap    = new Map();
    const manufacturerMap = new Map();

    products.forEach(p => {
      if (p.category && p.category.name) {
        categoryMap.set(p.category.name, p.category.url);
      }
      if (p.manufacturer && p.manufacturer.name) {
        manufacturerMap.set(p.manufacturer.name, p.manufacturer.url);
      }
    });

    if (!categoryMap.size && !manufacturerMap.size) return;

    const wrapper = document.createElement('div');
    wrapper.className = 'ajax-search-facets';

    if (categoryMap.size) {
      const cats = Array.from(categoryMap.entries())
        .map(([name, url]) => {
          const nameHL = highlightText(name, currentQuery);
          return `<a href="${url}" class="facet-link">${nameHL}</a>`;
        })
        .join(' / ');
      wrapper.innerHTML += `
        <div class="facet-line">
          <strong>Категория:</strong> ${cats}
        </div>
      `;
    }

    if (manufacturerMap.size) {
      const brands = Array.from(manufacturerMap.entries())
        .map(([name, url]) => {
          const nameHL = highlightText(name, currentQuery);
          return `<a href="${url}" class="facet-link">${nameHL}</a>`;
        })
        .join(', ');
      wrapper.innerHTML += `
        <div class="facet-line">
          <strong>Бренд:</strong> ${brands}
        </div>
      `;
    }

    results.appendChild(wrapper);
  };

  // Общий рендер: товары → фасеты → показать контейнер
  const renderAll = ({ products = [] }) => {
    clearResults();
    renderProducts(products);
    renderFacets(products);
    results.style.display = 'block';
  };

  // AJAX-поиск
  const search = q => {
    if (!q) { clearResults(); return; }
    // Store query for highlight (case-insensitive matching)
    currentQuery = q;
    const sep = ajaxUrl.includes('?') ? '&' : '?';
    fetch(`${ajaxUrl}${sep}q=${encodeURIComponent(q)}`, { credentials: 'same-origin' })
      .then(r => {
        if (!r.ok) throw new Error(`HTTP ${r.status}`);
        return r.json();
      })
      .then(renderAll)
      .catch(err => {
        console.error('Sphinx AJAX error:', err);
        clearResults();
      });
  };

  // Навешиваем события
  if (input) {
    input.addEventListener('input', debounce(e => search(e.target.value.trim()), 300));
    // Enter оставляем на полную страницу /search
  }

  document.addEventListener('click', e => {
    if (!widget.contains(e.target)) clearResults();
  });
});
