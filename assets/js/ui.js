/* Shared UI helpers: INR formatting, toasts, confirm dialog, view states, field errors. No innerHTML with data. */
(function (global) {
  'use strict';
  const inrFmt = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', minimumFractionDigits: 2 });

  const UI = {
    inr(v) { const n = Number(v); return Number.isFinite(n) ? inrFmt.format(n) : '—'; },

    date(iso) {
      if (!iso) return '';
      const d = new Date(iso);
      return Number.isNaN(d.getTime()) ? '' : d.toLocaleString('en-IN', { dateStyle: 'medium', timeStyle: 'short' });
    },

    el(tag, attrs, children) {
      const e = document.createElement(tag);
      if (attrs) {
        Object.keys(attrs).forEach((k) => {
          const v = attrs[k];
          if (v === null || v === undefined || v === false) return;
          if (k === 'text') e.textContent = String(v);
          else if (k === 'class') e.className = v;
          else if (k === 'dataset') Object.assign(e.dataset, v);
          else if (k.startsWith('on') && typeof v === 'function') e.addEventListener(k.slice(2), v);
          else e.setAttribute(k, v === true ? '' : String(v));
        });
      }
      (children || []).forEach((c) => { if (c !== null && c !== undefined) e.append(c instanceof Node ? c : document.createTextNode(String(c))); });
      return e;
    },

    /** Shows the child with data-show="<state>" inside root, hides the others. */
    setState(root, state, message) {
      if (!root) return;
      root.dataset.state = state;
      root.querySelectorAll(':scope > [data-show]').forEach((n) => { n.hidden = n.dataset.show !== state; });
      if (message !== undefined) {
        const t = root.querySelector(':scope > [data-show="' + state + '"] [data-error-text]');
        if (t) t.textContent = message;
      }
    },

    toast(message, type) {
      const area = document.getElementById('toastArea');
      if (!area) { global.alert(message); return; }
      const box = UI.el('div', { class: 'alert alert-' + (type || 'success') + ' alert-dismissible fade show', role: type === 'danger' ? 'alert' : 'status' }, [
        message,
        UI.el('button', { type: 'button', class: 'btn-close', 'data-bs-dismiss': 'alert', 'aria-label': 'Close' }),
      ]);
      area.append(box);
      setTimeout(() => { box.classList.remove('show'); setTimeout(() => box.remove(), 300); }, 6000);
    },

    /** Promise-based confirmation dialog for destructive actions. */
    confirm(message, okLabel) {
      return new Promise((resolve) => {
        const modalEl = document.getElementById('confirmModal');
        if (!modalEl || !global.bootstrap) { resolve(global.confirm(message)); return; }
        document.getElementById('confirmModalBody').textContent = message;
        const ok = document.getElementById('confirmModalOk');
        ok.textContent = okLabel || 'Confirm';
        const modal = global.bootstrap.Modal.getOrCreateInstance(modalEl);
        let result = false;
        const onOk = () => { result = true; modal.hide(); };
        ok.addEventListener('click', onOk, { once: true });
        modalEl.addEventListener('hidden.bs.modal', () => { ok.removeEventListener('click', onOk); resolve(result); }, { once: true });
        modal.show();
      });
    },

    clearErrors(form) {
      form.querySelectorAll('.is-invalid').forEach((n) => n.classList.remove('is-invalid'));
      form.querySelectorAll('.invalid-feedback').forEach((n) => { n.textContent = ''; });
    },

    /** Maps API field errors onto inputs (name=field) and feedback nodes (#err-field or [data-err=field]). */
    showErrors(form, err) {
      UI.clearErrors(form);
      const fields = (err && err.fieldErrors) || {};
      let shown = false;
      Object.keys(fields).forEach((f) => {
        const input = form.querySelector('[name="' + CSS.escape(f) + '"]');
        const fb = form.querySelector('#err-' + CSS.escape(f)) || form.querySelector('[data-err="' + CSS.escape(f) + '"]');
        if (input) { input.classList.add('is-invalid'); shown = true; }
        if (fb) { fb.textContent = fields[f]; shown = true; }
      });
      if (!shown) UI.toast(err && err.message ? err.message : 'Something went wrong.', 'danger');
      const first = form.querySelector('.is-invalid');
      if (first) first.focus();
    },

    busy(button, isBusy, label) {
      if (!button) return;
      if (isBusy) {
        button.dataset.label = button.textContent;
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
        button.textContent = label || 'Please wait…';
      } else {
        button.disabled = false;
        button.removeAttribute('aria-busy');
        if (button.dataset.label) button.textContent = button.dataset.label;
      }
    },

    statusBadge(status) {
      const map = { pending: 'warning', confirmed: 'info', processing: 'primary', shipped: 'primary', delivered: 'success', cancelled: 'secondary', paid: 'success', proof_uploaded: 'info', failed: 'danger', refunded: 'secondary', approved: 'success', rejected: 'danger' };
      return 'text-bg-' + (map[status] || 'light');
    },

    label(s) { return String(s || '').replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase()); },
  };

  global.MFUI = UI;
})(window);
