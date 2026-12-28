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
});
