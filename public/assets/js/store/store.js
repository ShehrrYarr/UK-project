/*
 * The customer storefront: choosing a shop, picking dishes and the basket. The basket stays in
 * the browser until checkout, where the server prices it again (App\Services\OnlineOrderService).
 */
(() => {
  if (window.usfmsStore) return;
  const money = (pence) => `£${(pence / 100).toFixed(2)}`;
  window.usfmsStore = { money };

  const load = (tag, attributes) => new Promise((resolve, reject) => {
    const el = Object.assign(document.createElement(tag), attributes, { onload: resolve, onerror: reject });
    document.head.append(el);
  });
  let leaflet;
  const loadMap = (files) => leaflet ??= Promise.all([
    load('link', { rel: 'stylesheet', href: `${files}/leaflet.css` }), load('script', { src: `${files}/leaflet.js` }),
  ]);

  window.usfmsStore.post = async (url, body, csrf) => {
    let response;
    try {
      response = await fetch(url, {
        method: 'POST', credentials: 'same-origin', body: JSON.stringify(body),
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf },
      });
    } catch { throw { message: 'You seem to be offline. Check your connection and try again.' }; }
    const json = await response.json().catch(() => ({}));
    if (response.status === 419) { location.reload(); throw { message: 'One moment, refreshing the page.' }; }
    if (response.status === 429) throw { message: 'That was a lot of tries. Wait a minute, then try again.' };
    if (!response.ok) throw { ...json, message: Object.values(json.errors || {})[0]?.[0] || json.message || 'Something went wrong. Please try again.' };
    return json;
  };

  document.addEventListener('alpine:init', () => {
    Alpine.data('store', (config) => ({
      ...config,
      money,
      cart: [],
      basketOpen: false,
      added: '',
      addedShown: false,

      init() {
        this.near = { list: this.shops, postcode: this.postcode || '', from: null, busy: false, error: '', service: this.service };
        if (this.shop) {
          try { this.cart = JSON.parse(localStorage.getItem(this.cartKey())) || []; } catch { this.cart = []; }
          this.cart = this.cart.filter((row) => this.priceRow(row));
        }
        if (this.refill && this.shop?.id === this.refill.shop_id) {
          // An old order goes back in the basket, without anything that has left the menu since.
          const wanted = this.refill.items.map((row, i) => ({ notes: '', modifiers: [], choices: [], ...row, uid: `again-${Date.now()}-${i}` }));
          this.cart = wanted.filter((row) => {
            const item = this.find(row.item_id);
            row.choices = row.choices.map((choice) => ({ modifiers: [], ...choice }));
            row.notes ??= '';
            return item && !item.hidden && !item.sold_out && this.priceRow(row);
          });
          localStorage.setItem(this.cartKey(), JSON.stringify(this.cart));
          this.$nextTick(() => {
            if (this.cart.length) this.toggleBasket(true);
            if (this.cart.length < wanted.length) this.notice('Some dishes are no longer on the menu');
          });
        }
        this.$watch('cart', (cart) => { if (this.shop && !this.preview) localStorage.setItem(this.cartKey(), JSON.stringify(cart)); });
        // Ask where they are ordering from on the first visit.
        if (!this.shop && !this.preview && this.shops.length && !this.$root.hasAttribute('data-quiet') && !sessionStorage.getItem(`usfms-asked:${this.brand}`)) {
          sessionStorage.setItem(`usfms-asked:${this.brand}`, '1');
          this.$nextTick(() => this.findShop());
        }
      },
      cartKey() { return `usfms-cart:${this.brand}:${this.shop.id}`; },

      // ---- Choosing a shop ----
      near: { list: [], postcode: '', from: null, busy: false, error: '', service: 'collection' },
      pendingItem: null,
      findShop() {
        this.near.error = '';
        this.$refs.picker.showModal();
        this.drawMap();
      },
      closePicker() { this.$refs.picker.close(); this.pendingItem = null; },
      useMyLocation() {
        if (!navigator.geolocation) { this.near.error = 'Your browser cannot share a location. Enter your postcode instead.'; return; }
        this.near.busy = true;
        this.near.error = '';
        navigator.geolocation.getCurrentPosition(
          ({ coords }) => this.search({ lat: coords.latitude, lng: coords.longitude }),
          () => { this.near.busy = false; this.near.error = 'We could not get your location. Enter your postcode instead.'; },
          { timeout: 10000, maximumAge: 300000 },
        );
      },
      async search(body = null) {
        body ??= { postcode: this.near.postcode };
        if (!('lat' in body) && !body.postcode.trim()) { this.near.error = 'Enter your postcode first.'; return; }
        this.near.busy = true;
        this.near.error = '';
        try {
          const found = await window.usfmsStore.post(this.urls.near, body, this.csrf);
          this.near.list = found.shops;
          this.near.from = found.from;
          this.near.postcode = found.postcode || this.near.postcode;
          if (!this.$refs.picker.open) this.$refs.picker.showModal();
          this.drawMap();
        } catch (error) { this.near.error = error.message; }
        this.near.busy = false;
      },
      // Shops that offer the chosen service, nearest first; ones that cannot deliver there go last.
      nearShops() {
        const usable = (shop) => shop[this.near.service].on && (this.near.service !== 'delivery' || shop.delivery.reaches !== false);
        return [...this.near.list].sort((a, b) => usable(b) - usable(a));
      },
      canChoose(shop) { return shop[this.near.service].on && (this.near.service !== 'delivery' || shop.delivery.reaches !== false); },
      deliveryText(shop) {
        if (!shop.delivery.on) return 'No delivery from this shop';
        if (shop.delivery.reaches === false) return `Does not deliver to ${this.near.postcode}`;
        if (!shop.delivery.quote) return 'Enter your postcode to see the delivery fee';
        const { fee, min_order: minimum } = shop.delivery.quote;
        return `${fee ? `${money(fee)} delivery` : 'Free delivery'}${minimum ? `, minimum order ${money(minimum)}` : ''}`;
      },
      async choose(shop) {
        this.near.busy = true;
        this.near.error = '';
        try {
          const { url } = await window.usfmsStore.post(this.urls.choose, { shop_id: shop.id, service: this.near.service, postcode: this.near.postcode || null }, this.csrf);
          if (this.pendingItem) sessionStorage.setItem('usfms-open-item', this.pendingItem);
          this.$refs.picker.close();
          Livewire.navigate(url);
        } catch (error) { this.near.error = error.message; }
        this.near.busy = false;
      },
      async drawMap() {
        try { await loadMap(this.map_files()); } catch { return; }
        await this.$nextTick();
        const el = this.$refs.map;
        if (!el || !el.offsetParent) return; // hidden on small screens
        this.leaflet ??= L.map(el, { scrollWheelZoom: false }).addLayer(L.tileLayer(config.map.tiles, { attribution: config.map.attribution, maxZoom: 19 }));
        this.pins?.remove();
        const spots = this.near.list.filter((shop) => shop.lat !== null);
        this.pins = L.featureGroup(spots.map((shop) => L.marker([shop.lat, shop.lng], {
          alt: shop.name, icon: L.divIcon({ className: 'map-pin', html: '<i class="ri-map-pin-2-fill"></i>', iconSize: [36, 36], iconAnchor: [18, 34] }),
        }).bindTooltip(shop.name)));
        if (this.near.from) this.pins.addLayer(L.circleMarker([this.near.from.lat, this.near.from.lng], { radius: 7, weight: 3, color: '#fff', fillColor: '#1a73e8', fillOpacity: 1 }).bindTooltip('You'));
        this.pins.addTo(this.leaflet);
        this.leaflet.invalidateSize();
        // Once we know where they are, show them with the nearest shop rather than the whole country.
        const nearest = this.near.from && spots[0] && L.latLngBounds([this.near.from, spots[0]].map((spot) => [spot.lat, spot.lng]));
        if (spots.length) this.leaflet.fitBounds((nearest || this.pins.getBounds()).pad(0.35), { maxZoom: 14 });
      },
      map_files() { return config.map.files; },
      destroy() { this.leaflet?.remove(); document.documentElement.classList.remove('no-scroll'); },

      // ---- One dish ----
      item: null,
      row: null,
      find(id) { return this.menu.items.find((item) => item.id === id); },
      groupsOf(item) { return (item?.groups || []).map((id) => this.menu.groups.find((group) => group.id === id)).filter((group) => group?.modifiers.length); },
      open(id, editing = null) {
        if (!this.shop) { if (!this.preview) { this.pendingItem = this.find(id)?.name; this.findShop(); } return; }
        const item = this.find(id);
        if (!item || item.sold_out) return;
        const first = (slot) => slot.options.find((option) => option.default && !this.find(option.item_id).sold_out) || slot.options.find((option) => !this.find(option.item_id).sold_out);
        this.row = editing ? JSON.parse(JSON.stringify(editing)) : {
          item_id: id, quantity: 1, notes: '', modifiers: [],
          choices: item.slots.map((slot) => ({ slot_id: slot.id, item_id: first(slot)?.item_id, modifiers: [] })),
        };
        this.item = item;
        this.$refs.dish.showModal();
        this.$nextTick(() => { const body = this.$refs.dish.querySelector('.dialog-body'); if (body) body.scrollTop = 0; });
      },
      choiceFor(slot) { return this.row.choices.find((choice) => choice.slot_id === slot.id); },
      pickOption(slot, id) { Object.assign(this.choiceFor(slot), { item_id: id, modifiers: [] }); },
      toggle(target, group, modifier) {
        const chosen = target.modifiers.filter((id) => group.modifiers.some((m) => m.id === id));
        if (chosen.includes(modifier.id)) { if (!(group.max === 1 && group.min === 1)) target.modifiers = target.modifiers.filter((id) => id !== modifier.id); return; }
        if (group.max === 1) target.modifiers = target.modifiers.filter((id) => !chosen.includes(id));
        else if (group.max !== null && chosen.length >= group.max) return;
        target.modifiers = [...target.modifiers, modifier.id];
      },
      groupHint(group) {
        if (group.min && group.min === group.max) return `Choose ${group.min}`;
        if (group.min) return group.max ? `Choose ${group.min} to ${group.max}` : `Choose at least ${group.min}`;
        return group.max ? `Up to ${group.max}` : 'Optional';
      },
      problem() {
        if (!this.row) return '';
        const lacking = (item, chosen) => this.groupsOf(item).find((group) => group.modifiers.filter((m) => chosen.includes(m.id)).length < group.min);
        const own = lacking(this.item, this.row.modifiers);
        if (own) return own.name;
        for (const choice of this.row.choices) {
          const missing = lacking(this.find(choice.item_id), choice.modifiers);
          if (missing) return missing.name;
        }
        return '';
      },
      allergensOf(row) {
        const line = this.priceRow(row);
        return line ? [...new Set([line, ...line.components].flatMap((part) => part.allergens))] : (this.find(row?.item_id)?.allergens || []);
      },
      rowTotal() { return this.priceRow(this.row)?.amount ?? this.find(this.row.item_id).takeaway * this.row.quantity; },
      addRow() {
        if (this.problem()) return;
        const { uid, ...row } = JSON.parse(JSON.stringify(this.row));
        const same = (other) => JSON.stringify({ ...other, uid: 0, quantity: 0 }) === JSON.stringify({ ...row, uid: 0, quantity: 0 });
        if (uid) this.cart = this.cart.map((old) => (old.uid === uid ? { uid, ...row } : old));
        else {
          const twin = this.cart.find((old) => { const { uid: id, ...rest } = old; return same(rest); });
          if (twin) twin.quantity = Math.min(99, twin.quantity + row.quantity);
          else this.cart.push({ uid: `${Date.now()}${Math.random()}`, ...row });
          this.cart = [...this.cart];
        }
        this.notice(uid ? 'Basket updated' : `${this.item.name} added`);
        this.$refs.dish.close();
      },
      notice(text) {
        this.added = text;
        this.addedShown = true;
        clearTimeout(this.noticeTimer);
        this.noticeTimer = setTimeout(() => { this.addedShown = false; }, 2500);
      },
      openPending() {
        const name = sessionStorage.getItem('usfms-open-item');
        sessionStorage.removeItem('usfms-open-item');
        const item = name && this.menu?.items.find((candidate) => candidate.name === name && !candidate.hidden);
        if (item) this.open(item.id);
      },

      // ---- Basket ----
      order(rows = this.cart) { return { order_type: 'takeaway', fee_ids: [], items: rows.map(({ uid, ...row }) => row) }; },
      priceRow(row) { try { return window.usfmsPricing.price(this.menu, this.order([row])).lines[0]; } catch { return null; } },
      totals() {
        if (!this.cart.length) return { lines: [], subtotal: 0, fees: [], total: 0 };
        const priced = window.usfmsPricing.price(this.menu, this.order());
        return { ...priced, delivery: this.quote?.fee || 0, total: priced.total + (this.quote?.fee || 0) };
      },
      count() { return this.cart.reduce((sum, row) => sum + row.quantity, 0); },
      describe(row) {
        const names = (item, chosen) => this.groupsOf(item).flatMap((group) => group.modifiers).filter((m) => chosen.includes(m.id)).map((m) => m.name);
        return [...names(this.find(row.item_id), row.modifiers), ...row.choices.map((choice) => {
          const item = this.find(choice.item_id);
          const extra = names(item, choice.modifiers);
          return extra.length ? `${item.name} (${extra.join(', ')})` : item.name;
        }), row.notes ? `"${row.notes}"` : ''].filter(Boolean).join(', ');
      },
      change(row, by) {
        row.quantity = Math.min(99, row.quantity + by);
        this.cart = row.quantity < 1 ? this.cart.filter((other) => other.uid !== row.uid) : [...this.cart];
      },
      shortBy() { return this.quote ? Math.max(0, this.quote.min_order - this.totals().subtotal) : 0; },
      isOpen() { return Boolean(this.shop?.[this.service].open); },
      toggleBasket(open) {
        this.basketOpen = open;
        document.documentElement.classList.toggle('no-scroll', open);
        if (open) this.$nextTick(() => this.$refs.basketClose?.focus());
      },
    }));

    // Highlights the category that is on screen, and scrolls its tab into view.
    Alpine.data('menuTabs', () => ({
      active: null,
      init() {
        const sections = [...this.$root.querySelectorAll('[data-category]')];
        this.active = Number(sections[0]?.dataset.category);
        this.observer = new IntersectionObserver((entries) => entries.forEach((entry) => {
          if (!entry.isIntersecting) return;
          this.active = Number(entry.target.dataset.category);
          const tab = this.$root.querySelector(`[data-tab="${this.active}"]`);
          tab?.parentElement.scrollTo({ left: tab.offsetLeft - tab.parentElement.firstElementChild.offsetLeft - 40, behavior: 'smooth' });
        }), { rootMargin: '-25% 0px -65%' });
        sections.forEach((section) => this.observer.observe(section));
        this.openPending?.();
      },
      destroy() { this.observer.disconnect(); },
      jump(id) { this.$root.querySelector(`[data-category="${id}"]`)?.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' }); },
      query: '',
      matches(name) { return !this.query || name.toLowerCase().includes(this.query.trim().toLowerCase()); },
    }));
  });
})();
