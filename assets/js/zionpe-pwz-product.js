/**
 * Pay with ZionPe on product and cart pages (1.26.0).
 *
 * The button opens a panel on this page: email, delivery address (the
 * store's own WooCommerce fields for the country), delivery method, order
 * note, totals from WooCommerce. "Continue" asks the store to create the
 * order through WooCommerce checkout and sends the shopper to ZionPe's sheet
 * in the same tab. Nothing about prices is decided here: every number comes
 * from the server.
 *
 * ZionPe vault: 02-Payments/PAY_WITH_ZIONPE_PRODUCT_PAGE_SCOPE.md.
 */
(function ($) {
  'use strict';

  var P = window.zionpePwzProduct;
  if (!P || !$) return;
  var T = P.i18n || {};

  function el(tag, attrs, text) {
    var n = document.createElement(tag);
    if (attrs) {
      Object.keys(attrs).forEach(function (k) {
        if (k === 'className') n.className = attrs[k];
        else if (attrs[k] !== null && attrs[k] !== undefined && attrs[k] !== false) n.setAttribute(k, attrs[k] === true ? '' : attrs[k]);
      });
    }
    if (text !== undefined && text !== null) n.textContent = text;
    return n;
  }

  // ── The button matches the theme's own Add to cart row ──────────────────
  function matchTheme(wrap) {
    var ref = wrap.getAttribute('data-context') === 'cart'
      ? document.querySelector('.wc-proceed-to-checkout .checkout-button')
      : document.querySelector('form.cart .single_add_to_cart_button');
    if (!ref) return;
    var cs = window.getComputedStyle(ref);
    var h = Math.round(parseFloat(cs.height) || 48);
    h = Math.max(40, Math.min(55, h));
    wrap.style.setProperty('--zionpe-pwzp-h', h + 'px');
    if (cs.borderTopLeftRadius) wrap.style.setProperty('--zionpe-pwzp-r', cs.borderTopLeftRadius);
  }

  // ── Variable products: shown once a buyable variation is chosen ─────────
  function watchVariations(wrap) {
    if (wrap.getAttribute('data-variable') !== '1') return;
    var $form = $('form.variations_form').first();
    $form.on('found_variation', function (e, v) {
      wrap.hidden = !(v && v.is_purchasable && v.is_in_stock && v.variation_is_active !== false);
    });
    $form.on('reset_data hide_variation', function () { wrap.hidden = true; });
  }

  // ── What the server needs to know about the product being bought ────────
  function productPayload(wrap) {
    var out = { context: wrap.getAttribute('data-context') || 'product' };
    if (out.context !== 'product') return out;
    var form = document.querySelector('form.cart');
    if (form) {
      // The whole Add to cart form: quantity, variation, attributes and any
      // add-on fields, so the store's own validation sees what Add to cart sees.
      new FormData(form).forEach(function (value, key) {
        if (typeof value === 'string' && key !== 'add-to-cart') out[key] = value;
      });
    }
    out.product_id = wrap.getAttribute('data-product-id');
    if (!out.quantity) out.quantity = 1;
    return out;
  }

  function attribution() {
    var out = {};
    $('input[name^="wc_order_attribution_"]').each(function () {
      var name = $(this).attr('name');
      var value = $(this).val();
      if (name && value) out[name] = value;
    });
    return out;
  }

  // ── The panel ───────────────────────────────────────────────────────────
  var state = null;

  function close() {
    if (!state) return;
    state.backdrop.remove();
    state.panel.remove();
    document.body.classList.remove('zionpe-pwzp-open');
    document.removeEventListener('keydown', onKey);
    if (state.opener) state.opener.focus();
    state = null;
  }
  function onKey(e) { if (e.key === 'Escape' && state && !state.busy) close(); }

  function open(wrap, opener) {
    if (state) close();
    var backdrop = el('div', { className: 'zionpe-pwzp-backdrop' });
    var panel = el('div', { className: 'zionpe-pwzp-panel', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'zionpe-pwzp-title' });
    var head = el('div', { className: 'zionpe-pwzp-head' });
    var titleWrap = el('div');
    var title = el('p', { className: 'zionpe-pwzp-title', id: 'zionpe-pwzp-title' });
    var mark = el('span', { 'aria-hidden': 'true' });
    mark.innerHTML = P.mark; // static SVG from the plugin
    title.appendChild(mark);
    title.appendChild(el('span', null, T.title));
    var sub = el('span', { className: 'zionpe-pwzp-sub' }, '');
    titleWrap.appendChild(title);
    titleWrap.appendChild(sub);
    var x = el('button', { type: 'button', className: 'zionpe-pwzp-x', 'aria-label': T.close }, '×');
    head.appendChild(titleWrap);
    head.appendChild(x);
    var body = el('div', { className: 'zionpe-pwzp-body' });
    body.appendChild(el('div', { className: 'zionpe-pwzp-loading' }, T.working));
    var foot = el('div', { className: 'zionpe-pwzp-foot' });
    panel.appendChild(head);
    panel.appendChild(body);
    panel.appendChild(foot);
    document.body.appendChild(backdrop);
    document.body.appendChild(panel);
    document.body.classList.add('zionpe-pwzp-open');

    state = {
      wrap: wrap, opener: opener, panel: panel, backdrop: backdrop, body: body, foot: foot, sub: sub,
      values: {}, rateId: '', quote: null, errors: {}, busy: false, timer: null, seq: 0, terms: false,
    };
    backdrop.addEventListener('click', function () { if (!state.busy) close(); });
    x.addEventListener('click', function () { if (!state.busy) close(); });
    document.addEventListener('keydown', onKey);
    x.focus();
    requote();
  }

  function request(action, extra) {
    var data = $.extend(
      { action: action, nonce: P.nonce },
      productPayload(state.wrap),
      attribution(),
      state.values,
      { rate_id: state.rateId },
      extra || {}
    );
    return $.post(P.ajaxUrl, data);
  }

  function requote() {
    if (!state) return;
    var mine = ++state.seq;
    request('zionpe_pwz_quote').done(function (res) {
      if (!state || mine !== state.seq) return;
      if (!res || !res.success) {
        renderProblem(res && res.data && res.data.message ? res.data.message : T.failed);
        return;
      }
      applyQuote(res.data);
    }).fail(function () {
      if (state && mine === state.seq) renderProblem(T.failed);
    });
  }

  function scheduleQuote() {
    if (!state) return;
    clearTimeout(state.timer);
    state.timer = setTimeout(requote, 450);
  }

  function applyQuote(q) {
    state.quote = q;
    // First answer: a signed-in customer's own details.
    if (!state.prefilled) {
      state.prefilled = true;
      Object.keys(q.prefill || {}).forEach(function (k) {
        if (q.prefill[k] && !state.values[k]) state.values[k] = q.prefill[k];
      });
      if (!state.values.shipping_country) state.values.shipping_country = q.country;
    }
    var chosen = (q.rates || []).filter(function (r) { return r.chosen; })[0];
    if (chosen) state.rateId = chosen.id;
    state.sub.textContent = q.totals.total + ' ' + T.to + ' ' + P.storeName;
    render();
  }

  function renderProblem(message) {
    if (!state) return;
    state.body.textContent = '';
    state.body.appendChild(el('div', { className: 'zionpe-pwzp-problem', role: 'alert' }, message));
    state.foot.textContent = '';
  }

  function fieldNode(f) {
    var wrap = el('div', { className: 'zionpe-pwzp-f' + (state.errors[f.key] ? ' err' : '') });
    var id = 'zionpe-pwzp-' + f.key;
    wrap.appendChild(el('label', { for: id }, f.label + (f.required ? '' : ' ' + T.optional)));
    var value = state.values[f.key] || '';
    var input;
    var options = null;
    if (f.type === 'country') options = state.quote.countries;
    else if (f.type === 'state' && state.quote.states && Object.keys(state.quote.states).length) options = state.quote.states;
    else if (f.type === 'select' && f.options) options = f.options;

    if (options) {
      input = el('select', { id: id, name: f.key, autocomplete: f.autocomplete || null });
      if (f.type !== 'country') input.appendChild(el('option', { value: '' }, T.select));
      Object.keys(options).forEach(function (code) {
        var o = el('option', { value: code }, String(options[code]).replace(/<[^>]*>/g, ''));
        if (code === value) o.selected = true;
        input.appendChild(o);
      });
    } else if (f.type === 'state') {
      // A country without a state list but a state field: plain text.
      input = el('input', { id: id, name: f.key, type: 'text', autocomplete: f.autocomplete || null });
      input.value = value;
    } else {
      var type = f.type === 'email' ? 'email' : (f.type === 'tel' ? 'tel' : 'text');
      input = el('input', { id: id, name: f.key, type: type, autocomplete: f.autocomplete || null, placeholder: f.placeholder || null });
      input.value = value;
    }
    if (f.required) input.setAttribute('aria-required', 'true');
    if (state.errors[f.key]) input.setAttribute('aria-invalid', 'true');

    var addressKeys = ['shipping_country', 'shipping_state', 'shipping_postcode', 'shipping_city'];
    input.addEventListener(options ? 'change' : 'input', function () {
      state.values[f.key] = input.value;
      if (state.errors[f.key]) {
        delete state.errors[f.key];
        wrap.classList.remove('err');
        var e = wrap.querySelector('.zionpe-pwzp-err');
        if (e) e.remove();
      }
      if (f.key === 'shipping_country') {
        state.values.shipping_state = '';
        requote(); // the country changes the fields themselves
      } else if (addressKeys.indexOf(f.key) !== -1) {
        scheduleQuote();
      }
    });
    wrap.appendChild(input);
    if (state.errors[f.key]) wrap.appendChild(el('p', { className: 'zionpe-pwzp-err', role: 'alert' }, state.errors[f.key]));
    return wrap;
  }

  function render() {
    var q = state.quote;
    var body = state.body;
    var scroll = body.scrollTop;
    body.textContent = '';

    if (state.errors._general) body.appendChild(el('div', { className: 'zionpe-pwzp-problem', role: 'alert' }, state.errors._general));

    var fields = (q.fields || []).slice().sort(function (a, b) { return a.priority - b.priority; });
    var contact = fields.filter(function (f) { return f.key === 'billing_email' || f.key === 'billing_phone'; });
    var address = fields.filter(function (f) { return f.key.indexOf('shipping_') === 0; });
    // Email first: ZionPe sends the code to it and only it can pay.
    contact.sort(function (a, b) { return (a.key === 'billing_email' ? 0 : 1) - (b.key === 'billing_email' ? 0 : 1); });

    body.appendChild(el('p', { className: 'zionpe-pwzp-lbl' }, T.email));
    contact.forEach(function (f) { body.appendChild(fieldNode(f)); });

    if (q.needsShipping) {
      body.appendChild(el('p', { className: 'zionpe-pwzp-lbl' }, T.address));
      var i = 0;
      while (i < address.length) {
        var f = address[i];
        var next = address[i + 1];
        var pairs = { shipping_first_name: 'shipping_last_name', shipping_city: 'shipping_postcode' };
        if (next && pairs[f.key] === next.key) {
          var row = el('div', { className: 'zionpe-pwzp-row' });
          row.appendChild(fieldNode(f));
          row.appendChild(fieldNode(next));
          body.appendChild(row);
          i += 2;
        } else {
          body.appendChild(fieldNode(f));
          i += 1;
        }
      }

      body.appendChild(el('p', { className: 'zionpe-pwzp-lbl' }, T.delivery));
      if (!q.rates || !q.rates.length) {
        body.appendChild(el('p', { className: 'zionpe-pwzp-note' }, T.noRates));
      } else {
        q.rates.forEach(function (r) {
          var lab = el('label', { className: 'zionpe-pwzp-rate' + (r.id === state.rateId ? ' on' : '') });
          var left = el('span');
          var radio = el('input', { type: 'radio', name: 'zionpe_pwzp_rate', value: r.id });
          radio.checked = r.id === state.rateId;
          radio.addEventListener('change', function () { state.rateId = r.id; requote(); });
          left.appendChild(radio);
          left.appendChild(document.createTextNode(r.label));
          lab.appendChild(left);
          lab.appendChild(el('b', null, r.amount));
          body.appendChild(lab);
        });
      }
      if (state.errors.rates) body.appendChild(el('p', { className: 'zionpe-pwzp-err', role: 'alert' }, state.errors.rates));
    } else {
      // Nothing to ship: only the country (WooCommerce taxes by it).
      var country = address.filter(function (f) { return f.key === 'shipping_country'; })[0];
      if (country) body.appendChild(fieldNode(country));
    }

    if (q.notesEnabled) {
      body.appendChild(el('p', { className: 'zionpe-pwzp-lbl' }, T.note));
      var nw = el('div', { className: 'zionpe-pwzp-f' });
      var ta = el('textarea', { name: 'order_comments', placeholder: T.notePh, 'aria-label': T.note });
      ta.value = state.values.order_comments || '';
      ta.addEventListener('input', function () { state.values.order_comments = ta.value; });
      nw.appendChild(ta);
      body.appendChild(nw);
    }

    if (state.errors.cart) body.appendChild(el('div', { className: 'zionpe-pwzp-problem', role: 'alert' }, state.errors.cart));
    body.scrollTop = scroll;
    renderFoot();
  }

  function renderFoot() {
    var q = state.quote;
    var foot = state.foot;
    foot.textContent = '';
    function line(label, amount, big) {
      var r = el('div', { className: 'zionpe-pwzp-tot' + (big ? ' big' : '') });
      r.appendChild(el('span', null, label));
      r.appendChild(el('span', null, amount));
      foot.appendChild(r);
    }
    line(T.subtotal, q.totals.subtotal);
    if (q.totals.discount) line(T.discount, q.totals.discount);
    if (q.totals.shipping) line(T.delivery, q.totals.shipping);
    if (q.totals.fees) line(T.fees, q.totals.fees);
    (q.totals.taxes || []).forEach(function (t) { line(q.totals.taxIncl ? t.label + ' ' + T.included : t.label, t.amount); });
    line(T.total, q.totals.total, true);

    if (q.terms) {
      var tl = el('label', { className: 'zionpe-pwzp-terms' });
      var tb = el('input', { type: 'checkbox', name: 'terms' });
      tb.checked = state.terms;
      tb.addEventListener('change', function () { state.terms = tb.checked; });
      tl.appendChild(tb);
      tl.appendChild(el('span', null, q.terms));
      foot.appendChild(tl);
      if (state.errors.terms) foot.appendChild(el('p', { className: 'zionpe-pwzp-err', role: 'alert' }, state.errors.terms));
    }

    var go = el('button', { type: 'button', className: 'zionpe-pwzp-go' }, state.busy ? T.working : T.continue);
    if (state.busy) go.disabled = true;
    go.addEventListener('click', place);
    foot.appendChild(go);
    foot.appendChild(el('p', { className: 'zionpe-pwzp-bank' }, T.bank));
  }

  function place() {
    if (!state || state.busy) return;
    clearTimeout(state.timer);
    state.busy = true;
    state.errors = {};
    renderFoot();
    request('zionpe_pwz_place', state.terms ? { terms: '1' } : {}).done(function (res) {
      if (!state) return;
      if (res && res.success && res.data && res.data.redirect && res.data.redirect.indexOf('https://') === 0) {
        window.location.href = res.data.redirect;
        return;
      }
      state.busy = false;
      var d = (res && res.data) || {};
      if (d.errors) {
        state.errors = d.errors;
        if (d.quote) applyQuote(d.quote); else render();
        var first = state.panel.querySelector('.zionpe-pwzp-f.err input, .zionpe-pwzp-f.err select');
        if (first) first.focus();
      } else {
        state.errors = { _general: d.message || T.failed };
        if (d.unavailable && state.wrap) state.wrap.hidden = true;
        render();
        state.body.scrollTop = 0;
      }
    }).fail(function () {
      if (!state) return;
      state.busy = false;
      state.errors = { _general: T.failed };
      render();
    });
  }

  // The Cart block's express button (zionpe-pwz-cart-block.js) opens the same panel.
  window.zionpePwzOpen = function (wrap, btn) { open(wrap, btn); };

  // ── Start ───────────────────────────────────────────────────────────────
  $(function () {
    document.querySelectorAll('.zionpe-pwzp').forEach(function (wrap) {
      matchTheme(wrap);
      watchVariations(wrap);
      var btn = wrap.querySelector('.zionpe-pwzp-button');
      if (!btn) return;
      btn.addEventListener('click', function () {
        if (wrap.getAttribute('data-variable') === '1') {
          var vid = document.querySelector('form.variations_form input[name="variation_id"]');
          if (!vid || !parseInt(vid.value, 10)) {
            var old = wrap.querySelector('.zionpe-pwzp-msg');
            if (!old) wrap.appendChild(el('p', { className: 'zionpe-pwzp-msg', role: 'status' }, T.chooseOpts));
            return;
          }
        }
        open(wrap, btn);
      });
    });
    // The cart page re-renders its totals over AJAX: our row comes back with
    // it, so wire any new one.
    $(document.body).on('updated_cart_totals', function () {
      document.querySelectorAll('.zionpe-pwzp:not([data-wired])').forEach(function (wrap) {
        wrap.setAttribute('data-wired', '1');
        matchTheme(wrap);
        var btn = wrap.querySelector('.zionpe-pwzp-button');
        if (btn) btn.addEventListener('click', function () { open(wrap, btn); });
      });
    });
    document.querySelectorAll('.zionpe-pwzp').forEach(function (w) { w.setAttribute('data-wired', '1'); });
  });
})(window.jQuery);
