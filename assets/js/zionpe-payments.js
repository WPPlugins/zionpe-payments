(function () {
  /**
   * Zionpe Payments Frontend
   *
   * This script looks for elements with the class `zionpe-payment-form`
   * and uses data attributes + global `ZionpePaymentsConfig` to:
   *  - Call the Zionpe API to create/retrieve a Stripe PaymentIntent
   *  - Initialize Stripe Elements
   *  - Render a basic payment form and handle submission
   */

  function logDebug() {
    if (window && window.console && console.debug) {
      console.debug.apply(console, ['[Zionpe]', ...arguments]);
    }
  }

  function showMessage(containerId, message, isError) {
    var el = document.getElementById(containerId + '-messages');
    if (!el) return;
    el.textContent = message || '';
    el.style.color = isError ? '#b91c1c' : '#059669'; // red-700 / green-600
  }

  async function fetchPaymentIntent(config, payload) {
    var baseUrl = (config && config.apiBaseUrl) || 'https://zionpe.com/api';
    var url = baseUrl.replace(/\/+$/, '') + '/wp/checkout/create-intent';

    var headers = {
      'Content-Type': 'application/json'
    };

    var res = await fetch(url, {
      method: 'POST',
      headers: headers,
      body: JSON.stringify(payload || {})
    });

    if (!res.ok) {
      var txt = await res.text();
      throw new Error('Zionpe API error: ' + res.status + ' ' + txt);
    }

    var data = await res.json();
    if (!data || !data.success) {
      throw new Error('Zionpe API returned failure response.');
    }

    if (!data.clientSecret) {
      throw new Error('Missing clientSecret in Zionpe API response.');
    }

    return data;
  }

  async function mountPaymentForm(rootEl, globalConfig) {
    var mode = rootEl.getAttribute('data-zionpe-mode');
    var containerId = rootEl.id;
    var config = Object.assign({}, globalConfig || {});

    // Read per-element config from data attributes (no JSON parsing).
    var apiBaseAttr = rootEl.getAttribute('data-zionpe-api-base');
    var siteKeyAttr = rootEl.getAttribute('data-zionpe-api-key');
    var amountAttr = rootEl.getAttribute('data-zionpe-amount');
    var currencyAttr = rootEl.getAttribute('data-zionpe-currency');
    var descriptionAttr = rootEl.getAttribute('data-zionpe-description');

    if (apiBaseAttr) config.apiBaseUrl = apiBaseAttr;
    if (siteKeyAttr) config.siteKey = siteKeyAttr;

    logDebug('Zionpe final config for element', {
      containerId: containerId,
      mode: mode,
      config: config
    });

    if (!config.siteKey) {
      showMessage(containerId, 'ZionPe site key is missing. Please configure the plugin settings.', true);
      return;
    }

    try {
      showMessage(containerId, 'Preparing secure payment form...', false);

      var payload = {
        siteKey: config.siteKey,
        amount: amountAttr,
        currency: currencyAttr,
        description: descriptionAttr,
        siteUrl: window.location.origin,
      };

      var pi = await fetchPaymentIntent(config, payload);

      var stripeOptions = {};
      if (pi.connectedAccountId) {
        stripeOptions.stripeAccount = pi.connectedAccountId;
      }

      var stripe = Stripe(pi.publishableKey, stripeOptions);
      var elements = stripe.elements({ clientSecret: pi.clientSecret });

      // Clear any existing children in root container (in case of re-init).
      while (rootEl.firstChild) {
        rootEl.removeChild(rootEl.firstChild);
      }

      // Create dedicated container for Stripe Elements.
      var stripeContainer = document.createElement('div');
      stripeContainer.className = 'zionpe-stripe-container';
      rootEl.appendChild(stripeContainer);

      var paymentElement;
      try {
        paymentElement = elements.create('payment');
      } catch (createErr) {
        logDebug('Failed to create Payment Element', createErr);
        showMessage(
          containerId,
          (createErr && createErr.message) ||
            'Stripe configuration error while creating payment form.',
          true
        );
        return;
      }

      var hasMounted = false;
      var hasLoadError = false;
      
      // Create button container for proper layout
      var buttonContainer = document.createElement('div');
      buttonContainer.style.marginTop = '16px';
      buttonContainer.style.width = '100%';
      
      var payButton = document.createElement('button');
      payButton.type = 'submit';
      payButton.textContent = 'Pay Now';
      payButton.style.width = '100%';
      payButton.style.padding = '14px 24px';
      payButton.style.backgroundColor = '#000000';
      payButton.style.borderRadius = '8px';
      payButton.style.border = 'none';
      payButton.style.color = '#ffffff';
      payButton.style.cursor = 'pointer';
      payButton.style.fontSize = '16px';
      payButton.style.fontWeight = '600';
      payButton.style.letterSpacing = '0.5px';
      payButton.style.transition = 'all 0.2s ease';
      payButton.style.boxShadow = '0 4px 14px rgba(0, 0, 0, 0.25)';
      
      // Hover effect
      payButton.addEventListener('mouseenter', function() {
        payButton.style.backgroundColor = '#1a1a1a';
        payButton.style.transform = 'translateY(-1px)';
        payButton.style.boxShadow = '0 6px 20px rgba(0, 0, 0, 0.35)';
      });
      payButton.addEventListener('mouseleave', function() {
        payButton.style.backgroundColor = '#000000';
        payButton.style.transform = 'translateY(0)';
        payButton.style.boxShadow = '0 4px 14px rgba(0, 0, 0, 0.25)';
      });
      
      // Security indicator (no external branding per WordPress.org guidelines)
      var secureTagline = document.createElement('div');
      secureTagline.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:inline-block;vertical-align:middle;margin-right:4px;"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>Secure payment';
      secureTagline.style.textAlign = 'center';
      secureTagline.style.marginTop = '10px';
      secureTagline.style.fontSize = '12px';
      secureTagline.style.color = '#6b7280';
      secureTagline.style.display = 'flex';
      secureTagline.style.alignItems = 'center';
      secureTagline.style.justifyContent = 'center';

      // Mount the Stripe Payment Element into the dedicated container.
      try {
        paymentElement.mount(stripeContainer);
        hasMounted = true;
      } catch (mountErr) {
        logDebug('Failed to mount Payment Element', mountErr);
        showMessage(
          containerId,
          (mountErr && mountErr.message) ||
            'Unable to display payment form. Please check your Stripe configuration.',
          true
        );
        return;
      }

      // Stripe Payment Element lifecycle events for better debugging.
      var isReady = false;
      paymentElement.on('ready', function () {
        isReady = true;
        showMessage(containerId, '', false);
      });

      paymentElement.on('loaderror', function (event) {
        hasLoadError = true;
        logDebug('Payment Element loaderror', event);
        var msg =
          event && event.error && event.error.message
            ? event.error.message
            : 'Unable to load payment form. Please check your Stripe configuration.';
        showMessage(containerId, msg, true);
      });

      // Append the pay button and tagline after the element.
      buttonContainer.appendChild(payButton);
      buttonContainer.appendChild(secureTagline);
      rootEl.appendChild(buttonContainer);

      payButton.addEventListener('click', async function (e) {
        e.preventDefault();
        if (!hasMounted) {
          showMessage(
            containerId,
            'Payment form could not be initialised. Please refresh the page or contact support.',
            true
          );
          return;
        }
        if (hasLoadError) {
          showMessage(
            containerId,
            'Payment form failed to load. Please refresh the page or contact support.',
            true
          );
          return;
        }
        if (!isReady) {
          showMessage(
            containerId,
            'Payment form is still loading. Please wait a moment and try again.',
            true
          );
          return;
        }
        payButton.disabled = true;
        payButton.textContent = 'Processing...';
        payButton.style.opacity = '0.7';
        payButton.style.cursor = 'not-allowed';
        showMessage(containerId, '');

        try {
          var result = await stripe.confirmPayment({
            elements: elements,
            confirmParams: {
              return_url: window.location.href
            },
            redirect: 'if_required'
          });

          if (result.error) {
            showMessage(containerId, result.error.message || 'Payment failed, please try again.', true);
          } else if (result.paymentIntent && result.paymentIntent.status === 'succeeded') {
            showMessage(containerId, 'Payment successful. Thank you!', false);
            
            // Notify backend about successful payment (for merchant email)
            try {
              var notifyUrl = (config.apiBaseUrl || 'https://zionpe.com/api').replace(/\/+$/, '') + '/wp/checkout/payment-success';
              fetch(notifyUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                  siteKey: config.siteKey,
                  paymentIntentId: result.paymentIntent.id
                })
              }).then(function(res) {
                logDebug('Payment notification sent:', res.ok);
              }).catch(function(e) {
                logDebug('Payment notification failed:', e);
              });
            } catch (notifyErr) {
              logDebug('Notify error:', notifyErr);
            }
          } else {
            showMessage(containerId, 'Payment processing. Please wait or check your email for a receipt.', false);
          }
        } catch (err) {
          logDebug('Stripe error', err);
          showMessage(containerId, err.message || 'Unexpected error, please try again.', true);
        } finally {
          payButton.disabled = false;
          payButton.textContent = 'Pay Now';
          payButton.style.opacity = '1';
          payButton.style.cursor = 'pointer';
        }
      });
    } catch (error) {
      logDebug('Failed to mount Zionpe payment form', error);
      showMessage(containerId, error.message || 'Unable to load payment form.', true);
    }
  }

  function initZionpePayments() {
    if (typeof Stripe === 'undefined') {
      // Stripe.js not loaded yet – wait a bit.
      setTimeout(initZionpePayments, 500);
      return;
    }

    var config = window.ZionpePaymentsConfig || {};
    logDebug('Zionpe global config from WP', config);
    var forms = document.querySelectorAll('.zionpe-payment-form');
    if (!forms.length) {
      return;
    }

    forms.forEach(function (el) {
      mountPaymentForm(el, config);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initZionpePayments);
  } else {
    initZionpePayments();
  }
})();


