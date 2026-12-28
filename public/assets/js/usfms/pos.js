/*
 * The till. It sells from a menu stored in the browser, so it works with or without a
 * connection. Every sale is written to IndexedDB before it is sent and removed only when the
 * server confirms it. The server ignores a uuid it already has, so resending is always safe.
 */
(() => {
  if (window.usfmsTill) return;
  window.usfmsTill = true;

  // ---- Browser storage ----
  let opening;
  const database = () => opening ??= new Promise((resolve, reject) => {
    const request = indexedDB.open('usfms-pos', 1);
    request.onupgradeneeded = () => {
      request.result.createObjectStore('orders', { keyPath: 'uuid' });
      request.result.createObjectStore('bundles');
    };
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => { opening = null; reject(request.error); };
  });
  const run = async (store, mode, action) => {
    const db = await database();
    return new Promise((resolve, reject) => {
      const tx = db.transaction(store, mode);
      const request = action(tx.objectStore(store));
      // Resolve on commit, not on request success: only then is the sale really saved.
      tx.oncomplete = () => resolve(request.result);
      tx.onerror = tx.onabort = () => reject(tx.error);
    });
  };
  const plain = (value) => JSON.parse(JSON.stringify(value));
  const queue = {
    all: async () => (await run('orders', 'readonly', (s) => s.getAll())).sort((a, b) => a.created - b.created),
    save: (record) => run('orders', 'readwrite', (s) => s.put(plain(record))),
    remove: (uuid) => run('orders', 'readwrite', (s) => s.delete(uuid)),
  };
  const bundles = {
    get: (key) => run('bundles', 'readonly', (s) => s.get(key)),
    save: (key, value) => run('bundles', 'readwrite', (s) => s.put(plain(value), key)),
    clear: () => run('bundles', 'readwrite', (s) => s.clear()),
  };

  // Logging out removes the saved till page and menu. Unsent sales always stay.
  document.addEventListener('submit', async (event) => {
    const form = event.target;
    if (!/\/logout$/.test(form.action || '')) return;
    event.preventDefault();
    const waiting = (await queue.all().catch(() => [])).length;
    if (waiting && !(await window.usfms.confirm(`${waiting} sale(s) on this till have not been sent yet. They stay on this device until someone logs in and opens the POS again.`, { button: 'Log out anyway' }))) return;
    await Promise.allSettled([caches?.delete('usfms-pos-pages'), waiting ? null : bundles.clear()]);
    Object.keys(sessionStorage).filter((key) => key.startsWith('usfms-pos:')).forEach((key) => sessionStorage.removeItem(key));
    form.submit();
  });

  const uuid = () => crypto.randomUUID ? crypto.randomUUID() : '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, (c) => (c ^ (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (c / 4)))).toString(16));
  const pence = (text) => (/^\d{1,7}(\.\d{0,2})?$/.test(String(text).trim()) ? Math.round(Number(text) * 100) : NaN);
  const open = (id) => window.dispatchEvent(new CustomEvent('open-modal', { detail: { id } }));
  const close = (id) => window.dispatchEvent(new CustomEvent('close-modal', { detail: { id } }));
  const toast = (message, type = 'success') => window.usfms.toast(message, type);

  const pinMatches = async (pin, verifier, iterations) => {
    const [salt, hash] = verifier.split(':');
    const text = new TextEncoder();
    const key = await crypto.subtle.importKey('raw', text.encode(pin), 'PBKDF2', false, ['deriveBits']);
    const bits = await crypto.subtle.deriveBits({ name: 'PBKDF2', hash: 'SHA-256', salt: text.encode(salt), iterations }, key, 256);
    return [...new Uint8Array(bits)].map((b) => b.toString(16).padStart(2, '0')).join('') === hash;
  };

  const emptyCart = () => ({ order_type: 'takeaway', items: [], discount_id: '', fee_ids: [], notes: '' });

  document.addEventListener('alpine:init', () => {
    Alpine.data('pos', (base) => ({
      base,
      bundle: null,
      problem: '',
      online: navigator.onLine,
      loggedOut: false,
      device: null,
      operator: null,
      cart: emptyCart(),
      category: null,
      search: '',
      waiting: [],
      busy: false,
      syncing: false,
      pick: null,
      pay: null,
      lock: { user: null, pin: '', error: '', tries: 0, until: 0 },
      shiftForm: { cash: '', type: 'out', amount: '', reason: '', notes: '' },
      report: null,
      orders: [],
      orderSearch: '',
      refund: null,
      paper: '',
      autoPrint: false,
      timers: [],

      // ---- Start ----
      async init() {
        this.device = localStorage.getItem('usfms-pos:device') || uuid();
        localStorage.setItem('usfms-pos:device', this.device);
        this.autoPrint = localStorage.getItem('usfms-pos:print') === '1';
        this.$watch('autoPrint', (on) => localStorage.setItem('usfms-pos:print', on ? '1' : '0'));
        try { this.cart = { ...emptyCart(), ...JSON.parse(sessionStorage.getItem(`usfms-pos:cart:${base}`) || '{}') }; } catch { /* start empty */ }
        this.$watch('cart', (cart) => sessionStorage.setItem(`usfms-pos:cart:${base}`, JSON.stringify(cart)));

        this.goOnline = () => { this.online = true; this.refresh().then(() => this.sync()); };
        this.goOffline = () => { this.online = false; };
        window.addEventListener('online', this.goOnline);
        window.addEventListener('offline', this.goOffline);
        this.timers.push(setInterval(() => this.tick(), 15000));

        try { this.useBundle(await bundles.get(base)); } catch { /* first visit */ }
        await this.refresh();
        if (!this.bundle) this.problem = this.loggedOut ? 'Please log in again.' : 'This till needs a connection the first time it is opened.';
        await this.countWaiting();
        this.sync();
        this.checkOnline();
        this.stop = window.usfms.watchOrders(() => (this.pulse ? [this.pulse] : []), () => this.checkOnline(), 15000);
        this.keepForOffline();
      },
      destroy() {
        this.stop?.();
        this.timers.forEach(clearInterval);
        window.removeEventListener('online', this.goOnline);
        window.removeEventListener('offline', this.goOffline);
      },
      // Online orders waiting for someone to accept them.
      online_waiting: 0,
      online_latest: null,
      pulse: null,
      async checkOnline() {
        if (!this.$root.dataset.online || !this.online || this.loggedOut) return;
        try {
          const { count, latest, pulse } = await this.api('GET', '/online', null, { retry: false });
          this.online_waiting = count;
          this.pulse = pulse;
          if (latest > (this.online_latest ?? 0) && count && !document.getElementById('order-alerts')) toast('A new online order is waiting.', 'info');
          this.online_latest = Math.max(latest, this.online_latest ?? 0);
        } catch { /* checked again shortly */ }
      },
      ticks: 0,
      async tick() {
        this.ticks += 1;
        if (this.waiting.length) await this.sync();
        // Every minute, or at once while offline to notice the connection returning.
        if (this.ticks % 4 === 0 || !this.online) await this.refresh();
      },
      async keepForOffline() {
        navigator.storage?.persist?.();
        if (!('serviceWorker' in navigator)) return;
        try {
          await navigator.serviceWorker.register(`${this.$root.dataset.root}/pos-sw.js`);
          const worker = (await navigator.serviceWorker.ready).active;
          const files = performance.getEntriesByType('resource').map((entry) => entry.name);
          const pictures = (this.bundle?.menu.items || []).map((item) => item.image).filter(Boolean);
          worker.postMessage({ type: 'keep', urls: [location.origin + base, ...files, ...pictures] });
        } catch { /* the till still works, but cannot be reopened offline */ }
      },

      // ---- Server ----
      async api(method, path, body = null, { root = base, timeout = 10000, retry = true } = {}) {
        let response;
        try {
          response = await fetch(root + path, {
            method, credentials: 'same-origin', signal: AbortSignal.timeout(timeout), body: body ? JSON.stringify(body) : undefined,
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': this.bundle?.csrf || '' },
          });
        } catch {
          this.online = false;
          throw { network: true, message: 'There is no connection right now.' };
        }
        const json = await response.json().catch(() => null);
        if (response.status >= 500 || (response.ok && json === null)) throw { network: true, message: 'The server had a problem. Try again.' };
        this.online = true;
        if (response.status === 419 && retry) {
          await this.refresh();
          return this.api(method, path, body, { root, timeout, retry: false });
        }
        if (response.status === 401) this.loggedOut = true;
        if (!response.ok) throw { status: response.status, reason: json?.reason, message: Object.values(json?.errors || {})[0]?.[0] || json?.message || 'That did not work.' };
        return json;
      },
      async refresh() {
        try {
          const bundle = await this.api('GET', '/bundle', null, { retry: false });
          this.loggedOut = false;
          this.useBundle(bundle);
          await bundles.save(base, bundle);
        } catch { /* keep the stored menu */ }
      },
      useBundle(bundle) {
        if (!bundle) return;
        this.bundle = bundle;
        this.problem = '';
        // A different login must never carry on selling under the previous person's name.
        if (sessionStorage.getItem('usfms-pos:login') !== String(bundle.user.id)) {
          sessionStorage.setItem('usfms-pos:login', bundle.user.id);
          sessionStorage.removeItem('usfms-pos:operator');
          sessionStorage.removeItem('usfms-pos:locked');
          this.operator = null;
        }
        if (!this.operator) {
          const saved = Number(sessionStorage.getItem('usfms-pos:operator'));
          // Whoever logged in is already identified, so they do not need a PIN straight away.
          this.operator = bundle.staff.find((s) => s.id === saved) || (sessionStorage.getItem('usfms-pos:locked') ? null : bundle.user);
        }
        const known = new Set(bundle.menu.items.map((item) => item.id));
        const kept = this.cart.items.filter((row) => known.has(row.item_id));
        if (kept.length < this.cart.items.length) toast('An item in this order is no longer on the menu and was removed.', 'warning');
        if (kept.length < this.cart.items.length) this.cart.items = kept;
        if (this.cart.discount_id && !bundle.menu.discounts.some((d) => d.id === this.cart.discount_id)) this.cart.discount_id = '';
      },

      // ---- Tills, cashiers and shifts ----
      get till() { return this.bundle?.tills.find((t) => t.device_id === this.device) || null; },
      get shift() { return this.till?.shift || null; },
      get screen() {
        if (!this.bundle) return 'loading';
        if (!this.till) return 'till';
        if (!this.operator) return 'locked';
        return this.shift ? 'sell' : 'closed';
      },
      get managers() { return this.bundle?.staff.filter((s) => s.manager) || []; },
      async act(action) {
        if (this.busy) return null;
        this.busy = true;
        try { return await action(); } catch (error) { toast(error.message || 'That did not work.', 'error'); return null; } finally { this.busy = false; }
      },
      linkTill(till) {
        return this.act(async () => { await this.api('POST', '/till', { till_id: till.id, device_id: this.device }); await this.refresh(); });
      },
      lockTill() {
        this.operator = null;
        this.lock = { ...this.lock, user: null, pin: '', error: '' };
        sessionStorage.removeItem('usfms-pos:operator');
        sessionStorage.setItem('usfms-pos:locked', '1');
      },
      press(key) {
        this.lock.error = '';
        if (key === 'back') this.lock.pin = this.lock.pin.slice(0, -1);
        else if (this.lock.pin.length < 6) this.lock.pin += key;
      },
      async unlock() {
        const { user, pin } = this.lock;
        if (!user || pin.length < 4 || this.busy) return;
        this.busy = true;
        try {
          let ok = false;
          try {
            await this.api('POST', '/pin', { user_id: user.id, pin });
            ok = true;
          } catch (error) {
            if (!error.network && error.status !== 401) throw error;
            if (!user.pin) throw { message: 'A manager\'s PIN needs a connection. Ask a cashier to unlock the till.' };
            if (Date.now() < this.lock.until) throw { message: 'Too many wrong PINs. Wait a minute.' };
            ok = await pinMatches(pin, user.pin, user.iterations);
            this.lock.tries = ok ? 0 : this.lock.tries + 1;
            if (this.lock.tries >= 5) { this.lock.until = Date.now() + 60000; this.lock.tries = 0; }
            if (!ok) throw { message: 'Wrong PIN.' };
          }
          this.operator = { id: user.id, name: user.name, role: user.role };
          sessionStorage.setItem('usfms-pos:operator', user.id);
          sessionStorage.removeItem('usfms-pos:locked');
          this.lock.user = null;
        } catch (error) { this.lock.error = error.message; }
        this.lock.pin = '';
        this.busy = false;
      },
      openShift() {
        const cash = pence(this.shiftForm.cash);
        if (Number.isNaN(cash)) return toast('Enter the cash in the drawer, such as 100.00.', 'error');
        return this.act(async () => {
          await this.api('POST', '/shifts', { till_id: this.till.id, device_id: this.device, cashier_id: this.operator.id, opening_cash: cash });
          this.shiftForm.cash = '';
          await this.refresh();
        });
      },
      showReport() {
        return this.act(async () => { this.report = await this.api('GET', `/shifts/${this.shift.id}`); this.shiftForm = { cash: '', type: 'out', amount: '', reason: '', notes: '' }; open('shift'); });
      },
      moveCash() {
        const amount = pence(this.shiftForm.amount);
        if (!amount || !this.shiftForm.reason.trim()) return toast('Enter an amount and a reason.', 'error');
        return this.act(async () => {
          this.report = await this.api('POST', `/shifts/${this.shift.id}/cash`, { cashier_id: this.operator.id, type: this.shiftForm.type, amount, reason: this.shiftForm.reason.trim() });
          Object.assign(this.shiftForm, { amount: '', reason: '' });
          toast('Cash movement recorded.');
        });
      },
      async closeShift() {
        const cash = pence(this.shiftForm.cash);
        if (Number.isNaN(cash)) return toast('Count the drawer and enter the total.', 'error');
        await this.sync();
        if (this.waiting.length) return toast('Some sales have not been sent yet. Reconnect before closing the shift.', 'error');
        if (!(await window.usfms.confirm('No more sales can be made in this shift.', { button: 'Close shift' }))) return null;
        return this.act(async () => {
          const report = await this.api('POST', `/shifts/${this.shift.id}/close`, { cashier_id: this.operator.id, actual_cash: cash, notes: this.shiftForm.notes || null });
          close('shift');
          this.showPaper(usfmsPrint.page(usfmsPrint.shift(report)));
          await this.refresh();
        });
      },

      // ---- Menu and basket ----
      get items() {
        const term = this.search.trim().toLowerCase();
        return (this.bundle?.menu.items || []).filter((item) => (term ? item.name.toLowerCase().includes(term) : !this.category || item.category_id === this.category));
      },
      item(id) { return this.bundle.menu.items.find((i) => i.id === id); },
      groupsOf(item) { return item ? item.groups.map((id) => this.bundle.menu.groups.find((g) => g.id === id)).filter(Boolean) : []; },
      get order() {
        if (!this.bundle || !this.cart.items.length) return null;
        try { return usfmsPricing.price(Alpine.raw(this.bundle.menu), plain(this.cart)); } catch (error) { return { error: error.message, lines: [], total: 0 }; }
      },
      get extraFees() { return (this.bundle?.menu.fees || []).filter((f) => !f.automatic && ['both', this.cart.order_type].includes(f.applies_to)); },
      rule(row) { return row.type === 'percent' ? `${row.value / 100}%` : usfmsPrint.money(row.value); },
      money: (value) => usfmsPrint.money(value || 0),

      add(item) {
        const needsChoice = item.type === 'combo' || this.groupsOf(item).some((group) => group.min > 0);
        if (needsChoice) return this.customise(item);
        const same = this.cart.items.find((row) => row.item_id === item.id && !row.modifiers.length && !row.notes);
        if (same) same.quantity += 1;
        else this.cart.items.push({ item_id: item.id, quantity: 1, modifiers: [], choices: [], notes: '' });
        return null;
      },
      addFirst() { if (this.search.trim() && this.items.length) { this.add(this.items[0]); this.search = ''; } },
      change(index, by) {
        const row = this.cart.items[index];
        row.quantity += by;
        if (row.quantity < 1) this.cart.items.splice(index, 1);
      },
      customise(item, index = null) {
        this.pick = index === null
          ? { item, index, row: { item_id: item.id, quantity: 1, modifiers: [], notes: '', choices: item.slots.map((slot) => ({ slot_id: slot.id, item_id: (slot.options.find((o) => o.default) || slot.options[0])?.item_id, modifiers: [] })) } }
          : { item, index, row: plain(this.cart.items[index]) };
        open('options');
      },
      toggle(target, group, modifier) {
        const chosen = target.modifiers.includes(modifier.id);
        if (chosen) target.modifiers = target.modifiers.filter((id) => id !== modifier.id);
        else {
          // Single-choice groups swap the choice instead of refusing the tap.
          const others = group.max === 1 ? group.modifiers.map((m) => m.id) : [];
          target.modifiers = [...target.modifiers.filter((id) => !others.includes(id)), modifier.id];
        }
      },
      choose(choice, option) { choice.item_id = option.item_id; choice.modifiers = []; },
      get picked() {
        if (!this.pick) return null;
        try { return usfmsPricing.price(Alpine.raw(this.bundle.menu), plain({ order_type: this.cart.order_type, items: [this.pick.row], fee_ids: [] })).lines[0]; } catch (error) { return { error: error.message }; }
      },
      savePick() {
        if (!this.pick || this.picked?.error) return;
        const row = plain(this.pick.row);
        if (this.pick.index === null) this.cart.items.push(row); else this.cart.items.splice(this.pick.index, 1, row);
        close('options');
      },
      async clearCart() {
        if (this.cart.items.length > 1 && !(await window.usfms.confirm('Remove everything from this order?', { button: 'Clear order' }))) return;
        this.cart = emptyCart();
      },

      // ---- Paying ----
      startPay(existing = null) {
        if (!existing && (!this.order || this.order.error)) return;
        this.pay = { existing, due: existing ? existing.total : this.order.total, method: 'cash', cash: '', part: '' };
        if (existing) close('orders');
        open('pay');
      },
      get quickCash() {
        const due = this.pay?.due || 0;
        return [...new Set([due, ...[500, 1000, 2000, 5000].map((note) => Math.ceil(due / note) * note)])].filter((v) => v >= due).slice(0, 5);
      },
      get payments() {
        if (!this.pay) return null;
        const { due, method } = this.pay;
        if (method === 'card') return [{ method: 'card', amount: due }];
        if (method === 'cash') {
          const tendered = this.pay.cash === '' ? due : pence(this.pay.cash);
          return tendered >= due ? [{ method: 'cash', amount: due, tendered }] : null;
        }
        const part = pence(this.pay.part);
        return part > 0 && part < due ? [{ method: 'cash', amount: part, tendered: part }, { method: 'card', amount: due - part }] : null;
      },
      get changeDue() { const cash = this.payments?.find((p) => p.method === 'cash'); return cash ? cash.tendered - cash.amount : 0; },
      async takePayment() {
        if (!this.payments || this.busy) return;
        if (!this.pay.existing) return this.submit(plain(this.payments));
        await this.act(async () => {
          const receipt = await this.api('POST', `/orders/${this.pay.existing.id}/pay`, { shift_id: this.shift.id, cashier_id: this.operator.id, payments: plain(this.payments) });
          close('pay');
          this.showPaper(usfmsPrint.page(usfmsPrint.receipt(receipt)), this.autoPrint);
        });
      },
      today() { return new Intl.DateTimeFormat('en-CA', { timeZone: this.bundle.timezone }).format(new Date()); },
      nextNumber() {
        const key = `usfms-pos:number:${base}:${this.till.code}`;
        const date = this.today();
        const saved = JSON.parse(localStorage.getItem(key) || '{}');
        const last = Math.max(saved.date === date ? saved.number : 0, this.bundle.today === date ? this.till.last_number : 0);
        localStorage.setItem(key, JSON.stringify({ date, number: last + 1 }));
        return `${this.till.code}-${String(last + 1).padStart(4, '0')}`;
      },
      async submit(payments, isRetry = false) {
        if (this.busy) return;
        this.busy = true;
        const order = this.order;
        const payload = {
          uuid: uuid(), device_id: this.device, shift_id: this.shift.id, cashier_id: this.operator.id, order_no: this.nextNumber(),
          order_type: this.cart.order_type, menu_hash: this.bundle.menu_hash, offline: false, placed_at: new Date().toISOString(), total: order.total,
          notes: this.cart.notes.trim() || null, discount_id: this.cart.discount_id || null, fee_ids: this.cart.fee_ids, items: this.cart.items, payments,
        };
        const record = { uuid: payload.uuid, base, created: Date.now(), payload: { ...payload, offline: true }, total: order.total, error: null };
        const local = this.localReceipt(order, payload);
        try {
          // Saved first, so a crash or power cut after taking the money cannot lose the sale.
          if (payments.length) await queue.save(record);
          let receipt;
          let offline = false;
          try {
            receipt = await this.api('POST', '/orders', payload, { timeout: 8000 });
            await queue.remove(payload.uuid);
          } catch (error) {
            const undelivered = error.network || error.status === 401;
            if (!undelivered || !payments.length) {
              await queue.remove(payload.uuid);
              throw error;
            }
            offline = true;
            receipt = local;
          }
          close('pay');
          this.cart = emptyCart();
          await this.countWaiting();
          const papers = [usfmsPrint.receipt(receipt)];
          // The kitchen screen cannot show this order yet, so it needs a paper ticket.
          if (offline) papers.push(usfmsPrint.ticket(receipt));
          this.showPaper(usfmsPrint.page(...papers), offline || this.autoPrint);
          toast(offline ? `${payload.order_no} saved on this till. Give the kitchen the printed ticket.` : `${receipt.order_no} sent to the kitchen.`, offline ? 'warning' : 'success');
        } catch (error) {
          this.busy = false;
          if (error.reason === 'menu_changed' && !isRetry) {
            await this.refresh();
            if (this.order && !this.order.error && this.order.total === payload.total) return this.submit(payments, true);
            close('pay');
          }
          if (['shift_closed', 'till_taken'].includes(error.reason)) { close('pay'); await this.refresh(); }
          toast(error.message || 'The sale could not be saved. Do not hand over the order.', 'error');
          return;
        }
        this.busy = false;
      },
      localReceipt(order, payload) {
        const line = (l) => ({ name: l.name, quantity: l.quantity, amount: l.amount, modifiers: l.modifiers.map((m) => m.name), allergens: l.allergens, notes: l.notes });
        const time = new Intl.DateTimeFormat('en-GB', { timeZone: this.bundle.timezone, day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' }).format(new Date()).replace(',', '');
        return {
          ...this.bundle.receipt, order_no: payload.order_no, order_type: payload.order_type === 'eat_in' ? 'Eat-In' : 'Takeaway', payment_status: 'paid', time,
          cashier: this.operator.name, prices_include_vat: this.bundle.menu.prices_include_vat, notes: payload.notes,
          lines: order.lines.map((l) => ({ ...line(l), components: l.components.map(line) })), subtotal: order.subtotal, discount_name: order.discount_name, discount: order.discount,
          fees: order.fees.map((f) => ({ name: f.name, amount: this.bundle.menu.prices_include_vat ? f.gross : f.net })), net: order.net, vat: order.vat, total: order.total, vat_lines: order.vat_lines,
          payments: payload.payments.map((p) => ({ ...p, change: p.method === 'cash' ? p.tendered - p.amount : 0 })), refunds: [],
        };
      },

      // ---- Sales waiting to be sent ----
      async countWaiting() { this.waiting = await queue.all().catch(() => []); },
      async sync() {
        if (this.syncing || this.busy) return;
        this.syncing = true;
        const send = async () => {
          let sent = 0;
          for (const record of await queue.all()) {
            try {
              await this.api('POST', '/orders', record.payload, { root: record.base, timeout: 15000 });
              await queue.remove(record.uuid);
              sent += 1;
            } catch (error) {
              if (error.network || error.status === 401) break;
              await queue.save({ ...record, error: error.message });
            }
          }
          if (sent) { toast(`${sent} saved ${sent === 1 ? 'sale' : 'sales'} sent.`); await this.refresh(); }
        };
        try {
          // One tab at a time.
          if (navigator.locks) await navigator.locks.request('usfms-pos-sync', { ifAvailable: true }, (lock) => (lock ? send() : null));
          else await send();
        } catch { /* tried again on the next tick */ }
        await this.countWaiting();
        this.syncing = false;
      },

      // ---- Orders, refunds and receipts ----
      async showOrders() { await this.loadOrders(); open('orders'); },
      loadOrders() { return this.act(async () => { this.orders = await this.api('GET', `/orders?q=${encodeURIComponent(this.orderSearch.trim())}`); }); },
      reprint(order) { close('orders'); this.showPaper(usfmsPrint.page(usfmsPrint.receipt(order))); },
      startRefund(order) {
        const cancelling = order.payment_status === 'unpaid';
        this.refund = {
          order, cancelling, reason: '', manager_id: this.managers[0]?.id || '', pin: '', method: order.payments[0]?.method || 'cash',
          prepared: ['ready', 'completed'].includes(order.status), items: order.lines.map((l) => ({ id: l.id, name: l.name, left: l.quantity - l.refunded, quantity: l.quantity - l.refunded })),
        };
        close('orders');
        open('refund');
      },
      sendRefund() {
        const { order, cancelling, reason, manager_id, pin, method, prepared, items } = this.refund;
        if (!reason.trim() || !pin) return toast('Enter a reason and a manager\'s PIN.', 'error');
        const body = { cashier_id: this.operator.id, manager_id, pin, reason: reason.trim(), prepared };
        return this.act(async () => {
          try {
            const receipt = cancelling
              ? await this.api('POST', `/orders/${order.id}/cancel`, body)
              : await this.api('POST', `/orders/${order.id}/refund`, { ...body, shift_id: this.shift.id, method: method === 'online' ? 'card' : method, items: items.map(({ id, quantity }) => ({ id, quantity: Number(quantity) })) });
            close('refund');
            if (cancelling) toast('Order cancelled.'); else this.showPaper(usfmsPrint.page(usfmsPrint.receipt(receipt)));
          } finally { this.refund.pin = ''; }
        });
      },
      showPaper(html, print = false) {
        this.paper = html;
        if (print) this.$refs.paper.addEventListener('load', () => this.printPaper(), { once: true });
        setTimeout(() => open('paper'), 200);
      },
      printPaper() { this.$refs.paper.contentWindow.print(); },
    }));
  });
})();
