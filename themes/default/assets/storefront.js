(() => {
  'use strict';
  const config = window.BareBonesStorefront || {};
  const text = config.text || {};
  // The base carries ?lang= in a further store language (e.g. /api/v1/storefront?lang=en): the action goes on the
  // path and the request's own parameters join the base's query instead of being glued after it.
  const apiUrl = (action, params = {}) => {
    const url = new URL(config.apiUrl || '/api/v1/storefront', window.location.href);
    url.pathname = `${url.pathname.replace(/\/+$/, '')}/${action}`;
    Object.entries(params).forEach(([name, value]) => url.searchParams.set(name, value));
    return url.href;
  };

  // R64: an error in one of the shop's own scripts is reported (file and line only — no message, no page URL), so
  // the merchant learns of a page the theme broke after an upgrade. Browser add-ons and foreign scripts are skipped.
  let clientErrorsLeft = 3;
  const reportClientError = (source, line) => {
    if (clientErrorsLeft <= 0 || typeof source !== 'string' || !Number.isInteger(line) || line < 1) return;
    let script;
    try { script = new URL(source, window.location.href); } catch { return; }
    if (script.origin !== window.location.origin || !/\.m?js$/.test(script.pathname)) return;
    clientErrorsLeft -= 1;
    const body = JSON.stringify({source: script.origin + script.pathname, line});
    try {
      const sent = navigator.sendBeacon && navigator.sendBeacon(apiUrl('client_error'), new Blob([body], {type: 'text/plain'}));
      if (!sent) fetch(apiUrl('client_error'), {method: 'POST', body, keepalive: true}).catch(() => {});
    } catch { /* reporting must never raise an error of its own */ }
  };
  window.addEventListener('error', (event) => {
    if (event instanceof ErrorEvent) reportClientError(event.filename, event.lineno);
  });
  window.addEventListener('unhandledrejection', (event) => {
    const stack = event.reason && typeof event.reason.stack === 'string' ? event.reason.stack : '';
    const frame = stack.match(/(https?:\/\/[^\s)]+?):(\d+):\d+/);
    if (frame) reportClientError(frame[1], Number(frame[2]));
  });

  function setTab(id) {
    document.querySelectorAll('[data-product-tab]').forEach((tab) => {
      const active = tab.dataset.productTab === id;
      tab.classList.toggle('active', active);
      tab.setAttribute('aria-selected', active ? 'true' : 'false');
    });
    document.querySelectorAll('.tab-content').forEach((content) => {
      content.classList.toggle('active', content.id === `tab-${id}`);
    });
  }

  function escapeHtml(value) {
    return String(value).replace(/[&<>"]/g, (character) => ({
      '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'
    })[character]);
  }

  // Amounts are in the cart's currency, written like the server's I18n::price (config.priceFormat from stores.json):
  // the browser's own currency format put "HUF 7,980" next to the page's "5 490 Ft".
  function formatCents(cents) {
    const format = config.priceFormat;
    const [whole, fraction] = (Math.abs(cents) / 100).toFixed(format.decimals).split('.');
    const number = `${cents < 0 ? '-' : ''}${whole.replace(/\B(?=(\d{3})+(?!\d))/g, format.thousands)}${fraction ? format.decimal + fraction : ''}`;
    return format.position === 'before' ? format.symbol + number : `${number} ${format.symbol}`;
  }

  // Goods after the discount: checkout prices free shipping thresholds and payment fees on this amount.
  function checkoutGoods(subtotal) {
    const discountElement = document.getElementById('checkout-discount');
    return Math.max(0, subtotal - (discountElement ? parseInt(discountElement.value || '0', 10) : 0));
  }

  // Each refresh supersedes the previous one: a response that arrives after a newer request started is dropped.
  let shippingRequest = 0;
  let paymentRequest = 0;

  async function fetchCheckoutJson(action, params) {
    const response = await fetch(apiUrl(action, params), {headers: {Accept: 'application/json'}});
    if (!response.ok) throw new Error(`HTTP ${response.status}`);
    return response.json();
  }

  // Integer cents carried by the rendered option (never re-parsed from the formatted, locale-dependent label).
  function optionCents(input) {
    const cents = input ? parseInt(input.dataset.priceCents || '', 10) : NaN;
    return Number.isFinite(cents) ? cents : 0;
  }

  function showCheckoutError(box, className, message) {
    box.innerHTML = `<div class="${className}" role="alert">${escapeHtml(message)}</div>`;
  }

  // The page's live region (storefront/shell): cart and wishlist results are announced, not only shown on a button.
  function announce(message) {
    const region = document.getElementById('storefront-flash');
    if (region) region.textContent = message || '';
  }

  // A theme may render several cart links (desktop header + mobile bar): every one must show the new count.
  // [data-cart-count] is an explicit count slot; .cart-badge[data-cart-badge] is a whole link that holds such a slot.
  function updateCartCount(count) {
    const value = String(count);
    document.querySelectorAll('.cart-icon').forEach((icon) => {
      if (icon.querySelector('.cart-badge, [data-cart-count]')) return;
      const badge = document.createElement('span');
      badge.className = 'cart-badge';
      icon.appendChild(badge);
    });
    document.querySelectorAll('.cart-badge:not([data-cart-badge]), [data-cart-count]').forEach((slot) => {
      slot.textContent = value;
    });
  }

  async function addToCart(productId, quantity, variantId, button) {
    const original = button.textContent;
    if (button.dataset.variantPicker && !variantId) {
      button.textContent = text.selectVariant;
      setTimeout(() => { button.textContent = original; }, 1600);
      return;
    }
    button.disabled = true;
    const form = new FormData();
    form.append('cart_action', 'add');
    form.append('product_id', productId);
    form.append('quantity', quantity || 1);
    if (variantId) form.append('variant_id', variantId);
    form.append('csrf_token', config.csrfToken || '');
    try {
      const response = await fetch(config.currentUrl || '', {
        method: 'POST', body: form, headers: {'X-Requested-With': 'XMLHttpRequest'}
      });
      const result = await response.json();
      if (!response.ok || !result.ok) {
        button.textContent = text[result.error] || text.cartError;
        announce(button.textContent);
        return;
      }
      // Above the stock or the per-line maximum the cart keeps less than asked: say how many it holds.
      button.textContent = result.clamped
        ? String(text.quantityClamped || '').replace('{count}', String(result.quantity))
        : text.added;
      announce(result.clamped ? button.textContent : '');
      updateCartCount(result.count);
    } catch {
      button.textContent = text.cartError;
      announce(text.cartError);
    } finally {
      setTimeout(() => { button.disabled = false; button.textContent = original; }, 1600);
    }
  }

  // R33: the billing fields are required only while "billing to another address" is ticked (hidden required fields
  // would block the submit), and the toggle tells assistive technology whether the fields are shown.
  function bindBillingToggle() {
    const toggle = document.querySelector('.checkout-billing-toggle input[name="billing_different"]');
    const box = document.getElementById('checkout-billing-fields');
    if (!toggle || !box) return;
    const sync = () => {
      toggle.setAttribute('aria-expanded', toggle.checked ? 'true' : 'false');
      box.querySelectorAll('input[name^="billing_"]').forEach((input) => { input.required = toggle.checked; });
    };
    toggle.addEventListener('change', sync);
    sync();
  }
  document.addEventListener('DOMContentLoaded', bindBillingToggle);

  function bindReviewForm() {
    const form = document.querySelector('[data-review-form]');
    if (!form) return;
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      const button = form.querySelector('[type="submit"]');
      const message = form.querySelector('[data-review-msg]');
      if (button) button.disabled = true;
      const data = Object.fromEntries(new FormData(form));
      const csrfToken = String(data.csrf_token || '');
      delete data.csrf_token;
      data.product_id = Number(data.product_id);
      data.rating = Number(data.rating);
      try {
        const response = await fetch(form.action, {
          method: 'POST',
          headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken},
          body: JSON.stringify(data)
        });
        const result = await response.json();
        if (result.ok) form.reset();
        if (message) {
          const errors = {duplicate_review: form.dataset.duplicateLabel, rate_limited: form.dataset.rateLimitedLabel};
          const error = errors[result.error] || (response.status === 429 ? form.dataset.rateLimitedLabel : '') || form.dataset.errorLabel;
          message.hidden = false;
          message.textContent = result.ok ? form.dataset.successLabel : error;
        }
      } catch {
        if (message) {
          message.hidden = false;
          message.textContent = form.dataset.errorLabel;
        }
      } finally {
        if (button) button.disabled = false;
      }
    });
  }

  // Packeta pick-up point widget (Admin → Shipping → Packeta): Packeta's map replaces the point list for the shipping
  // methods it serves. Its library loads on the first click only; when it cannot load, the list (if any) stays usable.
  let packetaLibrary = null;
  let packetaFailed = false;
  let packetaGroup = '';
  function loadPacketaLibrary(src) {
    if (window.Packeta && window.Packeta.Widget) return Promise.resolve();
    if (!packetaLibrary) {
      packetaLibrary = new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = src;
        script.async = true;
        script.onload = () => (window.Packeta && window.Packeta.Widget ? resolve() : reject(new Error('packeta')));
        script.onerror = () => reject(new Error('packeta'));
        document.head.appendChild(script);
      }).catch((error) => {
        packetaLibrary = null;
        throw error;
      });
    }
    return packetaLibrary;
  }

  // R71 (review round 30, low 16): the pick-up point block belongs to the methods that deliver to a point; under an
  // address delivery it is hidden (was: its label and refresh button stayed). Without JS it stays for the refresh button.
  function syncPickupBlock() {
    const block = document.getElementById('pickup-point');
    if (!block || block.dataset.pickupMethods === undefined) return;
    const checked = document.querySelector('form[data-checkout-form] input[name="shipping_method"]:checked');
    block.hidden = !!checked && !block.dataset.pickupMethods.split(' ').includes(checked.value);
  }

  function syncPacketaWidget() {
    syncPickupBlock();
    const box = document.querySelector('[data-packeta-widget]');
    if (!box) return;
    const checked = document.querySelector('form[data-checkout-form] input[name="shipping_method"]:checked');
    const active = !!checked && (box.dataset.methods || '').split(' ').includes(checked.value);
    box.hidden = !active;
    box.querySelectorAll('input[type="hidden"]').forEach((input) => { input.disabled = !active || packetaFailed; });
    ['checkout-pickup-point', 'checkout-pickup-search'].forEach((id) => {
      const field = document.getElementById(id);
      if (!field) return;
      field.hidden = active && !packetaFailed;
      field.disabled = field.hidden;
    });
  }

  function bindPacketaWidget() {
    const box = document.querySelector('[data-packeta-widget]');
    if (!box) return;
    const pointInput = box.querySelector('[data-packeta-point]');
    const labelInput = box.querySelector('[data-packeta-label]');
    const chosen = box.querySelector('[data-packeta-chosen]');
    let options = {};
    try {
      options = JSON.parse(box.dataset.options || '{}');
    } catch {
      options = {};
    }
    const show = (message, error) => {
      chosen.textContent = message;
      chosen.classList.toggle('pickup-widget-error', error);
    };
    box.querySelector('[data-packeta-pick]').addEventListener('click', async () => {
      try {
        await loadPacketaLibrary(box.dataset.library);
        packetaFailed = false;
      } catch {
        packetaFailed = true;
        syncPacketaWidget();
        show(box.dataset.failed || '', true);
        return;
      }
      syncPacketaWidget();
      window.Packeta.Widget.pick(box.dataset.apiKey, (point) => {
        if (!point) return; // closed without a choice
        // A point that cannot take parcels now (vacation, full, closing) or of another carrier is not taken.
        if (point.error || (point.pickupPointType && point.pickupPointType !== 'internal')) {
          show(box.dataset.refused || '', true);
          return;
        }
        const place = [point.street, [point.zip, point.city].filter(Boolean).join(' ')].filter(Boolean).join(', ');
        const label = [point.name, place].filter(Boolean).join(' — ');
        pointInput.value = String(point.id);
        labelInput.value = label;
        show(label, false);
        // R68 (review round 27, low): a Z-BOX may refuse cash on delivery, so the payment methods follow the chosen point
        // (the order checks the point again).
        packetaGroup = point.group === 'zbox' ? 'zbox' : '';
        refreshCheckoutPayments();
      }, options);
    });
    document.addEventListener('change', (event) => {
      if (event.target && event.target.name === 'shipping_method') syncPacketaWidget();
    });
    syncPacketaWidget();
  }

  async function refreshCheckoutPayments(shippingMethod, userChange = false) {
    syncPacketaWidget();
    const country = document.getElementById('checkout-country');
    const box = document.getElementById('payment-options');
    const subtotalElement = document.getElementById('checkout-subtotal');
    if (!country || !box || !subtotalElement) return;
    const request = ++paymentRequest;
    const subtotal = parseInt(subtotalElement.value || '0', 10);
    const checkedShipping = document.querySelector('input[name="shipping_method"]:checked');
    const selectedShipping = shippingMethod || (checkedShipping ? checkedShipping.value : '');
    const shippingPrice = optionCents(checkedShipping);
    if (!selectedShipping) {
      box.innerHTML = `<div class="payment-empty">${escapeHtml(text.selectShipping)}</div>`;
      showInvoiceLimit(box, '');
      // R73 (review round 31, low 18): goods to send and no delivery method is "—", as the server renders it (was: "Free shipping").
      // A download-only order (no address required) has no delivery and stays "free".
      const street = document.getElementById('checkout-street');
      updateCheckoutTotal(street && street.required ? null : shippingPrice, 0, subtotal);
      return;
    }
    const previous = box.querySelector('input[name="payment"]:checked');
    const previousCode = previous ? previous.value : '';
    box.innerHTML = `<div class="payment-loading" role="status">${escapeHtml(text.paymentLoading)}</div>`;
    const params = {
      country: country.value, currency: config.currency,
      amount: String(checkoutGoods(subtotal) + shippingPrice), shipping: String(shippingPrice),
      shipping_method: selectedShipping, vat_id: checkoutVatId(), company: checkoutCompany(), billing_country: checkoutBillingCountry(), residence_country: checkoutResidence()
    };
    const packetaBox = document.querySelector('[data-packeta-widget]');
    if (packetaGroup && packetaBox && !packetaBox.hidden) params.pickup_group = packetaGroup;
    let result;
    try {
      result = await fetchCheckoutJson('payment_methods', params);
    } catch {
      if (request === paymentRequest) showCheckoutError(box, 'payment-error', text.paymentError || text.paymentUnavailable);
      return;
    }
    if (request !== paymentRequest) return;
    // Pickup can change the goods VAT too; only a buyer change should trigger a server re-price.
    if (userChange === true && repriceCheckout(result.vat_scenario, undefined, result.vat_id_notice)) return;
    showInvoiceLimit(box, result.invoice_over_limit || '');
    const methods = Array.isArray(result.methods) ? result.methods : [];
    if (!methods.length) {
      box.innerHTML = `<div class="payment-empty">${escapeHtml(result.unavailable || text.paymentUnavailable)}</div>`;
      updateCheckoutTotal(shippingPrice, 0, subtotal);
      return;
    }
    box.innerHTML = '';
    const selectedIndex = Math.max(0, methods.findIndex((method) => (method.code || '') === previousCode));
    // Shipping the order charges with this method (cash on delivery adds the carrier's COD surcharge).
    const methodShipping = (method) => {
      const cents = parseInt(method.shipping, 10);
      return Number.isFinite(cents) ? cents : shippingPrice;
    };
    methods.forEach((method, index) => {
      const label = document.createElement('label');
      label.className = 'payment-option';
      const fee = parseInt(method.fee || 0, 10);
      label.innerHTML = `<span><input type="radio" name="payment" value="${escapeHtml(method.code || '')}" ${index === selectedIndex ? 'checked' : ''}${method.requires_online ? ' data-online' : ''}> ${escapeHtml(method.label || method.code || '')}${method.description ? `<small>${escapeHtml(method.description)}</small>` : ''}</span> <strong>${fee === 0 ? escapeHtml(text.free) : formatCents(fee)}</strong>`;
      label.querySelector('input').addEventListener('change', () => updateCheckoutTotal(methodShipping(method), fee, subtotal));
      box.appendChild(label);
    });
    updateCheckoutTotal(methodShipping(methods[selectedIndex]), parseInt(methods[selectedIndex].fee || 0, 10), subtotal);
  }

  // R73 (review round 31, low 21): why purchase on invoice is not offered (the company's credit limit), kept in step with
  // the payment methods as the server-rendered page shows it; '' hides it.
  function showInvoiceLimit(box, notice) {
    let note = document.querySelector('.checkout-invoice-limit');
    if (!note && notice) {
      note = document.createElement('p');
      note.className = 'checkout-invoice-limit';
      note.setAttribute('role', 'status');
      box.insertAdjacentElement('afterend', note);
    }
    if (!note) return;
    note.textContent = notice;
    note.hidden = !notice;
  }

  // Buyer VAT ID the order would use: the checkout takes it only together with a company name.
  function checkoutVatId() {
    const vatId = document.getElementById('checkout-vat-id');
    const company = document.getElementById('checkout-company');
    return vatId && (!company || company.value.trim() !== '') ? vatId.value.trim() : '';
  }

  // Company the VAT ID is checked against (VIES holder name), as the order sends it.
  function checkoutCompany() {
    const company = document.getElementById('checkout-company');
    return company ? company.value.trim() : '';
  }

  // Billing country the order would use (a download is taxed there): only when billed to another address.
  function checkoutBillingCountry() {
    const toggle = document.querySelector('form[data-checkout-form] input[name="billing_different"]');
    const select = document.getElementById('checkout-billing-country');
    return toggle && toggle.checked && select ? select.value : '';
  }

  // R39: the country of residence declared for the e-books' VAT (offered when billing and delivery countries differ).
  function checkoutResidence() {
    const select = document.getElementById('checkout-residence');
    return select ? select.value : '';
  }

  // Another VAT scenario (export, reverse charge) re-prices the whole order: let the server re-render it. R37: so does
  // another rate within OSS when the store keeps the net abroad (AT 20 % → HU 27 %): the goods cost another gross.
  // R66: so does another VAT ID warning in the same scenario (a domestic IČ DPH VIES calls invalid), which the page
  // showed only after a submit; a theme without data-vat-id-notice keeps the old behaviour.
  function repriceCheckout(scenario, goodsSubtotal, vatIdNotice) {
    const subtotalElement = document.getElementById('checkout-subtotal');
    const rendered = subtotalElement ? subtotalElement.dataset.vatScenario : '';
    const otherGoods = Number.isInteger(goodsSubtotal) && subtotalElement && goodsSubtotal !== parseInt(subtotalElement.value || '0', 10);
    const renderedNotice = subtotalElement ? subtotalElement.dataset.vatIdNotice : undefined;
    const otherNotice = typeof vatIdNotice === 'string' && typeof renderedNotice === 'string' && vatIdNotice !== renderedNotice;
    if (!rendered || !scenario || (rendered === scenario && !otherGoods && !otherNotice)) return false;
    const button = document.querySelector('form[data-checkout-form] [name="checkout_refresh"]');
    if (!button) return false;
    submitCheckoutRefresh(button);
    return true;
  }

  // R34: a server re-price reloads the form; the field the buyer just changed gets the focus back (ticked consents are
  // kept by the server).
  const checkoutFocusKey = 'bbe-checkout-focus';
  function submitCheckoutRefresh(button) {
    const active = document.activeElement;
    const name = active && active.form === button.form ? active.getAttribute('name') : '';
    try {
      if (name) sessionStorage.setItem(checkoutFocusKey, name);
    } catch {
      // storage unavailable: the reload just starts at the top
    }
    button.form.requestSubmit(button);
  }

  function restoreCheckoutFocus() {
    let name = null;
    try {
      name = sessionStorage.getItem(checkoutFocusKey);
      sessionStorage.removeItem(checkoutFocusKey);
    } catch {
      return;
    }
    const form = document.querySelector('form[data-checkout-form]');
    const field = form && name ? Array.from(form.elements).find((element) => element.getAttribute('name') === name) : null;
    if (field) field.focus();
  }

  async function refreshCheckoutShipping(userChange) {
    const country = document.getElementById('checkout-country');
    const box = document.getElementById('shipping-options');
    const summaryShipping = document.getElementById('summary-shipping');
    const subtotalElement = document.getElementById('checkout-subtotal');
    if (!country || !box || !summaryShipping || !subtotalElement) return;
    const request = ++shippingRequest;
    paymentRequest++; // payment options of the previous shipping choice are stale as well
    const subtotal = parseInt(subtotalElement.value || '0', 10);
    // The rendered options stay until new rates arrive: a failed request only adds a notice above them.
    box.querySelectorAll('.shipping-loading, .shipping-error').forEach((node) => node.remove());
    box.insertAdjacentHTML('afterbegin', `<div class="shipping-loading" role="status">${escapeHtml(text.shippingLoading)}</div>`);
    const params = {country: country.value, subtotal: String(checkoutGoods(subtotal)), vat_id: checkoutVatId(), company: checkoutCompany(), billing_country: checkoutBillingCountry(), residence_country: checkoutResidence()};
    let result;
    try {
      result = await fetchCheckoutJson('shipping_rates', params);
    } catch {
      if (request !== shippingRequest) return;
      box.querySelectorAll('.shipping-loading').forEach((node) => node.remove());
      box.insertAdjacentHTML('afterbegin', `<div class="shipping-error shipping-notice" role="alert">${escapeHtml(text.shippingError || text.shippingUnavailable)}</div>`);
      return;
    }
    if (request !== shippingRequest) return;
    if (userChange === true && repriceCheckout(result.vat_scenario, result.goods_subtotal, result.vat_id_notice)) return;
    const methods = Array.isArray(result.methods) ? result.methods : [];
    const freeHint = document.getElementById('free-shipping-hint');
    if (freeHint) {
      freeHint.textContent = result.free_shipping_hint || '';
      freeHint.hidden = !result.free_shipping_hint;
    }
    if (!methods.length) {
      box.innerHTML = `<div class="shipping-empty">${escapeHtml(text.shippingUnavailable)}</div>`;
      summaryShipping.textContent = '—';
      await refreshCheckoutPayments('');
      return;
    }
    // Keep the choice on screen when the rates arrive — the server-rendered one (e.g. after applying a coupon) or one
    // the shopper picked while they were loading; fall back to the first rate.
    const previous = box.querySelector('input[name="shipping_method"]:checked');
    const previousCode = previous ? previous.value : '';
    box.innerHTML = '';
    const selectedIndex = Math.max(0, methods.findIndex((method) => (method.method_code || method.key || '') === previousCode));
    methods.forEach((method, index) => {
      const label = document.createElement('label');
      label.className = 'shipping-option';
      const methodCode = method.method_code || method.key || '';
      const price = parseInt(method.price || 0, 10);
      label.innerHTML = `<span><input type="radio" name="shipping_method" value="${escapeHtml(methodCode)}" data-price-cents="${price}" ${index === selectedIndex ? 'checked' : ''}> ${escapeHtml(method.label || methodCode)}<small>${escapeHtml(method.delivery_label || '')}</small></span> <strong>${price === 0 ? escapeHtml(text.freeShipping || text.free) : formatCents(price)}</strong>`;
      label.querySelector('input').addEventListener('change', () => refreshCheckoutPayments(methodCode, true));
      box.appendChild(label);
    });
    await refreshCheckoutPayments(methods[selectedIndex].method_code || methods[selectedIndex].key || '');
  }

  function updateCheckoutTotal(deliveryPrice, paymentFee, subtotal) {
    // R49 (review round 19, low): free shipping reads "Free shipping" as the server renders it (was: "0,00 €").
    // R73 (low 18): null — no delivery method — reads "—".
    const shipping = deliveryPrice === null ? 0 : deliveryPrice;
    document.getElementById('summary-shipping').textContent = deliveryPrice === null ? '—' : (shipping === 0 ? (text.freeShipping || text.free) : formatCents(shipping));
    const payment = document.getElementById('summary-payment');
    if (payment) payment.textContent = paymentFee === 0 ? text.free : formatCents(paymentFee);
    const discountElement = document.getElementById('checkout-discount');
    const discount = discountElement ? parseInt(discountElement.value || '0', 10) : 0;
    document.getElementById('summary-total').textContent = formatCents(subtotal - discount + shipping + paymentFee);
    quoteCheckoutTotal(subtotal - discount + shipping + paymentFee);
  }

  // R49 (review round 19, finding 2): the order posts the total on screen (quoted_total), as the no-JS form does in its
  // <noscript>; a server total that differs (a price changed, the OSS threshold passed) is shown again, not charged.
  function quoteCheckoutTotal(cents) {
    const form = document.querySelector('form[data-checkout-form]');
    if (!form || !Number.isInteger(cents)) return;
    let input = form.querySelector('input[name="quoted_total"][data-js-quote]');
    if (!input) {
      input = document.createElement('input');
      input.type = 'hidden';
      input.name = 'quoted_total';
      input.dataset.jsQuote = '1';
      form.appendChild(input);
    }
    input.value = String(cents);
  }

  function setConsentCookie(categories) {
    const base = config.baseUrl || '';
    document.cookie = `cc_v1=${encodeURIComponent(JSON.stringify(categories))};path=${base || '/'};max-age=31536000;SameSite=Lax`;
  }

  function saveConsent(categories, method) {
    const banner = document.getElementById('cc-banner');
    setConsentCookie(categories);
    const form = new FormData();
    form.append('necessary', categories.necessary ? 1 : 0);
    form.append('analytics', categories.analytics ? 1 : 0);
    form.append('marketing', categories.marketing ? 1 : 0);
    form.append('method', method);
    form.append('csrf_token', config.csrfToken || '');
    fetch(apiUrl('cookie_consent'), {method: 'POST', body: form}).catch(() => {});
    if (banner) banner.remove();
  }

  function addFromButton(cartButton) {
    const quantityInput = cartButton.dataset.quantityInput ? document.getElementById(cartButton.dataset.quantityInput) : null;
    const variant = cartButton.dataset.variantPicker
      ? document.querySelector(`[name="variant-${cartButton.dataset.variantPicker}"]:checked`)
      : null;
    addToCart(cartButton.dataset.productId, quantityInput ? quantityInput.value : cartButton.dataset.quantity, variant ? variant.value : '', cartButton);
  }

  // Add-to-cart buttons submit a real form (works without JS); with JS the submit stays on the page.
  document.addEventListener('submit', (event) => {
    const cartButton = event.target.querySelector('[data-storefront-action="cart-add"]');
    if (!cartButton) return;
    event.preventDefault();
    addFromButton(cartButton);
  });

  document.addEventListener('click', (event) => {
    // A theme override that still renders a formless type="button" add-to-cart button keeps working.
    const cartButton = event.target.closest('[data-storefront-action="cart-add"]');
    if (cartButton && !cartButton.form) {
      addFromButton(cartButton);
      return;
    }
    const tab = event.target.closest('[data-product-tab]');
    if (tab) setTab(tab.dataset.productTab);
  });

  // data-submit-on-change (WCAG 3.2.2): a select submits on a pointer choice, not on every arrow key —
  // keyboard users press Enter or the visible submit button; a quantity field submits once typing pauses.
  let keyboardSelect = null;
  let submitTimer = 0;
  document.addEventListener('keydown', (event) => {
    const select = event.target.closest && event.target.closest('select[data-submit-on-change]');
    if (!select) return;
    if (event.key === 'Enter' && select.form) {
      event.preventDefault();
      select.form.requestSubmit();
    } else if (event.key !== 'Tab') {
      keyboardSelect = select;
    }
  });
  document.addEventListener('pointerdown', () => { keyboardSelect = null; });
  document.addEventListener('input', (event) => {
    if (event.target.closest('input[data-submit-on-change]')) clearTimeout(submitTimer);
  });

  document.addEventListener('change', (event) => {
    const variant = event.target.closest('[data-variant-picker] input[type="radio"]');
    if (variant) {
      const detail = variant.closest('.product-detail');
      const price = detail ? detail.querySelector('[data-product-price]') : null;
      const availability = detail ? detail.querySelector('[data-product-availability]') : null;
      if (price) price.textContent = variant.dataset.price || '';
      if (availability) availability.textContent = variant.dataset.availability || '';
    }
    const control = event.target.closest('[data-submit-on-change]');
    if (!control || !control.form) return;
    clearTimeout(submitTimer);
    if (control.tagName !== 'SELECT') submitTimer = setTimeout(() => control.form.requestSubmit(), 800);
    else if (keyboardSelect !== control) control.form.requestSubmit();
  });

  document.addEventListener('submit', (event) => {
    const form = event.target.closest('form[data-confirm]');
    if (form && !window.confirm(form.dataset.confirm)) event.preventDefault();
  });

  // One order per click: lock the checkout button while the POST (and the gateway redirect) runs.
  document.addEventListener('submit', (event) => {
    const form = event.target.closest('form[data-checkout-form]');
    if (!form || event.defaultPrevented) return;
    // Applying a coupon or a saved address only refills the form; it must not lock the order button.
    if (event.submitter && ['coupon_action', 'address_action', 'checkout_refresh'].includes(event.submitter.name)) return;
    const button = form.querySelector('button.btn-checkout');
    if (!button) return;
    if (form.dataset.submitting === '1') {
      event.preventDefault();
      return;
    }
    form.dataset.submitting = '1';
    if (!button.dataset.label) button.dataset.label = button.textContent;
    const online = form.querySelector('input[name="payment"]:checked[data-online]');
    button.textContent = (online ? form.dataset.redirectingLabel : form.dataset.submittingLabel) || button.textContent;
    button.setAttribute('aria-busy', 'true');
    setTimeout(() => { button.disabled = true; }, 0);
  });

  // Back from the gateway restores the page from bfcache: unlock the button again.
  window.addEventListener('pageshow', () => {
    document.querySelectorAll('form[data-checkout-form]').forEach((form) => {
      const button = form.querySelector('button.btn-checkout');
      delete form.dataset.submitting;
      if (!button) return;
      button.disabled = false;
      button.removeAttribute('aria-busy');
      if (button.dataset.label) button.textContent = button.dataset.label;
    });
  });

  // Subcategory menus are <details> (tap/keyboard/no-JS). JS adds hover on mouse devices, one open menu,
  // Escape to close back to the toggle and closing on an outside click.
  function bindCategoryMenus() {
    const menus = [...document.querySelectorAll('.header-nav .nav-sub')];
    if (!menus.length) return;
    const closeOthers = (keep) => menus.forEach((menu) => { if (menu !== keep) menu.open = false; });
    const hover = window.matchMedia('(hover: hover) and (pointer: fine)');
    menus.forEach((menu) => {
      const item = menu.closest('.nav-item');
      menu.addEventListener('toggle', () => { if (menu.open) closeOthers(menu); });
      // A menu opened by hovering stays open when the caret is then clicked; it closes when the mouse leaves.
      item.addEventListener('mouseenter', () => {
        if (!hover.matches || menu.open) return;
        menu.open = true;
        menu.dataset.hoverOpen = '1';
      });
      item.addEventListener('mouseleave', () => {
        if (menu.dataset.hoverOpen !== '1') return;
        delete menu.dataset.hoverOpen;
        if (!menu.contains(document.activeElement)) menu.open = false;
      });
      menu.querySelector('summary').addEventListener('click', (event) => {
        if (menu.dataset.hoverOpen !== '1') return;
        event.preventDefault();
        delete menu.dataset.hoverOpen;
      });
      menu.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || !menu.open) return;
        menu.open = false;
        menu.querySelector('summary').focus();
      });
    });
    document.addEventListener('click', (event) => {
      if (!event.target.closest('.header-nav .nav-item')) closeOthers(null);
    });
  }

  // Search suggestions as an ARIA combobox: arrows move through the list, Enter opens the highlighted product,
  // Escape closes. Built with textContent and same-origin links only; without JS the form submits as before.
  function bindSearchSuggest(input, index) {
    const form = input.form;
    if (!form) return;
    const list = document.createElement('ul');
    list.id = `search-suggest-${index}`;
    list.className = 'search-suggestions';
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-label', input.dataset.searchSuggest || '');
    list.hidden = true;
    form.classList.add('search-suggest-host');
    input.insertAdjacentElement('afterend', list);
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-controls', list.id);
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('autocomplete', 'off');
    let timer = 0;
    let request = 0;
    let active = -1;
    const options = () => [...list.querySelectorAll('[role="option"]')];
    const close = () => {
      list.hidden = true;
      list.replaceChildren();
      active = -1;
      input.setAttribute('aria-expanded', 'false');
      input.removeAttribute('aria-activedescendant');
    };
    const highlight = (next) => {
      const items = options();
      if (!items.length) return;
      active = (next + items.length) % items.length;
      items.forEach((item, position) => item.setAttribute('aria-selected', position === active ? 'true' : 'false'));
      input.setAttribute('aria-activedescendant', items[active].id);
    };
    const show = (suggestions) => {
      list.replaceChildren();
      active = -1;
      suggestions.forEach((suggestion) => {
        let url;
        try { url = new URL(String(suggestion.url || ''), window.location.href); } catch { return; }
        if (url.origin !== window.location.origin || !suggestion.name) return;
        // An option must not contain a link (nested-interactive); it carries its target instead.
        const option = document.createElement('li');
        option.id = `${list.id}-${list.children.length}`;
        option.className = 'search-suggestion';
        option.setAttribute('role', 'option');
        option.setAttribute('aria-selected', 'false');
        option.dataset.href = url.href;
        option.textContent = String(suggestion.name);
        list.appendChild(option);
      });
      list.hidden = list.children.length === 0;
      input.setAttribute('aria-expanded', list.hidden ? 'false' : 'true');
      input.removeAttribute('aria-activedescendant');
    };
    input.addEventListener('input', () => {
      clearTimeout(timer);
      const query = input.value.trim();
      if (query.length < 2) { request++; close(); return; }
      timer = setTimeout(async () => {
        const mine = ++request;
        try {
          const response = await fetch(apiUrl('search_suggest', {q: query}), {headers: {Accept: 'application/json'}});
          const result = response.ok ? await response.json() : [];
          if (mine === request) show(Array.isArray(result) ? result : []);
        } catch {
          if (mine === request) close();
        }
      }, 250);
    });
    input.addEventListener('keydown', (event) => {
      if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        if (list.hidden) return;
        event.preventDefault();
        highlight(active + (event.key === 'ArrowDown' ? 1 : -1));
      } else if (event.key === 'Enter' && !list.hidden && active >= 0) {
        event.preventDefault();
        window.location.assign(options()[active].dataset.href);
      } else if (event.key === 'Escape' && !list.hidden) {
        event.preventDefault();
        close();
      }
    });
    // Close after focus leaves; mousedown on an option keeps focus so its click still lands.
    list.addEventListener('mousedown', (event) => event.preventDefault());
    list.addEventListener('click', (event) => {
      const option = event.target.closest('[role="option"]');
      if (option) window.location.assign(option.dataset.href);
    });
    input.addEventListener('blur', close);
  }

  document.addEventListener('DOMContentLoaded', () => {
    bindReviewForm();
    bindCategoryMenus();
    document.querySelectorAll('input[data-search-suggest]').forEach(bindSearchSuggest);
    const country = document.getElementById('checkout-country');
    if (country) country.addEventListener('change', () => refreshCheckoutShipping(true));
    ['checkout-vat-id', 'checkout-company'].forEach((id) => {
      const field = document.getElementById(id);
      if (field && country) field.addEventListener('change', () => refreshCheckoutShipping(true));
    });
    // A download is taxed in the billing country (R33): another one may change the rate within one scenario (OSS AT
    // vs DE), so the server re-prices the form.
    const subtotalInput = document.getElementById('checkout-subtotal');
    if (subtotalInput && subtotalInput.dataset.billingReprices === '1') {
      const refresh = document.querySelector('form[data-checkout-form] [name="checkout_refresh"]');
      let billingTimer = 0;
      const reprice = () => {
        clearTimeout(billingTimer);
        billingTimer = 0;
        if (refresh) submitCheckoutRefresh(refresh);
      };
      const toggle = document.querySelector('form[data-checkout-form] input[name="billing_different"]');
      if (toggle) toggle.addEventListener('change', reprice);
      // R35 (low): every arrow key in the country list fires "change"; re-price once the buyer stops (or leaves the list).
      const billingCountry = document.getElementById('checkout-billing-country');
      if (billingCountry) {
        billingCountry.addEventListener('change', () => {
          clearTimeout(billingTimer);
          billingTimer = setTimeout(reprice, 1000);
        });
        billingCountry.addEventListener('blur', () => { if (billingTimer) reprice(); });
      }
      // R39: the country of residence the buyer declares decides the e-books' VAT when billing and delivery differ.
      const residence = document.getElementById('checkout-residence');
      if (residence) residence.addEventListener('change', reprice);
    }
    bindPacketaWidget();
    document.addEventListener('change', (event) => {
      if (event.target && event.target.name === 'shipping_method') syncPickupBlock();
    });
    syncPickupBlock();
    restoreCheckoutFocus();
    const renderedTotal = document.getElementById('checkout-total');
    if (renderedTotal && renderedTotal.value !== '') quoteCheckoutTotal(parseInt(renderedTotal.value, 10));
    if (document.getElementById('shipping-options')) refreshCheckoutShipping();

    const banner = document.getElementById('cc-banner');
    if (!banner) return;
    // The banner is a real form (account.php cookie_consent) so it closes without JS; with JS it is saved in place.
    banner.addEventListener('submit', (event) => {
      event.preventDefault();
      const method = event.submitter ? event.submitter.value : 'preferences';
      saveConsent({
        necessary: true,
        analytics: method === 'banner_accept_all' || (method === 'preferences' && document.getElementById('cc-ana').checked),
        marketing: method === 'banner_accept_all' || (method === 'preferences' && document.getElementById('cc-mkt').checked)
      }, method);
    });
    const prefsToggle = document.getElementById('cc-prefs-toggle');
    prefsToggle.hidden = false;
    prefsToggle.addEventListener('click', () => {
      banner.classList.add('show-prefs');
      document.getElementById('cc-accept').hidden = true;
      document.getElementById('cc-reject').hidden = true;
      document.getElementById('cc-save').hidden = false;
    });
  });
})();
