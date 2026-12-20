/**
 * ZionPe WooCommerce Checkout Handler
 *
 * Handles Stripe Elements integration for WooCommerce checkout
 * Compatible with WooCommerce 3.0+ and WordPress 5.0+
 * Handles conflicts with WooPayments and other Stripe plugins
 * Supports Pay By Bank and other redirect-based payment methods
 *
 * @package ZionPe_Payments
 * @since 1.8.0
 */

(function ($) {
  'use strict';

  if (window.ZionpeWCCheckoutLoaded) {
    return;
  }
  window.ZionpeWCCheckoutLoaded = true;

  var ZionpeWCCheckout = {
    stripe: null,
    elements: null,
    paymentElement: null,
    clientSecret: null,
    publishableKey: null,
    connectedAccountId: null,
    paymentIntentId: null,
    
    isSettingUp: false,
    isReady: false,
    isSubmitting: false,
    paymentConfirmed: false,
    isProcessingRedirectReturn: false,
    
    setupTimeout: null,
    currentAmount: 0,
    selectedPaymentMethodType: null,

    // Which ZionPe gateway the shopper has selected. Each method the merchant
    // splits out (Klarna, Pay by Bank, …) is its own WooCommerce gateway with
    // its own radio row, its own container and its own PaymentIntent — so the
    // element must be built for whichever one is active, not for a single
    // hardcoded 'zionpe'.
    activeGateway: 'zionpe',

    MAX_RETRIES: 3,
    RETRY_BASE_DELAY: 2000,

    REDIRECT_PAYMENT_TYPES: ['pay_by_bank', 'bacs_debit', 'us_bank_account', 'ideal', 'bancontact', 'sofort', 'eps', 'giropay', 'p24', 'acss_debit'],

    /** Every ZionPe gateway on this checkout: { id: { types, order, wallets } } */
    gateways: function() {
      var map = (typeof zionpe_wc_params !== 'undefined' && zionpe_wc_params.gateways) || null;
      if (map && typeof map === 'object' && Object.keys(map).length) { return map; }
      // Older markup / single-gateway install.
      return {
        zionpe: {
          types: zionpe_wc_params.enabled_payment_method_types || ['card'],
          order: zionpe_wc_params.payment_method_order || [],
          wallets: zionpe_wc_params.wallets || {}
        }
      };
    },

    isZionpeGateway: function(id) {
      return !!this.gateways()[id];
    },

    gatewayConfig: function() {
      var cfg = this.gateways()[this.activeGateway];
      return cfg || { types: ['card'], order: [], wallets: {} };
    },

    /**
     * The hidden PaymentIntent input belonging to the ACTIVE gateway. Every
     * ZionPe row keeps its own field — a shared name would let another row's
     * empty input win the POST and the order would arrive with no payment.
     */
    $intentInput: function() {
      var field = (this.gatewayConfig() || {}).intentField;
      if (field) {
        var $el = $('#' + field);
        if ($el.length) { return $el; }
      }
      return $('#zionpe_payment_intent_id');
    },

    /** The container belonging to the ACTIVE gateway. */
    $container: function() {
      var $el = $('#zionpe-card-element-' + this.activeGateway);
      if ($el.length) { return $el; }
      return $('#zionpe-card-element');
    },

    init: function () {
      var self = this;

      if (typeof zionpe_wc_params === 'undefined') {
        console.error('[ZionPe] Missing checkout params');
        return;
      }

      console.log('[ZionPe] Initializing checkout handler v1.13.0');
      
      if (this.handleRedirectToBankPage()) {
        return;
      }

      if (this.checkForRedirectReturn()) {
        return;
      }

      $(document.body).off('.zionpe').on('updated_checkout.zionpe', function() {
        self.handleCheckoutUpdate();
      });

      $(document).off('.zionpe').on('change.zionpe', 'input[name="payment_method"]', function() {
        var id = $(this).val();
        if (!self.isZionpeGateway(id)) { return; }
        if (id !== self.activeGateway) {
          // Switching between ZionPe methods needs a fresh PaymentIntent —
          // a Klarna intent cannot be confirmed as a card and vice versa.
          self.activeGateway = id;
          self.resetState();
          self.delayedSetup(150);
          return;
        }
        self.handlePaymentMethodSelected();
      });

      var $form = $('form.checkout').off('.zionpe');
      Object.keys(this.gateways()).forEach(function(id) {
        $form.on('checkout_place_order_' + id + '.zionpe', function(e) {
          self.activeGateway = id;
          return self.handleSubmit(e);
        });
      });

      var $checked = $('input[name="payment_method"]:checked');
      if ($checked.length && this.isZionpeGateway($checked.val())) {
        this.activeGateway = $checked.val();
        this.delayedSetup(300);
      }

      console.log('[ZionPe] Checkout handler initialized');
    },

    handleCheckoutUpdate: function() {
      var $checked = $('input[name="payment_method"]:checked');
      if (!$checked.length || !this.isZionpeGateway($checked.val())) {
        return;
      }
      this.activeGateway = $checked.val();

      var $container = this.$container();
      if ($container.length === 0) {
        return;
      }

      if (this.isReady && this.paymentElement) {
        var hasChildren = $container.find('iframe').length > 0;
        if (hasChildren) {
          console.log('[ZionPe] Payment form still mounted, skipping setup');
          return;
        }
      }

      this.resetState();
      this.delayedSetup(200);
    },

    handlePaymentMethodSelected: function() {
      if (this.isReady) {
        console.log('[ZionPe] Already ready');
        return;
      }
      this.delayedSetup(100);
    },

    delayedSetup: function(delay) {
      var self = this;
      
      if (this.setupTimeout) {
        clearTimeout(this.setupTimeout);
      }

      this.setupTimeout = setTimeout(function() {
        self.setupPaymentForm();
      }, delay);
    },

    resetState: function() {
      console.log('[ZionPe] Resetting state (preserving PaymentIntent)');
      this.isReady = false;
      this.isSettingUp = false;
      this.paymentElement = null;
      this.elements = null;
      this.stripe = null;
    },
    
    cacheKey: function() {
      // The method set is part of the identity of a PaymentIntent: an intent
      // created for ['card'] can never offer Pay by Bank. Without this, a
      // shopper who loaded checkout before the merchant switched a method on
      // kept being served the old intent — the toggle looked broken.
      var types = (this.gatewayConfig().types || []).slice().sort().join('-');
      return 'zionpe_payment_intent_' + this.activeGateway + '_' + types;
    },

    getCachedPaymentIntent: function(amount) {
      try {
        var cached = sessionStorage.getItem(this.cacheKey());
        if (!cached) return null;
        
        var data = JSON.parse(cached);
        if (Math.abs(data.amount - amount) <= 1) {
          console.log('[ZionPe] Using cached PaymentIntent, amount:', data.amount);
          return data;
        }
        console.log('[ZionPe] Amount changed from', data.amount, 'to', amount, '- creating new PaymentIntent');
        sessionStorage.removeItem(this.cacheKey());
        return null;
      } catch (e) {
        return null;
      }
    },
    
    cachePaymentIntent: function(data) {
      try {
        sessionStorage.setItem(this.cacheKey(), JSON.stringify(data));
      } catch (e) {
        console.warn('[ZionPe] Could not cache PaymentIntent');
      }
    },
    
    clearCachedPaymentIntent: function() {
      try {
        sessionStorage.removeItem(this.cacheKey());
      } catch (e) {}
    },

    setupPaymentForm: function () {
      var self = this;

      if (this.isReady) {
        console.log('[ZionPe] Already ready, skipping setup');
        return;
      }

      if (this.isSettingUp) {
        console.log('[ZionPe] Setup in progress, skipping');
        return;
      }

      var $container = this.$container();
      if ($container.length === 0) {
        console.log('[ZionPe] Container not found');
        return;
      }

      if (typeof Stripe === 'undefined') {
        console.log('[ZionPe] Waiting for Stripe.js...');
        this.waitForStripe(function() {
          self.setupPaymentForm();
        });
        return;
      }

      var cartTotal = this.getCartTotal();
      if (cartTotal <= 0) {
        console.log('[ZionPe] Cart total is 0, waiting...');
        return;
      }

      var cached = this.getCachedPaymentIntent(cartTotal);
      if (cached && cached.clientSecret) {
        console.log('[ZionPe] Reusing cached PaymentIntent');
        this.isSettingUp = true;
        this.clientSecret = cached.clientSecret;
        this.publishableKey = cached.publishableKey;
        this.connectedAccountId = cached.connectedAccountId;
        this.currentAmount = cartTotal;
        this.initializeStripeElements($container);
        return;
      }

      if (this.clientSecret && this.publishableKey && Math.abs(this.currentAmount - cartTotal) <= 1) {
        console.log('[ZionPe] Reusing existing PaymentIntent from memory');
        this.isSettingUp = true;
        this.initializeStripeElements($container);
        return;
      }

      this.isSettingUp = true;
      console.log('[ZionPe] Setting up payment form, amount:', cartTotal);
      
      $container.html('<p style="color: #666; margin: 0; font-size: 14px; padding: 10px 0;">Loading secure payment form...</p>');

      this.createPaymentIntentWithRetry(cartTotal, 0);
    },

    /**
     * Create payment intent with automatic retry on failure
     */
    createPaymentIntentWithRetry: function(cartTotal, attempt) {
      var self = this;
      var $container = this.$container();

      if (attempt > 0) {
        console.log('[ZionPe] Retry attempt', attempt, 'of', this.MAX_RETRIES);
        $container.html(
          '<p style="color: #666; margin: 0; font-size: 14px; padding: 10px 0;">' +
          'Loading secure payment form... (retry ' + attempt + '/' + this.MAX_RETRIES + ')' +
          '</p>'
        );
      }

      this.createPaymentIntent(cartTotal)
        .done(function(response) {
          if (!response || !response.success) {
            var msg = response ? response.message : 'Failed to create payment intent';
            if (attempt < self.MAX_RETRIES && self.isRetryableError(null, msg)) {
              var delay = self.RETRY_BASE_DELAY * Math.pow(2, attempt);
              console.log('[ZionPe] Server error, retrying in', delay, 'ms:', msg);
              setTimeout(function() {
                self.createPaymentIntentWithRetry(cartTotal, attempt + 1);
              }, delay);
              return;
            }
            self.handleSetupError(msg);
            return;
          }

          self.clientSecret = response.clientSecret;
          self.publishableKey = response.publishableKey;
          self.connectedAccountId = response.connectedAccountId;
          self.currentAmount = cartTotal;
          
          self.cachePaymentIntent({
            clientSecret: response.clientSecret,
            publishableKey: response.publishableKey,
            connectedAccountId: response.connectedAccountId,
            amount: cartTotal
          });

          self.initializeStripeElements($container);
        })
        .fail(function(xhr, status, error) {
          if (attempt < self.MAX_RETRIES) {
            var delay = self.RETRY_BASE_DELAY * Math.pow(2, attempt);
            console.log('[ZionPe] Request failed (attempt', attempt + 1, '), retrying in', delay, 'ms. Status:', status, 'Error:', error);
            setTimeout(function() {
              self.createPaymentIntentWithRetry(cartTotal, attempt + 1);
            }, delay);
            return;
          }

          var errorMessage = self.getDetailedErrorMessage(xhr, status, error);
          self.handleSetupError(errorMessage);
        });
    },

    /**
     * Determine if an error is worth retrying
     */
    isRetryableError: function(xhr, message) {
      if (message && /configuration|site key|not enabled|not found/i.test(message)) {
        return false;
      }
      return true;
    },

    /**
     * Get a user-friendly error message from the AJAX failure details
     */
    getDetailedErrorMessage: function(xhr, status, error) {
      if (status === 'timeout') {
        return 'Connection timed out. Please check your internet connection and try again.';
      }

      if (status === 'abort') {
        return 'Request was cancelled. Please try again.';
      }

      if (xhr && xhr.status === 0) {
        return 'Unable to connect to the payment server. Please check your internet connection and try again.';
      }

      if (xhr && xhr.status >= 500) {
        var serverMsg = '';
        try {
          var resp = JSON.parse(xhr.responseText);
          serverMsg = resp.message || '';
        } catch (e) {}
        return serverMsg || 'Payment server is temporarily unavailable. Please try again in a moment.';
      }

      if (xhr && xhr.status >= 400 && xhr.status < 500) {
        var clientMsg = '';
        try {
          var resp2 = JSON.parse(xhr.responseText);
          clientMsg = resp2.message || '';
        } catch (e) {}
        return clientMsg || 'Payment configuration error. Please contact the store owner.';
      }

      if (!error || error === '') {
        return 'Unable to connect to the payment server. Please check your internet connection and try again.';
      }

      return 'Connection error: ' + error;
    },

    initializeStripeElements: function($container) {
      var self = this;

      try {
        console.log('[ZionPe] Initializing Stripe Elements');

        var stripeOptions = {};
        if (this.connectedAccountId) {
          stripeOptions.stripeAccount = this.connectedAccountId;
        }

        this.stripe = Stripe(this.publishableKey, stripeOptions);
        
        this.elements = this.stripe.elements({
          clientSecret: this.clientSecret,
          appearance: {
            theme: 'stripe',
            variables: {
              colorPrimary: '#0570de',
              colorBackground: '#ffffff',
              colorText: '#30313d',
              colorDanger: '#df1b41',
              fontFamily: 'system-ui, -apple-system, sans-serif',
              fontSizeBase: '14px',
              borderRadius: '4px',
            },
          },
        });

        // Render exactly what the merchant switched on, in the order they
        // dragged the methods into (ZionPe → Payment methods). A wallet set to
        // 'never' is not offered at all — previously Apple Pay / Google Pay
        // appeared or vanished purely on device support, with the merchant's
        // setting having no say.
        var gwCfg = this.gatewayConfig();
        var walletCfg = gwCfg.wallets || {};
        var order = Array.isArray(gwCfg.order) && gwCfg.order.length
          ? gwCfg.order
          : ['card', 'google_pay', 'apple_pay', 'link'];

        this.paymentElement = this.elements.create('payment', {
          layout: {
            // Radios, not tabs: one row per method, and only the selected
            // row opens its form. With tabs it was never obvious which
            // method was actually going to be charged.
            type: 'accordion',
            defaultCollapsed: false,
            radios: true,
            spacedAccordionItems: true,
          },
          wallets: {
            applePay: walletCfg.applePay === 'never' ? 'never' : 'auto',
            googlePay: walletCfg.googlePay === 'never' ? 'never' : 'auto',
          },
          paymentMethodOrder: order,
        });

        $container.empty();
        
        try {
          this.paymentElement.mount($container[0]);
        } catch (mountError) {
          console.error('[ZionPe] Mount error:', mountError);
          this.handleSetupError('Failed to mount payment form');
          return;
        }

        this.paymentElement.on('ready', function() {
          self.isSettingUp = false;
          self.isReady = true;
          console.log('[ZionPe] Payment form ready!');
        });

        this.paymentElement.on('loaderror', function(event) {
          console.error('[ZionPe] Load error:', event.error);
          self.handleSetupError(event.error ? event.error.message : 'Failed to load');
        });

        this.paymentElement.on('change', function(event) {
          var $errors = $('#zionpe-card-errors');
          if (event.error) {
            $errors.html('<span style="color: #dc3545;">' + event.error.message + '</span>');
          } else {
            $errors.empty();
          }
          if (event.value && event.value.type) {
            self.selectedPaymentMethodType = event.value.type;
            console.log('[ZionPe] Selected payment method type:', self.selectedPaymentMethodType);
          }
        });

      } catch (error) {
        console.error('[ZionPe] Stripe init error:', error);
        this.handleSetupError('Failed to initialize: ' + error.message);
      }
    },

    handleSetupError: function(message) {
      console.error('[ZionPe] Setup error:', message);
      this.isSettingUp = false;
      this.isReady = false;
      
      var self = this;
      var $container = this.$container();
      $container.html(
        '<div style="padding: 15px; background: #fee; border: 1px solid #fcc; border-radius: 4px; color: #c00;">' +
        '<strong>Payment form error:</strong><br>' + message +
        '<br><br><a href="#" id="zionpe-retry-btn" style="color: #0066cc; cursor: pointer;">Click here to retry</a>' +
        ' &nbsp;|&nbsp; <a href="javascript:location.reload()" style="color: #0066cc;">Refresh page</a>' +
        '</div>'
      );
      
      $container.find('#zionpe-retry-btn').on('click', function(e) {
        e.preventDefault();
        self.clientSecret = null;
        self.publishableKey = null;
        self.connectedAccountId = null;
        self.currentAmount = 0;
        self.clearCachedPaymentIntent();
        self.resetState();
        self.setupPaymentForm();
      });
    },

    waitForStripe: function(callback) {
      var attempts = 0;
      var maxAttempts = 50;
      
      var check = setInterval(function() {
        attempts++;
        if (typeof Stripe !== 'undefined') {
          clearInterval(check);
          console.log('[ZionPe] Stripe.js loaded');
          callback();
        } else if (attempts >= maxAttempts) {
          clearInterval(check);
          console.error('[ZionPe] Stripe.js failed to load');
        }
      }, 200);
    },

    getCartTotal: function() {
      var $total = $('.order-total .woocommerce-Price-amount bdi').first();
      if ($total.length === 0) {
        $total = $('.order-total .woocommerce-Price-amount').first();
      }
      
      if ($total.length > 0) {
        var text = $total.text().replace(/[^0-9.,]/g, '').replace(',', '');
        return parseFloat(text) || 0;
      }
      return 0;
    },

    /**
     * Read the shopper off the classic checkout form.
     *
     * Without this the PaymentIntent was created with nothing but an amount and
     * the charge was confirmed with no billing_details at all, so the merchant's
     * ZionPe dashboard showed "No billing details were captured for this
     * payment" on every classic-checkout order — and AVS had nothing to match
     * against. The Blocks checkout has always sent these; classic never did.
     */
    collectBillingDetails: function() {
      var val = function(id) {
        var $el = $('#' + id);
        return $el.length ? $.trim($el.val() || '') : '';
      };
      var name = $.trim(val('billing_first_name') + ' ' + val('billing_last_name'));
      return {
        name: name,
        email: val('billing_email'),
        phone: val('billing_phone'),
        address: {
          line1: val('billing_address_1'),
          line2: val('billing_address_2'),
          city: val('billing_city'),
          state: val('billing_state'),
          postal_code: val('billing_postcode'),
          country: val('billing_country'),
        },
      };
    },

    createPaymentIntent: function(amount) {
      var apiUrl = (zionpe_wc_params.api_base_url || 'https://zionpe.com/api').replace(/\/+$/, '');
      var billing = this.collectBillingDetails();
      var payload = {
        siteKey: zionpe_wc_params.site_key,
        amount: amount,
        currency: zionpe_wc_params.currency || 'GBP',
        description: 'WooCommerce Order',
        source: 'woocommerce',
        // Identify the shopper and the store on the intent itself, so the
        // payment is attributable even if the browser never reaches confirm.
        siteUrl: window.location.origin,
        customerEmail: billing.email,
        customerName: billing.name,
        metadata: {
          customer_name: billing.name,
          customer_phone: billing.phone,
          billing_city: billing.address.city,
          billing_postcode: billing.address.postal_code,
          billing_country: billing.address.country,
        },
      };
      var gwTypes = this.gatewayConfig().types;
      if (Array.isArray(gwTypes) && gwTypes.length > 0) {
        payload.paymentMethodTypes = gwTypes;
      }
      // 1.27.0: this version can finish a held new card (ZionPe's card check code).
      payload.cardVerify = true;
      return $.ajax({
        url: apiUrl + '/wp/checkout/create-intent',
        method: 'POST',
        contentType: 'application/json',
        timeout: 30000,
        data: JSON.stringify(payload),
      });
    },

    /**
     * Ask the shopper whether they actually made the transfer.
     *
     * "Yes" submits and the order is created On hold, waiting for the money.
     * "Choose another method" creates no order at all — they are still on
     * checkout and can pick another way to pay.
     */
    askToConfirmBankTransfer: function(paymentIntent, $form) {
      var self = this;
      var ask = (window.ZionpeUI && window.ZionpeUI.confirmBankTransfer)
        ? window.ZionpeUI.confirmBankTransfer()
        : Promise.resolve(window.confirm('Have you made the bank transfer? Your order is placed only if you confirm.'));

      ask.then(function(confirmed) {
        if (confirmed) {
          self.paymentConfirmed = true;
          self.paymentIntentId = paymentIntent.id;
          self.$intentInput().val(paymentIntent.id);
          self.clearCachedPaymentIntent();
          $form.submit();
          return;
        }

        // No order, no charge. Cancel the intent so Stripe stops waiting for
        // money against it, then start a fresh one for whatever they pick next.
        self.abandonIntent(paymentIntent.id);
        self.clearCachedPaymentIntent();
        self.$intentInput().val('');
        self.paymentConfirmed = false;
        self.paymentIntentId = null;
        self.resetState();
        self.delayedSetup(150);
        self.showError(self.cancelMessage());
      });
    },

    /**
     * Kill an intent the shopper walked away from.
     *
     * Bank transfer forces this: Stripe emails the funding instructions the
     * moment the intent is confirmed, so a shopper who then picks another
     * method has been told to send money for an order that will never exist.
     * Cancelling makes sure nothing can be collected against it.
     */
    abandonIntent: function(paymentIntentId) {
      if (!paymentIntentId || typeof zionpe_wc_params === 'undefined') { return; }
      var apiUrl = (zionpe_wc_params.api_base_url || '').replace(/\/+$/, '');
      if (!apiUrl) { return; }
      $.ajax({
        url: apiUrl + '/wp/checkout/cancel-intent',
        method: 'POST',
        contentType: 'application/json',
        timeout: 15000,
        data: JSON.stringify({
          siteKey: zionpe_wc_params.site_key,
          paymentIntentId: paymentIntentId
        })
      });
    },

    /** One sentence for a cancelled payment, whatever the rail. */
    cancelMessage: function() {
      return (window.ZionpeUI && window.ZionpeUI.CANCEL_MESSAGE) ||
        'No problem. Your order has not been placed, so you can choose another payment method.';
    },

    handleSubmit: function(e) {
      var self = this;

      // Pay with ZionPe: WooCommerce creates the order and the gateway sends
      // the shopper to ZionPe's sheet. The card form is not used.
      if (this.activeGateway === 'zionpe' && $('#zionpe_pwz_flow').val() === '1') {
        return true;
      }

      if (this.paymentConfirmed && this.paymentIntentId) {
        console.log('[ZionPe] Payment confirmed, submitting form');
        return true;
      }

      var isRedirectType = this.selectedPaymentMethodType && this.REDIRECT_PAYMENT_TYPES.indexOf(this.selectedPaymentMethodType) !== -1;
      if (isRedirectType) {
        console.log('[ZionPe] Redirect payment method selected, submitting form to create order first');
        $('#zionpe_redirect_flow').val('1');
        return true;
      }

      if (this.isSubmitting) {
        return false;
      }

      if (!this.stripe || !this.elements || !this.isReady) {
        alert('Payment form is not ready. Please wait a moment and try again.');
        return false;
      }

      this.isSubmitting = true;
      console.log('[ZionPe] Processing payment...');

      var $form = $('form.checkout');
      if (typeof $form.block === 'function') {
        $form.block({
          message: null,
          overlayCSS: { background: '#fff', opacity: 0.6 }
        });
      }

      this.stripe.confirmPayment({
        elements: this.elements,
        confirmParams: {
          return_url: window.location.href,
          // The shopper as WooCommerce knows them — this is what lands on
          // charge.billing_details, feeds AVS/postal checks, and fills the
          // Billing details panel in the merchant's ZionPe dashboard.
          payment_method_data: {
            billing_details: self.collectBillingDetails(),
          },
        },
        redirect: 'if_required',
      }).then(function(result) {
        if (result.error) {
          self.isSubmitting = false;
          if (typeof $form.unblock === 'function') {
            $form.unblock();
          }
          var cancelled = window.ZionpeUI && window.ZionpeUI.isCancellation(result.error);
          self.showError(cancelled ? self.cancelMessage() : result.error.message);
          return;
        }

        // Bank transfer is "pay later": Stripe shows the account details and the
        // intent sits in requires_action until the shopper actually sends the
        // money. Closing that dialog is NOT a commitment — placing the order
        // there and then produced an "Order received" page for someone who had
        // just cancelled. Ask them plainly instead.
        // Only a BANK TRANSFER asks this question. Pay by Bank and 3-D Secure
        // also sit in requires_action, and asking them "have you made the bank
        // transfer?" is nonsense — gate on the next_action only a bank transfer
        // produces.
        var isBankTransfer =
          result.paymentIntent &&
          result.paymentIntent.next_action &&
          result.paymentIntent.next_action.type === 'display_bank_transfer_instructions';

        if (isBankTransfer) {
          self.isSubmitting = false;
          if (typeof $form.unblock === 'function') {
            $form.unblock();
          }
          self.askToConfirmBankTransfer(result.paymentIntent, $form);
          return;
        }

        // ONLY these two states mean the shopper actually went through with it.
        // Stripe resolves confirmPayment with NO error and the intent still in
        // requires_action / requires_payment_method when someone closes the Pay
        // by Bank window or backs out of 3-D Secure. Treating "there is an
        // intent" as success is what placed an order for a Pay by Bank payment
        // the shopper had just cancelled.
        var paidStatus = result.paymentIntent && result.paymentIntent.status;
        // requires_capture (1.27.0): a new card held for ZionPe's card check; the store's server
        // asks ZionPe, which takes it, releases it or sends the shopper to the code page.
        var wentThrough = paidStatus === 'succeeded' || paidStatus === 'processing' || paidStatus === 'requires_capture';

        if (result.paymentIntent && !wentThrough) {
          self.isSubmitting = false;
          if (typeof $form.unblock === 'function') {
            $form.unblock();
          }
          console.log('[ZionPe] Payment not completed, status:', paidStatus);
          self.abandonIntent(result.paymentIntent.id);
          self.clearCachedPaymentIntent();
          self.$intentInput().val('');
          self.paymentConfirmed = false;
          self.paymentIntentId = null;
          self.resetState();
          self.delayedSetup(150);
          self.showError(self.cancelMessage());
          return;
        }

        if (result.paymentIntent) {
          console.log('[ZionPe] Payment successful:', result.paymentIntent.id);
          
          self.paymentConfirmed = true;
          self.paymentIntentId = result.paymentIntent.id;
          self.$intentInput().val(result.paymentIntent.id);
          
          self.clearCachedPaymentIntent();

          self.isSubmitting = false;
          if (typeof $form.unblock === 'function') {
            $form.unblock();
          }
          $form.submit();
        }
      }).catch(function(error) {
        self.isSubmitting = false;
        if (typeof $form.unblock === 'function') {
          $form.unblock();
        }
        console.error('[ZionPe] Payment error:', error);
        self.showError(error.message || 'Payment failed');
      });

      return false;
    },

    showError: function(message) {
      var $errors = $('#zionpe-card-errors');
      $errors.html('<span style="color: #dc3545; display: block; padding: 10px 0;">' + message + '</span>');
      
      if ($errors.length && $errors.offset()) {
        $('html, body').animate({
          scrollTop: $errors.offset().top - 100
        }, 300);
      }
    },

    handleRedirectToBankPage: function() {
      var self = this;
      var urlParams = new URLSearchParams(window.location.search);
      var orderId = urlParams.get('order_id');
      var orderKey = urlParams.get('order_key');
      if (urlParams.get('zionpe_redirect') !== '1' || !orderId || !orderKey) {
        return false;
      }
      console.log('[ZionPe] Redirect to bank step: order_id=', orderId);
      var $wrap = $('#zionpe-card-element').closest('.payment_method_zionpe');
      if (!$wrap.length) $wrap = $('.woocommerce-order-pay, form.checkout').first();
      if (!$wrap.length) $wrap = $('body');
      var $box = $wrap.find('.payment_box').length ? $wrap.find('.payment_box') : $wrap;
      $box.prepend(
        '<div id="zionpe-redirect-to-bank" style="background: #e8f5e9; border: 1px solid #4caf50; border-radius: 8px; padding: 20px; margin-bottom: 20px; text-align: center;">' +
        '<p style="margin: 0; font-size: 16px; color: #2e7d32;"><strong>Redirecting you to your bank...</strong></p>' +
        '<p style="margin: 8px 0 0 0; color: #666;">Please wait.</p>' +
        '</div>'
      );
      $.ajax({
        url: zionpe_wc_params.ajax_url,
        type: 'GET',
        data: { action: 'zionpe_get_redirect_data', order_id: orderId, order_key: orderKey },
        dataType: 'json',
        success: function(res) {
          if (!res.success || !res.data || !res.data.clientSecret || !res.data.returnUrl) {
            if ($('#zionpe-redirect-to-bank').length) {
              $('#zionpe-redirect-to-bank').html(
                '<p style="margin: 0; color: #c62828;"><strong>Session expired.</strong> Please place your order again.</p>' +
                '<p style="margin: 8px 0 0 0;"><a href="' + window.location.pathname + '" class="button">Return to checkout</a></p>'
              );
            }
            return;
          }
          var data = res.data;
          if (typeof Stripe === 'undefined') {
            if ($('#zionpe-redirect-to-bank').length) {
              $('#zionpe-redirect-to-bank').html('<p style="color: #c62828;">Stripe failed to load. Please refresh the page.</p>');
            }
            return;
          }
          var opts = {};
          if (data.connectedAccountId) opts.stripeAccount = data.connectedAccountId;
          var stripe = Stripe(data.publishableKey || '', opts);
          var elements = stripe.elements({ clientSecret: data.clientSecret });
          var redirectWallets = zionpe_wc_params.wallets || {};
          var paymentElement = elements.create('payment', {
            layout: {
              type: 'accordion',
              defaultCollapsed: false,
              radios: true,
              spacedAccordionItems: true,
            },
            wallets: {
              applePay: redirectWallets.applePay === 'never' ? 'never' : 'auto',
              googlePay: redirectWallets.googlePay === 'never' ? 'never' : 'auto',
            },
            paymentMethodOrder: (zionpe_wc_params.payment_method_order && zionpe_wc_params.payment_method_order.length)
              ? zionpe_wc_params.payment_method_order
              : ['card', 'google_pay', 'apple_pay', 'link'],
          });
          var container = document.getElementById('zionpe-card-element');
          if (!container) {
            container = document.createElement('div');
            container.id = 'zionpe-card-element';
            container.style.cssText = 'min-height: 40px;';
            var insert = document.getElementById('zionpe-redirect-to-bank');
            if (insert && insert.parentNode) insert.parentNode.insertBefore(container, insert.nextSibling);
          }
          container.innerHTML = '';
          paymentElement.mount(container);
          paymentElement.on('ready', function() {
            stripe.confirmPayment({
              elements: elements,
              confirmParams: { return_url: data.returnUrl },
              redirect: 'always',
            }).then(function(result) {
              if (result.error && $('#zionpe-redirect-to-bank').length) {
                $('#zionpe-redirect-to-bank').html(
                  '<p style="margin: 0; color: #c62828;"><strong>Error:</strong> ' + (result.error.message || 'Payment could not be started.') + '</p>' +
                  '<p style="margin: 8px 0 0 0;"><a href="' + window.location.pathname + '" class="button">Return to checkout</a></p>'
                );
              }
            });
          });
        },
        error: function() {
          if ($('#zionpe-redirect-to-bank').length) {
            $('#zionpe-redirect-to-bank').html(
              '<p style="margin: 0; color: #c62828;"><strong>Could not load payment session.</strong> Please place your order again.</p>' +
              '<p style="margin: 8px 0 0 0;"><a href="' + window.location.pathname + '" class="button">Return to checkout</a></p>'
            );
          }
        },
      });
      return true;
    },

    checkForRedirectReturn: function() {
      var self = this;
      var urlParams = new URLSearchParams(window.location.search);
      var paymentIntentParam = urlParams.get('payment_intent');
      var paymentIntentClientSecret = urlParams.get('payment_intent_client_secret');
      var redirectStatus = urlParams.get('redirect_status');
      
      if (!paymentIntentParam) {
        return false;
      }
      
      console.log('[ZionPe] Detected redirect return, payment_intent:', paymentIntentParam, 'status:', redirectStatus);
      
      if (this.isProcessingRedirectReturn) {
        return true;
      }
      this.isProcessingRedirectReturn = true;
      
      var $form = $('form.checkout');
      if ($form.length) {
        $form.prepend(
          '<div id="zionpe-redirect-processing" style="background: #e8f5e9; border: 1px solid #4caf50; border-radius: 8px; padding: 20px; margin-bottom: 20px; text-align: center;">' +
          '<p style="margin: 0; font-size: 16px; color: #2e7d32;"><strong>Processing your payment...</strong></p>' +
          '<p style="margin: 8px 0 0 0; color: #666;">Please wait while we confirm your bank payment.</p>' +
          '</div>'
        );
      }
      
      this.handleRedirectReturn(paymentIntentParam, paymentIntentClientSecret, redirectStatus);
      
      return true;
    },

    handleRedirectReturn: function(paymentIntentId, clientSecret, status) {
      var self = this;
      
      console.log('[ZionPe] Processing redirect return for payment:', paymentIntentId);
      
      if (status === 'failed') {
        this.showRedirectError('Your bank payment was declined. Please try again with a different payment method.');
        return;
      }
      
      this.waitForStripe(function() {
        self.verifyRedirectPayment(paymentIntentId, clientSecret);
      });
    },

    verifyRedirectPayment: function(paymentIntentId, clientSecret) {
      var self = this;
      var apiUrl = (zionpe_wc_params.api_base_url || 'https://zionpe.com/api').replace(/\/+$/, '');
      
      $.ajax({
        url: apiUrl + '/wp/checkout/get-config',
        method: 'POST',
        contentType: 'application/json',
        timeout: 30000,
        data: JSON.stringify({
          siteKey: zionpe_wc_params.site_key,
        }),
        success: function(configResponse) {
          if (!configResponse || !configResponse.success) {
            self.showRedirectError('Unable to verify payment configuration. Please contact support.');
            return;
          }
          
          var stripeOptions = {};
          if (configResponse.connectedAccountId) {
            stripeOptions.stripeAccount = configResponse.connectedAccountId;
          }
          
          var stripeInstance = Stripe(configResponse.publishableKey, stripeOptions);
          
          stripeInstance.retrievePaymentIntent(clientSecret).then(function(result) {
            if (result.error) {
              console.error('[ZionPe] Error retrieving payment intent:', result.error);
              self.showRedirectError(result.error.message || 'Unable to verify payment status.');
              return;
            }
            
            var paymentIntent = result.paymentIntent;
            console.log('[ZionPe] Payment intent status:', paymentIntent.status);
            
            if (paymentIntent.status === 'succeeded' || paymentIntent.status === 'requires_capture') {
              self.completeOrderAfterRedirect(paymentIntentId);
            } else if (paymentIntent.status === 'processing') {
              self.showRedirectProcessing(paymentIntentId);
            } else if (paymentIntent.status === 'requires_payment_method') {
              self.showRedirectError(self.cancelMessage());
            } else if (paymentIntent.status === 'canceled') {
              self.showRedirectError(self.cancelMessage());
            } else if (paymentIntent.status === 'requires_action') {
              self.showRedirectError('Additional authentication required. Please try again.');
            } else {
              self.showRedirectError('Payment was not completed. Please try again or use a different payment method.');
            }
          });
        },
        error: function(xhr, status, error) {
          console.error('[ZionPe] Failed to get config:', error);
          self.showRedirectError('Unable to verify payment. Please contact support.');
        }
      });
    },

    completeOrderAfterRedirect: function(paymentIntentId) {
      var self = this;
      
      console.log('[ZionPe] Completing order with payment intent:', paymentIntentId);
      
      $('#zionpe-redirect-processing').html(
        '<p style="margin: 0; font-size: 16px; color: #2e7d32;"><strong>Payment confirmed!</strong></p>' +
        '<p style="margin: 8px 0 0 0; color: #666;">Creating your order...</p>'
      );
      
      this.$intentInput().val(paymentIntentId);
      
      this.paymentConfirmed = true;
      this.paymentIntentId = paymentIntentId;
      
      this.clearCachedPaymentIntent();
      
      var $zionpeRadio = $('#payment_method_zionpe');
      if ($zionpeRadio.length && !$zionpeRadio.is(':checked')) {
        $zionpeRadio.prop('checked', true).trigger('change');
      }
      
      var cleanUrl = window.location.href.split('?')[0];
      if (window.history && window.history.replaceState) {
        window.history.replaceState({}, document.title, cleanUrl);
      }
      
      var $form = $('form.checkout');
      if ($form.length) {
        $form.submit();
      } else {
        self.showRedirectError('Unable to complete order. Please contact support.');
      }
    },

    showRedirectProcessing: function(paymentIntentId) {
      $('#zionpe-redirect-processing').html(
        '<p style="margin: 0; font-size: 16px; color: #ff9800;"><strong>Payment is being processed by your bank</strong></p>' +
        '<p style="margin: 8px 0 0 0; color: #666;">Bank transfers can take a few moments to complete. ' +
        'Your order will be created once the payment is confirmed.</p>' +
        '<p style="margin: 8px 0 0 0; color: #666;"><small>Payment Reference: ' + paymentIntentId + '</small></p>' +
        '<p style="margin: 12px 0 0 0;"><a href="' + window.location.pathname + '" class="button">Refresh Page</a></p>'
      );
    },

    showRedirectError: function(message) {
      var $processing = $('#zionpe-redirect-processing');
      if ($processing.length) {
        $processing.removeClass().css({
          'background': '#ffebee',
          'border': '1px solid #f44336',
          'border-radius': '8px',
          'padding': '20px',
          'margin-bottom': '20px',
          'text-align': 'center'
        }).html(
          '<p style="margin: 0; font-size: 16px; color: #c62828;"><strong>Payment Error</strong></p>' +
          '<p style="margin: 8px 0 0 0; color: #666;">' + message + '</p>' +
          '<p style="margin: 12px 0 0 0;"><a href="' + window.location.pathname + '" class="button">Try Again</a></p>'
        );
      }
      
      var cleanUrl = window.location.href.split('?')[0];
      if (window.history && window.history.replaceState) {
        window.history.replaceState({}, document.title, cleanUrl);
      }
    }
  };

  $(function() {
    ZionpeWCCheckout.init();
  });

})(jQuery);
