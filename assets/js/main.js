// MrHub Compara (finds.mrhubcompara.com) — Vanilla JS (zero dependencies, accessible)
document.addEventListener('DOMContentLoaded', () => {
  // 1. Compact sticky header on scroll
  const header = document.querySelector('.site-header');
  if (header) {
    let ticking = false;
    const onScroll = () => {
      if (!ticking) {
        window.requestAnimationFrame(() => {
          header.classList.toggle('is-compact', window.scrollY > 48);
          ticking = false;
        });
        ticking = true;
      }
    };
    window.addEventListener('scroll', onScroll, { passive: true });
    onScroll();
  }

  // 2. Accessible mobile filter drawer (Category / Search / Partner pages)
  const openFilterBtn = document.querySelector('[data-filter-open]');
  const filterPanel = document.getElementById('filter-drawer');
  const filterBackdrop = document.querySelector('[data-filter-backdrop]');
  const closeFilterBtn = document.querySelector('[data-filter-close]');

  if (openFilterBtn && filterPanel && filterBackdrop) {
    const closeDrawer = () => {
      filterPanel.classList.remove('is-open');
      filterBackdrop.classList.remove('is-open');
      openFilterBtn.setAttribute('aria-expanded', 'false');
      document.body.style.overflow = '';
      openFilterBtn.focus();
    };

    const openDrawer = () => {
      filterPanel.classList.add('is-open');
      filterBackdrop.classList.add('is-open');
      openFilterBtn.setAttribute('aria-expanded', 'true');
      document.body.style.overflow = 'hidden';
      if (closeFilterBtn) closeFilterBtn.focus();
    };

    openFilterBtn.addEventListener('click', openDrawer);
    if (closeFilterBtn) closeFilterBtn.addEventListener('click', closeDrawer);
    filterBackdrop.addEventListener('click', closeDrawer);

    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && filterPanel.classList.contains('is-open')) {
        closeDrawer();
      }
    });
  }

  // 3. Horizontal carousel prev/next buttons (Home discovery strips)
  document.querySelectorAll('[data-carousel]').forEach((section) => {
    const track = section.querySelector('.carousel-track');
    const prev = section.querySelector('[data-carousel-prev]');
    const next = section.querySelector('[data-carousel-next]');
    if (!track) return;

    const scrollStep = () => Math.max(240, Math.floor(track.clientWidth * 0.78));
    if (prev) {
      prev.addEventListener('click', () => {
        track.scrollBy({ left: -scrollStep(), behavior: 'smooth' });
      });
    }
    if (next) {
      next.addEventListener('click', () => {
        track.scrollBy({ left: scrollStep(), behavior: 'smooth' });
      });
    }
  });

  // 4. Auto-submit sort selects
  document.querySelectorAll('select[data-auto-submit]').forEach((sel) => {
    sel.addEventListener('change', () => sel.form && sel.form.submit());
  });

  // 5. Inline validation: max price >= min price
  document.querySelectorAll('.filters-form, .inline-filters').forEach((form) => {
    form.addEventListener('submit', (e) => {
      const min = form.querySelector('input[name="price_min"]');
      const max = form.querySelector('input[name="price_max"]');
      const existingErr = form.querySelector('.filter-error');
      if (existingErr) existingErr.remove();

      if (min && max && min.value !== '' && max.value !== '' && Number(max.value) < Number(min.value)) {
        e.preventDefault();
        const msg = document.createElement('p');
        msg.className = 'filter-error';
        msg.setAttribute('role', 'alert');
        msg.textContent = 'Max price must be greater than or equal to min price.';
        form.appendChild(msg);
        max.focus();
      }
    });
  });

  // 6. Debounced, abortable search autocomplete (/api/search-suggest)
  const searchInput = document.getElementById('header-search-input');
  const suggestBox = document.getElementById('search-suggest-list');
  if (searchInput && suggestBox) {
    let debounceTimer = null;
    let activeController = null;
    let lastQuery = '';

    const hideSuggest = () => {
      suggestBox.hidden = true;
      suggestBox.innerHTML = '';
      searchInput.setAttribute('aria-expanded', 'false');
    };

    const escapeHtml = (str) => String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');

    const renderSuggestions = (items, q) => {
      if (!Array.isArray(items) || items.length === 0) {
        hideSuggest();
        return;
      }
      const rows = items.map((it) => {
        const href = '/produto/' + encodeURIComponent(it.slug || '');
        const img = it.image_url
          ? `<img src="${escapeHtml(it.image_url)}" alt="" width="40" height="40" loading="lazy" decoding="async">`
          : '<span class="suggest-thumb-placeholder" aria-hidden="true"></span>';
        const price = Number(it.price_usd || 0).toFixed(2);
        return `<a class="suggest-item" role="option" href="${href}">${img}<span class="suggest-meta"><span class="suggest-title">${escapeHtml(it.title || '')}</span><span class="suggest-sub">${escapeHtml(it.category_name || 'Deals')} · <strong>$${price}</strong></span></span></a>`;
      }).join('');
      const allLink = `<a class="suggest-all" href="/search?q=${encodeURIComponent(q)}">View all results for “${escapeHtml(q)}” →</a>`;
      suggestBox.innerHTML = rows + allLink;
      suggestBox.hidden = false;
      searchInput.setAttribute('aria-expanded', 'true');
    };

    const fetchSuggestions = (q) => {
      if (activeController) {
        activeController.abort();
      }
      activeController = new AbortController();
      const url = '/api/search-suggest?q=' + encodeURIComponent(q);
      fetch(url, { signal: activeController.signal, headers: { 'Accept': 'application/json' } })
        .then((res) => (res.ok ? res.json() : null))
        .then((data) => {
          if (data && data.ok && searchInput.value.trim() === q) {
            renderSuggestions(data.items || [], q);
          }
        })
        .catch(() => { /* aborted or network error — fail silently */ });
    };

    searchInput.addEventListener('input', () => {
      const q = searchInput.value.trim();
      if (debounceTimer) clearTimeout(debounceTimer);
      if (q.length < 2) {
        if (activeController) activeController.abort();
        lastQuery = '';
        hideSuggest();
        return;
      }
      if (q === lastQuery) return;
      debounceTimer = setTimeout(() => {
        lastQuery = q;
        fetchSuggestions(q);
      }, 250);
    });

    searchInput.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') {
        hideSuggest();
      }
    });

    document.addEventListener('click', (e) => {
      if (!suggestBox.hidden && !e.target.closest('.search-form')) {
        hideSuggest();
      }
    });
  }
});
