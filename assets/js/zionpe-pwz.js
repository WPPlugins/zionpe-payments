/**
 * Pay with ZionPe on the classic checkout and the order-pay page (1.25.0).
 *
 * The button only asks WooCommerce to place the order the normal way with
 * zionpe_pwz_flow=1. WooCommerce validates the form and creates the order
 * exactly as it does for any payment; the gateway then gets the order's
 * PaymentIntent from ZionPe and answers with ZionPe's sheet as the redirect,
 * which WooCommerce opens in the same tab. Nothing is paid or recorded here.
 *
 * @package ZionPe_Payments
 * @since 1.25.0
 */
(function ($) {
  'use strict';

  if (window.ZionpePwzLoaded) {
    return;
  }
  window.ZionpePwzLoaded = true;

  function reset() {
    $('#zionpe_pwz_flow').val('');
    $('[data-zionpe-pwz]').prop('disabled', false);
  }

  $(document).on('click', '[data-zionpe-pwz]', function (e) {
    e.preventDefault();
    var $btn = $(this);
    var $form = $btn.closest('form');
    if (!$form.length) {
      $form = $('form.checkout, form#order_review').first();
    }
    if (!$form.length || $btn.prop('disabled')) {
      return;
    }

    // Pay with ZionPe is part of the main ZionPe row; make sure that row is
    // the one WooCommerce processes.
    var $radio = $form.find('input[name="payment_method"][value="zionpe"]');
    if ($radio.length && !$radio.is(':checked')) {
      $radio.prop('checked', true).trigger('change');
    }

    $('#zionpe_pwz_flow').val('1');
    $btn.prop('disabled', true);
    $form.trigger('submit');

    // The order-pay form posts the page; the classic checkout answers by
    // AJAX and fires checkout_error when the form needs fixing.
    if (!$form.is('form.checkout')) {
      return;
    }
    setTimeout(function () {
      // If WooCommerce never started (another plugin stopped the submit),
      // give the button back.
      if (!$form.hasClass('processing')) {
        reset();
      }
    }, 1500);
  });

  // The form needed fixing, or ZionPe said Pay with ZionPe is not available:
  // the next Place order is a normal payment again.
  $(document.body).on('checkout_error', reset);
  $(document).on('change', 'input[name="payment_method"]', function () {
    if ($(this).val() !== 'zionpe') {
      reset();
    }
  });
  // Back from the sheet with the browser's Back button (page from bfcache).
  window.addEventListener('pageshow', function (ev) {
    if (ev.persisted) {
      reset();
    }
  });
})(jQuery);
