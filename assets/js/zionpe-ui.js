/**
 * ZionPe checkout UI helpers — shared by the classic and Blocks checkouts.
 *
 * Two things live here because both checkouts need them to behave identically:
 *
 *  1. A real dialog. `window.confirm()` renders the browser's own grey box with
 *     "woocommerce.zionpe.com says" above it — the least trustworthy thing a
 *     shopper can be shown at the moment they are deciding whether to pay.
 *  2. One sentence for a cancelled payment. Whatever the rail — bank transfer,
 *     Pay by Bank, a wallet sheet — a shopper who backed out should read the
 *     same calm line, not each provider's own wording.
 *
 * @package ZionPe_Payments
 * @since 1.21.0
 */
(function () {
  'use strict';

  if (window.ZionpeUI) {
    return;
  }

  var STYLE_ID = 'zionpe-ui-style';

  function injectStyles() {
    if (document.getElementById(STYLE_ID)) {
      return;
    }
    var css =
      '.zionpe-modal-overlay{position:fixed;inset:0;background:rgba(15,18,22,.55);z-index:999999;display:flex;align-items:center;justify-content:center;padding:20px;opacity:0;transition:opacity .15s ease}' +
      '.zionpe-modal-overlay.is-open{opacity:1}' +
      '.zionpe-modal{background:#fff;border-radius:14px;max-width:560px;width:100%;box-shadow:0 24px 60px rgba(0,0,0,.28);overflow:hidden;transform:translateY(8px);transition:transform .15s ease}' +
      '.zionpe-modal-overlay.is-open .zionpe-modal{transform:translateY(0)}' +
      '.zionpe-modal__head{display:flex;align-items:center;gap:12px;padding:24px 26px 0}' +
      '.zionpe-modal__badge{width:34px;height:34px;border-radius:9px;background:#111827;color:#fff;display:flex;align-items:center;justify-content:center;font-size:16px;flex:0 0 34px}' +
      '.zionpe-modal__title{margin:0;font-size:17px;font-weight:700;color:#111827;line-height:1.3}' +
      '.zionpe-modal__body{padding:14px 26px 6px;color:#4b5563;font-size:14px;line-height:1.65}' +
      '.zionpe-modal__body p{margin:0 0 10px}' +
      '.zionpe-modal__actions{display:flex;gap:12px;padding:20px 26px 22px;flex-wrap:wrap}' +
      '.zionpe-modal__btn{flex:1 1 auto;white-space:nowrap;border:0;border-radius:9px;padding:13px 18px;font-size:14px;font-weight:600;cursor:pointer;line-height:1.2}' +
      '.zionpe-modal__btn--primary{background:#111827;color:#fff}' +
      '.zionpe-modal__btn--primary:hover{background:#1f2937}' +
      '.zionpe-modal__btn--ghost{background:#fff;color:#374151;border:1px solid #d1d5db}' +
      '.zionpe-modal__btn--ghost:hover{background:#f9fafb}' +
      '.zionpe-modal__note{padding:0 26px 20px;margin:0;color:#6b7280;font-size:12px;line-height:1.5}' +
      '@media (max-width:520px){.zionpe-modal__btn{flex:1 1 100%}}';
    var style = document.createElement('style');
    style.id = STYLE_ID;
    style.appendChild(document.createTextNode(css));
    document.head.appendChild(style);
  }

  var ZionpeUI = {
    /**
     * The one sentence a shopper reads when they backed out of a payment,
     * whichever rail they were on. Reassurance first, next step second.
     */
    CANCEL_MESSAGE:
      'No problem. Your order has not been placed, so you can choose another payment method.',

    /**
     * Did the shopper cancel, or did the payment actually fail?
     *
     * Providers word an abandoned payment a dozen different ways; a shopper who
     * simply changed their mind should never be told something "failed".
     *
     * @param {Object|string} err Stripe error or message.
     * @returns {boolean}
     */
    isCancellation: function (err) {
      if (!err) {
        return false;
      }
      var code = (err.code || '').toString();
      var message = (typeof err === 'string' ? err : err.message || '').toLowerCase();
      if (code === 'payment_intent_authentication_failure') {
        return true;
      }
      return (
        message.indexOf('cancel') !== -1 ||
        message.indexOf('abandon') !== -1 ||
        message.indexOf('closed the') !== -1
      );
    },

    /**
     * A styled confirm dialog. Resolves true (confirmed) or false (cancelled).
     * Escape and clicking the backdrop both mean cancel — the safe answer.
     *
     * @param {Object} opts
     * @returns {Promise<boolean>}
     */
    confirm: function (opts) {
      opts = opts || {};
      injectStyles();

      return new Promise(function (resolve) {
        var overlay = document.createElement('div');
        overlay.className = 'zionpe-modal-overlay';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');

        var paragraphs = (opts.messages || [opts.message || '']).map(function (line) {
          var p = document.createElement('p');
          p.textContent = line;
          return p;
        });

        var modal = document.createElement('div');
        modal.className = 'zionpe-modal';

        var head = document.createElement('div');
        head.className = 'zionpe-modal__head';
        var badge = document.createElement('span');
        badge.className = 'zionpe-modal__badge';
        badge.textContent = opts.icon || '🏦';
        var title = document.createElement('h2');
        title.className = 'zionpe-modal__title';
        title.textContent = opts.title || 'Please confirm';
        head.appendChild(badge);
        head.appendChild(title);

        var body = document.createElement('div');
        body.className = 'zionpe-modal__body';
        paragraphs.forEach(function (p) {
          body.appendChild(p);
        });

        var actions = document.createElement('div');
        actions.className = 'zionpe-modal__actions';
        var confirmBtn = document.createElement('button');
        confirmBtn.type = 'button';
        confirmBtn.className = 'zionpe-modal__btn zionpe-modal__btn--primary';
        confirmBtn.textContent = opts.confirmLabel || 'Confirm';
        var cancelBtn = document.createElement('button');
        cancelBtn.type = 'button';
        cancelBtn.className = 'zionpe-modal__btn zionpe-modal__btn--ghost';
        cancelBtn.textContent = opts.cancelLabel || 'Cancel';
        actions.appendChild(confirmBtn);
        actions.appendChild(cancelBtn);

        modal.appendChild(head);
        modal.appendChild(body);
        modal.appendChild(actions);

        if (opts.note) {
          var note = document.createElement('p');
          note.className = 'zionpe-modal__note';
          note.textContent = opts.note;
          modal.appendChild(note);
        }

        overlay.appendChild(modal);
        document.body.appendChild(overlay);
        window.requestAnimationFrame(function () {
          overlay.classList.add('is-open');
        });
        confirmBtn.focus();

        var settled = false;
        function close(result) {
          if (settled) {
            return;
          }
          settled = true;
          document.removeEventListener('keydown', onKey);
          overlay.classList.remove('is-open');
          window.setTimeout(function () {
            if (overlay.parentNode) {
              overlay.parentNode.removeChild(overlay);
            }
            resolve(result);
          }, 150);
        }
        function onKey(e) {
          if (e.key === 'Escape') {
            close(false);
          }
        }

        confirmBtn.addEventListener('click', function () {
          close(true);
        });
        cancelBtn.addEventListener('click', function () {
          close(false);
        });
        overlay.addEventListener('click', function (e) {
          if (e.target === overlay) {
            close(false);
          }
        });
        document.addEventListener('keydown', onKey);
      });
    },

    /**
     * The bank-transfer question, in one place so both checkouts ask it the
     * same way.
     *
     * @returns {Promise<boolean>}
     */
    confirmBankTransfer: function () {
      return ZionpeUI.confirm({
        icon: '🏦',
        title: 'Have you made the bank transfer?',
        messages: [
          'Your order is placed only when you confirm. We will hold it until the money arrives, which usually takes 0 to 3 business days.',
          'Not transferred yet? Choose another method instead and no order will be created.',
        ],
        confirmLabel: 'Yes, I have transferred',
        cancelLabel: 'Choose another method',
        note: 'Your bank may already have emailed you these details. If you choose another method we cancel the request, so please ignore that email.',
      });
    },
  };

  window.ZionpeUI = ZionpeUI;
})();
