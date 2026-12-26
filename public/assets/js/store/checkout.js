/* Checkout and order tracking. Both live inside the "store" component from store.js. */
(() => {
  if (window.usfmsCheckout) return;
  window.usfmsCheckout = true;
  const DETAILS = 'usfms-details'; // kept for this browser tab only, because they are personal
  const read = (key) => { try { return JSON.parse(sessionStorage.getItem(key)) || {}; } catch { return {}; } };
  let stripeScript;
  const loadStripe = () => stripeScript ??= new Promise((resolve, reject) => {
    document.head.append(Object.assign(document.createElement('script'), {
      src: 'https://js.stripe.com/v3/', onload: resolve, onerror: () => { stripeScript = null; reject(new Error('stripe')); },
    }));
  });

  document.addEventListener('alpine:init', () => {
    Alpine.data('checkout', (config) => ({
      form: { name: '', phone: '', email: '', address_line1: '', address_line2: '', town: '', delivery_notes: '', notes: '', ...read(DETAILS) },
      errors: {},
      payment: config.gateway ? 'card' : 'in_person',
      tip: 0,
      otherTip: '',
      problem: '',
      stale: false,
      busy: false,
      cardReady: false,

      init() {
        this.$watch('form', (form) => sessionStorage.setItem(DETAILS, JSON.stringify(form)));
        if (config.gateway === 'stripe' && this.cart.length) this.mountCard();
        this.$watch('payment', () => this.updateAmount());
        this.$watch('tip', () => this.updateAmount());
        this.$watch('cart', () => { this.updateAmount(); if (this.cart.length && config.gateway === 'stripe' && !this.elements) this.mountCard(); });
      },
      destroy() { if (this.cardElement) Alpine.raw(this.cardElement).destroy(); },

      async mountCard() {
        try { await loadStripe(); } catch { this.problem = 'The card form could not load. Check your connection, then reload this page.'; this.stale = true; return; }
        const style = getComputedStyle(document.body);
        const css = (name) => style.getPropertyValue(name).trim();
        // Not reactive: Alpine must not wrap Stripe's own objects.
        this.stripe = Alpine.raw(window.Stripe(config.public_key));
        this.elements = Alpine.raw(this.stripe.elements({
          mode: 'payment', currency: 'gbp', amount: this.amount(), captureMethod: 'manual', paymentMethodTypes: ['card'], locale: 'en-GB',
          appearance: { variables: { colorPrimary: css('--brand'), colorText: css('--text'), colorBackground: css('--field'), borderRadius: css('--radius'), fontSizeBase: '16px' } },
        }));
        this.cardElement = Alpine.raw(this.elements.create('payment', { layout: 'tabs' }));
        this.cardElement.on('ready', () => { this.cardReady = true; });
        this.cardElement.mount(this.$refs.card);
      },
      amount() { return Math.max(30, this.totals().total + this.tipDue()); },
      updateAmount() { if (this.elements && this.cart.length) Alpine.raw(this.elements).update({ amount: this.amount() }); },

      tipDue() { return config.service === 'delivery' && this.payment === 'card' ? this.tip : 0; },
      readTip() {
        const pounds = Number(this.otherTip.replace(/[£\s]/g, ''));
        this.tip = Number.isFinite(pounds) && pounds > 0 ? Math.min(5000, Math.round(pounds * 100)) : 0;
      },
      ready() {
        const canPay = this.payment === 'in_person' ? config.in_person : config.gateway === 'simulated' || this.cardReady;
        return !this.busy && canPay && this.cart.length > 0 && this.isOpen() && this.shortBy() === 0;
      },
      buttonText() {
        if (this.busy) return 'One moment...';
        if (!this.isOpen()) return 'The shop is closed right now';
        if (this.shortBy() > 0) return `Add ${window.usfmsStore.money(this.shortBy())} more for delivery`;
        const total = window.usfmsStore.money(this.totals().total + this.tipDue());
        return this.payment === 'card' ? `Pay ${total}` : `Place order, ${total}`;
      },

      async fail(error) {
        this.busy = false;
        this.errors = Object.fromEntries(Object.entries(error.errors || {}).map(([key, messages]) => [key, messages[0]]));
        const first = Object.keys(this.errors).map((key) => this.$root.querySelector(`[name="${key}"]`)).find(Boolean);
        this.problem = first ? 'Please check the marked fields.' : error.message;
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
        const { delivery_notes, address_line1, address_line2, town, ...details } = this.form;
        const body = {
          shop_id: config.shop_id, service: config.service, payment: this.payment, total: this.totals().total, tip: this.tipDue(),
          items: this.order().items, ...details, ...(config.service === 'delivery' ? { address_line1, address_line2, town, delivery_notes } : {}),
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
