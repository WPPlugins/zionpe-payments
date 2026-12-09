/**
 * ZionPe Express Checkout — Apple Pay / Google Pay buttons on cart & checkout.
 *
 * Flow (nothing is charged until WooCommerce has priced the order):
 *   1. ask the store for the cart snapshot
 *   2. mount Stripe's Express Checkout Element with those totals
 *   3. the shopper's address / shipping choice re-quotes against the real cart
 *   4. on confirm: the store creates the order and returns the ONLY amount we
 *      may charge, we create a PaymentIntent for it and confirm the wallet
 *
 * @package ZionPe_Payments
 * @since 1.19.0
 */
(function ($) {
  'use strict';

  if (typeof zionpe_express_params === 'undefined') {
    return;
  }
  if (window.ZionpeExpressLoaded) {
    return;
  }
  window.ZionpeExpressLoaded = true;

  var P = zionpe_express_params;

  function endpoint(name) {
    return P.ajax_url.replace('%%endpoint%%', name);
  }

  /**
   * On a product page the wallet buys THAT product, so every call carries it.
   * The quantity is read live from the add-to-cart form.
   */
  function productContext() {
    if (P.is_product !== 'yes' || !P.product_id) {
      return {};
    }
    var $form = $('form.cart').first();
    var qty = parseInt($form.find('input.qty').val(), 10);
    var variation = parseInt($form.find('input[name="variation_id"]').val(), 10);
    var out = {
      product_id: P.product_id,
      quantity: qty > 0 ? qty : 1,
      variation_id: variation > 0 ? variation : 0,
    };
    // Variation attributes (1.26.0): an "any" attribute must be sent, or
    // WooCommerce refuses the variation ("… is a required field").
    $form.find('[name^="attribute_"]').each(function () {
      var name = $(this).attr('name');
      var value = $(this).val();
      if (name && value) {
        out[name] = value;
      }
    });
    return out;
  }

  /**
   * WooCommerce records where an order came from using hidden fields its own
   * script fills in. An order we create over AJAX never submits that form, so
   * every express order showed "Origin: Unknown". Pass the fields through.
   */
  function attribution() {
    var out = {};
    $('input[name^="wc_order_attribution_"]').each(function () {
      var name = $(this).attr('name');
      var value = $(this).val();
      if (name && value) {
        out[name] = value;
      }
    });
    return out;
  }

  function post(name, data) {
    return $.post(
      endpoint(name),
      $.extend({ nonce: P.nonce }, productContext(), attribution(), data || {})
    );
  }

  // The theme's own Add to cart button: height (clamped to Stripe's 40-55 px)
  // and corner radius. null when the theme has no such button.
  function themeButton() {
    var ref = document.querySelector('form.cart .single_add_to_cart_button');
    if (!ref || !window.getComputedStyle) return null;
    var cs = window.getComputedStyle(ref);
    var h = Math.round(parseFloat(cs.height) || 48);
    var r = parseFloat(cs.borderTopLeftRadius);
    return {
      height: Math.max(40, Math.min(55, h)),
      radius: isNaN(r) ? '' : Math.min(r, Math.max(40, Math.min(55, h)) / 2) + 'px',
    };
  }

  function showError(message) {
    var $el = $('#zionpe-express-error');
    if ($el.length) {
      $el.text(message || '');
    }
    if (message) {
      console.error('[ZionPe Express]', message);
    }
  }

  /** Release an order the wallet did not end up paying for. */
  function abandonOrder(order) {
    if (!order || !order.orderId) {
      return;
    }
    post('zionpe_express_abandon', {
      order_id: order.orderId,
      order_key: order.orderKey,
    });
  }

  var Express = {
    stripe: null,
    elements: null,
    element: null,
    snapshot: null,
    chosenRate: null,

    /**
     * Block-based Cart and Checkout render no PHP action we can hook, so the
     * container never exists on those pages — which is why the buttons simply
     * did not appear on a block store. Create it and place it above the block's
     * own call to action.
     */
    ensureContainer: function () {
      if ($('#zionpe-express-checkout').length) {
        return true;
      }

      // Anchor OUTSIDE the two-column layout. Dropping the button into the
      // checkout's field column pushed it next to "Contact information" and
      // broke the page — it belongs above the whole form, in its own band.
      var anchors = [
        '.zionpe-express-anchor',           // product page (rendered by PHP)
        '.wp-block-woocommerce-checkout',   // Checkout block (whole thing)
        '.wc-block-checkout',
        'form.woocommerce-checkout',        // classic checkout
        '.wc-block-cart',                   // Cart block (whole thing)
        '.wc-block-cart__submit',
        'form.woocommerce-cart-form',
      ];

      var onProduct = P.is_product === 'yes';
      var widthClass = 'zionpe-express-w-' + ((P.button && P.button.width) || 'full');
      var markup =
        '<div class="zionpe-express-wrap ' + widthClass + (onProduct ? ' is-product' : '') + '">' +
          (onProduct ? '' : '<p class="zionpe-express-label">' + (P.i18n && P.i18n.express ? P.i18n.express : 'Express checkout') + '</p>') +
          '<div id="zionpe-express-checkout"></div>' +
          '<div id="zionpe-express-error" role="alert"></div>' +
          // The "OR" rule separates the button from the form it replaces —
          // on a product page there is no form below it to separate from.
          (onProduct ? '' : '<div class="zionpe-express-or"><span>' + (P.i18n && P.i18n.or ? P.i18n.or : 'OR') + '</span></div>') +
        '</div>';

      for (var i = 0; i < anchors.length; i++) {
        var $anchor = $(anchors[i]).first();
        if ($anchor.length) {
          $anchor.before(markup);
          return true;
        }
      }
      return false;
    },

    start: function () {
      var self = this;
      if (typeof Stripe === 'undefined') {
        return;
      }
      if (!this.ensureContainer()) {
        // Block markup can mount after us — watch briefly, then give up quietly.
        var tries = 0;
        var poll = setInterval(function () {
          tries++;
          if (self.ensureContainer()) {
            clearInterval(poll);
            self.start();
          } else if (tries > 20) {
            clearInterval(poll);
          }
        }, 500);
        return;
      }

      if (P.is_product === 'yes') {
        $(document).on('change.zionpeexpress', 'form.cart input.qty, form.cart input[name="variation_id"]', function () {
          clearTimeout(self._reprice);
          self._reprice = setTimeout(function () {
            post('zionpe_express_init').done(function (res) {
              if (res && res.success && res.data && self.elements) {
                self.snapshot = res.data;
                self.elements.update({ amount: Math.max(res.data.total, 50) });
              }
            });
          }, 400);
        });
      }

      post('zionpe_express_init')
        .done(function (res) {
          if (!res || !res.success || !res.data) {
            return; // empty cart — nothing to express-checkout
          }
          self.snapshot = res.data;
          self.loadConfig();
        })
        .fail(function () {
          // Silent: the normal checkout is untouched and still works.
        });
    },

    loadConfig: function () {
      var self = this;
      $.ajax({
        url: P.api_base_url + '/wp/checkout/get-config',
        method: 'POST',
        contentType: 'application/json',
        data: JSON.stringify({ siteKey: P.site_key }),
        timeout: 20000,
      })
        .done(function (cfg) {
          if (!cfg || !cfg.success || !cfg.publishableKey) {
            return;
          }
          var opts = {};
          if (cfg.connectedAccountId) {
            opts.stripeAccount = cfg.connectedAccountId;
          }
          self.stripe = Stripe(cfg.publishableKey, opts);
          self.mount();
        })
        .fail(function () {
          showError('');
        });
    },

    mount: function () {
      var self = this;
      var snap = this.snapshot;

      // `mode: 'payment'` with the current total — the sheet needs an amount to
      // display before an order exists. The charge itself is created later,
      // for the total WooCommerce calculates.
      // Product page: the wallet button takes the theme's Add to cart height
      // and corners, the same as the Pay with ZionPe button above it (Romman,
      // 9 Dec 2026: Google Pay was 420x48 with square corners under a 604x44
      // round theme button). Stripe allows a height of 40 to 55 px only.
      var theme = P.is_product === 'yes' ? themeButton() : null;
      var elOpts = {
        mode: 'payment',
        amount: Math.max(snap.total, 50),
        currency: snap.currency,
      };
      if (theme && theme.radius) {
        elOpts.appearance = { variables: { borderRadius: theme.radius } };
      }
      this.elements = this.stripe.elements(elOpts);

      this.element = this.elements.create('expressCheckout', {
        paymentMethods: {
          applePay: P.wallets.applePay === 'never' ? 'never' : 'auto',
          googlePay: P.wallets.googlePay === 'never' ? 'never' : 'auto',
          link: 'never',
        },
        buttonTheme: {
          applePay: P.button.theme === 'white' ? 'white' : 'black',
          googlePay: P.button.theme === 'white' ? 'white' : 'black',
        },
        buttonHeight: theme ? theme.height : (parseInt(P.button.height, 10) || 48),
        layout: { maxColumns: 1, maxRows: 2 },
      });

      // If no wallet is usable on this device the element reports zero methods —
      // remove the empty space rather than leaving a gap above the form.
      this.element.on('ready', function (event) {
        var available = event && event.availablePaymentMethods;
        if (!available || (!available.applePay && !available.googlePay)) {
          $('.zionpe-express-wrap').remove();
        }
      });

      this.element.on('click', function (event) {
        event.resolve({
          emailRequired: true,
          phoneNumberRequired: false,
          shippingAddressRequired: !!self.snapshot.needsShipping,
          allowedShippingCountries: undefined,
          lineItems: self.snapshot.displayItems || [],
          shippingRates: self.snapshot.needsShipping
            ? (self.snapshot.shippingRates && self.snapshot.shippingRates.length
                ? self.snapshot.shippingRates
                : [{ id: 'pending', displayName: 'Shipping', amount: 0 }])
            : undefined,
        });
      });

      this.element.on('shippingaddresschange', function (event) {
        var addr = event.address || {};
        post('zionpe_express_shipping', {
          country: addr.country || '',
          state: addr.state || '',
          postcode: addr.postal_code || '',
          city: addr.city || '',
          rate_id: self.chosenRate || '',
        })
          .done(function (res) {
            if (!res || !res.success) {
              event.reject();
              return;
            }
            self.snapshot = res.data;
            var rates = res.data.shippingRates || [];
            if (res.data.needsShipping && rates.length === 0) {
              event.reject(); // we do not ship there
              return;
            }
            self.chosenRate = rates.length ? rates[0].id : null;
            event.resolve({
              lineItems: res.data.displayItems || [],
              shippingRates: res.data.needsShipping ? rates : undefined,
            });
          })
          .fail(function () {
            event.reject();
          });
      });

      this.element.on('shippingratechange', function (event) {
        var rate = event.shippingRate || {};
        self.chosenRate = rate.id || null;
        post('zionpe_express_shipping', { rate_id: self.chosenRate })
          .done(function (res) {
            if (!res || !res.success) {
              event.reject();
              return;
            }
            self.snapshot = res.data;
            event.resolve({ lineItems: res.data.displayItems || [] });
          })
          .fail(function () {
            event.reject();
          });
      });

      this.element.on('confirm', function (event) {
        self.confirm(event);
      });

      this.element.mount('#zionpe-express-checkout');
    },

    /**
     * The wallet has authorised. Create the order first — WooCommerce decides
     * the amount — then charge exactly that.
     */
    confirm: function (event) {
      var self = this;

      // Deferred-intent flow: Stripe requires elements.submit() before
      // confirmPayment, and it must run inside the confirm handler. Without it
      // every express payment fails at the last step.
      this.elements
        .submit()
        .then(function (result) {
          if (result && result.error) {
            showError(result.error.message);
            event.paymentFailed({ reason: 'fail' });
            return;
          }
          self.confirmAfterSubmit(event);
        })
        .catch(function () {
          event.paymentFailed({ reason: 'fail' });
        });
    },

    confirmAfterSubmit: function (event) {
      var self = this;
      var billing = (event.billingDetails || {});
      var shipping = (event.shippingAddress || {});
      var addr = billing.address || {};
      var shipAddr = shipping.address || {};
      var name = (shipping.name || billing.name || '').trim();
      var parts = name.split(' ');

      var payer = {
        email: billing.email || '',
        phone: billing.phone || '',
        first_name: parts.shift() || '',
        last_name: parts.join(' ') || '',
        address_1: shipAddr.line1 || addr.line1 || '',
        address_2: shipAddr.line2 || addr.line2 || '',
        city: shipAddr.city || addr.city || '',
        state: shipAddr.state || addr.state || '',
        postcode: shipAddr.postal_code || addr.postal_code || '',
        country: shipAddr.country || addr.country || '',
      };

      post('zionpe_express_create_order', {
        payer: JSON.stringify(payer),
        rate_id: self.chosenRate || '',
      })
        .done(function (res) {
          if (!res || !res.success || !res.data) {
            showError((res && res.data && res.data.message) || 'Could not create your order.');
            event.paymentFailed({ reason: 'fail' });
            return;
          }
          var order = res.data;

          $.ajax({
            url: P.api_base_url + '/wp/checkout/create-intent',
            method: 'POST',
            contentType: 'application/json',
            timeout: 30000,
            data: JSON.stringify({
              siteKey: P.site_key,
              amount: order.total,
              currency: order.currency,
              description: 'WooCommerce Order #' + order.orderId,
              siteUrl: window.location.origin,
              customerEmail: payer.email,
              customerName: (payer.first_name + ' ' + payer.last_name).trim(),
              orderId: order.orderId,
              orderKey: order.orderKey,
              // No explicit payment_method_types here ON PURPOSE. The Express
              // Element runs in automatic-payment-methods mode, and Stripe
              // refuses to confirm details collected that way against an
              // intent created with explicit types ("...cannot be confirmed
              // through the API configured with payment_method_types").
              // Omitting them makes the server create the intent with
              // automatic_payment_methods — the matching half.
              metadata: {
                customer_name: (payer.first_name + ' ' + payer.last_name).trim(),
                customer_phone: payer.phone,
                billing_city: payer.city,
                billing_postcode: payer.postcode,
                billing_country: payer.country,
                express_checkout: 'yes',
              },
            }),
          })
            .done(function (intent) {
              if (!intent || !intent.success || !intent.clientSecret) {
                showError((intent && intent.message) || 'Could not start the payment.');
                abandonOrder(order);
                event.paymentFailed({ reason: 'fail' });
                return;
              }

              self.stripe
                .confirmPayment({
                  elements: self.elements,
                  clientSecret: intent.clientSecret,
                  confirmParams: {
                    return_url: order.returnUrl,
                    payment_method_data: {
                      billing_details: {
                        name: (payer.first_name + ' ' + payer.last_name).trim(),
                        email: payer.email,
                        phone: payer.phone,
                        address: {
                          line1: payer.address_1,
                          line2: payer.address_2,
                          city: payer.city,
                          state: payer.state,
                          postal_code: payer.postcode,
                          country: payer.country,
                        },
                      },
                    },
                  },
                  redirect: 'if_required',
                })
                .then(function (result) {
                  if (result.error) {
                    showError(result.error.message);
                    abandonOrder(order);
                    event.paymentFailed({ reason: 'fail' });
                    return;
                  }

                  var intentId = result.paymentIntent.id;
                  var fallbackUrl =
                    order.returnUrl +
                    (order.returnUrl.indexOf('?') === -1 ? '?' : '&') +
                    'payment_intent=' +
                    encodeURIComponent(intentId) +
                    '&redirect_status=succeeded';

                  // Mark the order paid server-side FIRST. If the shopper closes
                  // the tab on the way to the thank-you page, the order is
                  // already complete rather than sitting pending against a real
                  // charge. The thank-you page verification stays as a fallback.
                  post('zionpe_express_complete', {
                    order_id: order.orderId,
                    order_key: order.orderKey,
                    payment_intent: intentId,
                  })
                    .done(function (res) {
                      window.location.href =
                        (res && res.success && res.data && res.data.redirect)
                          ? res.data.redirect
                          : fallbackUrl;
                    })
                    .fail(function () {
                      window.location.href = fallbackUrl;
                    });
                });
            })
            .fail(function () {
              showError('Could not reach ZionPe to start the payment.');
              abandonOrder(order);
              event.paymentFailed({ reason: 'fail' });
            });
        })
        .fail(function () {
          showError('Could not create your order.');
          event.paymentFailed({ reason: 'fail' });
        });
    },
  };

  $(function () {
    Express.start();
  });
})(jQuery);
