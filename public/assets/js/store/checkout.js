/* Checkout and order tracking. Both live inside the "store" component from store.js. */
(() => {
  if (window.usfmsCheckout) return;
  window.usfmsCheckout = true;
  const DETAILS = 'usfms-details'; // kept for this browser tab only, because they are personal
  const read = (key) => { try { return JSON.parse(sessionStorage.getItem(key)) || {}; } catch { return {}; } };
  const pickAddress = (address) => (address ? { postcode: address.postcode, address_line1: address.address_line1, address_line2: address.address_line2 || '', town: address.town, delivery_notes: address.delivery_notes || '' } : {});
  const POSTCODE = /^[a-z]{1,2}\d[a-z\d]?\s*\d[a-z]{2}$/i;
  const SERVICE = 'usfms-service'; // survives a trip back to the menu, and is forgotten once the order is sent
  // What they typed before, unless they have since searched for shops near another postcode.
  const startForm = (config) => {
    const saved = read(`${DETAILS}:${config.customer?.id ?? 'guest'}`);
    const known = config.addresses.find((address) => address.postcode === config.postcode) || (config.postcode ? null : config.addresses[0]);
    const place = { postcode: config.postcode || '', address_line1: '', address_line2: '', town: '', delivery_notes: '', ...pickAddress(known) };
    const moved = config.postcode && saved.searched !== config.postcode;
    return { name: config.customer?.name ?? '', phone: config.customer?.phone ?? '', email: config.customer?.email ?? '', notes: '', ...place, ...saved.form, ...(moved ? place : {}) };
  };
  let stripeScript;
  const loadStripe = () => stripeScript ??= new Promise((resolve, reject) => {
    document.head.append(Object.assign(document.createElement('script'), {
      src: 'https://js.stripe.com/v3/', onload: resolve, onerror: () => { stripeScript = null; reject(new Error('stripe')); },
    }));
  });

  document.addEventListener('alpine:init', () => {
    Alpine.data('checkout', (config) => ({
      config,
      // Kept apart per login, so one person's details never appear for the next.
      detailsKey: `${DETAILS}:${config.customer?.id ?? 'guest'}`,
      form: startForm(config),
      service: null, // 'delivery' or 'collection' once the customer has chosen
      quote: null, // the delivery fee and minimum for form.postcode
      checking: false,
      checkTurn: 0,
      addresses: config.addresses,
      promo: null,
      promoCode: '',
      promoBusy: false,
      usePoints: false,
      errors: {},
      payment: config.gateway ? 'card' : 'in_person',
      tip: 0,
      otherTip: '',
      problem: '',
      stale: false,
      busy: false,
      cardReady: false,
      cardFailed: false,

      init() {
        this.$watch('form', (form) => sessionStorage.setItem(this.detailsKey, JSON.stringify({ form, searched: config.postcode })));
        for (const changed of ['service', 'quote']) this.$watch(changed, () => this.updateAmount());
        const before = sessionStorage.getItem(SERVICE)?.split(':');
        if (Number(before?.[0]) === config.shop_id && this.shop[before[1]]?.open) this.pick(before[1]);
        this.$watch('promo', () => this.updateAmount());
        this.$watch('usePoints', () => this.updateAmount());
        this.$watch('payment', () => this.updateAmount());
        this.$watch('tip', () => this.updateAmount());
        this.$watch('cart', () => { this.updateAmount(); this.mountCard(); });
      },
      destroy() { if (this.cardElement) Alpine.raw(this.cardElement).destroy(); },

      // ---- Delivery or pickup ----
      pick(service) {
        this.service = service;
        sessionStorage.setItem(SERVICE, `${config.shop_id}:${service}`);
        if (config.gateway && !config.in_person[service]) this.payment = 'card';
        if (service === 'delivery' && !this.quote) this.checkPostcode();
        this.$nextTick(() => this.mountCard());
      },
      optionText(service) {
        const { on, open, minutes, text } = this.shop[service];
        if (!on) return `No ${service === 'delivery' ? 'delivery' : 'pickup'} from this shop`;
        return open ? `${service === 'delivery' ? 'With you' : 'Ready'} in about ${minutes} minutes` : text;
      },
      postcodeTyped() {
        this.checkTurn += 1; // an answer for the old postcode no longer counts
        this.quote = null;
        this.checking = false;
        clearTimeout(this.checkTimer);
        if (POSTCODE.test(this.form.postcode.trim())) this.checkTimer = setTimeout(() => this.checkPostcode(), 500);
      },
      async checkPostcode() {
        clearTimeout(this.checkTimer);
        if (this.quote || this.checking || !this.form.postcode.trim()) return;
        const turn = this.checkTurn += 1;
        this.checking = true;
        delete this.errors.postcode;
        try {
          const quote = await window.usfmsStore.post(config.delivery_url, { shop_id: config.shop_id, postcode: this.form.postcode }, this.csrf);
          if (turn !== this.checkTurn) return;
          this.form.postcode = quote.postcode;
          this.quote = quote;
        } catch (error) {
          if (turn !== this.checkTurn) return;
          this.errors.postcode = error.message;
        }
        this.checking = false;
      },
      deliveryText() {
        if (this.checking) return 'Checking your postcode...';
        if (!this.quote) return this.errors.postcode ? '' : 'Enter your postcode to see the delivery fee.';
        const { fee, min_order: minimum } = this.quote;
        return `${fee ? `${window.usfmsStore.money(fee)} delivery` : 'Free delivery'}${minimum ? `, minimum order ${window.usfmsStore.money(minimum)}` : ''}.`;
      },
      fee() { return this.service === 'delivery' ? this.quote?.fee || 0 : 0; },
      shortBy() { return this.service === 'delivery' && this.quote ? Math.max(0, this.quote.min_order - this.subtotal()) : 0; },
      isOpen() { return Boolean(this.service && this.shop[this.service].open); },

      async mountCard() {
        if (config.gateway !== 'stripe' || !this.service || !this.cart.length || this.elements || this.mounting) return;
        this.mounting = true;
        try { await loadStripe(); } catch { this.mounting = false; this.problem = 'The card form could not load. Check your connection, then reload this page.'; this.stale = true; return; }
        const style = getComputedStyle(document.body);
        const css = (name) => style.getPropertyValue(name).trim();
        // Not reactive: Alpine must not wrap Stripe's own objects.
        this.stripe = Alpine.raw(window.Stripe(config.public_key));
        this.elements = Alpine.raw(this.stripe.elements({
          mode: 'payment', currency: 'gbp', amount: this.amount(), captureMethod: 'manual', paymentMethodTypes: ['card'], locale: 'en-GB',
          appearance: { variables: { colorPrimary: css('--brand'), colorText: css('--text'), colorBackground: css('--field'), borderRadius: css('--radius'), fontSizeBase: '16px' } },
        }));
        this.cardElement = Alpine.raw(this.elements.create('payment', { layout: 'tabs', wallets: { link: 'never' } }));
        this.cardElement.on('ready', () => { this.cardReady = !this.cardFailed; });
        // For example a mistake in the shop's keys, which would otherwise leave an empty box.
        this.cardElement.on('loaderror', () => { this.cardFailed = true; this.cardReady = false; });
        this.cardElement.mount(this.$refs.card);
      },
      useAddress(address) { Object.assign(this.form, pickAddress(address)); this.errors = {}; this.postcodeTyped(); this.checkPostcode(); },

      // ---- Money off. The same sum as OnlineOrderService::discount(). ----
      subtotal() { return this.cart.length ? window.usfmsPricing.price(this.menu, this.order()).subtotal : 0; },
      promoShort() { return this.promo ? Math.max(0, this.promo.min_spend - this.subtotal()) : 0; },
      promoOff() {
        if (!this.promo || this.promoShort()) return 0;
        const subtotal = this.subtotal();
        const pence = this.promo.type === 'percent' ? Math.floor((2 * subtotal * this.promo.value + 10000) / 20000) : this.promo.value;
        return Math.min(Math.max(0, subtotal - config.keep), pence);
      },
      pointsToUse() {
        if (!config.points?.balance) return 0;
        const { balance, step, pence } = config.points;
        return Math.min(Math.floor(balance / step), Math.floor((Math.max(0, this.subtotal() - config.keep) - this.promoOff()) / pence)) * step;
      },
      off() {
        const points = this.usePoints ? this.pointsToUse() : 0;
        const promo = this.promo && !this.promoShort();
        return {
          points, promo: promo ? this.promo.code : null, name: [promo && this.promo.code, points && `${points} points`].filter(Boolean).join(' and '),
          pence: this.promoOff() + (points ? points / config.points.step * config.points.pence : 0),
        };
      },
      totals() {
        if (!this.cart.length) return { lines: [], subtotal: 0, fees: [], total: 0 };
        const { pence, name, promo, points } = this.off();
        const menu = { ...this.menu, discounts: [{ id: 'online', name, type: 'fixed', value: pence }] };
        const priced = window.usfmsPricing.price(menu, { ...this.order(), discount_id: promo || points ? 'online' : null });
        return { ...priced, total: priced.total + this.fee() };
      },
      earns() { return config.points && this.cart.length ? Math.floor((this.totals().total - this.fee()) / 100) * config.points.per_pound : 0; },
      async applyPromo() {
        if (!this.promoCode.trim() || this.promoBusy) return;
        this.promoBusy = true;
        delete this.errors.promo;
        try { this.promo = await window.usfmsStore.post(config.promo_url, { code: this.promoCode }, this.csrf); } catch (error) { this.errors.promo = error.message; }
        this.promoBusy = false;
      },

      amount() { return Math.max(30, this.totals().total + this.tipDue()); },
      updateAmount() { if (this.elements && this.cart.length) Alpine.raw(this.elements).update({ amount: this.amount() }); },

      tipDue() { return this.service === 'delivery' && this.payment === 'card' ? this.tip : 0; },
      readTip() {
        const pounds = Number(this.otherTip.replace(/[£\s]/g, ''));
        this.tip = Number.isFinite(pounds) && pounds > 0 ? Math.min(5000, Math.round(pounds * 100)) : 0;
      },
      ready() {
        const canPay = this.payment === 'in_person' ? config.in_person[this.service] : config.gateway === 'simulated' || this.cardReady;
        return !this.busy && canPay && this.cart.length > 0 && this.isOpen() && this.shortBy() === 0 && (this.service !== 'delivery' || this.quote !== null);
      },
      buttonText() {
        if (this.busy) return 'One moment...';
        if (!this.isOpen()) return 'The shop is closed right now';
        if (this.service === 'delivery' && !this.quote) return this.checking ? 'Checking your postcode...' : this.errors.postcode ? 'Check your postcode' : 'Enter your postcode first';
        if (this.shortBy() > 0) return `Add ${window.usfmsStore.money(this.shortBy())} more for delivery`;
        const total = window.usfmsStore.money(this.totals().total + this.tipDue());
        return this.payment === 'card' ? `Pay ${total}` : `Place order, ${total}`;
      },

      async fail(error) {
        this.busy = false;
        this.errors = Object.fromEntries(Object.entries(error.errors || {}).map(([key, messages]) => [key, messages[0]]));
        const first = Object.keys(this.errors).map((key) => this.$root.querySelector(`[name="${key}"]`)).find(Boolean);
        this.problem = first ? 'Please check the marked fields.' : error.message;
        if (error.reason === 'promo') { this.promo = null; this.errors.promo = error.message; }
        this.stale = ['menu_changed', 'shop_changed', 'below_minimum', 'closed', 'delivery', 'already_sent'].includes(error.reason);
        await this.$nextTick();
        (first || this.$refs.problem)?.focus();
      },

      async send() {
        if (!this.ready()) return;
        this.busy = true;
        this.problem = '';
        this.errors = {};
        const missing = [...this.$root.querySelectorAll('.checkout-form [required]')].filter((input) => !input.value.trim());
        if (missing.length) { this.fail({ errors: Object.fromEntries(missing.map((input) => [input.name, ['Please fill this in.']])) }); return; }

        const isStripe = this.payment === 'card' && config.gateway === 'stripe';
        if (isStripe) {
          const { error } = await Alpine.raw(this.elements).submit(); // checks the card fields first
          if (error) { this.busy = false; return; }
        }
        const { delivery_notes, address_line1, address_line2, town, postcode, ...details } = this.form;
        const body = {
          shop_id: config.shop_id, service: this.service, payment: this.payment, total: this.totals().total, tip: this.tipDue(),
          promo: this.off().promo, points: this.off().points, items: this.order().items, ...details, ...(this.service === 'delivery' ? { address_line1, address_line2, town, postcode, delivery_notes } : {}),
        };
        // Pressing the button again after a lost answer must not order twice, but a changed order is a new one.
        const same = JSON.stringify(body);
        const last = read('usfms-attempt');
        const uuid = last.body === same ? last.uuid : this.uuid();
        sessionStorage.setItem('usfms-attempt', JSON.stringify({ uuid, body: same }));

        try {
          const order = await window.usfmsStore.post(config.url, { uuid, ...body }, this.csrf);
          sessionStorage.setItem('usfms-sent', order.token); // the tracking page empties the basket
          if (order.secret && isStripe) {
            const { error } = await Alpine.raw(this.stripe).confirmPayment({
              elements: Alpine.raw(this.elements), clientSecret: order.secret,
              confirmParams: { return_url: order.track, payment_method_data: { billing_details: { name: this.form.name, email: this.form.email } } },
            });
            // Only reached when the payment did not go through; otherwise Stripe opens the tracking page.
            this.fail({ message: error.message || 'Your card was not accepted. Try another one.' });
            return;
          }
          if (order.secret) await window.usfmsStore.post(`${order.track}/test-payment`, {}, this.csrf);
          Livewire.navigate(order.track);
        } catch (error) { this.fail(error); }
      },
      // crypto.randomUUID only exists on https pages.
      uuid() {
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 15) | 64;
        bytes[8] = (bytes[8] & 63) | 128;
        const hex = [...bytes].map((byte) => byte.toString(16).padStart(2, '0')).join('');
        return [hex.slice(0, 8), hex.slice(8, 12), hex.slice(12, 16), hex.slice(16, 20), hex.slice(20)].join('-');
      },
    }));

    Alpine.data('trackOrder', (config) => ({
      timer: null,
      init() {
        if (config.sent && sessionStorage.getItem('usfms-sent') === config.token) {
          sessionStorage.removeItem('usfms-sent');
          sessionStorage.removeItem('usfms-attempt');
          sessionStorage.removeItem(SERVICE);
          this.cart = [];
        }
        if (!config.finished) this.timer = setInterval(() => this.check(), 8000);
      },
      destroy() { clearInterval(this.timer); },
      async check() {
        if (document.hidden) return;
        try {
          const response = await fetch(config.url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
          if (response.ok && (await response.json()).key !== config.key) { clearInterval(this.timer); Livewire.navigate(location.pathname); }
        } catch { /* tries again shortly */ }
      },
    }));
  });
})();
