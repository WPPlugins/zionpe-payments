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

  // Prevent multiple initializations
  if (window.ZionpeWCCheckoutLoaded) {
    return;
  }
  window.ZionpeWCCheckoutLoaded = true;

  var ZionpeWCCheckout = {
    // State
    stripe: null,
    elements: null,
    paymentElement: null,
    clientSecret: null,
    publishableKey: null,
    connectedAccountId: null,
    paymentIntentId: null,
    
    // Flags
    isSettingUp: false,
    isReady: false,
    isSubmitting: false,
    paymentConfirmed: false,
    isProcessingRedirectReturn: false,
    
    // Config
    setupTimeout: null,
    currentAmount: 0,
    selectedPaymentMethodType: null,

    /** Payment method types that require redirect (order created first, then redirect to bank) */
    REDIRECT_PAYMENT_TYPES: ['pay_by_bank', 'bacs_debit', 'us_bank_account', 'ideal', 'bancontact', 'sofort', 'eps', 'giropay', 'p24', 'acss_debit'],

    /**
     * Initialize the checkout handler
     */
    init: function () {
      var self = this;

      // Check for required params
      if (typeof zionpe_wc_params === 'undefined') {
        console.error('[ZionPe] Missing checkout params');
        return;
      }

      console.log('[ZionPe] Initializing checkout handler v1.11.0');
      
      // Pay by Bank two-step: redirect to "redirect to bank" page
      if (this.handleRedirectToBankPage()) {
        return;
      }

      // Check if returning from a redirect payment (Pay By Bank, etc.)
      if (this.checkForRedirectReturn()) {
        return; // Will handle the redirect return
      }

      // Bind events - use namespaced events to prevent duplicates
      $(document.body).off('.zionpe').on('updated_checkout.zionpe', function() {
        self.handleCheckoutUpdate();
      });

      // Handle payment method selection
      $(document).off('.zionpe').on('change.zionpe', 'input[name="payment_method"]', function() {
        if ($(this).val() === 'zionpe') {
          self.handlePaymentMethodSelected();
        }
      });

      // Handle form submission
      $('form.checkout').off('.zionpe').on('checkout_place_order_zionpe.zionpe', function(e) {
        return self.handleSubmit(e);
      });

      // Initial setup if ZionPe is already selected
      if ($('#payment_method_zionpe').is(':checked')) {
        this.delayedSetup(300);
      }

      console.log('[ZionPe] Checkout handler initialized');
    },

    /**
     * Handle checkout update event
     */
    handleCheckoutUpdate: function() {
      if (!$('#payment_method_zionpe').is(':checked')) {
        return;
      }

      // Check if we need to reinitialize
      var $container = $('#zionpe-card-element');
      if ($container.length === 0) {
        return;
      }

      // If already ready and element is still mounted, do nothing
      if (this.isReady && this.paymentElement) {
        var hasChildren = $container.find('iframe').length > 0;
        if (hasChildren) {
          console.log('[ZionPe] Payment form still mounted, skipping setup');
          return;
        }
      }

      // Reset state if element was unmounted
      this.resetState();
      this.delayedSetup(200);
    },

    /**
     * Handle payment method selected
     */
    handlePaymentMethodSelected: function() {
      if (this.isReady) {
        console.log('[ZionPe] Already ready');
        return;
      }
      this.delayedSetup(100);
    },

    /**
     * Delayed setup to prevent rapid fire
     */
    delayedSetup: function(delay) {
      var self = this;
      
      // Clear any pending setup
      if (this.setupTimeout) {
        clearTimeout(this.setupTimeout);
      }

      this.setupTimeout = setTimeout(function() {
        self.setupPaymentForm();
      }, delay);
    },

    /**
     * Reset state for re-initialization
     * Note: We preserve clientSecret to avoid creating duplicate PaymentIntents
     */
    resetState: function() {
      console.log('[ZionPe] Resetting state (preserving PaymentIntent)');
      this.isReady = false;
      this.isSettingUp = false;
      this.paymentElement = null;
      this.elements = null;
      this.stripe = null;
      // Don't reset clientSecret - we want to reuse the same PaymentIntent
      // this.clientSecret = null;
    },
    
    /**
     * Get cached PaymentIntent from sessionStorage
     */
    getCachedPaymentIntent: function(amount) {
      try {
        var cached = sessionStorage.getItem('zionpe_payment_intent');
        if (!cached) return null;
        
        var data = JSON.parse(cached);
        // Check if amount matches (within 1 cent tolerance)
        if (Math.abs(data.amount - amount) <= 1) {
          console.log('[ZionPe] Using cached PaymentIntent, amount:', data.amount);
          return data;
        }
        // Amount changed, clear cache
        console.log('[ZionPe] Amount changed from', data.amount, 'to', amount, '- creating new PaymentIntent');
        sessionStorage.removeItem('zionpe_payment_intent');
        return null;
      } catch (e) {
        return null;
      }
    },
    
    /**
     * Cache PaymentIntent in sessionStorage
     */
    cachePaymentIntent: function(data) {
      try {
        sessionStorage.setItem('zionpe_payment_intent', JSON.stringify(data));
      } catch (e) {
        console.warn('[ZionPe] Could not cache PaymentIntent');
      }
    },
    
    /**
     * Clear cached PaymentIntent (call after successful payment)
     */
    clearCachedPaymentIntent: function() {
      try {
        sessionStorage.removeItem('zionpe_payment_intent');
      } catch (e) {}
    },

    /**
     * Setup the payment form
     */
    setupPaymentForm: function () {
      var self = this;

      // Guards
      if (this.isReady) {
        console.log('[ZionPe] Already ready, skipping setup');
        return;
      }

      if (this.isSettingUp) {
        console.log('[ZionPe] Setup in progress, skipping');
        return;
      }

      var $container = $('#zionpe-card-element');
      if ($container.length === 0) {
        console.log('[ZionPe] Container not found');
        return;
      }

      // Check Stripe availability
      if (typeof Stripe === 'undefined') {
        console.log('[ZionPe] Waiting for Stripe.js...');
        this.waitForStripe(function() {
          self.setupPaymentForm();
        });
        return;
      }

      // Get cart total
      var cartTotal = this.getCartTotal();
      if (cartTotal <= 0) {
        console.log('[ZionPe] Cart total is 0, waiting...');
        return;
      }

      // Check for cached PaymentIntent first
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

      // Also check if we already have a clientSecret in memory
      if (this.clientSecret && this.publishableKey && Math.abs(this.currentAmount - cartTotal) <= 1) {
        console.log('[ZionPe] Reusing existing PaymentIntent from memory');
        this.isSettingUp = true;
        this.initializeStripeElements($container);
        return;
      }

      // Start setup
      this.isSettingUp = true;
      console.log('[ZionPe] Setting up payment form, amount:', cartTotal);
      
      $container.html('<p style="color: #666; margin: 0; font-size: 14px; padding: 10px 0;">Loading secure payment form...</p>');

      // Create payment intent
      this.createPaymentIntent(cartTotal)
        .done(function(response) {
          if (!response || !response.success) {
            self.handleSetupError(response ? response.message : 'Failed to create payment intent');
            return;
          }

          self.clientSecret = response.clientSecret;
          self.publishableKey = response.publishableKey;
          self.connectedAccountId = response.connectedAccountId;
          self.currentAmount = cartTotal;
          
          // Cache the PaymentIntent
          self.cachePaymentIntent({
            clientSecret: response.clientSecret,
            publishableKey: response.publishableKey,
            connectedAccountId: response.connectedAccountId,
            amount: cartTotal
          });

          self.initializeStripeElements($container);
        })
        .fail(function(xhr, status, error) {
          self.handleSetupError('Network error: ' + error);
        });
    },

    /**
     * Initialize Stripe Elements
     */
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

        this.paymentElement = this.elements.create('payment', {
          layout: 'tabs',
        });

        // Clear container and mount
        $container.empty();
        
        // Mount with error handling
        try {
          this.paymentElement.mount($container[0]);
        } catch (mountError) {
          console.error('[ZionPe] Mount error:', mountError);
          this.handleSetupError('Failed to mount payment form');
          return;
        }

        // Handle ready event
        this.paymentElement.on('ready', function() {
          self.isSettingUp = false;
          self.isReady = true;
          console.log('[ZionPe] Payment form ready!');
        });

        // Handle errors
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

    /**
     * Handle setup errors
     */
    handleSetupError: function(message) {
      console.error('[ZionPe] Setup error:', message);
      this.isSettingUp = false;
      this.isReady = false;
      
      var $container = $('#zionpe-card-element');
      $container.html(
        '<div style="padding: 15px; background: #fee; border: 1px solid #fcc; border-radius: 4px; color: #c00;">' +
        '<strong>Payment form error:</strong><br>' + message +
        '<br><br><a href="javascript:location.reload()" style="color: #0066cc;">Click here to refresh</a>' +
        '</div>'
      );
    },

    /**
     * Wait for Stripe.js to load
     */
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

    /**
     * Get cart total
     */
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
     * Create payment intent via API (only requested payment methods = faster load, cleaner UI)
     */
    createPaymentIntent: function(amount) {
      var apiUrl = (zionpe_wc_params.api_base_url || 'https://zionpe.com/api').replace(/\/+$/, '');
      var payload = {
        siteKey: zionpe_wc_params.site_key,
        amount: amount,
        currency: zionpe_wc_params.currency || 'GBP',
        description: 'WooCommerce Order',
        source: 'woocommerce',
      };
      if (Array.isArray(zionpe_wc_params.enabled_payment_method_types) && zionpe_wc_params.enabled_payment_method_types.length > 0) {
        payload.paymentMethodTypes = zionpe_wc_params.enabled_payment_method_types;
      }
      return $.ajax({
        url: apiUrl + '/wp/checkout/create-intent',
        method: 'POST',
        contentType: 'application/json',
        timeout: 30000,
        data: JSON.stringify(payload),
      });
    },

    /**
     * Handle form submission
     */
    handleSubmit: function(e) {
      var self = this;

      // Already confirmed, let form submit
      if (this.paymentConfirmed && this.paymentIntentId) {
        console.log('[ZionPe] Payment confirmed, submitting form');
        return true;
      }

      // Pay by Bank (and other redirect methods): submit form first to create order, then redirect to bank
      var isRedirectType = this.selectedPaymentMethodType && this.REDIRECT_PAYMENT_TYPES.indexOf(this.selectedPaymentMethodType) !== -1;
      if (isRedirectType) {
        console.log('[ZionPe] Redirect payment method selected, submitting form to create order first');
        $('#zionpe_redirect_flow').val('1');
        return true; // Let form submit; server will create order and redirect to bank page
      }

      // Prevent double submit
      if (this.isSubmitting) {
        return false;
      }

      // Check if ready
      if (!this.stripe || !this.elements || !this.isReady) {
        alert('Payment form is not ready. Please wait a moment and try again.');
        return false;
      }

      this.isSubmitting = true;
      console.log('[ZionPe] Processing payment...');

      // Block form
      var $form = $('form.checkout');
      if (typeof $form.block === 'function') {
        $form.block({
          message: null,
          overlayCSS: { background: '#fff', opacity: 0.6 }
        });
      }

      // Confirm payment with Stripe
      this.stripe.confirmPayment({
        elements: this.elements,
        confirmParams: {
          return_url: window.location.href,
        },
        redirect: 'if_required',
      }).then(function(result) {
        if (result.error) {
          self.isSubmitting = false;
          if (typeof $form.unblock === 'function') {
            $form.unblock();
          }
          self.showError(result.error.message);
          return;
        }

        if (result.paymentIntent) {
          console.log('[ZionPe] Payment successful:', result.paymentIntent.id);
          
          self.paymentConfirmed = true;
          self.paymentIntentId = result.paymentIntent.id;
          $('#zionpe_payment_intent_id').val(result.paymentIntent.id);
          
          // Clear cached PaymentIntent so next order creates new one
          self.clearCachedPaymentIntent();

          // Submit the form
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

    /**
     * Show error message
     */
    showError: function(message) {
      var $errors = $('#zionpe-card-errors');
      $errors.html('<span style="color: #dc3545; display: block; padding: 10px 0;">' + message + '</span>');
      
      // Scroll to error
      if ($errors.length && $errors.offset()) {
        $('html, body').animate({
          scrollTop: $errors.offset().top - 100
        }, 300);
      }
    },

    /**
     * If we are on the "redirect to bank" step (order created, need to run confirmPayment and redirect).
     * Fetches client_secret via AJAX, mounts Payment Element, runs confirmPayment.
     */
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
          var paymentElement = elements.create('payment', { layout: 'tabs' });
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

    /**
     * Check if returning from a redirect-based payment (Pay By Bank, etc.)
     */
    checkForRedirectReturn: function() {
      var self = this;
      var urlParams = new URLSearchParams(window.location.search);
      var paymentIntentParam = urlParams.get('payment_intent');
      var paymentIntentClientSecret = urlParams.get('payment_intent_client_secret');
      var redirectStatus = urlParams.get('redirect_status');
      
      // If no payment_intent in URL, not a redirect return
      if (!paymentIntentParam) {
        return false;
      }
      
      console.log('[ZionPe] Detected redirect return, payment_intent:', paymentIntentParam, 'status:', redirectStatus);
      
      // Prevent multiple processing
      if (this.isProcessingRedirectReturn) {
        return true;
      }
      this.isProcessingRedirectReturn = true;
      
      // Show processing message
      var $form = $('form.checkout');
      if ($form.length) {
        $form.prepend(
          '<div id="zionpe-redirect-processing" style="background: #e8f5e9; border: 1px solid #4caf50; border-radius: 8px; padding: 20px; margin-bottom: 20px; text-align: center;">' +
          '<p style="margin: 0; font-size: 16px; color: #2e7d32;"><strong>Processing your payment...</strong></p>' +
          '<p style="margin: 8px 0 0 0; color: #666;">Please wait while we confirm your bank payment.</p>' +
          '</div>'
        );
      }
      
      // Process the redirect return
      this.handleRedirectReturn(paymentIntentParam, paymentIntentClientSecret, redirectStatus);
      
      return true;
    },

    /**
     * Handle redirect return from bank payment
     */
    handleRedirectReturn: function(paymentIntentId, clientSecret, status) {
      var self = this;
      
      console.log('[ZionPe] Processing redirect return for payment:', paymentIntentId);
      
      if (status === 'failed') {
        this.showRedirectError('Your bank payment was declined. Please try again with a different payment method.');
        return;
      }
      
      // Wait for Stripe to load, then verify the payment
      this.waitForStripe(function() {
        self.verifyRedirectPayment(paymentIntentId, clientSecret);
      });
    },

    /**
     * Verify payment after redirect
     */
    verifyRedirectPayment: function(paymentIntentId, clientSecret) {
      var self = this;
      var apiUrl = (zionpe_wc_params.api_base_url || 'https://zionpe.com/api').replace(/\/+$/, '');
      
      // First, get the Stripe publishable key and connected account from our API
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
          
          // Initialize Stripe with the correct account
          var stripeOptions = {};
          if (configResponse.connectedAccountId) {
            stripeOptions.stripeAccount = configResponse.connectedAccountId;
          }
          
          var stripeInstance = Stripe(configResponse.publishableKey, stripeOptions);
          
          // Retrieve and check the payment intent status
          stripeInstance.retrievePaymentIntent(clientSecret).then(function(result) {
            if (result.error) {
              console.error('[ZionPe] Error retrieving payment intent:', result.error);
              self.showRedirectError(result.error.message || 'Unable to verify payment status.');
              return;
            }
            
            var paymentIntent = result.paymentIntent;
            console.log('[ZionPe] Payment intent status:', paymentIntent.status);
            
            if (paymentIntent.status === 'succeeded') {
              // Payment successful! Submit the order
              self.completeOrderAfterRedirect(paymentIntentId);
            } else if (paymentIntent.status === 'processing') {
              // Payment is still processing (common for bank payments)
              self.showRedirectProcessing(paymentIntentId);
            } else if (paymentIntent.status === 'requires_payment_method') {
              // User cancelled at bank or payment method failed
              self.showRedirectError('Payment was cancelled or declined by your bank. Please try again or use a different payment method.');
            } else if (paymentIntent.status === 'canceled') {
              // Payment explicitly cancelled
              self.showRedirectError('Payment was cancelled. Please try again.');
            } else if (paymentIntent.status === 'requires_action') {
              // Still needs action - might need to redirect again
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

    /**
     * Complete the WooCommerce order after successful redirect payment
     */
    completeOrderAfterRedirect: function(paymentIntentId) {
      var self = this;
      
      console.log('[ZionPe] Completing order with payment intent:', paymentIntentId);
      
      // Update the processing message
      $('#zionpe-redirect-processing').html(
        '<p style="margin: 0; font-size: 16px; color: #2e7d32;"><strong>Payment confirmed!</strong></p>' +
        '<p style="margin: 8px 0 0 0; color: #666;">Creating your order...</p>'
      );
      
      // Set the payment intent ID in the hidden field
      $('#zionpe_payment_intent_id').val(paymentIntentId);
      
      // Mark payment as confirmed
      this.paymentConfirmed = true;
      this.paymentIntentId = paymentIntentId;
      
      // Clear cached PaymentIntent so next order creates new one
      this.clearCachedPaymentIntent();
      
      // Select ZionPe payment method if not selected
      var $zionpeRadio = $('#payment_method_zionpe');
      if ($zionpeRadio.length && !$zionpeRadio.is(':checked')) {
        $zionpeRadio.prop('checked', true).trigger('change');
      }
      
      // Clean up URL (remove payment params)
      var cleanUrl = window.location.href.split('?')[0];
      if (window.history && window.history.replaceState) {
        window.history.replaceState({}, document.title, cleanUrl);
      }
      
      // Submit the checkout form via AJAX
      var $form = $('form.checkout');
      if ($form.length) {
        // Trigger WooCommerce checkout submission
        $form.submit();
      } else {
        self.showRedirectError('Unable to complete order. Please contact support.');
      }
    },

    /**
     * Show processing message for bank payments that are still processing
     */
    showRedirectProcessing: function(paymentIntentId) {
      $('#zionpe-redirect-processing').html(
        '<p style="margin: 0; font-size: 16px; color: #ff9800;"><strong>Payment is being processed by your bank</strong></p>' +
        '<p style="margin: 8px 0 0 0; color: #666;">Bank transfers can take a few moments to complete. ' +
        'Your order will be created once the payment is confirmed.</p>' +
        '<p style="margin: 8px 0 0 0; color: #666;"><small>Payment Reference: ' + paymentIntentId + '</small></p>' +
        '<p style="margin: 12px 0 0 0;"><a href="' + window.location.pathname + '" class="button">Refresh Page</a></p>'
      );
    },

    /**
     * Show error for redirect payment failure
     */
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
      
      // Clean up URL
      var cleanUrl = window.location.href.split('?')[0];
      if (window.history && window.history.replaceState) {
        window.history.replaceState({}, document.title, cleanUrl);
      }
    }
  };

  // Initialize on document ready
  $(function() {
    ZionpeWCCheckout.init();
  });

})(jQuery);
