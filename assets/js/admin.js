/* Admin UI helpers: confirmation dialogs for forms/buttons with data-confirm, slug autofill. */
(function () {
  'use strict';
  function confirmDialog(message, label) {
    return new Promise((resolve) => {
      const el = document.getElementById('confirmModal');
      if (!el || !window.bootstrap) { resolve(window.confirm(message)); return; }
      document.getElementById('confirmModalBody').textContent = message;
      const ok = document.getElementById('confirmModalOk');
      ok.textContent = label || 'Confirm';
      const m = window.bootstrap.Modal.getOrCreateInstance(el);
      let result = false;
      const onOk = () => { result = true; m.hide(); };
      ok.addEventListener('click', onOk, { once: true });
      el.addEventListener('hidden.bs.modal', () => { ok.removeEventListener('click', onOk); resolve(result); }, { once: true });
      m.show();
    });
  }
  document.addEventListener('submit', async (ev) => {
    const form = ev.target;
    const submitter = ev.submitter;
    const msg = (submitter && submitter.dataset.confirm) || form.dataset.confirm;
    if (!msg || form.dataset.confirmed === '1') return;
    ev.preventDefault();
    if (await confirmDialog(msg, (submitter && submitter.dataset.confirmLabel) || form.dataset.confirmLabel)) {
      form.dataset.confirmed = '1';
      if (submitter && submitter.name) {
        const h = document.createElement('input');
        h.type = 'hidden'; h.name = submitter.name; h.value = submitter.value;
        form.append(h);
      }
      form.submit();
    }
  });
  document.querySelectorAll('[data-slug-source]').forEach((slug) => {
    const src = document.getElementById(slug.dataset.slugSource);
    if (!src) return;
    src.addEventListener('input', () => {
      if (slug.dataset.touched === '1') return;
      slug.value = src.value.toLowerCase().normalize('NFKD').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 180);
    });
    slug.addEventListener('input', () => { slug.dataset.touched = '1'; });
  });
})();
