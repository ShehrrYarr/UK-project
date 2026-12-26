/*
 * Connects Herozi's bundled plugins to Livewire.
 *
 * Herozi starts its plugins once, on DOMContentLoaded. With wire:navigate the page
 * body is swapped without a reload, so plugins are started here through Alpine,
 * which runs for every element that appears and cleans up when it goes away.
 */
(() => {
  if (window.usfms) return;
  window.usfms = {};

  // layout.js calls these; they normally come from Herozi's sidebar.js, which
  // cannot be loaded twice. Active links are handled by wire:current instead.
  window.findActiveMenu = window.findActiveMenu || (() => {});
  window.dropdownInit = window.dropdownInit || (() => {});

  // ---- Toasts and confirmations (SweetAlert2) ----
  window.usfms.toast = (message, type = 'success') => Swal.fire({
    toast: true, position: 'top-end', icon: type, title: message, showConfirmButton: false,
    timer: type === 'error' ? 6000 : 3000, timerProgressBar: true,
  });

  window.usfms.confirm = async (text, { title = 'Are you sure?', button = 'Yes, continue', icon = 'warning' } = {}) => {
    const result = await Swal.fire({
      title, text, icon, showCancelButton: true, confirmButtonText: button, cancelButtonText: 'Cancel',
      customClass: { confirmButton: 'btn btn-primary me-2', cancelButton: 'btn btn-light' }, buttonsStyling: false,
    });
    return result.isConfirmed;
  };

  window.addEventListener('toast', (e) => window.usfms.toast(e.detail.message, e.detail.type));

  // ---- Modals (Bootstrap) ----
  const modal = (id) => {
    const el = document.getElementById(id);
    return el ? bootstrap.Modal.getOrCreateInstance(el) : null;
  };
  window.addEventListener('open-modal', (e) => modal(e.detail.id)?.show());
  window.addEventListener('close-modal', (e) => modal(e.detail.id)?.hide());

  // An open modal's backdrop lives on <body> and would survive a page swap.
  document.addEventListener('livewire:navigating', () => {
    document.querySelectorAll('.modal.show, .offcanvas.show').forEach((el) => {
      (bootstrap.Modal.getInstance(el) || bootstrap.Offcanvas.getInstance(el))?.dispose();
      el.classList.remove('show');
    });
    document.querySelectorAll('.modal-backdrop, .offcanvas-backdrop').forEach((el) => el.remove());
    document.querySelectorAll('.tooltip').forEach((el) => el.remove());
    document.body.classList.remove('modal-open');
    document.body.removeAttribute('style');
  });

  // Theme and layout live on <html>; put them back after a page swap.
  document.addEventListener('livewire:navigated', () => {
    if (!window.ATTRIBUTES || window.DEFAULT_VALUES.AUTH_LAYOUT) return;
    Object.values(window.ATTRIBUTES).forEach((attribute) => {
      let value = sessionStorage.getItem(attribute);
      if (attribute === 'AUTH_LAYOUT' || !value) return;
      if (attribute === 'data-bs-theme' && value === 'auto') {
        value = matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
      }
      document.documentElement.setAttribute(attribute, value);
    });
  });

  // Herozi's dark sidebar is a separate setting; make it follow the theme.
  const root = document.documentElement;
  const matchSidebar = () => {
    const wanted = root.getAttribute('data-bs-theme') === 'dark' ? 'dark-sidebar' : 'light-sidebar';
    if (root.getAttribute('data-sidebar') !== wanted) root.setAttribute('data-sidebar', wanted);
  };
  new MutationObserver(matchSidebar).observe(root, { attributes: true, attributeFilter: ['data-bs-theme', 'data-sidebar'] });
  matchSidebar();

  // Delegated, so these work for elements that arrive later.
  document.addEventListener('click', (e) => {
    const toggle = e.target.closest('.toggle-password');
    if (toggle) {
      const input = toggle.previousElementSibling;
      const show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      toggle.querySelector('.toggle-icon').className = `${show ? 'ri-eye-line' : 'ri-eye-off-line'} text-muted toggle-icon`;
    }
    if (e.target.closest('#fullscreen-button')) {
      document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen?.();
    }
  });

  // A lost session or CSRF token: reload, which leads to the right login page.
  document.addEventListener('livewire:init', () => {
    Livewire.hook('request', ({ fail }) => {
      fail(({ status, preventDefault }) => {
        if (status === 419 || status === 401) {
          preventDefault();
          window.location.reload();
        } else if (status === 403) {
          preventDefault();
          window.usfms.toast('You do not have permission to do that.', 'error');
        }
      });
    });
  });

  const english = {
    days: ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'],
    daysShort: ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'],
    daysMin: ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'],
    months: ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
    monthsShort: ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
    today: 'Today', clear: 'Clear', dateFormat: 'dd/MM/yyyy', timeFormat: 'HH:mm', firstDay: 1,
  };
  const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

  document.addEventListener('alpine:init', () => {
    // x-on:click="$confirm('Delete this?', () => $wire.delete(1))"
    Alpine.magic('confirm', () => async (text, action, options) => {
      if (await window.usfms.confirm(text, options)) action();
    });

    Alpine.directive('tooltip', (el, { expression }, { cleanup }) => {
      const tip = new bootstrap.Tooltip(el, { title: expression, trigger: 'hover' });
      cleanup(() => tip.dispose());
    });

    // Air Datepicker: shows dd/mm/yyyy, keeps an ISO date in the Livewire property.
    Alpine.data('datepicker', (value) => ({
      value,
      picker: null,
      init() {
        this.picker = new AirDatepicker(this.$refs.input, {
          locale: english, autoClose: true, buttons: ['today', 'clear'],
          container: this.$root.closest('.modal') || undefined,
          position: this.$refs.input.getBoundingClientRect().left > window.innerWidth / 2 ? 'bottom right' : 'bottom left',
          selectedDates: this.value ? [`${this.value}T00:00:00`] : [],
          onSelect: ({ date }) => { this.value = date ? iso(date) : ''; },
        });
        this.$watch('value', (v) => {
          const current = this.picker.selectedDates[0];
          if (v && (!current || iso(current) !== v)) this.picker.selectDate(new Date(`${v}T00:00:00`), { silent: true });
          if (!v && current) this.picker.clear({ silent: true });
        });
      },
      destroy() { this.picker?.destroy(); },
    }));

    // Choices.js, single or multiple. Options are replaced when the server changes them.
    Alpine.data('choices', (value, options, multiple) => ({
      value,
      choices: null,
      init() {
        this.choices = new Choices(this.$refs.select, {
          removeItemButton: multiple, shouldSort: false, itemSelectText: '', allowHTML: false,
          searchEnabled: options.length > 6, placeholderValue: multiple ? 'Select...' : null,
        });
        this.fill();
        this.$refs.select.addEventListener('change', () => {
          const picked = this.choices.getValue(true);
          this.value = multiple ? picked : (picked ?? '');
        });
        this.$watch('value', () => this.fill());
      },
      fill() {
        const picked = [].concat(this.value ?? []).map(String);
        const now = [].concat(this.choices.getValue(true) ?? []).map(String);
        if (this.choices._usfmsReady && picked.join() === now.join()) return;
        this.choices._usfmsReady = true;
        const list = options.map((o) => ({ value: String(o.value), label: o.label, selected: picked.includes(String(o.value)) }));
        if (!multiple) list.unshift({ value: '', label: 'Select...', selected: !picked.filter(Boolean).length });
        this.choices.clearStore();
        this.choices.setChoices(list, 'value', 'label', true);
      },
      destroy() { this.choices?.destroy(); },
    }));

    // Kitchen screen: timers, and a sound when a newer order appears. The timers are plain
    // elements that Livewire ignores: a refresh that lands after leaving the page would
    // otherwise evaluate Alpine expressions whose component no longer exists.
    Alpine.data('kitchen', (serverTime, minutes) => ({
      offset: serverTime - Date.now(), // the screen's own clock may be wrong
      sound: localStorage.getItem('usfms-kitchen:sound') === '1',
      latest: null,
      audio: null,
      timer: null,
      init() {
        this.latest = Number(this.$root.dataset.latest);
        this.timer = setInterval(() => {
          this.$root.querySelectorAll('[data-placed]').forEach((el) => this.show(el));
          const latest = Number(this.$root.dataset.latest);
          if (latest > this.latest) { this.latest = latest; if (this.sound) this.beep(); }
        }, 1000);
      },
      destroy() { clearInterval(this.timer); this.audio?.close(); },
      toggleSound() {
        this.sound = !this.sound;
        localStorage.setItem('usfms-kitchen:sound', this.sound ? '1' : '0');
        if (this.sound) this.beep();
      },
      beep() {
        this.audio ??= new AudioContext();
        this.audio.resume();
        [0, 0.25, 0.5].forEach((delay) => {
          const tone = this.audio.createOscillator();
          const volume = this.audio.createGain();
          const start = this.audio.currentTime + delay;
          tone.frequency.value = 880;
          volume.gain.setValueAtTime(0.4, start);
          volume.gain.exponentialRampToValueAtTime(0.001, start + 0.2);
          tone.connect(volume).connect(this.audio.destination);
          tone.start(start);
          tone.stop(start + 0.2);
        });
      },
      show(el) {
        const s = Math.max(0, Math.floor((Date.now() + this.offset - el.dataset.placed) / 1000));
        const pad = (n) => String(n).padStart(2, '0');
        const share = s / (minutes * 60);
        el.textContent = s < 3600 ? `${Math.floor(s / 60)}:${pad(s % 60)}` : `${Math.floor(s / 3600)}h ${pad(Math.floor((s % 3600) / 60))}m`;
        el.className = `badge fs-5 ${share < 0.5 ? 'bg-success' : (share < 1 ? 'bg-warning' : 'bg-danger')}`;
      },
    }));

    // A Leaflet map with one pin that can be dragged to the shop's front door.
    Alpine.data('shopPin', (lat, lng, tiles, attribution) => ({
      lat, lng, map: null, pin: null,
      init() {
        const at = () => (this.lat && this.lng ? [Number(this.lat), Number(this.lng)] : null);
        this.map = L.map(this.$refs.map, { scrollWheelZoom: false }).setView(at() || [54.2, -2.8], at() ? 16 : 5);
        L.tileLayer(tiles, { attribution, maxZoom: 19 }).addTo(this.map);
        const place = (point) => {
          if (!this.pin) {
            this.pin = L.marker(point, { draggable: true, alt: 'Shop location' }).addTo(this.map);
            this.pin.on('dragend', () => this.keep(this.pin.getLatLng()));
          }
          this.pin.setLatLng(point);
        };
        if (at()) place(at());
        this.map.on('click', (e) => this.keep(e.latlng));
        this.$watch('lat', () => this.$nextTick(() => { if (at()) { place(at()); this.map.setView(at(), Math.max(this.map.getZoom(), 15)); } }));
        this.resize = new ResizeObserver(() => this.map.invalidateSize());
        this.resize.observe(this.$refs.map);
      },
      keep(point) { this.lng = Number(point.lng.toFixed(6)); this.lat = Number(point.lat.toFixed(6)); },
      destroy() { this.resize?.disconnect(); this.map?.remove(); },
    }));

    Alpine.data('chart', (options) => ({
      chart: null,
      init() {
        // ApexCharts only understands hex, while some theme colours are rgba().
        const css = (name) => {
          const canvas = document.createElement('canvas').getContext('2d');
          canvas.fillStyle = getComputedStyle(document.documentElement).getPropertyValue(`--bs-${name}`).trim() || '#888888';
          if (canvas.fillStyle.startsWith('#')) return canvas.fillStyle;
          return `#${canvas.fillStyle.match(/[\d.]+/g).slice(0, 3).map((n) => Number(n).toString(16).padStart(2, '0')).join('')}`;
        };
        this.chart = new ApexCharts(this.$refs.chart, {
          ...options,
          colors: (options.colors || ['primary']).map(css),
          chart: { toolbar: { show: false }, fontFamily: 'inherit', foreColor: css('secondary-color'), ...options.chart },
          dataLabels: { enabled: false },
          grid: { borderColor: css('border-color') },
          yaxis: options.pounds ? { labels: { formatter: (v) => `£${Number(v).toLocaleString('en-GB')}` } } : {},
        });
        this.chart.render();
      },
      destroy() { this.chart?.destroy(); },
    }));
  });
})();
