/**
 * Pay with ZionPe in the Cart block (1.26.0): an express payment method, so
 * WooCommerce shows it in the cart's own express area with its "Or" line.
 * The button opens the panel from zionpe-pwz-product.js (context cart).
 */
(function () {
  'use strict';
  var registry = window.wc && window.wc.wcBlocksRegistry;
  var element = window.wp && window.wp.element;
  var P = window.zionpePwzProduct;
  if (!registry || !registry.registerExpressPaymentMethod || !element || !P) return;
  var h = element.createElement;

  function Button() {
    return h(
      'div',
      { className: 'zionpe-pwzp', 'data-context': 'cart', 'data-product-id': '0', style: { marginTop: 0 } },
      h('button', {
        type: 'button',
        className: 'zionpe-pwzp-button',
        'aria-label': (P.i18n && P.i18n.title) || 'Pay with ZionPe',
        onClick: function (e) {
          e.preventDefault();
          if (window.zionpePwzOpen) window.zionpePwzOpen(e.currentTarget.parentNode, e.currentTarget);
        },
        // Static markup from the plugin: the Z mark + the label.
        dangerouslySetInnerHTML: { __html: P.mark + '<span>' + ((P.i18n && P.i18n.title) || 'Pay with ZionPe').replace(/[<>&]/g, '') + '</span>' },
      })
    );
  }

  registry.registerExpressPaymentMethod({
    name: 'zionpe_pwz_cart',
    title: 'Pay with ZionPe',
    description: 'Pay with ZionPe',
    content: h(Button),
    edit: h(Button),
    // Loaded only on the cart page, for a cart the store allows.
    canMakePayment: function () { return true; },
    paymentMethodId: 'zionpe',
    supports: { features: ['products'] },
  });
})();
