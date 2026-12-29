/*
 * Fryline TV Menu: draws a shop's menu on a TV and keeps it up to date, all day, without anyone touching it.
 * The page is also the preview on the website; then the menu is already in it and nothing is asked or stored.
 * TV boxes can have old browsers, so no syntax newer than 2018 here.
 */
(function () {
  'use strict';

  var LOOK = 10;            // seconds between looks at the change file
  var WAITING = 4;          // seconds between checks whether a manager has entered the code
  var OFFLINE_AFTER = 60;   // seconds without the server before the small red dot shows
  var FLIP = 10 * 60;       // seconds until the coloured band changes sides, so that it does not burn in
  var STORE = 'fryline-tv';

  var page = window.FRYLINE_TV;
  var stage = document.getElementById('stage');
  var version = (/FrylineTV\/([\w.]+)/.exec(navigator.userAgent) || [])[1];

  // ---- Drawing ----

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
  }

  function pounds(pence) { return '£' + Math.floor(pence / 100) + '.' + ('0' + pence % 100).slice(-2); }

  /** Makes text smaller until it fits its box, down to a size that can still be read. Letters may reach a little outside their line. */
  function fit(node, smallest) {
    var size = parseFloat(getComputedStyle(node).fontSize);
    while (size > smallest && (node.scrollWidth > node.clientWidth + 1 || node.scrollHeight > node.clientHeight + size * .6)) node.style.fontSize = (size -= 2) + 'px';
  }

  function prices(dish) {
    var box = el('div', 'prices');
    function add(label, amount, both) {
      var price = el('div', both ? 'price both' : 'price');
      if (label) price.appendChild(el('small', '', label));
      var strong = el('strong');
      if (dish.from) strong.appendChild(el('em', '', 'From'));
      strong.appendChild(document.createTextNode(amount));
      price.appendChild(strong);
      box.appendChild(price);
    }
    if (dish.sold_out) add('', 'Sold out');
    else if (dish.eat_in === dish.takeaway) add('', pounds(dish.takeaway));
    else { add('Eat In', pounds(dish.eat_in), true); add('Takeaway', pounds(dish.takeaway), true); }
    return box;
  }

  function dishCard(dish, photos) {
    var card = el('article', dish.sold_out ? 'dish gone' : 'dish');
    if (photos) {
      var photo = el('div', 'photo');
      var letter = function () { photo.appendChild(el('b', '', dish.name.charAt(0))); };
      if (!dish.image) letter();
      else {
        var img = el('img');
        img.alt = '';
        img.onerror = function () { img.remove(); letter(); };
        img.src = dish.image;
        photo.appendChild(img);
      }
      card.appendChild(photo);
    }
    var words = el('div', 'words');
    words.appendChild(el('div', 'name', dish.name));
    if (photos && dish.description) words.appendChild(el('div', 'about', dish.description));
    words.appendChild(prices(dish));
    card.appendChild(words);
    return card;
  }

  /** Splits long categories into pages of about the same size, so that no page has a single dish left over. */
  function pagesOf(menu) {
    var pages = [];
    menu.slides.forEach(function (slide) {
      if (slide.type === 'poster') { pages.push({ key: slide.id, slide: slide, seconds: slide.seconds }); return; }
      var photos = slide.items.filter(function (dish) { return dish.image; }).length * 2 >= slide.items.length;
      var count = Math.ceil(slide.items.length / (photos ? 6 : 12));
      for (var i = 0, at = 0; i < count; i++) {
        var size = Math.ceil((slide.items.length - at) / (count - i));
        pages.push({ key: slide.id + '/' + i, slide: slide, items: slide.items.slice(at, at + size), photos: photos, number: i, count: count, seconds: menu.seconds });
        at += size;
      }
    });
    return pages;
  }

  function menuBoard(menu, entry, flipped) {
    var highlight = entry.slide.id.indexOf('category:') !== 0;
    var board = el('div', 'board menu' + (highlight ? ' highlight' : '') + (flipped ? ' flip' : ''));
    var band = el('aside', 'band');
    var logo = el('div', 'logo');
    if (menu.brand.logo) {
      var img = el('img');
      img.alt = menu.brand.name;
      img.onerror = function () { img.remove(); logo.appendChild(el('span', '', menu.brand.name)); };
      img.src = menu.brand.logo;
      logo.appendChild(img);
    } else logo.appendChild(el('span', '', menu.brand.name));
    band.appendChild(logo);
    band.appendChild(el('h1', 'title', entry.slide.title));
    if (entry.count > 1) {
      var dots = el('div', 'pages');
      for (var i = 0; i < entry.count; i++) dots.appendChild(el('i', i === entry.number ? 'on' : ''));
      band.appendChild(dots);
    }
    board.appendChild(band);
    var dishes = el('main', 'dishes ' + (entry.photos ? 'photos n' + entry.items.length : 'list'));
    if (!entry.photos) dishes.style.gridTemplateRows = 'repeat(' + (upright ? Math.max(8, entry.items.length) : Math.max(4, Math.ceil(entry.items.length / 2))) + ', minmax(0, 1fr))';
    entry.items.forEach(function (dish) { dishes.appendChild(dishCard(dish, entry.photos)); });
    board.appendChild(dishes);
    var notes = el('footer', 'notes');
    [menu.allergy].concat(menu.fees).forEach(function (note) { notes.appendChild(el('span', '', note)); });
    board.appendChild(notes);
    return board;
  }

  function posterBoard(entry) {
    var board = el('div', 'board poster');
    var img = el('img');
    img.alt = entry.slide.title;
    img.src = entry.slide.image;
    board.appendChild(img);
    return board;
  }

  function messageBoard(title, text) {
    var board = el('div', 'board message');
    board.appendChild(el('h1', '', title));
    if (text) board.appendChild(el('p', '', text));
    return board;
  }

  function show(board, again) {
    var old = [].slice.call(stage.children);
    if (again) { board.style.animation = 'none'; old.forEach(function (node) { node.remove(); }); }
    else {
      old.forEach(function (node) { node.classList.add('leaving'); });
      setTimeout(function () { old.forEach(function (node) { node.remove(); }); }, 520);
    }
    // A few pixels to and fro, which nobody sees but the panel does.
    drift = (drift + 1) % DRIFT.length;
    board.style.transform = 'translate(' + DRIFT[drift][0] + 'px,' + DRIFT[drift][1] + 'px)';
    stage.appendChild(board);
    [].forEach.call(board.querySelectorAll('.title'), function (node) { fit(node, 56); });
    [].forEach.call(board.querySelectorAll('.name'), function (node) { fit(node, 28); });
    // Without its description a dish still has its name and price, but not the other way round.
    [].forEach.call(board.querySelectorAll('.words'), function (node) { if (node.scrollHeight > node.clientHeight + 4 && node.querySelector('.about')) node.querySelector('.about').remove(); });
  }
  var DRIFT = [[0, 0], [8, 4], [4, 10], [-6, 6], [-10, -4], [-2, -10], [7, -7]];
  var drift = 0;

  // ---- The picture on the wall: which way up, how large ----

  var turn = 0, upright = false;

  function place() {
    var width = upright ? 1080 : 1920, height = upright ? 1920 : 1080;
    var sideways = turn === 90 || turn === 270;
    var scale = Math.min(window.innerWidth / (sideways ? height : width), window.innerHeight / (sideways ? width : height));
    stage.className = upright ? 'tall' : 'wide';
    stage.style.transform = 'rotate(' + turn + 'deg) scale(' + scale + ') translate(-50%, -50%)';
  }
  window.addEventListener('resize', place);

  // ---- Turning the pages ----

  var menu = null, pages = [], at = 0, timer = null, flipped = false, lastFlip = Date.now();

  function draw(again) {
    clearTimeout(timer);
    if (!pages.length) { show(messageBoard(menu.brand.name, 'Welcome! Please ask our staff for the menu.'), again); return; }
    at = at % pages.length;
    var entry = pages[at];
    if (!again && Date.now() - lastFlip > FLIP * 1000) { flipped = !flipped; lastFlip = Date.now(); }
    show(entry.slide.type === 'poster' ? posterBoard(entry) : menuBoard(menu, entry, flipped), again);
    timer = setTimeout(function () { at++; draw(pages.length === 1); }, Math.max(3, entry.seconds) * 1000);
    if (pages.length === 1 && Date.now() - lastFlip > FLIP * 1000) { flipped = !flipped; lastFlip = Date.now(); }
  }

  function use(next, preview) {
    var first = menu === null;
    var current = pages.length ? pages[at % pages.length].key : null;
    menu = next;
    upright = menu.turn !== 0;
    turn = preview ? 0 : menu.turn; // a preview stands upright on a screen that lies wide
    place();
    Object.keys(menu.colours).forEach(function (name) { document.documentElement.style.setProperty('--' + name.replace('_', '-'), menu.colours[name]); });
    document.body.style.background = menu.colours.brand;
    pages = pagesOf(menu);
    // A price that changes on the page in view changes there, without a jump.
    var same = pages.findIndex(function (entry) { return entry.key === current; });
    if (same >= 0) at = same;
    draw(!first && same >= 0);
  }

  if (page.menu) {
    use(page.menu, true);
    return;
  }

  // ---- What this TV remembers, also without a connection and after a power cut ----

  var kept = {};
  try { kept = JSON.parse(localStorage.getItem(STORE)) || {}; } catch (e) { /* starts with a new code */ }
  function keep(changes) {
    Object.keys(changes).forEach(function (key) { kept[key] = changes[key]; });
    try { localStorage.setItem(STORE, JSON.stringify(kept)); } catch (e) { /* still works until it is switched off */ }
  }

  /** @return a promise of {status, body}; it fails only when the server cannot be reached */
  function ask(url, options) {
    var abort = new AbortController();
    var late = setTimeout(function () { abort.abort(); }, 10000);
    options = options || {};
    options.signal = abort.signal;
    options.cache = 'no-store';
    return fetch(url, options).then(function (response) {
      return response.text().then(function (text) {
        clearTimeout(late);
        if (response.status >= 500 || response.status === 429) throw new Error('busy');
        return { status: response.status, body: text };
      });
    }, function (error) { clearTimeout(late); throw error; });
  }

  function api(path, token, data) {
    var headers = { Accept: 'application/json', 'X-App-Version': version || 'browser' };
    if (token) headers.Authorization = 'Bearer ' + token;
    if (data) headers['Content-Type'] = 'application/json';
    return ask(page.root + '/api/v1/tv/' + path, { method: data ? 'POST' : 'GET', headers: headers, body: data ? JSON.stringify(data) : undefined })
      .then(function (answer) { answer.body = JSON.parse(answer.body); return answer; }); // a hotel-style login page is not an answer
  }

  // ---- Connecting ----

  function deviceName() {
    var model = /FrylineTV\/[\w.]+ \(([^)]+)\)/.exec(navigator.userAgent);
    return model ? model[1].slice(0, 100) : 'TV with a browser';
  }

  function showCode() {
    var board = el('div', 'board pair');
    var left = el('div');
    left.appendChild(el('h1', '', 'Connect this TV'));
    var steps = el('ol');
    ['Scan the QR code with your phone, or open “TV menus” in your shop on the website.', 'Sign in as a Shop Admin or Super Admin.', 'Choose what this TV shows and enter the code.'].forEach(function (step) { steps.appendChild(el('li', '', step)); });
    left.appendChild(steps);
    var code = kept.pairing ? kept.pairing.code : '';
    left.appendChild(el('div', 'code', code ? code.slice(0, 3) + ' ' + code.slice(3) : '· · ·'));
    left.appendChild(el('div', 'status', code ? 'This TV goes on by itself.' : 'Waiting for the internet…'));
    board.appendChild(left);
    var qr = el('div', 'qr');
    if (code) qr.innerHTML = kept.pairing.qr; // an SVG from our own server
    board.appendChild(qr);
    menu = null; pages = []; turn = 0; upright = false;
    clearTimeout(timer);
    document.body.style.background = '#17130f';
    place();
    show(board, true);
  }

  function newCode() {
    return api('pair', null, { name: deviceName() }).then(function (answer) {
      if (answer.status !== 201) throw new Error('no code');
      keep({ pairing: { code: answer.body.code, qr: answer.body.qr, token: answer.body.token, until: Date.now() + answer.body.minutes * 60000 } });
      showCode();
    });
  }

  function waitForManager() {
    if (!kept.pairing || kept.pairing.until < Date.now()) return newCode();
    return api('menu', kept.pairing.token).then(function (answer) {
      if (answer.status === 401) return; // not yet
      if (answer.status !== 200) throw new Error('refused');
      keep({ token: kept.pairing.token, pairing: null });
      return accept(answer.body, null);
    });
  }

  // ---- Keeping up to date ----

  var lastAsked = 0, lastPulse = null, lastHeard = Date.now(), started = Date.now();

  /** Photos first, so that a new menu never appears with holes in it. A slow one does not hold up a new price for long. */
  function ready(next) {
    var wanted = [];
    next.slides.forEach(function (slide) { (slide.items || [slide]).forEach(function (row) { if (row.image) wanted.push(row.image); }); });
    if (next.brand.logo) wanted.push(next.brand.logo);
    var all = Promise.all(wanted.map(function (url) {
      return new Promise(function (done) { var img = new Image(); img.onload = img.onerror = done; img.src = url; });
    }));
    if (navigator.serviceWorker) {
      navigator.serviceWorker.ready.then(function (registration) { registration.active.postMessage({ type: 'keep', page: page.root + '/tv', files: page.files, images: wanted }); });
    }
    return Promise.race([all, new Promise(function (done) { setTimeout(done, 6000); })]);
  }

  function accept(body, pulse) {
    keep({ hash: body.hash, pulse: body.pulse, check: body.check });
    lastAsked = Date.now();
    lastPulse = pulse;
    if (body.page !== page.version && sessionStorage.getItem(STORE) !== body.page) {
      sessionStorage.setItem(STORE, body.page); // once for each release, whatever happens
      location.reload();
      return;
    }
    if (!body.menu) { if (!menu) use(kept.menu); return; }
    return ready(body.menu).then(function () {
      keep({ menu: body.menu });
      use(body.menu);
    });
  }

  function lookForChanges() {
    var due = Date.now() - lastAsked > (kept.check || 60) * 1000;
    var look = kept.pulse ? ask(kept.pulse).then(function (answer) { return answer.status === 200 ? answer.body : null; }) : Promise.resolve(null);
    return look.then(function (pulse) {
      if (!due && (pulse === null || pulse === lastPulse)) return;
      return api('menu?hash=' + (menu && kept.hash ? kept.hash : ''), kept.token).then(function (answer) {
        if (answer.status === 200) return accept(answer.body, pulse);
        if (answer.status === 401) {
          keep({ token: null, menu: null, hash: null, pulse: null, pairing: null });
          showCode();
          return waitForManager();
        }
        // Suspended or closed: nothing to sell, so no old prices either. It comes back by itself.
        keep({ menu: null, hash: null });
        clearTimeout(timer);
        menu = null; pages = [];
        lastAsked = Date.now() - ((kept.check || 60) - 60) * 1000;
        show(messageBoard('Closed', 'This screen is switched off at the moment.'), true);
      });
    });
  }

  function tick() {
    var work;
    try { work = kept.token ? lookForChanges() : waitForManager(); } catch (error) { work = Promise.reject(error); }
    work.then(function () { lastHeard = Date.now(); }, function () { /* the last menu stays; tried again below */ }).then(function () {
      document.getElementById('offline').hidden = Date.now() - lastHeard < OFFLINE_AFTER * 1000;
      // A fresh start every night, when nobody is looking, keeps a small TV box quick.
      var hour = new Date().getHours();
      if (Date.now() - started > 20 * 3600000 && hour >= 3 && hour < 5 && Date.now() - lastHeard < 30000) location.reload();
      setTimeout(tick, (kept.token ? LOOK : WAITING) * 1000);
    });
  }

  if (navigator.serviceWorker) navigator.serviceWorker.register(page.root + '/tv-sw.js', { scope: page.root + '/tv' }).catch(function () { /* works, but not after a restart without internet */ });
  if (navigator.wakeLock) {
    var stayAwake = function () { if (!document.hidden) navigator.wakeLock.request('screen').catch(function () {}); };
    document.addEventListener('visibilitychange', stayAwake);
    stayAwake();
  }

  place();
  if (kept.token && kept.menu) use(kept.menu); else if (!kept.token) showCode();
  tick();
}());
