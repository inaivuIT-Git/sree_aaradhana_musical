'use strict';
// Ask before deleting. Kept in a file (not inline) so the admin page's Content-Security-Policy can block inline scripts.
document.querySelectorAll('form[data-confirm]').forEach(form => {
  form.addEventListener('submit', e => {
    if (!window.confirm(form.dataset.confirm)) e.preventDefault();
  });
});
// Stop double submissions while a large upload is in progress.
document.querySelectorAll('form').forEach(form => {
  form.addEventListener('submit', e => {
    if (e.defaultPrevented) return;
    const button = form.querySelector('button');
    if (button && form.classList.contains('add-form')) {
      button.disabled = true;
      button.textContent = 'Uploading…';
    }
  });
});
