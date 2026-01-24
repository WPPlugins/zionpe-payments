/**
 * ZionPe WooCommerce Checkout Handler
 *
 * Handles Stripe Elements integration for WooCommerce checkout
 * Compatible with WooCommerce 3.0+ and WordPress 5.0+
 * Handles conflicts with WooPayments and other Stripe plugins
 *
 * @package ZionPe_Payments
 * @since 1.6.1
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
    
    // Config
    setupTimeout: null,
    currentAmount: 0,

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

      console.log('[ZionPe] Initializing checkout handler v1.6.1');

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
     */
    resetState: function() {
      console.log('[ZionPe] Resetting state');
      this.isReady = false;
      this.isSettingUp = false;
      this.paymentElement = null;
      this.elements = null;
      this.stripe = null;
      this.clientSecret = null;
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
     * Create payment intent via API
     */
    createPaymentIntent: function(amount) {
      var apiUrl = (zionpe_wc_params.api_base_url || 'https://zionpe.com/api').replace(/\/+$/, '');
      
      return $.ajax({
        url: apiUrl + '/wp/checkout/create-intent',
        method: 'POST',
        contentType: 'application/json',
        timeout: 30000,
        data: JSON.stringify({
          siteKey: zionpe_wc_params.site_key,
          amount: amount,
          currency: zionpe_wc_params.currency || 'GBP',
          description: 'WooCommerce Order',
          source: 'woocommerce',
        }),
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
    }
  };

  // Initialize on document ready
  $(function() {
    ZionpeWCCheckout.init();
  });

})(jQuery);
