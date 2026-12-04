// MrHub Compara — Vanilla JS, no libraries
document.addEventListener('DOMContentLoaded', () => {
  // Mobile menu
  const toggle = document.querySelector('.menu-toggle');
  const nav = document.getElementById('main-menu');
  if (toggle && nav) {
    toggle.addEventListener('click', () => {
      const open = nav.classList.toggle('open');
      toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      toggle.setAttribute('aria-label', open ? 'Close menu' : 'Open menu');
    });
  }

  // Auto-submit the sort select in filter bars (keeps the other
  // filter values because they are in the same form).
  document.querySelectorAll('.filters-bar select[name="ordem"]').forEach((sel) => {
    sel.addEventListener('change', () => sel.form && sel.form.submit());
  });

  // Guard: max price must not be below min price, when both exist.
  document.querySelectorAll('.filters-bar').forEach((form) => {
    form.addEventListener('submit', (e) => {
      const min = form.querySelector('input[name="price_min"]');
      const max = form.querySelector('input[name="price_max"]');
      if (min && max && min.value !== '' && max.value !== '' && Number(max.value) < Number(min.value)) {
        e.preventDefault();
        max.focus();
        alert('Max price must be higher than min price.');
      }
    });
  });
});
