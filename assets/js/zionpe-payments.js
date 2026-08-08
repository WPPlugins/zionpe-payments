(function () {
  /**
   * ZionPe Payments — shortcode payment forms.
   *
   * Renders donation-style payment forms for `.zionpe-payment-form` elements:
   *  - optional preset amount pills + custom amount input
   *  - optional customer email capture (receipt + Stripe Link prefill)
   *  - lazy PaymentIntent creation for the chosen amount
   *  - Stripe Payment Element + confirm, honouring the merchant's configured
   *    Success Message and Redirect URL settings
   *  - return handling for redirect rails (3DS, Pay by Bank, Klarna): shows
   *    the outcome instead of a fresh empty form and notifies the merchant
   */

  var STRIPE_WAIT_MS = 500;
  var STRIPE_WAIT_MAX_TRIES = 20; // ~10s then give up with a visible error
  var AMOUNT_DEBOUNCE_MS = 450;

  function logDebug() {
    if (window && window.console && console.debug) {
      console.debug.apply(console, ['[ZionPe]', ...arguments]);
    }
  }

  function formatAmount(amount, currency) {
    try {
      return new Intl.NumberFormat(undefined, {
        style: 'currency',
        currency: (currency || 'GBP').toUpperCase(),
      }).format(amount);
    } catch (e) {
      return (currency || 'GBP').toUpperCase() + ' ' + Number(amount).toFixed(2);
    }
  }

  function apiBase(config) {
    return ((config && config.apiBaseUrl) || 'https://zionpe.com/api').replace(/\/+$/, '');
  }

  function showMessage(containerId, message, isError) {
    var el = document.getElementById(containerId + '-messages');
    if (!el) return;
    el.textContent = message || '';
    el.style.color = isError ? '#b91c1c' : '#059669';
  }

  function notifyPaymentSuccess(config, paymentIntentId) {
    try {
      fetch(apiBase(config) + '/wp/checkout/payment-success', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ siteKey: config.siteKey, paymentIntentId: paymentIntentId }),
      }).catch(function (e) { logDebug('notify failed', e); });
    } catch (e) { logDebug('notify error', e); }
  }

  async function fetchPaymentIntent(config, payload) {
    var res = await fetch(apiBase(config) + '/wp/checkout/create-intent', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload || {}),
    });
    var data = null;
    try { data = await res.json(); } catch (e) { /* fall through */ }
    if (!res.ok || !data || !data.success || !data.clientSecret) {
      var msg = (data && data.message) || ('Payment server error (' + res.status + ').');
      throw new Error(msg);
    }
    return data;
  }

  function renderPanel(rootEl, headline, body, tone) {
    var colors = {
      success: { bg: '#ecfdf5', border: '#10b981', text: '#065f46' },
      pending: { bg: '#fffbeb', border: '#f59e0b', text: '#92400e' },
      error:   { bg: '#fef2f2', border: '#ef4444', text: '#991b1b' },
    };
    var c = colors[tone] || colors.success;
    while (rootEl.firstChild) rootEl.removeChild(rootEl.firstChild);
    var panel = document.createElement('div');
    panel.style.cssText = 'padding:20px;border-radius:8px;text-align:center;background:' + c.bg + ';border:1px solid ' + c.border + ';';
    var h = document.createElement('div');
    h.style.cssText = 'font-weight:600;font-size:15px;color:' + c.text + ';';
    h.textContent = headline;
    panel.appendChild(h);
    if (body) {
      var p = document.createElement('div');
      p.style.cssText = 'margin-top:6px;font-size:13px;color:' + c.text + ';opacity:.85;';
      p.textContent = body;
      panel.appendChild(p);
    }
    rootEl.appendChild(panel);
  }

  /**
   * Redirect rails (3DS bank pages, Pay by Bank, Klarna) come back to this
   * page with payment_intent params. Resolve the outcome instead of showing
   * a fresh empty form to a customer who may already have paid.
   */
  async function handleRedirectReturn(rootEl, config) {
    var params = new URLSearchParams(window.location.search);
    var clientSecret = params.get('payment_intent_client_secret');
    var piId = params.get('payment_intent');
    if (!clientSecret || !piId) return false;

    renderPanel(rootEl, 'Checking your payment…', '', 'pending');
    try {
      var cfgRes = await fetch(apiBase(config) + '/wp/checkout/get-config', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ siteKey: config.siteKey }),
      });
      var cfg = await cfgRes.json();
      if (!cfg || !cfg.success) throw new Error('config unavailable');

      var stripe = Stripe(cfg.publishableKey, cfg.connectedAccountId ? { stripeAccount: cfg.connectedAccountId } : {});
      var out = await stripe.retrievePaymentIntent(clientSecret);
      if (out.error) throw new Error(out.error.message || 'verification failed');

      var status = out.paymentIntent && out.paymentIntent.status;
      if (status === 'succeeded') {
        renderPanel(rootEl, config.successMessage || 'Payment successful. Thank you!', '', 'success');
        notifyPaymentSuccess(config, out.paymentIntent.id);
        if (config.returnUrl) {
          var sep = config.returnUrl.indexOf('?') === -1 ? '?' : '&';
          window.location.replace(config.returnUrl + sep + 'payment_intent=' + encodeURIComponent(out.paymentIntent.id));
          return true;
        }
      } else if (status === 'processing') {
        renderPanel(rootEl, 'Your payment is processing.', 'You will receive a receipt by email once it completes.', 'pending');
      } else {
        renderPanel(rootEl, 'Payment was not completed.', 'Please refresh the page to try again.', 'error');
      }
    } catch (e) {
      logDebug('redirect verify failed', e);
      renderPanel(rootEl, 'We could not confirm your payment.', 'If you were charged, you will receive a receipt by email. Otherwise please refresh and try again.', 'pending');
    }
    // Clean the query string so a reload shows a fresh form.
    if (window.history && window.history.replaceState) {
      window.history.replaceState({}, document.title, window.location.pathname + window.location.hash);
    }
    return true;
  }

  function styleAmountPill(btn, selected) {
    btn.style.cssText =
      'padding:10px 14px;border-radius:8px;font-size:15px;font-weight:600;cursor:pointer;min-width:72px;transition:all .15s ease;' +
      (selected
        ? 'background:#000;color:#fff;border:1px solid #000;'
        : 'background:#fff;color:#111827;border:1px solid #d1d5db;');
  }

  async function mountPaymentForm(rootEl, globalConfig) {
    var containerId = rootEl.id;
    var config = Object.assign({}, globalConfig || {});

    var attr = function (name) { return rootEl.getAttribute('data-zionpe-' + name) || ''; };
    if (attr('api-base')) config.apiBaseUrl = attr('api-base');
    if (attr('api-key')) config.siteKey = attr('api-key');
    if (attr('return-url')) config.returnUrl = attr('return-url');

    if (!config.siteKey) {
      showMessage(containerId, 'ZionPe site key is missing. Please configure the plugin settings.', true);
      return;
    }

    // Redirect-return takes over the first form on the page.
    if (!window.__zionpeRedirectHandled) {
      window.__zionpeRedirectHandled = true;
      var handled = await handleRedirectReturn(rootEl, config);
      if (handled) return;
    }

    var currency = (attr('currency') || 'GBP').toUpperCase();
    var description = attr('description');
    var fixedAmount = parseFloat(attr('amount')) > 0 ? parseFloat(attr('amount')) : 0;
    var presets = (attr('amounts') || '')
      .split(',')
      .map(function (s) { return parseFloat(s.trim()); })
      .filter(function (n) { return isFinite(n) && n > 0; })
      .slice(0, 6);
    var customAllowed = attr('custom-amount') === 'yes';
    var minAmount = parseFloat(attr('min-amount')) > 0 ? parseFloat(attr('min-amount')) : 1;
    var buttonText = attr('button-text');
    var collectEmail = attr('collect-email') !== 'no';

    var state = {
      amount: fixedAmount || (presets.length ? presets[0] : 0),
      stripe: null,
      elements: null,
      paymentElement: null,
      elementReady: false,
      intentAmount: 0,
      creating: false,
      debounceTimer: null,
    };

    while (rootEl.firstChild) rootEl.removeChild(rootEl.firstChild);

    // ---- Amount selector (presets / custom) ----
    var pills = [];
    var customInput = null;
    if (presets.length || customAllowed) {
      var amountWrap = document.createElement('div');
      amountWrap.style.cssText = 'margin-bottom:14px;';

      if (presets.length) {
        var pillRow = document.createElement('div');
        pillRow.style.cssText = 'display:flex;flex-wrap:wrap;gap:8px;';
        presets.forEach(function (preset) {
          var b = document.createElement('button');
          b.type = 'button';
          b.textContent = formatAmount(preset, currency);
          styleAmountPill(b, preset === state.amount);
          b.addEventListener('click', function () {
            if (customInput) customInput.value = '';
            setAmount(preset);
          });
          pills.push({ el: b, value: preset });
          pillRow.appendChild(b);
        });
        amountWrap.appendChild(pillRow);
      }

      if (customAllowed) {
        var customWrap = document.createElement('div');
        customWrap.style.cssText = 'position:relative;margin-top:' + (presets.length ? '10px' : '0') + ';';
        var symbol = document.createElement('span');
        symbol.textContent = formatAmount(0, currency).replace(/[\d.,\s]/g, '') || currency;
        symbol.style.cssText = 'position:absolute;left:12px;top:50%;transform:translateY(-50%);color:#6b7280;font-size:15px;';
        customInput = document.createElement('input');
        customInput.type = 'number';
        customInput.min = String(minAmount);
        customInput.step = '0.01';
        customInput.inputMode = 'decimal';
        customInput.placeholder = 'Enter custom amount';
        customInput.style.cssText = 'width:100%;box-sizing:border-box;padding:11px 12px 11px 32px;border:1px solid #d1d5db;border-radius:8px;font-size:15px;background:#fff;';
        customInput.addEventListener('input', function () {
          var v = parseFloat(customInput.value);
          if (isFinite(v) && v >= minAmount) setAmount(v);
        });
        customWrap.appendChild(symbol);
        customWrap.appendChild(customInput);
        amountWrap.appendChild(customWrap);
      }

      rootEl.appendChild(amountWrap);
    }

    // ---- Email capture ----
    var emailInput = null;
    if (collectEmail) {
      emailInput = document.createElement('input');
      emailInput.type = 'email';
      emailInput.placeholder = 'Email for your receipt';
      emailInput.autocomplete = 'email';
      emailInput.style.cssText = 'width:100%;box-sizing:border-box;padding:11px 12px;border:1px solid #d1d5db;border-radius:8px;font-size:15px;background:#fff;margin-bottom:12px;';
      rootEl.appendChild(emailInput);
    }

    // ---- Stripe Payment Element container + button ----
    var stripeContainer = document.createElement('div');
    stripeContainer.className = 'zionpe-stripe-container';
    stripeContainer.style.minHeight = '10px';
    rootEl.appendChild(stripeContainer);

    var buttonContainer = document.createElement('div');
    buttonContainer.style.cssText = 'margin-top:16px;width:100%;';
    var payButton = document.createElement('button');
    payButton.type = 'submit';
    payButton.style.cssText = 'width:100%;padding:14px 24px;background:#000;border:none;border-radius:8px;color:#fff;cursor:pointer;font-size:16px;font-weight:600;letter-spacing:.5px;transition:all .2s ease;box-shadow:0 4px 14px rgba(0,0,0,.25);';
    payButton.addEventListener('mouseenter', function () { payButton.style.background = '#1a1a1a'; });
    payButton.addEventListener('mouseleave', function () { payButton.style.background = '#000'; });

    var secureTagline = document.createElement('div');
    secureTagline.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;margin-right:4px;"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>Secure payment';
    secureTagline.style.cssText = 'text-align:center;margin-top:10px;font-size:12px;color:#6b7280;display:flex;align-items:center;justify-content:center;';

    buttonContainer.appendChild(payButton);
    buttonContainer.appendChild(secureTagline);
    rootEl.appendChild(buttonContainer);

    function updateButtonLabel() {
      if (buttonText) {
        payButton.textContent = state.amount > 0 ? buttonText + ' • ' + formatAmount(state.amount, currency) : buttonText;
      } else {
        payButton.textContent = state.amount > 0 ? 'Pay ' + formatAmount(state.amount, currency) : 'Pay Now';
      }
    }

    function setButtonBusy(busy, label) {
      payButton.disabled = busy;
      payButton.style.opacity = busy ? '0.7' : '1';
      payButton.style.cursor = busy ? 'not-allowed' : 'pointer';
      if (label) payButton.textContent = label; else updateButtonLabel();
    }

    function setAmount(value) {
      state.amount = value;
      pills.forEach(function (p) {
        styleAmountPill(p.el, !customInput || customInput.value === '' ? p.value === value : false);
      });
      updateButtonLabel();
      if (state.debounceTimer) clearTimeout(state.debounceTimer);
      state.debounceTimer = setTimeout(function () { ensureIntent(); }, AMOUNT_DEBOUNCE_MS);
    }

    async function ensureIntent() {
      if (!(state.amount > 0)) return;
      if (state.creating || state.intentAmount === state.amount) return;
      state.creating = true;
      state.elementReady = false;
      showMessage(containerId, 'Preparing secure payment form…', false);
      setButtonBusy(true);

      try {
        // A PaymentIntent's amount is fixed, so a changed amount needs a fresh
        // intent + a remounted Payment Element.
        if (state.paymentElement) {
          try { state.paymentElement.unmount(); } catch (e) { /* ignore */ }
          state.paymentElement = null;
        }

        var payload = {
          siteKey: config.siteKey,
          amount: state.amount,
          currency: currency,
          description: description || document.title,
          siteUrl: window.location.origin,
        };
        var pmTypes = (attr('pm-types') || '')
          .split(',')
          .map(function (s) { return s.trim(); })
          .filter(Boolean);
        if (pmTypes.length) payload.paymentMethodTypes = pmTypes;
        if (emailInput && emailInput.value) payload.customerEmail = emailInput.value.trim();

        var pi = await fetchPaymentIntent(config, payload);
        state.stripe = Stripe(pi.publishableKey, pi.connectedAccountId ? { stripeAccount: pi.connectedAccountId } : {});
        state.elements = state.stripe.elements({
          clientSecret: pi.clientSecret,
          appearance: {
            theme: 'stripe',
            variables: { colorPrimary: '#111827', borderRadius: '8px' },
          },
        });
        // Tabs layout keeps the form compact — one method visible at a time
        // instead of a long vertical accordion.
        state.paymentElement = state.elements.create('payment', {
          layout: { type: 'tabs' },
          wallets: { applePay: 'auto', googlePay: 'auto' },
          paymentMethodOrder: ['card', 'google_pay', 'apple_pay', 'link'],
        });
        state.paymentElement.on('ready', function () {
          state.elementReady = true;
          showMessage(containerId, '', false);
          setButtonBusy(false);
        });
        state.paymentElement.on('loaderror', function (event) {
          var msg = (event && event.error && event.error.message) || 'Unable to load payment form.';
          showMessage(containerId, msg, true);
        });
        state.paymentElement.mount(stripeContainer);
        state.intentAmount = state.amount;
      } catch (err) {
        logDebug('intent error', err);
        showMessage(containerId, err.message || 'Unable to load payment form.', true);
        setButtonBusy(false);
      } finally {
        state.creating = false;
      }
    }

    payButton.addEventListener('click', async function (e) {
      e.preventDefault();
      if (!(state.amount > 0)) {
        showMessage(containerId, 'Please choose or enter an amount first.', true);
        return;
      }
      if (state.amount < minAmount) {
        showMessage(containerId, 'Minimum amount is ' + formatAmount(minAmount, currency) + '.', true);
        return;
      }
      if (emailInput && emailInput.value && emailInput.validity && !emailInput.validity.valid) {
        showMessage(containerId, 'Please enter a valid email address.', true);
        emailInput.focus();
        return;
      }
      if (!state.paymentElement || !state.elementReady || state.intentAmount !== state.amount) {
        await ensureIntent();
        if (!state.elementReady) {
          showMessage(containerId, 'Payment form is still loading. Please try again in a moment.', true);
          return;
        }
      }

      setButtonBusy(true, 'Processing…');
      showMessage(containerId, '');

      try {
        var returnTo = config.returnUrl || window.location.href;
        var confirmParams = { return_url: returnTo };
        if (emailInput && emailInput.value) {
          confirmParams.receipt_email = emailInput.value.trim();
        }
        var result = await state.stripe.confirmPayment({
          elements: state.elements,
          confirmParams: confirmParams,
          redirect: 'if_required',
        });

        if (result.error) {
          showMessage(containerId, result.error.message || 'Payment failed, please try again.', true);
          setButtonBusy(false);
        } else if (result.paymentIntent && result.paymentIntent.status === 'succeeded') {
          notifyPaymentSuccess(config, result.paymentIntent.id);
          if (config.returnUrl) {
            var sep = config.returnUrl.indexOf('?') === -1 ? '?' : '&';
            window.location.assign(config.returnUrl + sep + 'payment_intent=' + encodeURIComponent(result.paymentIntent.id));
            return;
          }
          renderPanel(rootEl, config.successMessage || 'Payment successful. Thank you!', '', 'success');
        } else {
          renderPanel(rootEl, 'Your payment is processing.', 'You will receive a receipt by email once it completes.', 'pending');
        }
      } catch (err) {
        logDebug('confirm error', err);
        showMessage(containerId, err.message || 'Unexpected error, please try again.', true);
        setButtonBusy(false);
      }
    });

    updateButtonLabel();
    if (state.amount > 0) {
      ensureIntent();
    } else {
      showMessage(containerId, '', false);
      setButtonBusy(false);
    }
  }

  function initZionpePayments(tries) {
    tries = tries || 0;
    var forms = document.querySelectorAll('.zionpe-payment-form');
    if (!forms.length) return;

    if (typeof Stripe === 'undefined') {
      if (tries >= STRIPE_WAIT_MAX_TRIES) {
        forms.forEach(function (el) {
          showMessage(el.id, 'Payment form could not load (Stripe.js blocked or offline). Please refresh the page.', true);
        });
        return;
      }
      setTimeout(function () { initZionpePayments(tries + 1); }, STRIPE_WAIT_MS);
      return;
    }

    var config = window.ZionpePaymentsConfig || {};
    logDebug('global config', config);
    forms.forEach(function (el) {
      mountPaymentForm(el, config);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { initZionpePayments(0); });
  } else {
    initZionpePayments(0);
  }
})();
