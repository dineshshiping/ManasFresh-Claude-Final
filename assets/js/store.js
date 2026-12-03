/* Storefront page modules. Every authenticated read and every mutation goes through ManasFreshApi. */
(function () {
  'use strict';
  const UI = window.MFUI;
  const meta = (n) => (document.querySelector('meta[name="' + n + '"]') || {}).content || '';
  const BASE = meta('mf-base-url');
  const authed = meta('mf-authenticated') === '1';
  const link = (p, q) => { const u = new URL(BASE + '/' + p.replace(/^\/+/, '')); if (q) Object.keys(q).forEach((k) => u.searchParams.set(k, q[k])); return u.toString(); };
  const currentRelative = () => { const p = location.pathname + location.search; const base = new URL(BASE + '/').pathname; return p.startsWith(base) ? p.slice(base.length) : p.replace(/^\//, ''); };

  const api = new window.ManasFreshApi({
    baseUrl: BASE,
    csrfToken: meta('mf-csrf'),
    timeoutMs: 20000,
    onUnauthorized: (err) => {
      if (err.code === 'UNAUTHENTICATED' || err.code === 'TOKEN_INVALID' || err.code === 'AUTH_CONFLICT') {
        if (document.body.dataset.page !== 'login' && document.body.dataset.page !== 'cart') {
          location.href = link('login.php', { next: currentRelative() });
        }
      }
    },
  });
  window.mfApi = api;

  const handleMaintenance = (e) => { if (e && e.code === 'MAINTENANCE_MODE') { location.href = link('maintenance.php'); return true; } return false; };
  const fail = (e) => { if (!handleMaintenance(e)) UI.toast(e.message || 'Something went wrong.', 'danger'); };

  function updateCartBadge(cart) {
    const b = document.querySelector('[data-cart-count]');
    if (!b) return;
    const n = cart ? cart.item_count : 0;
    b.textContent = String(n);
    b.hidden = n === 0;
  }

  async function addToCart(productId, quantity, btn) {
    if (!authed) { location.href = link('login.php', { next: currentRelative() }); return; }
    UI.busy(btn, true, 'Adding…');
    try {
      const cart = await api.post('cart/add.php', { product_id: productId, quantity });
      updateCartBadge(cart);
      UI.toast('Added to cart.', 'success');
    } catch (e) { fail(e); } finally { UI.busy(btn, false); }
  }

  // ---------------------------------------------------------------- global
  document.addEventListener('click', async (ev) => {
    const add = ev.target.closest('[data-add-to-cart]');
    if (add) { ev.preventDefault(); addToCart(Number(add.dataset.addToCart), 1, add); return; }
    const out = ev.target.closest('[data-action="logout"]');
    if (out) {
      ev.preventDefault();
      try { await api.post('auth/logout.php', {}); } catch (_) { /* session may already be gone */ }
      location.href = link('');
    }
  });
  document.querySelectorAll('[data-add-form]').forEach((f) => f.addEventListener('submit', (ev) => {
    ev.preventDefault();
    const q = Number(f.querySelector('[name=quantity]').value);
    if (!Number.isInteger(q) || q < 1) { UI.toast('Enter a valid quantity.', 'warning'); return; }
    addToCart(Number(f.dataset.addForm), q, f.querySelector('button[type=submit]'));
  }));
  if (authed && document.body.dataset.page !== 'cart') {
    api.get('cart/index.php').then(updateCartBadge).catch(() => {});
  }

  const pages = {};

  // ---------------------------------------------------------------- cart
  pages.cart = function () {
    const root = document.getElementById('cartRoot');
    const list = document.getElementById('cartItems');
    const tpl = document.getElementById('cartItemTpl');
    async function load() {
      UI.setState(root, 'loading');
      if (!authed) { UI.setState(root, 'guest'); return; }
      try { render(await api.get('cart/index.php')); } catch (e) { if (!handleMaintenance(e)) UI.setState(root, e.status === 401 ? 'guest' : 'error', e.message); }
    }
    function render(cart) {
      updateCartBadge(cart);
      if (!cart.items.length) { UI.setState(root, 'empty'); return; }
      list.replaceChildren();
      const issues = [];
      cart.items.forEach((it) => {
        const node = tpl.content.firstElementChild.cloneNode(true);
        const img = node.querySelector('img');
        if (it.product.image_url) img.src = it.product.image_url; else img.remove();
        const a = node.querySelector('[data-name]');
        a.textContent = it.product.name;
        a.href = link('product.php', { slug: it.product.slug });
        node.querySelector('[data-unit]').textContent = UI.inr(it.unit_price);
        node.querySelector('[data-line]').textContent = UI.inr(it.line_total);
        const qty = node.querySelector('[data-qty]');
        const qid = 'qty-' + it.product.id;
        qty.id = qid;
        node.querySelector('[data-qty-label]').setAttribute('for', qid);
        qty.value = it.quantity;
        qty.max = Math.max(1, Math.min(100, it.product.stock_available || 1));
        qty.addEventListener('change', async () => {
          const v = Number(qty.value);
          if (!Number.isInteger(v) || v < 1) { qty.value = it.quantity; return; }
          try { render(await api.patch('cart/update.php', { product_id: it.product.id, quantity: v })); } catch (e) { fail(e); qty.value = it.quantity; }
        });
        node.querySelector('[data-remove]').addEventListener('click', async () => {
          if (!(await UI.confirm('Remove "' + it.product.name + '" from your cart?', 'Remove'))) return;
          try { render(await api.delete('cart/remove.php', { product_id: it.product.id })); } catch (e) { fail(e); }
        });
        if (!it.available) { const iss = node.querySelector('[data-issue]'); iss.hidden = false; iss.textContent = it.issue; issues.push(it.product.name + ': ' + it.issue); }
        list.append(node);
      });
      document.getElementById('cartCount').textContent = String(cart.item_count);
      document.getElementById('cartSubtotal').textContent = UI.inr(cart.subtotal);
      const box = document.getElementById('cartIssues');
      box.hidden = issues.length === 0;
      box.textContent = issues.length ? 'Please fix these items before checkout. ' + issues.join(' ') : '';
      const btn = document.getElementById('checkoutBtn');
      btn.classList.toggle('disabled', !cart.all_available);
      btn.setAttribute('aria-disabled', String(!cart.all_available));
      UI.setState(root, 'ready');
    }
    root.querySelector('[data-retry]').addEventListener('click', load);
    load();
  };

  // ---------------------------------------------------------------- checkout
  pages.checkout = function () {
    const root = document.getElementById('checkoutRoot');
    const addrList = document.getElementById('addressList');
    const payList = document.getElementById('paymentList');
    const placeBtn = document.getElementById('placeOrderBtn');
    const qErr = document.getElementById('quoteError');
    let addressId = null; let method = null; let quote = null; let idemKey = null;
    const methodLabel = { wallet: 'Wallet', upi: 'UPI', bank_transfer: 'Bank transfer', cod: 'Cash on delivery' };

    async function init() {
      try {
        const [cart, addrs] = await Promise.all([api.get('cart/index.php'), api.get('user/addresses.php')]);
        if (!cart.items.length) { UI.setState(root, 'empty'); return; }
        if (!cart.all_available) { UI.setState(root, 'error', 'Some items in your cart are unavailable. Please review your cart.'); return; }
        renderAddresses(addrs.items);
        UI.setState(root, 'ready');
        if (addressId) await requote();
      } catch (e) { if (!handleMaintenance(e)) UI.setState(root, 'error', e.message); }
    }
    function renderAddresses(items) {
      addrList.replaceChildren();
      document.getElementById('noAddress').hidden = items.length > 0;
      items.forEach((a) => {
        const id = 'addr-' + a.id;
        const input = UI.el('input', { class: 'form-check-input', type: 'radio', name: 'address', id, value: a.id });
        if (a.is_default || addressId === null) { input.checked = true; addressId = a.id; }
        input.addEventListener('change', () => { addressId = a.id; requote(); });
        addrList.append(UI.el('div', { class: 'form-check border rounded p-2 ps-5' }, [input,
          UI.el('label', { class: 'form-check-label small', for: id }, [UI.el('strong', { text: a.name }), ' · ' + a.phone, UI.el('br'),
            [a.address_line1, a.address_line2, a.landmark, a.city, a.state].filter(Boolean).join(', ') + ' — ' + a.pincode])]));
      });
    }
    function renderPayments(q) {
      payList.replaceChildren();
      q.available_payment_methods.forEach((m) => {
        const id = 'pm-' + m.method;
        const input = UI.el('input', { class: 'form-check-input', type: 'radio', name: 'payment', id, value: m.method, disabled: !m.available });
        if (m.method === method) input.checked = true;
        input.addEventListener('change', () => { method = m.method; requote(); });
        const extra = m.available ? (m.final_amount ? ' — total ' + UI.inr(m.final_amount) : '') : ' (' + (m.reason || 'unavailable') + ')';
        payList.append(UI.el('div', { class: 'form-check border rounded p-2 ps-5' + (m.available ? '' : ' text-muted') }, [input, UI.el('label', { class: 'form-check-label', for: id }, [methodLabel[m.method] || m.method, UI.el('span', { class: 'small', text: extra })])]));
      });
    }
    function renderQuote(q) {
      const items = document.getElementById('quoteItems');
      items.replaceChildren(...q.items.map((i) => UI.el('li', { class: 'd-flex justify-content-between' }, [UI.el('span', { text: i.name + ' × ' + i.quantity }), UI.el('span', { text: UI.inr(i.line_total) })])));
      const rows = [['Items (incl. GST)', q.subtotal], ['  of which taxable value', q.taxable_amount]];
      if (q.tax_type === 'igst') rows.push(['  IGST', q.igst_amount]); else if (q.tax_type === 'cgst_sgst') { rows.push(['  CGST', q.cgst_amount]); rows.push(['  SGST', q.sgst_amount]); }
      rows.push(['Shipping', q.shipping_cost]); rows.push(['Discount', q.discount_amount]);
      const dl = document.getElementById('quoteTotals');
      dl.replaceChildren();
      rows.forEach(([k, v]) => { dl.append(UI.el('dt', { class: 'col-7 fw-normal' + (k.startsWith('  ') ? ' ps-3 text-muted' : ''), text: k.trim() }), UI.el('dd', { class: 'col-5 text-end mb-1', text: UI.inr(v) })); });
      dl.append(UI.el('dt', { class: 'col-7 fs-6', text: 'Total payable' }), UI.el('dd', { class: 'col-5 text-end fs-6 fw-bold', text: UI.inr(q.final_amount) }));
      const s = q.shipping;
      const ship = document.getElementById('shipDetails');
      ship.replaceChildren();
      [['Zone', s.zone_name + (s.is_fallback_zone ? ' (standard)' : '')], ['Delivery estimate', s.estimated_delivery_days || '—'], ['Actual weight', s.actual_weight_kg + ' kg'], ['Volumetric weight', s.volumetric_weight_kg + ' kg'], ['Chargeable weight', s.chargeable_weight_kg + ' kg'], ['Slab', s.slab_kg + ' kg'], ['Base rate', UI.inr(s.base_rate)], ['Extra weight charge', UI.inr(s.excess_charge)], ['COD handling', UI.inr(s.cod_handling_fee)], ['Minimum charge', UI.inr(s.minimum_shipping_charge)]]
        .forEach(([k, v]) => ship.append(UI.el('dt', { class: 'col-6 fw-normal', text: k }), UI.el('dd', { class: 'col-6 text-end mb-0', text: v })));
    }
    async function requote() {
      if (!addressId) { placeBtn.disabled = true; return; }
      placeBtn.disabled = true;
      qErr.hidden = true;
      idemKey = null; // any change → a new order attempt
      try {
        const body = { address_id: addressId };
        if (method) body.payment_method = method;
        quote = await api.post('checkout/quote.php', body);
        if (!method) { const first = quote.available_payment_methods.find((m) => m.available && m.method === quote.payment_method) || quote.available_payment_methods.find((m) => m.available); method = first ? first.method : null; if (method && method !== quote.payment_method) { await requote(); return; } }
        renderPayments(quote);
        renderQuote(quote);
        const chosen = quote.available_payment_methods.find((m) => m.method === method);
        placeBtn.disabled = !(chosen && chosen.available);
      } catch (e) {
        if (handleMaintenance(e)) return;
        qErr.hidden = false; qErr.textContent = e.message;
        if (e.code === 'COD_NOT_AVAILABLE') { method = null; await requote(); }
      }
    }
    placeBtn.addEventListener('click', async () => {
      if (!quote || !method || !addressId) return;
      if (!(await UI.confirm('Place this order for ' + UI.inr(quote.final_amount) + ' using ' + (methodLabel[method] || method) + '?', 'Place order'))) return;
      idemKey = idemKey || window.ManasFreshApi.newIdempotencyKey(); // reused on retries of the same attempt
      UI.busy(placeBtn, true, 'Placing order…');
      try {
        const body = { address_id: addressId, payment_method: method };
        const notes = document.getElementById('orderNotes').value.trim();
        if (notes) body.notes = notes;
        const order = await api.post('checkout/place-order.php', body, { idempotencyKey: idemKey });
        location.href = link('user/order.php', { id: order.id, placed: 1 });
      } catch (e) {
        UI.busy(placeBtn, false);
        if (handleMaintenance(e)) return;
        qErr.hidden = false; qErr.textContent = e.message;
        if (e.status === 409 || e.status === 422) { idemKey = null; }
      }
    });
    init();
  };

  // ---------------------------------------------------------------- login
  function phoneE164(raw) {
    const d = String(raw || '').replace(/[^\d+]/g, '');
    if (/^\+\d{8,15}$/.test(d)) return d;
    const digits = d.replace(/\D/g, '');
    if (/^[6-9]\d{9}$/.test(digits)) return '+91' + digits;
    if (/^0[6-9]\d{9}$/.test(digits)) return '+91' + digits.slice(1);
    if (/^91[6-9]\d{9}$/.test(digits)) return '+' + digits;
    return null;
  }

  function firebaseAuth(root) {
    const cfg = JSON.parse(root.dataset.firebaseConfig || '{}');
    if (!window.firebase || !cfg.apiKey || !cfg.projectId) throw new Error('Firebase sign-in is not configured.');
    if (!window.firebase.apps.length) window.firebase.initializeApp(cfg);
    return window.firebase.auth();
  }

  pages.login = function () {
    const root = document.getElementById('loginRoot');
    if (!root) return;
    const mode = root.dataset.otpMode;
    const next = root.dataset.next;
    const errBox = document.getElementById('loginError');
    const phoneForm = document.getElementById('phoneForm');
    const otpForm = document.getElementById('otpForm');
    const resendBtn = document.getElementById('resendBtn');
    let challenge = null; let phone = null; let confirmation = null; let verifier = null; let cooldownTimer = null;
    const showErr = (m) => { errBox.hidden = !m; errBox.textContent = m || ''; };
    function cooldown(sec) {
      resendBtn.disabled = true;
      let left = sec;
      clearInterval(cooldownTimer);
      cooldownTimer = setInterval(() => { left -= 1; resendBtn.textContent = left > 0 ? 'Resend OTP in ' + left + 's' : 'Resend OTP'; if (left <= 0) { clearInterval(cooldownTimer); resendBtn.disabled = false; } }, 1000);
    }
    async function send() {
      showErr('');
      phone = phoneE164(document.getElementById('phone').value);
      document.getElementById('phoneErr').textContent = phone ? '' : 'Enter a valid mobile number.';
      if (!phone) return;
      const btn = document.getElementById('sendOtpBtn');
      UI.busy(btn, true, 'Sending…');
      try {
        if (mode === 'firebase') {
          const auth = firebaseAuth(root);
          verifier = verifier || new window.firebase.auth.RecaptchaVerifier('recaptcha-container', { size: 'invisible' });
          confirmation = await auth.signInWithPhoneNumber(phone, verifier);
          cooldown(60);
        } else {
          const r = await api.post('auth/request-otp.php', { phone, purpose: 'login' });
          challenge = r.challenge_id;
          cooldown(r.resend_after_seconds || 60);
        }
        document.getElementById('otpPhone').textContent = phone;
        phoneForm.hidden = true; otpForm.hidden = false;
        document.getElementById('otp').focus();
      } catch (e) { if (!handleMaintenance(e)) showErr(e.message || 'Could not send OTP.'); } finally { UI.busy(btn, false); }
    }
    phoneForm.addEventListener('submit', (ev) => { ev.preventDefault(); send(); });
    resendBtn.addEventListener('click', send);
    document.getElementById('changeNumber').addEventListener('click', () => { otpForm.hidden = true; phoneForm.hidden = false; });
    otpForm.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      showErr('');
      const otp = document.getElementById('otp').value.trim();
      document.getElementById('otpErr').textContent = /^\d{6}$/.test(otp) ? '' : 'Enter the 6-digit OTP.';
      if (!/^\d{6}$/.test(otp)) return;
      const btn = document.getElementById('verifyOtpBtn');
      UI.busy(btn, true, 'Verifying…');
      try {
        let r;
        if (mode === 'firebase') {
          const cred = await confirmation.confirm(otp);
          const idToken = await cred.user.getIdToken();
          r = await api.post('auth/firebase-exchange.php', { id_token: idToken, client: 'web' });
          await firebaseAuth(root).signOut();
        } else {
          r = await api.post('auth/verify-otp.php', { challenge_id: challenge, phone, otp, client: 'web' });
        }
        api.csrfToken = r.csrf_token;
        location.href = r.user.profile_complete ? next : link('user/profile.php', { complete: 1 });
      } catch (e) { if (!handleMaintenance(e)) showErr(e.message || 'Verification failed.'); UI.busy(btn, false); }
    });
  };

  // ---------------------------------------------------------------- profile
  pages.profile = function () {
    const root = document.getElementById('profileRoot');
    const form = document.getElementById('profileForm');
    let me = null; let challenge = null;
    async function load() {
      try {
        me = await api.get('user/profile.php');
        form.name.value = me.name || '';
        form.email.value = me.email || '';
        document.getElementById('pPhone').textContent = me.phone;
        document.getElementById('pDevices').textContent = String(me.active_devices);
        document.getElementById('completeProfile').hidden = me.profile_complete;
        UI.setState(root, 'ready');
      } catch (e) { if (!handleMaintenance(e)) UI.setState(root, 'error', e.message); }
    }
    form.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      UI.clearErrors(form);
      const btn = form.querySelector('button[type=submit]');
      UI.busy(btn, true, 'Saving…');
      try {
        const body = { name: form.name.value.trim() };
        body.email = form.email.value.trim() || null;
        me = await api.patch('user/profile.php', body);
        document.getElementById('completeProfile').hidden = true;
        UI.toast('Profile saved.');
      } catch (e) { UI.showErrors(form, e); } finally { UI.busy(btn, false); }
    });
    document.getElementById('logoutAllBtn').addEventListener('click', async () => {
      if (!(await UI.confirm('Sign out of every device, including this browser? We will send an OTP to ' + me.phone + ' to confirm.', 'Send OTP'))) return;
      try {
        const r = await api.post('auth/request-otp.php', { phone: me.phone, purpose: 'login' });
        challenge = r.challenge_id;
        document.getElementById('logoutAllForm').hidden = false;
        document.getElementById('laOtp').focus();
      } catch (e) { fail(e); }
    });
    document.getElementById('logoutAllForm').addEventListener('submit', async (ev) => {
      ev.preventDefault();
      try {
        await api.post('auth/logout-all.php', { challenge_id: challenge, otp: document.getElementById('laOtp').value.trim() });
        location.href = link('login.php');
      } catch (e) { fail(e); }
    });
    load();
  };

  // ---------------------------------------------------------------- change phone
  pages['change-phone'] = function () {
    const root = document.getElementById('changePhoneRoot');
    const mode = root.dataset.otpMode;
    const err = document.getElementById('cpError');
    const pf = document.getElementById('cpPhoneForm');
    const of = document.getElementById('cpOtpForm');
    let phone = null; let challenge = null; let confirmation = null; let verifier = null;
    const showErr = (m) => { err.hidden = !m; err.textContent = m || ''; };
    pf.addEventListener('submit', async (ev) => {
      ev.preventDefault(); showErr('');
      phone = phoneE164(document.getElementById('cpPhone').value);
      document.getElementById('cpPhoneErr').textContent = phone ? '' : 'Enter a valid mobile number.';
      if (!phone) return;
      try {
        if (mode === 'firebase') {
          verifier = verifier || new window.firebase.auth.RecaptchaVerifier('recaptcha-container', { size: 'invisible' });
          confirmation = await firebaseAuth(root).signInWithPhoneNumber(phone, verifier);
        } else {
          challenge = (await api.post('auth/request-otp.php', { phone, purpose: 'change_phone' })).challenge_id;
        }
        document.getElementById('cpOtpPhone').textContent = phone;
        pf.hidden = true; of.hidden = false;
      } catch (e) { if (!handleMaintenance(e)) showErr(e.message); }
    });
    of.addEventListener('submit', async (ev) => {
      ev.preventDefault(); showErr('');
      const otp = document.getElementById('cpOtp').value.trim();
      if (!/^\d{6}$/.test(otp)) { document.getElementById('cpOtpErr').textContent = 'Enter the 6-digit OTP.'; return; }
      try {
        let r;
        if (mode === 'firebase') {
          const cred = await confirmation.confirm(otp);
          r = await api.post('user/change-phone.php', { firebase_id_token: await cred.user.getIdToken() });
          await firebaseAuth(root).signOut();
        } else {
          r = await api.post('user/change-phone.php', { challenge_id: challenge, phone, otp });
        }
        api.csrfToken = r.csrf_token || api.csrfToken;
        UI.toast('Phone number updated.');
        location.href = link('user/profile.php');
      } catch (e) { if (!handleMaintenance(e)) showErr(e.message); }
    });
  };

  // ---------------------------------------------------------------- addresses
  pages.addresses = function () {
    const root = document.getElementById('addressRoot');
    const cards = document.getElementById('addressCards');
    const form = document.getElementById('addressForm');
    function openForm(a) {
      UI.clearErrors(form);
      form.reset();
      document.getElementById('addrFormTitle').textContent = a ? 'Edit address' : 'Add address';
      form.id.value = a ? a.id : '';
      if (a) ['name', 'phone', 'address_line1', 'address_line2', 'landmark', 'city', 'state', 'pincode', 'address_type'].forEach((k) => { if (form[k]) form[k].value = a[k] || ''; });
      form.is_default.checked = a ? a.is_default : false;
      form.hidden = false;
      form.name.focus();
    }
    function render(items) {
      cards.replaceChildren();
      if (!items.length) { UI.setState(root, 'empty'); return; }
      items.forEach((a) => {
        const actions = UI.el('div', { class: 'd-flex gap-2 mt-2' }, [
          UI.el('button', { type: 'button', class: 'btn btn-outline-secondary btn-sm', text: 'Edit', onclick: () => openForm(a) }),
          a.is_default ? null : UI.el('button', { type: 'button', class: 'btn btn-outline-secondary btn-sm', text: 'Make default', onclick: async () => { try { await api.patch('user/addresses.php', { is_default: true }, { query: { id: a.id } }); load(); } catch (e) { fail(e); } } }),
          UI.el('button', { type: 'button', class: 'btn btn-outline-danger btn-sm', text: 'Delete', onclick: async () => {
            if (!(await UI.confirm('Delete this address?', 'Delete'))) return;
            try { const r = await api.delete('user/addresses.php', { id: a.id }); render(r.items); UI.toast('Address deleted.'); } catch (e) { fail(e); }
          } }),
        ]);
        cards.append(UI.el('div', { class: 'col' }, [UI.el('div', { class: 'card h-100' + (a.is_default ? ' border-brand' : '') }, [UI.el('div', { class: 'card-body small' }, [
          UI.el('div', { class: 'd-flex justify-content-between' }, [UI.el('strong', { text: a.name }), a.is_default ? UI.el('span', { class: 'badge bg-brand', text: 'Default' }) : UI.el('span', { class: 'badge text-bg-light', text: UI.label(a.address_type) })]),
          UI.el('div', { text: a.phone }),
          UI.el('div', { text: [a.address_line1, a.address_line2, a.landmark].filter(Boolean).join(', ') }),
          UI.el('div', { text: a.city + ', ' + a.state + ' — ' + a.pincode }),
          actions,
        ])])]));
      });
      UI.setState(root, 'ready');
    }
    async function load() { try { render((await api.get('user/addresses.php')).items); } catch (e) { if (!handleMaintenance(e)) UI.setState(root, 'error', e.message); } }
    document.getElementById('addAddressBtn').addEventListener('click', () => openForm(null));
    document.getElementById('cancelAddress').addEventListener('click', () => { form.hidden = true; });
    form.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      const body = {};
      ['name', 'phone', 'address_line1', 'address_line2', 'landmark', 'city', 'state', 'pincode', 'address_type'].forEach((k) => { const v = form[k].value.trim(); if (v !== '' || form.id.value) body[k] = v === '' ? null : v; });
      body.is_default = form.is_default.checked;
      const btn = form.querySelector('button[type=submit]');
      UI.busy(btn, true, 'Saving…');
      try {
        if (form.id.value) await api.patch('user/addresses.php', body, { query: { id: form.id.value } });
        else await api.post('user/addresses.php', body);
        form.hidden = true;
        UI.toast('Address saved.');
        const ret = document.getElementById('returnLink');
        if (ret) { location.href = ret.href; return; }
        load();
      } catch (e) { UI.showErrors(form, e); } finally { UI.busy(btn, false); }
    });
    load();
  };

  // ---------------------------------------------------------------- orders
  pages.orders = function () {
    const root = document.getElementById('ordersRoot');
    async function load(page) {
      UI.setState(root, 'loading');
      try {
        const r = await api.get('user/orders.php', { page, page_size: 10 });
        if (!r.total) { UI.setState(root, 'empty'); return; }
        const list = document.getElementById('orderList');
        list.replaceChildren(...r.items.map((o) => UI.el('a', { class: 'list-group-item list-group-item-action d-flex justify-content-between align-items-center flex-wrap gap-2', href: link('user/order.php', { id: o.id }) }, [
          UI.el('div', {}, [UI.el('div', { class: 'fw-semibold', text: o.order_number }), UI.el('div', { class: 'small text-muted', text: UI.date(o.created_at) + ' · ' + o.item_count + ' item(s)' })]),
          UI.el('div', { class: 'text-end' }, [UI.el('div', { class: 'fw-semibold', text: UI.inr(o.final_amount) }), UI.el('span', { class: 'badge ' + UI.statusBadge(o.order_status), text: UI.label(o.order_status) }), ' ', UI.el('span', { class: 'badge ' + UI.statusBadge(o.payment_status), text: UI.label(o.payment_status) })]),
        ])));
        const pager = document.getElementById('orderPager');
        pager.replaceChildren();
        for (let i = 1; i <= r.total_pages; i++) {
          pager.append(UI.el('li', { class: 'page-item' + (i === r.page ? ' active' : '') }, [UI.el('button', { type: 'button', class: 'page-link', text: String(i), onclick: () => load(i) })]));
        }
        UI.setState(root, 'ready');
      } catch (e) { if (!handleMaintenance(e)) UI.setState(root, 'error', e.message); }
    }
    load(1);
  };

  function renderInstructions(container, instr) {
    container.replaceChildren();
    if (!instr) return;
    if (instr.upi) container.append(UI.el('div', {}, ['UPI ID: ', UI.el('strong', { text: instr.upi.upi_id }), instr.upi.upi_number ? ' · UPI number: ' + instr.upi.upi_number : '']));
    if (instr.bank_transfer) {
      const b = instr.bank_transfer;
      container.append(UI.el('div', {}, ['Bank: ' + b.bank_name + ' · A/c name: ' + b.account_name + ' · A/c no: ', UI.el('strong', { text: b.account_number }), ' · IFSC: ' + b.ifsc]));
    }
  }

  // ---------------------------------------------------------------- order detail
  pages.order = function () {
    const root = document.getElementById('orderRoot');
    const id = Number(root.dataset.orderId);
    async function load() {
      try { render(await api.get('user/order.php', { id })); } catch (e) { if (!handleMaintenance(e)) UI.setState(root, 'error', e.message); }
    }
    function render(o) {
      document.getElementById('oNumber').textContent = o.order_number;
      document.getElementById('oDate').textContent = UI.date(o.created_at);
      const st = document.getElementById('oStatus'); st.className = 'badge fs-6 ' + UI.statusBadge(o.order_status); st.textContent = UI.label(o.order_status);
      document.getElementById('oPayment').textContent = UI.label(o.payment_method) + ': ' + UI.label(o.payment_status);
      document.getElementById('oItems').replaceChildren(...o.items.map((i) => UI.el('tr', {}, [UI.el('td', {}, [i.name, UI.el('div', { class: 'small text-muted', text: 'SKU ' + i.sku + ' · GST ' + i.gst_percent + '%' })]), UI.el('td', { class: 'text-end', text: String(i.quantity) }), UI.el('td', { class: 'text-end', text: UI.inr(i.unit_price) }), UI.el('td', { class: 'text-end', text: UI.inr(i.total) })])));
      const dl = document.getElementById('oTotals'); dl.replaceChildren();
      const rows = [['Items (incl. GST)', o.subtotal], ['Taxable value', o.taxable_amount]];
      if (Number(o.igst_amount) > 0) rows.push(['IGST', o.igst_amount]); else { rows.push(['CGST', o.cgst_amount]); rows.push(['SGST', o.sgst_amount]); }
      rows.push(['Shipping', o.shipping_cost]); rows.push(['Discount', o.discount_amount]);
      rows.forEach(([k, v]) => dl.append(UI.el('dt', { class: 'col-7 fw-normal', text: k }), UI.el('dd', { class: 'col-5 text-end mb-1', text: UI.inr(v) })));
      dl.append(UI.el('dt', { class: 'col-7', text: 'Total' }), UI.el('dd', { class: 'col-5 text-end fw-bold', text: UI.inr(o.final_amount) }));
      const a = o.shipping_address || {};
      document.getElementById('oAddress').replaceChildren(UI.el('strong', { text: a.name || '' }), UI.el('br'), (a.address_line1 || '') + (a.address_line2 ? ', ' + a.address_line2 : ''), UI.el('br'), (a.city || '') + ', ' + (a.state || '') + ' — ' + (a.pincode || ''), UI.el('br'), a.phone || '');
      const tr = document.getElementById('oTracking');
      tr.hidden = !o.tracking_number; tr.textContent = o.tracking_number ? 'Courier: ' + (o.courier_name || '—') + ' · Tracking: ' + o.tracking_number : '';
      document.getElementById('oHistory').replaceChildren(...o.status_history.map((h) => UI.el('li', { class: 'mb-2' }, [UI.el('span', { class: 'badge ' + UI.statusBadge(h.to), text: UI.label(h.to) }), ' ', UI.el('span', { class: 'text-muted', text: UI.label(h.type) + ' · ' + UI.date(h.at) }), h.note ? UI.el('div', { text: h.note }) : null])));
      const pay = document.getElementById('oPayBox');
      pay.hidden = !o.can_upload_proof;
      if (o.can_upload_proof) {
        renderInstructions(document.getElementById('oPayInstructions'), o.payment_instructions);
        const l = document.getElementById('oProofLink'); l.href = link('user/payment-proof.php', { order_id: o.id });
        l.textContent = o.payment_status === 'proof_uploaded' ? 'Replace payment proof' : (o.payment_status === 'failed' ? 'Upload a new payment proof' : 'Upload payment proof');
      }
      const inv = document.getElementById('oInvoice');
      inv.hidden = !o.invoice_number; if (o.invoice_number) { inv.href = link('user/invoice.php', { id: o.id }); inv.textContent = 'View ' + (o.document_type || 'invoice'); }
      const cancel = document.getElementById('oCancel');
      cancel.hidden = !o.can_cancel;
      UI.setState(root, 'ready');
    }
    let cancelKey = null;
    document.getElementById('oCancel').addEventListener('click', async (ev) => {
      if (!(await UI.confirm('Cancel this order? Stock will be released and any wallet/prepaid payment refunded to your wallet.', 'Cancel order'))) return;
      cancelKey = cancelKey || window.ManasFreshApi.newIdempotencyKey();
      UI.busy(ev.target, true, 'Cancelling…');
      try { render(await api.post('checkout/cancel.php', { order_id: id }, { idempotencyKey: cancelKey })); UI.toast('Order cancelled.'); } catch (e) { fail(e); } finally { UI.busy(ev.target, false); }
    });
    if (new URLSearchParams(location.search).get('placed')) UI.toast('Thank you! Your order has been placed.');
    load();
  };

  // ---------------------------------------------------------------- payment proof
  pages['payment-proof'] = function () {
    const root = document.getElementById('proofRoot');
    const id = Number(root.dataset.orderId);
    const form = document.getElementById('proofForm');
    api.get('user/order.php', { id }).then((o) => {
      if (!o.can_upload_proof) { UI.setState(root, 'error', 'Payment proof cannot be uploaded for this order.'); return; }
      document.getElementById('ppNumber').textContent = o.order_number;
      document.getElementById('ppAmount').textContent = UI.inr(o.final_amount);
      renderInstructions(document.getElementById('ppInstructions'), o.payment_instructions);
      UI.setState(root, 'ready');
    }).catch((e) => { if (!handleMaintenance(e)) UI.setState(root, 'error', e.message); });
    form.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      UI.clearErrors(form);
      const file = form.file.files[0];
      if (!file) { UI.showErrors(form, { fieldErrors: { file: 'Choose an image.' } }); return; }
      if (file.size > 5 * 1024 * 1024) { UI.showErrors(form, { fieldErrors: { file: 'The file must be 5 MB or smaller.' } }); return; }
      const fd = new FormData();
      fd.append('order_id', String(id));
      fd.append('file', file);
      if (form.bank_reference.value.trim()) fd.append('bank_reference', form.bank_reference.value.trim());
      const btn = form.querySelector('button[type=submit]');
      UI.busy(btn, true, 'Uploading…');
      try { await api.upload('checkout/payment-proof.php', fd); location.href = link('user/order.php', { id }); } catch (e) { UI.showErrors(form, e); UI.busy(btn, false); }
    });
  };

  // ---------------------------------------------------------------- wallet
  pages.wallet = function () {
    const root = document.getElementById('walletRoot');
    const form = document.getElementById('rechargeForm');
    let rechargeKey = null;
    async function load(page) {
      try {
        const w = await api.get('wallet/transactions.php', { page: page || 1, page_size: 20 });
        document.getElementById('wBalance').textContent = UI.inr(w.balance);
        document.getElementById('wLimits').textContent = 'Between ' + UI.inr(w.min_addition) + ' and ' + UI.inr(w.max_addition) + '. Pay via UPI/bank transfer first, then upload the screenshot.';
        renderInstructions(document.getElementById('wInstructions'), w.payment_instructions);
        form.hidden = !w.wallet_enabled;
        document.getElementById('wRequests').replaceChildren(...w.recent_requests.map((r) => UI.el('tr', {}, [UI.el('td', { text: UI.date(r.created_at) }), UI.el('td', { class: 'text-end', text: UI.inr(r.amount) }), UI.el('td', {}, [UI.el('span', { class: 'badge ' + UI.statusBadge(r.status), text: UI.label(r.status) })]), UI.el('td', { class: 'small', text: r.admin_notes || r.reference_note || '' })])));
        document.getElementById('wTx').replaceChildren(...w.items.map((t) => UI.el('tr', {}, [UI.el('td', { text: UI.date(t.created_at) }), UI.el('td', { text: t.description }), UI.el('td', { class: 'text-end ' + (t.type === 'credit' ? 'text-success' : 'text-danger'), text: (t.type === 'credit' ? '+' : '−') + UI.inr(t.amount) }), UI.el('td', { class: 'text-end', text: UI.inr(t.balance_after) })])));
        document.getElementById('wEmpty').hidden = w.items.length > 0;
        const pager = document.getElementById('wPager'); pager.replaceChildren();
        for (let i = 1; i <= w.total_pages && w.total_pages > 1; i++) pager.append(UI.el('li', { class: 'page-item' + (i === w.page ? ' active' : '') }, [UI.el('button', { type: 'button', class: 'page-link', text: String(i), onclick: () => load(i) })]));
        UI.setState(root, 'ready');
      } catch (e) { if (!handleMaintenance(e)) UI.setState(root, 'error', e.message); }
    }
    form.addEventListener('input', () => { rechargeKey = null; });
    form.addEventListener('submit', async (ev) => {
      ev.preventDefault();
      UI.clearErrors(form);
      const fd = new FormData();
      fd.append('amount', form.amount.value.trim());
      if (form.reference_note.value.trim()) fd.append('reference_note', form.reference_note.value.trim());
      if (form.file.files[0]) fd.append('file', form.file.files[0]);
      rechargeKey = rechargeKey || window.ManasFreshApi.newIdempotencyKey();
      const btn = form.querySelector('button[type=submit]');
      UI.busy(btn, true, 'Submitting…');
      try { await api.upload('wallet/requests.php', fd, { idempotencyKey: rechargeKey }); form.reset(); rechargeKey = null; UI.toast('Recharge request submitted. We will review it shortly.'); load(1); } catch (e) { UI.showErrors(form, e); } finally { UI.busy(btn, false); }
    });
    load(1);
  };

  const page = document.body.dataset.page;
  if (pages[page]) pages[page]();
})();
