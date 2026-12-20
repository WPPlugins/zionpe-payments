/**
 * ZionPe Payments - WooCommerce Blocks Checkout Integration
 * 
 * CRITICAL: Payment element only mounts AFTER billing fields are complete
 * This prevents card charges when form validation would fail
 * Supports Pay By Bank and other redirect-based payment methods
 * 
 * @package ZionPe_Payments
 * @since 1.8.0
 */

(function() {
    'use strict';

    const { registerPaymentMethod } = window.wc.wcBlocksRegistry;
    const { createElement, useState, useEffect, useCallback, useRef } = window.wp.element;
    const { decodeEntities } = window.wp.htmlEntities;
    const { getSetting } = window.wc.wcSettings;

    const MAX_RETRIES = 3;
    const RETRY_BASE_DELAY = 2000;
    const FETCH_TIMEOUT = 30000;

    const settings = getSetting('zionpe_data', {});
    const title = settings.title || 'Credit/Debit Card';
    const description = settings.description || 'Pay securely using your credit or debit card.';

    /**
     * Wallet switches come from the merchant's settings, not from device
     * support alone — a merchant who switched Apple Pay off must never see it.
     */
    const zionpeWalletConfig = (cfg) => {
        const w = (cfg && cfg.wallets) || {};
        return {
            applePay: w.applePay === 'never' ? 'never' : 'auto',
            googlePay: w.googlePay === 'never' ? 'never' : 'auto',
        };
    };

    /** The order the merchant dragged the methods into. */
    const zionpeMethodOrder = (cfg) => {
        const order = cfg && cfg.payment_method_order;
        return Array.isArray(order) && order.length
            ? order
            : ['card', 'google_pay', 'apple_pay', 'link'];
    };

    /**
     * Pay with ZionPe button (1.25.0, design §26.26): black, full width, 48px,
     * the Z mark + "Pay with ZionPe", above the card form and its Apple Pay /
     * Google Pay. Pressing it places the order the normal Blocks way with
     * zionpe_pwz_flow=1; the gateway answers with ZionPe's sheet as the
     * redirect and WooCommerce opens it in the same tab.
     */
    const PWZ_CSS = '.zionpe-pwz{margin:0 0 14px}'
        + '.zionpe-pwz-button{display:flex!important;align-items:center;justify-content:center;gap:10px;width:100%;height:48px;margin:0;padding:0 16px;border:0!important;border-radius:6px!important;background:#000!important;color:#fff!important;font-size:17px;font-weight:600;line-height:1;letter-spacing:0;text-transform:none;cursor:pointer;box-shadow:none!important}'
        + '.zionpe-pwz-button:hover{background:#1F2937!important}'
        + '.zionpe-pwz-button:focus-visible{outline:2px solid #9CA3AF;outline-offset:2px}'
        + '.zionpe-pwz-button[disabled]{opacity:.7;cursor:wait}'
        + '.zionpe-pwz-or{display:flex;align-items:center;gap:12px;margin:14px 0 0;font-size:12px;color:#6b7280}'
        + '.zionpe-pwz-or:before,.zionpe-pwz-or:after{content:"";flex:1;height:1px;background:#e5e7eb}';

    const ensurePwzCss = () => {
        if (document.getElementById('zionpe-pwz-css')) return;
        const style = document.createElement('style');
        style.id = 'zionpe-pwz-css';
        style.textContent = PWZ_CSS;
        document.head.appendChild(style);
    };

    const ZionpeMark = () => createElement('svg', {
        'aria-hidden': 'true',
        focusable: 'false',
        viewBox: '225 258 575 508',
        width: 22,
        height: 19,
        fill: 'currentColor',
        style: { flexShrink: 0, display: 'block' },
    },
        createElement('path', { d: 'M513.68,268.51c-.05.86-2.89,74.72-91.07,164.63h-186.56c69.85-89.6,70.92-160.31,70.92-164.32l206.71-.3h0Z' }),
        createElement('path', { d: 'M781.25,268.51c0,1.02-4.06,106.71-153.87,219.3-176.2,132.44-178.23,262.25-178.23,267.68h-206.71c.41-6.8,8.43-109.6,153.92-219,176.2-132.39,178.23-262.2,178.23-267.68l206.66-.3Z' }),
        createElement('path', { d: 'M787.95,590.86c-70.05,89.75-71.17,160.67-71.17,164.63h-206.71c.3-5.69,5.89-77.67,91.37-164.63h186.51Z' })
    );

    const PwzButton = ({ cfg, onClick, disabled }) => {
        ensurePwzCss();
        const label = (cfg && cfg.pay_with_zionpe_label) || 'Pay with ZionPe';
        return createElement('div', { className: 'zionpe-pwz' },
            createElement('button', {
                type: 'button',
                className: 'zionpe-pwz-button',
                'aria-label': label,
                disabled: !!disabled,
                onClick: onClick,
            }, createElement(ZionpeMark), createElement('span', null, label)),
            createElement('div', { className: 'zionpe-pwz-or' },
                createElement('span', null, (cfg && cfg.pay_with_zionpe_or) || 'Or pay another way'))
        );
    };

    /**
     * Check for redirect return from Pay By Bank or other async payments
     */
    const checkRedirectReturn = () => {
        const urlParams = new URLSearchParams(window.location.search);
        const paymentIntent = urlParams.get('payment_intent');
        const redirectStatus = urlParams.get('redirect_status');
        const clientSecret = urlParams.get('payment_intent_client_secret');
        
        if (paymentIntent && clientSecret) {
            return { paymentIntent, redirectStatus, clientSecret };
        }
        return null;
    };
    
    /**
     * Get cached PaymentIntent from sessionStorage
     */
    /**
     * Kill an intent the shopper walked away from, so Stripe stops waiting for
     * money against an order that will never exist.
     */
    const abandonIntent = (cfg, paymentIntentId) => {
        if (!paymentIntentId || !cfg || !cfg.api_base_url) {
            return;
        }
        fetch(cfg.api_base_url.replace(/\/+$/, '') + '/wp/checkout/cancel-intent', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ siteKey: cfg.site_key || '', paymentIntentId }),
        }).catch(() => {});
    };

    /** Cache key includes the method set — see the classic checkout note. */
    const blocksCacheKey = (cfg) => {
        const types = ((cfg && cfg.enabled_payment_method_types) || []).slice().sort().join('-');
        return 'zionpe_blocks_payment_intent_' + types;
    };

    const getCachedPaymentIntent = (amount, cfg) => {
        try {
            const cached = sessionStorage.getItem(blocksCacheKey(cfg));
            if (!cached) return null;
            
            const data = JSON.parse(cached);
            // Check if amount matches (within 1 pence tolerance for blocks which uses pence)
            if (Math.abs(data.amount - amount) <= 1) {
                console.log('[ZionPe Blocks] Using cached PaymentIntent, amount:', data.amount);
                return data;
            }
            // Amount changed, clear cache
            console.log('[ZionPe Blocks] Amount changed from', data.amount, 'to', amount, '- will create new PaymentIntent');
            sessionStorage.removeItem(blocksCacheKey(cfg));
            return null;
        } catch (e) {
            return null;
        }
    };
    
    /**
     * Cache PaymentIntent in sessionStorage
     */
    const cachePaymentIntent = (data, cfg) => {
        try {
            sessionStorage.setItem(blocksCacheKey(cfg), JSON.stringify(data));
        } catch (e) {
            console.warn('[ZionPe Blocks] Could not cache PaymentIntent');
        }
    };
    
    /**
     * Clear cached PaymentIntent (call after successful payment)
     */
    const clearCachedPaymentIntent = (cfg) => {
        try {
            sessionStorage.removeItem(blocksCacheKey(cfg));
        } catch (e) {}
    };

    /**
     * Fetch with timeout using AbortController
     */
    const fetchWithTimeout = (url, options, timeout) => {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), timeout || FETCH_TIMEOUT);
        return fetch(url, { ...options, signal: controller.signal })
            .finally(() => clearTimeout(timer));
    };

    /**
     * Fetch with automatic retry on network/server errors
     */
    const fetchWithRetry = async (url, options, retries) => {
        retries = retries || MAX_RETRIES;
        for (let attempt = 0; attempt <= retries; attempt++) {
            try {
                const response = await fetchWithTimeout(url, options, FETCH_TIMEOUT);
                if (response.ok || response.status < 500) {
                    return response;
                }
                if (attempt < retries) {
                    const delay = RETRY_BASE_DELAY * Math.pow(2, attempt);
                    console.log('[ZionPe Blocks] Server error ' + response.status + ', retrying in ' + delay + 'ms (attempt ' + (attempt + 1) + '/' + retries + ')');
                    await new Promise(r => setTimeout(r, delay));
                    continue;
                }
                return response;
            } catch (err) {
                if (attempt < retries && (err.name === 'AbortError' || err.name === 'TypeError')) {
                    const delay = RETRY_BASE_DELAY * Math.pow(2, attempt);
                    console.log('[ZionPe Blocks] Network error, retrying in ' + delay + 'ms (attempt ' + (attempt + 1) + '/' + retries + '):', err.message);
                    await new Promise(r => setTimeout(r, delay));
                    continue;
                }
                throw err;
            }
        }
    };

    /**
     * Check if billing address is complete
     */
    const isBillingComplete = (billingAddress) => {
        if (!billingAddress) return false;
        
        const required = [
            billingAddress.first_name,
            billingAddress.last_name,
            billingAddress.address_1,
            billingAddress.city,
            billingAddress.postcode,
            billingAddress.country
        ];
        
        return required.every(field => field && field.trim() !== '');
    };

    /**
     * Get missing billing fields
     */
    const getMissingFields = (billingAddress) => {
        if (!billingAddress) return ['All billing fields'];
        
        const fields = {
            'First name': billingAddress.first_name,
            'Last name': billingAddress.last_name,
            'Address': billingAddress.address_1,
            'City': billingAddress.city,
            'Postcode': billingAddress.postcode,
            'Country': billingAddress.country
        };
        
        return Object.entries(fields)
            .filter(([key, value]) => !value || value.trim() === '')
            .map(([key]) => key);
    };

    /**
     * ZionPe Payment Component
     */
    const ZionpePaymentMethod = (props) => {
        const { eventRegistration, emitResponse, billing } = props || {};

        // Each ZionPe row on a Blocks checkout (the combined gateway plus every
        // method the merchant split out) has its own settings blob and its own
        // Element container — otherwise the second row would mount into the
        // first one's node and neither would work.
        const methodName = (props && props.zionpeName) || 'zionpe';
        const settings = getSetting(methodName + '_data', {});
        const containerId = 'zionpe-payment-element-' + methodName;
        const { onPaymentSetup } = eventRegistration || {};
        
        const [stripe, setStripe] = useState(null);
        const [elements, setElements] = useState(null);
        const [paymentElement, setPaymentElement] = useState(null);
        const [clientSecret, setClientSecret] = useState(null);
        const [error, setError] = useState(null);
        const [isLoading, setIsLoading] = useState(false);
        const [isProcessing, setIsProcessing] = useState(false);
        const [isPaymentReady, setIsPaymentReady] = useState(false);
        const [redirectPaymentIntent, setRedirectPaymentIntent] = useState(null);
        const [redirectStatus, setRedirectStatus] = useState('none');
        const [redirectMessage, setRedirectMessage] = useState('');

        // Pay with ZionPe: only on the main row, only when the shop allows it.
        const [pwzHidden, setPwzHidden] = useState(false);
        const [pwzBusy, setPwzBusy] = useState(false);
        const pwzClickedAt = useRef(0);
        const pwzOn = methodName === 'zionpe' && !!settings.pay_with_zionpe && !pwzHidden;
        const onSubmit = props && props.onSubmit;

        const startPwz = () => {
            if (pwzBusy || typeof onSubmit !== 'function') return;
            // onPaymentSetup reads this; a stale press (the form needed fixing
            // and the shopper later presses Place order) must not count.
            pwzClickedAt.current = Date.now();
            setPwzBusy(true);
            setTimeout(() => setPwzBusy(false), 8000);
            onSubmit();
        };

        // The order failed or ZionPe said Pay with ZionPe is not available for
        // it: give the button back, or hide it and keep the normal methods.
        useEffect(() => {
            const reg = eventRegistration || {};
            const onFail = reg.onCheckoutFail || reg.onCheckoutAfterProcessingWithError;
            if (typeof onFail !== 'function') return undefined;
            const unsubscribe = onFail((result) => {
                pwzClickedAt.current = 0;
                setPwzBusy(false);
                const details = result && result.processingResponse && result.processingResponse.paymentDetails;
                if (details && details.zionpe_pwz_unavailable === 'yes') {
                    setPwzHidden(true);
                }
                return true;
            });
            return () => { if (typeof unsubscribe === 'function') unsubscribe(); };
        }, [eventRegistration]);

        const pwzBlock = pwzOn
            ? createElement(PwzButton, { cfg: settings, onClick: startPwz, disabled: pwzBusy })
            : null;
        const withPwz = (child) => pwzBlock
            ? createElement('div', null, pwzBlock, child)
            : child;

        // Check for redirect return on mount
        useEffect(() => {
            // First check for already processed redirect
            if (window.zionpeRedirectPaymentIntentId) {
                setRedirectPaymentIntent(window.zionpeRedirectPaymentIntentId);
                return;
            }
            
            // Check URL for redirect params
            const redirectInfo = checkRedirectReturn();
            if (!redirectInfo) {
                return;
            }
            
            console.log('[ZionPe] Processing redirect return:', redirectInfo.paymentIntent);
            setRedirectStatus('checking');
            setRedirectMessage('Verifying your payment...');
            
            if (redirectInfo.redirectStatus === 'failed') {
                setRedirectStatus('failed');
                setRedirectMessage('Your bank payment was declined. Please try again with a different payment method.');
                cleanupUrl();
                return;
            }
            
            const apiUrl = (settings.api_base_url || 'https://zionpe.com/api').replace(/\/+$/, '');
            
            fetchWithRetry(apiUrl + '/wp/checkout/get-config', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ siteKey: settings.site_key || '' }),
            })
            .then(res => res.json())
            .then(async (config) => {
                if (!config.success) {
                    throw new Error('Failed to get config');
                }
                
                const stripeInstance = window.Stripe(config.publishableKey, {
                    stripeAccount: config.connectedAccountId,
                });
                
                const { paymentIntent, error: piError } = await stripeInstance.retrievePaymentIntent(redirectInfo.clientSecret);
                
                if (piError) {
                    setRedirectStatus('failed');
                    setRedirectMessage(piError.message || 'Failed to verify payment');
                    cleanupUrl();
                    return;
                }
                
                console.log('[ZionPe] Payment intent status:', paymentIntent.status);
                
                if (paymentIntent.status === 'succeeded' || paymentIntent.status === 'requires_capture') {
                    setRedirectStatus('succeeded');
                    setRedirectMessage('Payment confirmed! Click "Place Order" to complete.');
                    window.zionpeRedirectPaymentIntentId = paymentIntent.id;
                    setRedirectPaymentIntent(paymentIntent.id);
                    cleanupUrl();
                } else if (paymentIntent.status === 'processing') {
                    setRedirectStatus('processing');
                    setRedirectMessage('Your bank is still processing the payment. Please wait or refresh.');
                    cleanupUrl();
                } else if (paymentIntent.status === 'requires_payment_method' || paymentIntent.status === 'canceled') {
                    setRedirectStatus('failed');
                    setRedirectMessage('Payment was cancelled or declined. Please try again.');
                    cleanupUrl();
                } else {
                    setRedirectStatus('failed');
                    setRedirectMessage('Payment was not completed. Please try again.');
                    cleanupUrl();
                }
            })
            .catch(err => {
                console.error('[ZionPe] Redirect verification error:', err);
                setRedirectStatus('failed');
                setRedirectMessage('Unable to verify payment. Please try again.');
                cleanupUrl();
            });
            
            function cleanupUrl() {
                const cleanUrl = window.location.href.split('?')[0];
                if (window.history && window.history.replaceState) {
                    window.history.replaceState({}, document.title, cleanUrl);
                }
            }
        }, []);

        // Check billing completeness
        const billingComplete = isBillingComplete(billing.billingAddress);
        const missingFields = getMissingFields(billing.billingAddress);

        // Initialize payment ONLY when billing is complete
        useEffect(() => {
            // Reset if billing becomes incomplete
            if (!billingComplete) {
                if (paymentElement) {
                    try {
                        paymentElement.unmount();
                    } catch (e) {}
                }
                setStripe(null);
                setElements(null);
                setPaymentElement(null);
                setClientSecret(null);
                setIsPaymentReady(false);
                setIsLoading(false);
                return;
            }

            // Don't re-initialize if already done
            if (clientSecret && stripe) {
                return;
            }

            const initializePayment = async () => {
                setIsLoading(true);
                setError(null);

                try {
                    const apiUrl = (settings.api_base_url || 'https://zionpe.com/api').replace(/\/+$/, '');
                    const siteKey = settings.site_key || '';
                    // WooCommerce Blocks: cart total in pence, convert to pounds
                    const cartTotalPence = billing.cartTotal.value || 0;
                    const cartTotal = cartTotalPence / 100;
                    const currency = settings.currency || 'GBP';

                    if (!siteKey) {
                        setError('Payment gateway is not configured. Please contact the store owner.');
                        setIsLoading(false);
                        return;
                    }

                    if (cartTotal <= 0) {
                        setError('Invalid cart total.');
                        setIsLoading(false);
                        return;
                    }

                    // Check for cached PaymentIntent first (use pence for comparison)
                    const cached = getCachedPaymentIntent(cartTotalPence, settings);
                    if (cached && cached.clientSecret && cached.publishableKey) {
                        console.log('[ZionPe Blocks] Reusing cached PaymentIntent');
                        
                        // Initialize Stripe with cached data
                        const stripeInstance = window.Stripe(cached.publishableKey, {
                            stripeAccount: cached.connectedAccountId,
                        });
                        
                        const elementsInstance = stripeInstance.elements({
                            clientSecret: cached.clientSecret,
                            appearance: {
                                theme: 'stripe',
                                variables: {
                                    colorPrimary: '#111827',
                                    borderRadius: '6px',
                                },
                            },
                        });
                        
                        const paymentEl = elementsInstance.create('payment', {
                            layout: {
                              // Radios, not tabs: one row per method, and only the selected
                              // row opens its form. With tabs it was never obvious which
                              // method was actually going to be charged.
                              type: 'accordion',
                              defaultCollapsed: false,
                              radios: true,
                              spacedAccordionItems: true,
                            },
                            // Merchant's own switches + drag order (ZionPe →
                            // Payment methods), not just device support.
                            wallets: zionpeWalletConfig(settings),
                            paymentMethodOrder: zionpeMethodOrder(settings),
                        });
                        
                        setStripe(stripeInstance);
                        setElements(elementsInstance);
                        setPaymentElement(paymentEl);
                        setClientSecret(cached.clientSecret);
                        setIsLoading(false);
                        return;
                    }

                    console.log('[ZionPe Blocks] Creating new payment for', cartTotal, currency);

                    const blocksAddr = billing.billingAddress || {};
                    const blocksName = `${blocksAddr.first_name || ''} ${blocksAddr.last_name || ''}`.trim();
                    const intentPayload = {
                        siteKey: siteKey,
                        amount: cartTotal,
                        currency: currency.toLowerCase(),
                        customerEmail: blocksAddr.email || '',
                        customerName: blocksName,
                        siteUrl: window.location.origin,
                        // Same shopper facts the confirm call sends, stamped on
                        // the intent so they survive an abandoned confirm.
                        metadata: {
                            customer_name: blocksName,
                            customer_phone: blocksAddr.phone || '',
                            billing_city: blocksAddr.city || '',
                            billing_postcode: blocksAddr.postcode || '',
                            billing_country: blocksAddr.country || '',
                        },
                    };
                    if (Array.isArray(settings.enabled_payment_method_types) && settings.enabled_payment_method_types.length > 0) {
                        intentPayload.paymentMethodTypes = settings.enabled_payment_method_types;
                    }

                    // 1.27.0: this version can finish a held new card (ZionPe's card check code).
                    intentPayload.cardVerify = true;
                    const response = await fetchWithRetry(apiUrl + '/wp/checkout/create-intent', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify(intentPayload),
                    });

                    const data = await response.json();

                    if (!data.success) {
                        setError(data.message || 'Failed to initialize payment.');
                        setIsLoading(false);
                        return;
                    }
                    
                    // Cache the PaymentIntent
                    cachePaymentIntent({
                        clientSecret: data.clientSecret,
                        publishableKey: data.publishableKey,
                        connectedAccountId: data.connectedAccountId,
                        amount: cartTotalPence
                    }, settings);

                    // Initialize Stripe
                    const stripeInstance = window.Stripe(data.publishableKey, {
                        stripeAccount: data.connectedAccountId,
                    });

                    // Create Elements with payment element disabled initially
                    const elementsInstance = stripeInstance.elements({
                        clientSecret: data.clientSecret,
                        appearance: {
                            theme: 'stripe',
                            variables: {
                                colorPrimary: '#111827',
                                borderRadius: '6px',
                            },
                        },
                    });

                    const paymentEl = elementsInstance.create('payment', {
                        layout: {
                          type: 'accordion',
                          defaultCollapsed: false,
                          radios: true,
                          spacedAccordionItems: true,
                        },
                        wallets: zionpeWalletConfig(settings),
                        paymentMethodOrder: zionpeMethodOrder(settings),
                    });

                    setStripe(stripeInstance);
                    setElements(elementsInstance);
                    setPaymentElement(paymentEl);
                    setClientSecret(data.clientSecret);
                    setIsLoading(false);

                    console.log('[ZionPe Blocks] Payment initialized successfully');

                } catch (err) {
                    console.error('[ZionPe] Init error:', err);
                    var msg = 'Failed to load payment form. Please refresh the page and try again.';
                    if (err.name === 'AbortError') {
                        msg = 'Connection timed out. Please check your internet connection and refresh.';
                    } else if (err.name === 'TypeError') {
                        msg = 'Unable to connect to the payment server. Please check your internet connection and refresh.';
                    }
                    setError(msg);
                    setIsLoading(false);
                }
            };

            initializePayment();
        }, [billingComplete, billing.cartTotal.value]);

        // Mount payment element when ready
        useEffect(() => {
            if (!paymentElement || !billingComplete) return;

            const container = document.getElementById(containerId);
            if (container) {
                try {
                    paymentElement.mount(container);
                    
                    paymentElement.on('ready', () => {
                        setIsPaymentReady(true);
                        console.log('[ZionPe] Payment element ready');
                    });

                    paymentElement.on('change', (event) => {
                        if (event.complete) {
                            console.log('[ZionPe] Payment details complete');
                        }
                    });
                } catch (e) {
                    console.error('[ZionPe] Mount error:', e);
                }
            }

            return () => {
                if (paymentElement) {
                    try {
                        paymentElement.unmount();
                    } catch (e) {}
                }
            };
        }, [paymentElement, billingComplete]);

        // Handle payment setup - runs when user clicks checkout
        useEffect(() => {
            const unsubscribe = onPaymentSetup(async () => {
                console.log('[ZionPe] onPaymentSetup called, billingComplete:', billingComplete, 'redirectPaymentIntent:', redirectPaymentIntent);

                // Pay with ZionPe pressed just now: no card here. The gateway
                // gets this order's intent and redirects to ZionPe's sheet.
                const pwzAt = pwzClickedAt.current;
                pwzClickedAt.current = 0;
                if (pwzAt && Date.now() - pwzAt < 15000) {
                    return {
                        type: emitResponse.responseTypes.SUCCESS,
                        meta: {
                            paymentMethodData: {
                                zionpe_pwz_flow: '1',
                            },
                        },
                    };
                }

                // If we have a payment intent from redirect return, use it directly
                if (redirectPaymentIntent) {
                    console.log('[ZionPe] Using redirect payment intent:', redirectPaymentIntent);
                    // Clear cache so next order creates new PaymentIntent
                    clearCachedPaymentIntent(settings);
                    return {
                        type: emitResponse.responseTypes.SUCCESS,
                        meta: {
                            paymentMethodData: {
                                zionpe_payment_intent_id: redirectPaymentIntent,
                            },
                        },
                    };
                }

                // CRITICAL: Double-check billing before ANY payment processing
                if (!isBillingComplete(billing.billingAddress)) {
                    const missing = getMissingFields(billing.billingAddress);
                    console.log('[ZionPe] Blocking payment - missing fields:', missing);
                    return {
                        type: emitResponse.responseTypes.ERROR,
                        message: 'Please complete billing details: ' + missing.join(', '),
                    };
                }

                if (!stripe || !elements || !clientSecret) {
                    return {
                        type: emitResponse.responseTypes.ERROR,
                        message: 'Payment not ready. Please wait and try again.',
                    };
                }

                setIsProcessing(true);
                setError(null);

                try {
                    // Submit payment element (validates card)
                    const { error: submitError } = await elements.submit();
                    
                    if (submitError) {
                        setIsProcessing(false);
                        console.log('[ZionPe] Submit error:', submitError);
                        return {
                            type: emitResponse.responseTypes.ERROR,
                            message: submitError.message,
                        };
                    }

                    // Get fresh billing data
                    const billingAddr = billing.billingAddress || {};
                    
                    // Confirm payment
                    // IMPORTANT: Return URL must be checkout page (NOT order-received!)
                    // So we can verify payment status and handle failures properly.
                    // Use the CURRENT page — the checkout is not always at /checkout/.
                    const { error: confirmError, paymentIntent } = await stripe.confirmPayment({
                        elements,
                        clientSecret,
                        confirmParams: {
                            return_url: window.location.origin + window.location.pathname,
                            payment_method_data: {
                                billing_details: {
                                    name: (billingAddr.first_name + ' ' + billingAddr.last_name).trim(),
                                    email: billingAddr.email || '',
                                    phone: billingAddr.phone || '',
                                    address: {
                                        line1: billingAddr.address_1 || '',
                                        line2: billingAddr.address_2 || '',
                                        city: billingAddr.city || '',
                                        state: billingAddr.state || '',
                                        postal_code: billingAddr.postcode || '',
                                        country: billingAddr.country || '',
                                    },
                                },
                            },
                        },
                        redirect: 'if_required',
                    });

                    if (confirmError && window.ZionpeUI && window.ZionpeUI.isCancellation(confirmError)) {
                        setIsProcessing(false);
                        return {
                            type: emitResponse.responseTypes.ERROR,
                            message: window.ZionpeUI.CANCEL_MESSAGE,
                        };
                    }

                    if (confirmError) {
                        setIsProcessing(false);
                        console.log('[ZionPe] Confirm error:', confirmError);
                        return {
                            type: emitResponse.responseTypes.ERROR,
                            message: confirmError.message,
                        };
                    }

                    // Bank transfer leaves the intent in requires_action until the
                    // shopper actually sends the money. Closing Stripe's
                    // instructions dialog is not a commitment — placing the order
                    // there and then told someone who had just cancelled that
                    // their order was received. Ask, once, before committing.
                    const isBankTransfer =
                        paymentIntent &&
                        paymentIntent.next_action &&
                        paymentIntent.next_action.type === 'display_bank_transfer_instructions';

                    if (isBankTransfer) {
                        setIsProcessing(false);
                        const confirmed = window.ZionpeUI
                            ? await window.ZionpeUI.confirmBankTransfer()
                            : window.confirm('Have you made the bank transfer? Your order is placed only if you confirm.');
                        if (!confirmed) {
                            abandonIntent(settings, paymentIntent.id);
                            clearCachedPaymentIntent(settings);
                            return {
                                type: emitResponse.responseTypes.ERROR,
                                message: (window.ZionpeUI && window.ZionpeUI.CANCEL_MESSAGE) ||
                                    'No problem. Your order has not been placed, so you can choose another payment method.',
                            };
                        }
                        clearCachedPaymentIntent(settings);
                        return {
                            type: emitResponse.responseTypes.SUCCESS,
                            meta: {
                                paymentMethodData: {
                                    zionpe_payment_intent_id: paymentIntent.id,
                                },
                            },
                        };
                    }

                    // Same rule as the classic checkout: an intent left in
                    // requires_action or requires_payment_method means the
                    // shopper closed the bank window, not that they paid.
                    // Accepting requires_action here (my own change in 1.23.0)
                    // is what placed orders for cancelled Pay by Bank payments.
                    // requires_capture (1.27.0): a new card held for ZionPe's card check, finished by the store's server.
                    if (paymentIntent && (paymentIntent.status === 'succeeded' || paymentIntent.status === 'processing' || paymentIntent.status === 'requires_capture')) {
                        console.log('[ZionPe] Payment success:', paymentIntent.id);
                        // Clear cache so next order creates new PaymentIntent
                        clearCachedPaymentIntent(settings);
                        setIsProcessing(false);
                        return {
                            type: emitResponse.responseTypes.SUCCESS,
                            meta: {
                                paymentMethodData: {
                                    zionpe_payment_intent_id: paymentIntent.id,
                                },
                            },
                        };
                    }

                    // Anything else: no order, and the same calm sentence every
                    // cancelled payment gets.
                    setIsProcessing(false);
                    if (paymentIntent && paymentIntent.id) {
                        abandonIntent(settings, paymentIntent.id);
                    }
                    clearCachedPaymentIntent(settings);
                    return {
                        type: emitResponse.responseTypes.ERROR,
                        message: (window.ZionpeUI && window.ZionpeUI.CANCEL_MESSAGE) ||
                            'No problem. Your order has not been placed, so you can choose another payment method.',
                    };

                } catch (err) {
                    console.error('[ZionPe] Payment error:', err);
                    setIsProcessing(false);
                    return {
                        type: emitResponse.responseTypes.ERROR,
                        message: err.message || 'An error occurred.',
                    };
                }
            });

            return () => unsubscribe();
        }, [stripe, elements, clientSecret, billing.billingAddress, billingComplete, onPaymentSetup, emitResponse.responseTypes, redirectPaymentIntent]);

        // RENDER: Redirect status message (checking, failed, processing)
        if (redirectStatus !== 'none' && !redirectPaymentIntent) {
            const statusStyles = {
                checking: { bg: '#fff3e0', border: '#ff9800', color: '#e65100' },
                succeeded: { bg: '#e8f5e9', border: '#4caf50', color: '#2e7d32' },
                processing: { bg: '#fff3e0', border: '#ff9800', color: '#e65100' },
                failed: { bg: '#ffebee', border: '#f44336', color: '#c62828' },
            };
            const style = statusStyles[redirectStatus] || statusStyles.failed;
            
            return createElement('div', {
                style: {
                    padding: '20px',
                    backgroundColor: style.bg,
                    border: '1px solid ' + style.border,
                    borderRadius: '8px',
                    textAlign: 'center',
                },
            },
                createElement('p', {
                    style: { margin: '0', fontWeight: '600', color: style.color, fontSize: '14px' },
                }, redirectMessage)
            );
        }

        // RENDER: If we have a redirect payment intent, show success
        if (redirectPaymentIntent) {
            return createElement('div', {
                style: {
                    padding: '20px',
                    backgroundColor: '#e8f5e9',
                    border: '1px solid #4caf50',
                    borderRadius: '8px',
                    textAlign: 'center',
                },
            },
                createElement('p', {
                    style: {
                        margin: '0',
                        fontWeight: '600',
                        color: '#2e7d32',
                        fontSize: '14px',
                    },
                }, '✓ Bank payment confirmed - Click "Place Order" to complete')
            );
        }

        // RENDER: Show message if billing not complete
        if (!billingComplete) {
            return withPwz(createElement('div', {
                style: {
                    padding: '20px',
                    backgroundColor: '#fef3c7',
                    border: '1px solid #f59e0b',
                    borderRadius: '8px',
                    textAlign: 'center',
                },
            },
                createElement('p', {
                    style: {
                        margin: '0 0 8px 0',
                        fontWeight: '600',
                        color: '#92400e',
                        fontSize: '14px',
                    },
                }, '⚠️ Complete billing details first'),
                createElement('p', {
                    style: {
                        margin: '0',
                        color: '#a16207',
                        fontSize: '13px',
                    },
                }, 'Missing: ' + missingFields.join(', '))
            ));
        }

        // RENDER: Loading state
        if (isLoading) {
            return withPwz(createElement('div', {
                style: {
                    padding: '25px',
                    textAlign: 'center',
                    color: '#6b7280',
                },
            }, 'Loading payment form...'));
        }

        // RENDER: Error state
        if (error) {
            return withPwz(createElement('div', {
                style: {
                    padding: '15px',
                    backgroundColor: '#fee2e2',
                    border: '1px solid #fecaca',
                    borderRadius: '6px',
                    color: '#dc2626',
                    fontSize: '14px',
                },
            }, error));
        }

        // RENDER: Payment element
        return createElement('div', { className: 'zionpe-blocks-payment' },
            // A sandbox checkout has to look like one. Without this a merchant
            // who left the sandbox key in place would have a shop that takes
            // orders and never takes money, with nothing on the page saying so.
            settings.sandbox && createElement('div', {
                style: {
                    display: 'flex',
                    alignItems: 'center',
                    gap: '8px',
                    margin: '0 0 12px',
                    padding: '10px 12px',
                    border: '1px solid #f0c36d',
                    background: '#fff8e6',
                    borderRadius: '8px',
                    color: '#7a5b12',
                    fontSize: '13px',
                    lineHeight: 1.5,
                },
            },
                createElement('span', { style: { fontWeight: 700, letterSpacing: '.02em' } }, 'SANDBOX'),
                createElement('span', null, 'This checkout is in sandbox. No real card is charged and no money moves.')
            ),
            pwzBlock,
            createElement('div', {
                id: containerId,
                style: {
                    padding: '10px 0',
                    minHeight: '150px',
                },
            }),
            isProcessing && createElement('div', {
                style: {
                    textAlign: 'center',
                    padding: '15px',
                    color: '#6b7280',
                    backgroundColor: '#f3f4f6',
                    borderRadius: '6px',
                    marginTop: '10px',
                },
            }, '⏳ Processing payment...')
        );
    };

    /**
     * Label component
     */
    const ZionpeLabel = (props) => {
        const cfg = getSetting(((props && props.zionpeName) || 'zionpe') + '_data', {});
        const label = cfg.title || title;
        return createElement('span', {
            style: { display: 'flex', alignItems: 'center', gap: '8px' },
        }, decodeEntities(label));
    };

    /**
     * Register payment method
     */
    const registerZionpeMethod = (name) => {
        const cfg = getSetting(name + '_data', {});
        const label = cfg.title || title;
        registerPaymentMethod({
            name: name,
            label: createElement(ZionpeLabel, { zionpeName: name }),
            content: createElement(ZionpePaymentMethod, { zionpeName: name }),
            edit: createElement('div', null, label),
            canMakePayment: () => true,
            ariaLabel: label,
            supports: {
                features: cfg.supports || settings.supports || ['products'],
            },
        });
    };

    registerZionpeMethod('zionpe');

    // Methods the merchant promoted to their own WooCommerce row. Without this
    // they would vanish from a Blocks checkout entirely: the combined gateway
    // stops offering them and nothing else would register them.
    (settings.method_gateways || []).forEach(function (name) {
        if (name && name !== 'zionpe') {
            registerZionpeMethod(name);
        }
    });

})();
