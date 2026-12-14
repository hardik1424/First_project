/* My account (/account): log in with mobile number + OTP, then see orders, tracking and details.
 * Talks to /tm-account/* (backend/app/Theme/AccountFront.php). The login cookie is HTTP-only: this script never sees it. */
(function () {
  'use strict';
  var $ = function (id) { return document.getElementById(id); };
  var phone = '', timer = null, data = null;
  var WA = '919712359275';
  var STATUS = { unfulfilled: 'Order placed', packed: 'Packed', shipped: 'Shipped', delivered: 'Delivered', rto: 'Returned', cancelled: 'Cancelled' };
  var STEP = { unfulfilled: 0, packed: 1, shipped: 2, delivered: 3 };

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function rs(n) { n = Number(n) || 0; return '₹' + n.toLocaleString('en-IN', { minimumFractionDigits: n % 1 ? 2 : 0, maximumFractionDigits: 2 }); }
  function day(s) { var d = new Date(String(s).replace(' ', 'T') + '+05:30'); return isNaN(d) ? s : d.toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' }); }
  function safeUrl(u) { return /^(https:\/\/|\/(?!\/))/.test(String(u || '')) ? u : ''; }

  function call(path, body) {
    var opt = { credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
    if (body && path === 'verify') { try { body.vid = localStorage.getItem('tm_vid') || ''; } catch (e) { /* private mode */ } }   // shop visitor id, for Customers > Segments
    if (body) { opt.method = 'POST'; opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(body); }
    return fetch('/tm-account/' + path, opt).then(function (r) {
      return r.json().catch(function () { return { ok: false, error: 'Something went wrong. Please try again.' }; }).then(function (j) {
        if (!j.ok) { var e = new Error(j.error || 'Something went wrong.'); e.status = r.status; e.open = j.login_open; throw e; }
        return j.data;
      });
    }, function () { throw new Error('No internet connection. Please try again.'); });
  }

  function show(which) {
    $('acLoading').hidden = true; $('acLogin').hidden = which !== 'login'; $('acHome').hidden = which !== 'home';
  }
  function err(id, msg) { var e = $(id); e.textContent = msg || ''; e.hidden = !msg; }

  /* ---------- login ---------- */
  function countdown(sec) {
    clearInterval(timer); $('acResend').hidden = true;
    var left = sec;
    var tick = function () {
      if (left <= 0) { clearInterval(timer); $('acTimer').textContent = ''; $('acResend').hidden = false; return; }
      $('acTimer').textContent = 'Resend OTP in ' + left + 's'; left--;
    };
    tick(); timer = setInterval(tick, 1000);
  }
  function sendOtp(btn) {
    err('acErr', '');
    var p = $('acPhone').value.replace(/\D/g, '').slice(-10);
    if (!/^[6-9]\d{9}$/.test(p)) { err('acErr', 'Enter your 10 digit mobile number.'); $('acPhone').focus(); return; }
    btn.disabled = true;
    call('otp', { phone: p }).then(function (r) {
      phone = p; try { localStorage.setItem('tm_ac_phone', p); } catch (x) { /* private mode */ }
      $('acTo').textContent = '+91 ' + r.phone;
      $('acPhoneForm').hidden = true; $('acCodeForm').hidden = false; $('acSub').textContent = 'We sent you a one-time code by SMS.';
      $('acCode').value = ''; $('acCode').focus(); countdown(r.wait || 30);
    }, function (e) { err('acErr', e.message); }).then(function () { btn.disabled = false; });
  }
  // autofill / paste: "+91 98765 43210", "098765 43210" or "9876543210" all become the 10 digits
  function tidy() {
    var el = $('acPhone'), d = el.value.replace(/\D/g, '');
    if (d.length > 10) { d = d.slice(-10); }
    if (d !== el.value) { el.value = d; }
  }
  $('acPhone').addEventListener('input', tidy);
  $('acPhone').addEventListener('change', tidy);
  // the number used last time on this phone is filled in (only the number, saved in this browser)
  try {
    var last = localStorage.getItem('tm_ac_phone');
    if (!last) { var ck = JSON.parse(localStorage.getItem('tmck_f') || '{}'); last = String(ck.phone || '').replace(/\D/g, '').slice(-10); }   // or the number typed at checkout
    if (last && /^[6-9]\d{9}$/.test(last) && !$('acPhone').value) { $('acPhone').value = last; }
  } catch (x) { /* private mode */ }
  $('acPhoneForm').addEventListener('submit', function (e) { e.preventDefault(); sendOtp($('acSend')); });
  $('acResend').addEventListener('click', function () { $('acPhone').value = phone; sendOtp(this); });
  $('acChange').addEventListener('click', function () {
    clearInterval(timer); $('acCodeForm').hidden = true; $('acPhoneForm').hidden = false; err('acErr', '');
    $('acSub').textContent = 'Log in with your mobile number to see your orders and track them.'; $('acPhone').focus();
  });
  $('acCode').addEventListener('input', function () {
    this.value = this.value.replace(/\D/g, '').slice(0, 6);
    if (this.value.length === 6) { $('acCodeForm').requestSubmit ? $('acCodeForm').requestSubmit() : verify(); }
  });
  function verify() {
    var b = $('acVerify'); if (b.disabled) { return; }
    err('acErr', '');
    var c = $('acCode').value;
    if (c.length !== 6) { err('acErr', 'Enter the 6 digit OTP.'); return; }
    b.disabled = true;
    call('verify', { phone: phone, code: c }).then(function (r) { clearInterval(timer); data = r; home(); }, function (e) { err('acErr', e.message); $('acCode').select(); }).then(function () { b.disabled = false; });
  }
  $('acCodeForm').addEventListener('submit', function (e) { e.preventDefault(); verify(); });

  /* ---------- account ---------- */
  function niceDate(d) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(d || ''));
    if (!m) { return d; }
    var t = new Date(+m[1], +m[2] - 1, +m[3]);
    return t.toLocaleDateString('en-IN', { weekday: 'short', day: 'numeric', month: 'short' });
  }
  var STEPS = ['Placed', 'Packed', 'Shipped', 'Delivered'];

  // ---- Order progress bar with the TM boy (5 steps: Placed, Packed, Shipped, Out for delivery, Delivered).
  // It stands still; only when the order moved on since the last visit does the boy run / ride to the new step (once).
  var OBN = ['Placed', 'Packed', 'Shipped', 'Out for delivery', 'Delivered'], OBP = [6, 28, 50, 72, 88];
  var VAN = '<svg viewBox="0 0 96 46" aria-hidden="true"><rect x="4" y="12" width="64" height="26" rx="5" fill="#E8742A"/><path d="M68 18h12l10 10v10H68z" fill="#C94C0A"/><path d="M72 21h7l6 7H72z" fill="#FFE7C7"/><rect x="4" y="12" width="64" height="5" rx="2.5" fill="#C94C0A"/><text x="36" y="32" font-size="9" font-weight="800" text-anchor="middle" fill="#fff">TM</text><g class="wh"><circle cx="22" cy="39" r="7" fill="#3A2418"/><circle cx="22" cy="39" r="3" fill="#E9DCC6"/></g><g class="wh"><circle cx="76" cy="39" r="7" fill="#3A2418"/><circle cx="76" cy="39" r="3" fill="#E9DCC6"/></g></svg>';
  function stepOf(o) { var s = o.status; return s === 'delivered' ? 4 : s === 'shipped' ? (o.out ? 3 : 2) : s === 'packed' ? 1 : 0; }
  function charBar(o) {
    var at = stepOf(o);
    return '<div class="ob" data-at="' + at + '" data-key="' + esc(o.number) + '" role="img" aria-label="Order progress: ' + OBN[at] + '">' +
      '<div class="ob-stage"><div class="ob-house"><svg viewBox="0 0 54 50" aria-hidden="true"><path d="M4 22L27 3l23 19v26H4z" fill="#FFE7C7" stroke="#C94C0A" stroke-width="2" stroke-linejoin="round"/><g class="ob-door"><rect x="21" y="26" width="13" height="22" rx="2" fill="#C94C0A"/></g></svg></div>' +
      '<div class="ob-conf"></div><div class="ob-track"><div class="ob-fill"></div></div>' +
      OBN.map(function (n, i) { return '<span class="ob-dot" style="left:' + OBP[i] + '%"></span><span class="ob-lbl" style="left:' + OBP[i] + '%">' + n + '</span>'; }).join('') +
      '<div class="ob-van">' + VAN + '</div>' +
      '<div class="ob-hero"><i class="ob-sh"></i><span class="ob-dust"></span><span class="ob-dust d2"></span><div class="ob-fig"><img class="ob-stand" src="/store/img/ob-stand.webp" alt="" width="50" height="76"><img class="ob-run" src="/store/img/ob-run.webp" alt="" width="62" height="76"></div></div></div></div>';
  }
  function obState(r, i, open) {
    var q = function (c) { return r.querySelector(c); }, onVan = i === 2 || i === 3;
    q('.ob-fill').style.width = OBP[i] + '%';
    [].forEach.call(r.querySelectorAll('.ob-dot'), function (d, k) { d.classList.toggle('on', k <= i); d.textContent = k <= i ? '✓' : ''; });
    [].forEach.call(r.querySelectorAll('.ob-lbl'), function (d, k) { d.classList.toggle('on', k <= i); });
    q('.ob-house').classList.toggle('show', i >= 3); q('.ob-house').classList.toggle('open', i === 4 && open !== false);
    q('.ob-van').classList.toggle('show', onVan); q('.ob-van').style.left = OBP[i] + '%';
    var hero = q('.ob-hero');   // on its way (packed, shipped, out for delivery): the boy keeps running, the van keeps driving; delivered: he stands beside the open door
    hero.classList.remove('onvan'); hero.classList.toggle('run', i >= 1 && i <= 3); q('.ob-van').classList.toggle('drive', onVan);
    hero.style.left = (onVan ? OBP[i] - 17 : i === 4 ? 74 : OBP[i]) + '%';
  }
  function obStatic(root) { [].forEach.call(root.querySelectorAll('.ob'), function (r) { obState(r, +r.getAttribute('data-at')); }); }
  function obPlay(root) {
    var r = root.querySelector('.ob'); if (!r) { return; }
    var at = +r.getAttribute('data-at'), k = 'tm_ob_' + r.getAttribute('data-key'), prev = null;
    try { prev = localStorage.getItem(k); localStorage.setItem(k, String(at)); } catch (e) { /* private mode */ }
    if (prev === null || isNaN(+prev) || +prev >= at || +prev < 0) { obState(r, at); return; }
    var hero = r.querySelector('.ob-hero'), van = r.querySelector('.ob-van');
    r.classList.add('noanim'); obState(r, +prev, false); void r.offsetWidth; r.classList.remove('noanim');
    obState(r, at, false); hero.classList.add('run'); if (at === 2 || at === 3) { van.classList.add('drive'); }
    setTimeout(function () {
      hero.classList.toggle('run', at >= 1 && at <= 3); van.classList.toggle('drive', at === 2 || at === 3);
      if (at === 4) { r.querySelector('.ob-house').classList.add('open'); var cf = r.querySelector('.ob-conf'); if (!cf.firstChild) { for (var n = 0; n < 16; n++) { var c = document.createElement('i'); c.style.background = ['#C94C0A', '#F6B640', '#14a050', '#e2703f'][n % 4]; c.style.setProperty('--x', (Math.random() * 90 - 70) + 'px'); c.style.setProperty('--y', (-Math.random() * 60 - 10) + 'px'); c.style.animationDelay = (n * 0.03) + 's'; cf.appendChild(c); } } cf.classList.add('go'); }
    }, 1800);
  }
  function retCard(q) {
    var tr = q.awb ? safeUrl(q.track_url) : '';
    return '<div class="ac-ret ac-ret--' + esc(q.status) + '"><b>' + (q.kind === 'exchange' ? 'Exchange' : 'Return') + ': ' + esc(q.label) + '</b><p>' + esc(q.text) + '</p>' +
      (q.kind === 'exchange' && q.want ? '<p>Wanted instead: <b>' + esc(q.want) + '</b></p>' : '') + (q.reply ? '<p><i>' + esc(q.reply) + '</i></p>' : '') +
      '<ul>' + q.items.map(function (i) { return '<li>' + esc(i.title) + (i.variant ? ' (' + esc(i.variant) + ')' : '') + ' × ' + i.qty + '</li>'; }).join('') + '</ul>' +
      (q.awb ? '<p>' + esc(q.courier) + ' · AWB ' + esc(q.awb) + (q.pickup_at ? ' · pickup ' + esc(q.pickup_at) : '') + (tr ? ' · <a href="' + esc(tr) + '" target="_blank" rel="noopener">Track</a>' : '') + '</p>' : '') +
      (q.can_cancel ? '<button type="button" class="ac-ret-cancel" data-id="' + q.id + '">Cancel this request</button>' : '') + '</div>';
  }
  // Inside an order: the latest request, or a button that opens the Returns page for this order
  function returnHtml(o) {
    var r = o.return;
    if (!r) { return ''; }
    var h = r.request ? retCard(r.request) : '';
    if (r.can) { h += '<button type="button" class="ac-ret-go" data-order="' + esc(o.number) + '">Return or exchange</button>'; }
    else if (r.why && !r.request) { h += '<p class="ac-meta">' + esc(r.why) + '</p>'; }
    return h;
  }
  var RET_REASONS = { wrong_item: 'I got the wrong perfume', damaged: 'The bottle was damaged or broken', leaking: 'The bottle is leaking', not_as_described: 'The smell is not what I expected', other: 'Another reason' };

  function orderHtml(o) {
    var st = o.status, cut = st === 'cancelled' || st === 'rto', at = STEP[st] || 0;
    var count = o.items.reduce(function (n, i) { return n + i.qty; }, 0);
    var first = o.items[0] || { title: '' }, img = safeUrl(first.img);
    var more = o.items.length > 1 ? ' + ' + (o.items.length - 1) + ' more' : '';
    var line = st === 'delivered' ? 'Delivered' : st === 'shipped' ? (o.out ? 'Out for delivery today' : o.etd ? 'Arriving ' + niceDate(o.etd) : 'On the way')
      : st === 'packed' ? (o.etd ? 'Packed · arriving ' + niceDate(o.etd) : 'Packed, ships soon') : cut ? (STATUS[st] || st) : 'Order placed';
    var track = cut ? '' : safeUrl(o.track_url);
    var help = 'https://wa.me/' + WA + '?text=' + encodeURIComponent('Hi TMPH, I need help with my order ' + o.number);
    var bar = cut ? '' : charBar(o);
    var items = o.items.map(function (i) {
      var url = safeUrl(i.url), im = safeUrl(i.img);
      return '<' + (url ? 'a href="' + esc(url) + '"' : 'div') + ' class="ac-item">' + (im ? '<img src="' + esc(im) + '" alt="" loading="lazy" width="48" height="48">' : '<span class="ac-noimg"></span>') +
        '<div><b>' + esc(i.title) + '</b><small>' + (i.variant ? esc(i.variant) + ' · ' : '') + 'Qty ' + i.qty + '</small></div><em>' + rs(i.price * i.qty) + '</em></' + (url ? 'a' : 'div') + '>';
    }).join('');
    var rows = [['Items', rs(o.subtotal)]];
    if (o.discount > 0) { rows.push(['Discount', '− ' + rs(o.discount)]); }
    if (o.shipping > 0) { rows.push(['Shipping', rs(o.shipping)]); }
    if (o.cod_fee > 0) { rows.push(['COD charge', rs(o.cod_fee)]); }
    if (o.tax_added && o.tax > 0) { rows.push(['GST', rs(o.tax)]); }
    rows.push(['Total', '<b>' + rs(o.total) + '</b>']);
    if (o.paid > 0 && o.paid < o.total) { rows.push(['Paid', rs(o.paid)], ['To pay on delivery', rs(o.total - o.paid)]); }
    return '<article class="ac-order s-' + esc(st) + '" data-order="' + esc(o.number) + '"><details><summary>' +
      (img ? '<img class="ac-oimg" src="' + esc(img) + '" alt="" loading="lazy" width="64" height="64">' : '<span class="ac-oimg"></span>') +
      '<div class="ac-oinfo"><span class="ac-badge s-' + esc(st) + '">' + esc(line) + '</span><b>' + esc(first.title) + esc(more) + '</b>' +
      '<small>' + rs(o.total) + ' · ' + esc(day(o.date)) + ' · #' + esc(o.number) + '</small></div><i class="ac-chev" aria-hidden="true"></i></summary>' +
      '<div class="ac-od">' + bar + '<div class="ac-items">' + items + '</div><dl>' + rows.map(function (r) { return '<dt>' + r[0] + '</dt><dd>' + r[1] + '</dd>'; }).join('') + '</dl>' +
        '<p class="ac-meta">' + esc(o.payment) + ' · ' + count + ' item' + (count === 1 ? '' : 's') + (o.courier || o.awb ? '<br>' + esc(o.courier) + (o.awb ? ' · AWB ' + esc(o.awb) : '') : '') + '</p>' +
        (o.address.length ? '<p class="ac-meta">' + o.address.map(esc).join(', ') + '</p>' : '') +
        returnHtml(o) +
        '<a class="ac-help" href="' + esc(help) + '" target="_blank" rel="noopener">Need help with this order?</a></div></details>' +
      (track ? '<a class="ac-track" href="' + esc(track) + '" target="_blank" rel="noopener">Track</a>' : '') + '</article>';
  }

  // Live tracking card on the menu: the newest order, 4 circles and the status
  function renderLive() {
    var box = $('acLive'), o = data.orders[0];
    // the order on its way comes first (shipped, then packed); otherwise the newest one
    var way = function (k) { return data.orders.filter(function (x) { return x.status === k; })[0]; };
    o = way('shipped') || way('packed') || o;
    if (!o) { box.hidden = true; box.innerHTML = ''; return; }
    var st = o.status, cut = st === 'cancelled' || st === 'rto', at = STEP[st] || 0;
    var line = st === 'delivered' ? 'Delivered' : st === 'shipped' ? (o.out ? 'Out for delivery today' : o.etd ? 'Arriving ' + niceDate(o.etd) : 'On the way')
      : st === 'packed' ? (o.etd ? 'Packed · arriving ' + niceDate(o.etd) : 'Packed, ships soon') : cut ? (STATUS[st] || st) : 'Order placed';
    var first = o.items[0] || { title: '' }, im = safeUrl(first.img), more = o.items.length > 1 ? ' + ' + (o.items.length - 1) + ' more' : '';
    box.hidden = false;
    box.innerHTML = '<button type="button" class="my-live-in s-' + esc(st) + '" data-go="orders" aria-label="Order ' + esc(o.number) + ': ' + esc(line) + '">' +
      '<span class="my-live-h"><span class="my-live-t">' + (im ? '<img src="' + esc(im) + '" alt="" width="40" height="40">' : '') + '<span><b>' + esc(first.title) + esc(more) + '</b><small>Order #' + esc(o.number) + ' · ' + rs(o.total) + '</small></span></span>' +
      '<span class="my-live-s' + (cut ? ' bad' : '') + '">' + esc(line) + '</span></span>' +
      (cut ? '' : charBar(o)) + '</button>';
    box.querySelector('button').addEventListener('click', function () { go('orders'); });
    obPlay(box);
  }
  function renderCredit() {
    var cr = (data.customer && data.customer.credit) || { balance: 0, history: [] };
    $('acCreditN').textContent = cr.balance > 0 ? rs(cr.balance) : '';
    $('acCredit').innerHTML = '<div class="my-bal"><small>Your store credit</small><b>' + rs(cr.balance) + '</b></div>' +
      '<p class="ac-meta">We add credit here for you, for example after a return. You will be able to use it on your next order soon.</p>' +
      (cr.history.length ? '<div class="my-hist">' + cr.history.map(function (h) {
        return '<div><span><b>' + esc(h.note) + '</b><small>' + esc(day(h.date)) + '</small></span><em class="' + (h.amount > 0 ? 'pos' : 'neg') + '">' + (h.amount > 0 ? '+' : '−') + rs(Math.abs(h.amount)) + '</em></div>';
      }).join('') + '</div>' : '<div class="ac-empty"><b>No credit yet</b><p>When we add store credit for you, it will show here.</p></div>');
  }

  function home() {
    var c = data.customer, name = (c.first_name || '').trim();
    $('acHello').textContent = 'Hi' + (name ? ', ' + name.charAt(0).toUpperCase() + name.slice(1) : '');
    $('acMeta').textContent = '+91 ' + c.phone.slice(0, 5) + ' ' + c.phone.slice(5);
    $('acCount').textContent = data.orders.length ? '(' + data.orders.length + ')' : '';
    $('acQWa').href = 'https://wa.me/' + WA + '?text=' + encodeURIComponent('Hi TMPH, I need help. My mobile number is ' + c.phone);
    $('acOrders').innerHTML = data.orders.length ? data.orders.map(orderHtml).join('') :
      '<div class="ac-empty"><b>No orders yet</b><p>Orders placed with this mobile number will show here.</p><a class="ac-btn ac-btn--sm" href="/collections/all">Start shopping</a></div>';
    obStatic($('acOrders'));
    $('acFirst').value = c.first_name; $('acLast').value = c.last_name; $('acEmail').value = c.email; $('acMob').value = '+91 ' + c.phone;
    $('acAv').textContent = (name || c.phone || 'T').charAt(0).toUpperCase();
    renderLive(); renderCredit(); renderWishlist(); renderAddresses();
    // Returns and replacements: boxes of orders that can be returned, the form, and the requests so far
    renderReturns();
    show('home');
    if (cur === 'returns' && $('acMenuRet').hidden) { cur = 'menu'; }
    view(cur);
  }
  var TITLES = { orders: 'My orders', returns: 'Returns and replacements', wishlist: 'Wishlist', credit: 'Store credit', addresses: 'Saved addresses', profile: 'My details' };
  var cur = TITLES[location.hash.replace('#', '')] ? location.hash.replace('#', '') : 'menu';
  function view(name) {
    cur = TITLES[name] ? name : 'menu';
    $('acMenuView').hidden = cur !== 'menu'; $('acSubView').hidden = cur === 'menu';
    ['Orders', 'Returns', 'Wishlist', 'Credit', 'Addresses', 'Profile'].forEach(function (k) { $('ac' + k).hidden = k.toLowerCase() !== cur; });
    $('acSubTitle').textContent = TITLES[cur] || '';
  }
  function go(name) {
    if (name === cur) { return; }
    try { history.pushState({ v: name }, '', '#' + name); } catch (e) { /* old browser */ }
    view(name); window.scrollTo(0, 0);
  }
  window.addEventListener('popstate', function () { if (data) { view(location.hash.replace('#', '')); } });
  document.querySelectorAll('[data-go]').forEach(function (b) { b.addEventListener('click', function () { go(b.getAttribute('data-go')); }); });
  $('acBack').addEventListener('click', function () { if (history.state && history.state.v) { history.back(); } else { view('menu'); } });

  // ---- Wishlist: perfumes saved with the heart on a product page
  function renderWishlist() {
    var w = (data.customer.wishlist || []), box = $('acWishlist');
    $('acWishN').textContent = w.length ? '(' + w.length + ')' : '';
    box.innerHTML = w.length ? '<div class="wl-grid">' + w.map(function (p) {
      return '<div class="wl-card"><a class="wl-img" href="' + esc(p.url) + '">' + (safeUrl(p.img) ? '<img src="' + esc(p.img) + '" alt="' + esc(p.title) + '" loading="lazy" width="160" height="160">' : '') + '</a>' +
        '<button type="button" class="wl-x" data-handle="' + esc(p.handle) + '" aria-label="Remove from wishlist"><i class="fa-solid fa-heart" aria-hidden="true"></i></button>' +
        '<a class="wl-t" href="' + esc(p.url) + '">' + esc(p.title) + '</a><span class="wl-p">' + (p.price ? 'from ' + rs(p.price) : '') + '</span></div>';
    }).join('') + '</div>' :
      '<div class="ac-empty"><b>Your wishlist is empty</b><p>Tap the heart on a perfume to save it here.</p><a class="ac-btn ac-btn--sm" href="/collections/all">See perfumes</a></div>';
  }
  $('acWishlist').addEventListener('click', function (e) {
    var x = e.target.closest('.wl-x');
    if (!x) { return; }
    x.disabled = true;
    call('wishlist-toggle', { handle: x.getAttribute('data-handle') }).then(function () {
      data.customer.wishlist = data.customer.wishlist.filter(function (p) { return p.handle !== x.getAttribute('data-handle'); });
      renderWishlist();
    }, function (er) { x.disabled = false; if (er.status === 401) { show('login'); } else { alert(er.message); } });
  });

  // ---- Saved addresses
  var addrEdit = null;     // null = list, {} = new, {id...} = editing
  function addrText(a) { return esc(a.line1) + ', ' + esc(a.city) + ', ' + esc(a.state) + ' - ' + esc(a.pin); }
  function renderAddresses() {
    var list = data.customer.addresses || [], box = $('acAddresses');
    $('acAddrN').textContent = list.length ? '(' + list.length + ')' : '';
    if (addrEdit) { box.innerHTML = addrForm(addrEdit); return; }
    box.innerHTML = (list.length ? list.map(function (a) {
      return '<div class="ad-card' + (a.is_default ? ' on' : '') + '"><div class="ad-top"><span class="ad-chip">' + esc(a.label) + '</span>' + (a.is_default ? '<span class="ad-def">Default</span>' : '') + '</div>' +
        '<b>' + esc(a.name) + ' · ' + esc(a.phone) + '</b><p>' + addrText(a) + '</p>' +
        '<div class="ad-act"><button type="button" data-ad="edit" data-id="' + a.id + '">Edit</button>' + (a.is_default ? '' : '<button type="button" data-ad="def" data-id="' + a.id + '">Make default</button>') +
        '<button type="button" data-ad="del" data-id="' + a.id + '">Delete</button></div></div>';
    }).join('') : '<div class="ac-empty"><b>No saved address</b><p>Save an address to use it for pickups and quick checkout.</p></div>') +
      (list.length < 10 ? '<button type="button" class="ac-btn ad-new" data-ad="new">+ Add a new address</button>' : '');
  }
  function addrForm(a) {
    var lab = a.label || 'Home';
    return '<form class="ad-form" novalidate><button type="button" class="rt-back" data-ad="cancel">‹ Back</button><h3 class="rt-h">' + (a.id ? 'Edit address' : 'New address') + '</h3>' +
      '<div class="ad-labels">' + ['Home', 'Work', 'Other'].map(function (l) { return '<label><input type="radio" name="label" value="' + l + '"' + (l === lab ? ' checked' : '') + '><span>' + l + '</span></label>'; }).join('') + '</div>' +
      '<div class="rt-addr-f ad-f"><input name="name" placeholder="Full name" maxlength="100" value="' + esc(a.name || '') + '"><input name="phone" placeholder="10 digit phone" inputmode="numeric" maxlength="10" value="' + esc(a.phone || (data.customer.phone || '')) + '">' +
      '<input name="line1" placeholder="House, street, area" maxlength="200" value="' + esc(a.line1 || '') + '"><input name="city" placeholder="City" maxlength="80" value="' + esc(a.city || '') + '">' +
      '<input name="state" placeholder="State" maxlength="80" value="' + esc(a.state || '') + '"><input name="pin" placeholder="6 digit pincode" inputmode="numeric" maxlength="6" value="' + esc(a.pin || '') + '"></div>' +
      '<label class="ad-defck"><input type="checkbox" name="is_default"' + (a.is_default ? ' checked' : '') + '> Make this my default address</label>' +
      '<p class="ac-ret-err" hidden></p><button type="submit" class="ac-btn">Save address</button></form>';
  }
  function addrDone(r) { data.customer.addresses = r.addresses; addrEdit = null; renderAddresses(); }
  function addrFail(er) { if (er.status === 401) { show('login'); } else { alert(er.message); } }
  $('acAddresses').addEventListener('click', function (e) {
    var b = e.target.closest('[data-ad]');
    if (!b) { return; }
    var k = b.getAttribute('data-ad'), id = +b.getAttribute('data-id'), list = data.customer.addresses || [];
    var a = list.filter(function (x) { return x.id === id; })[0];
    if (k === 'new') { addrEdit = {}; renderAddresses(); window.scrollTo(0, 0); }
    else if (k === 'cancel') { addrEdit = null; renderAddresses(); }
    else if (k === 'edit' && a) { addrEdit = a; renderAddresses(); window.scrollTo(0, 0); }
    else if (k === 'def' && a) { call('address-save', { id: a.id, label: a.label, name: a.name, phone: a.phone, line1: a.line1, city: a.city, state: a.state, pin: a.pin, is_default: true }).then(addrDone, addrFail); }
    else if (k === 'del' && a && confirm('Delete this address?')) { call('address-delete', { id: a.id }).then(addrDone, addrFail); }
  });
  $('acAddresses').addEventListener('submit', function (e) {
    var f = e.target.closest('.ad-form');
    if (!f) { return; }
    e.preventDefault();
    var er = f.querySelector('.ac-ret-err'), p = { id: addrEdit && addrEdit.id || 0, label: f.label.value, name: f.name.value.trim(), phone: f.phone.value.replace(/\D/g, ''), line1: f.line1.value.trim(), city: f.city.value.trim(), state: f.state.value.trim(), pin: f.pin.value.trim(), is_default: f.is_default.checked };
    if (!p.name || p.line1.length < 5 || !p.city || !p.state || !/^\d{6}$/.test(p.pin) || !/^\d{10}$/.test(p.phone)) {
      er.textContent = 'Please check: name, 10 digit phone, address, city, state and 6 digit pincode.'; er.hidden = false; return;
    }
    er.hidden = true;
    call('address-save', p).then(addrDone, function (x) { if (x.status === 401) { show('login'); } er.textContent = x.message; er.hidden = false; });
  });

  // ---- Returns page: order boxes -> one simple form (items, problem, unboxing video, note)
  var retOrder = '', retKind = '', MAX_MB = 50;
  function orderBy(num) { return (data && data.orders || []).filter(function (o) { return o.number === num; })[0]; }
  function thumbOf(o, title) {
    var im = '';
    o.items.forEach(function (i) { if (!im && (title == null || i.title === title)) { im = safeUrl(i.img); } });
    return im ? '<img src="' + esc(im) + '" alt="" loading="lazy" width="56" height="56">' : '<span class="rt-noimg"></span>';
  }
  function renderReturns() {
    var box = $('acReturns'), orders = (data && data.orders) || [];
    var canRet = orders.filter(function (o) { return o.return && o.return.can; });
    var withReq = orders.filter(function (o) { return o.return && o.return.request; });
    var openN = withReq.filter(function (o) { return ['requested', 'approved', 'booked', 'in_transit', 'received'].indexOf(o.return.request.status) >= 0; }).length;
    $('acMenuRet').hidden = !(withReq.length || canRet.length);
    $('acRetN').textContent = openN ? '(' + openN + ' open)' : '';
    var cur1 = retOrder && orderBy(retOrder);
    if (cur1 && cur1.return && cur1.return.can) { box.innerHTML = retKind ? retForm(cur1) : retKinds(cur1); return; }
    retOrder = ''; retKind = '';
    var h = '';
    if (canRet.length) {
      h += '<h3 class="rt-h">Which order has the problem?</h3><div class="rt-list">' + canRet.map(function (o) {
        var n = o.items.reduce(function (t, i) { return t + i.qty; }, 0), left = o.return.days_left;
        return '<button type="button" class="rt-order" data-order="' + esc(o.number) + '"><span class="rt-th">' + thumbOf(o) + '</span><span class="rt-in"><b>Order #' + esc(o.number) + '</b>' +
          '<small>' + esc(day(o.date)) + ' · ' + rs(o.total) + ' · ' + n + ' item' + (n === 1 ? '' : 's') + '</small>' +
          '<em>' + left + ' day' + (left === 1 ? '' : 's') + ' left</em></span><i class="rt-go" aria-hidden="true"></i></button>';
      }).join('') + '</div>';
    }
    if (withReq.length) {
      h += '<h3 class="rt-h">Your requests</h3>' + withReq.map(function (o) { return '<div class="ac-retwrap"><p class="ac-meta" style="margin-top:0"><b>Order #' + esc(o.number) + '</b></p>' + retCard(o.return.request) + '</div>'; }).join('');
    }
    box.innerHTML = h || '<div class="ac-empty"><b>Nothing to return right now</b><p>When an order is delivered, it will show here. If something is wrong with it, you can ask for a return or replacement within a few days.</p></div>';
  }
  function retKinds(o) {
    var r = o.return;
    return '<div class="rt-form" data-order="' + esc(o.number) + '"><button type="button" class="rt-back">‹ All orders</button>' +
      '<h3 class="rt-h">Order #' + esc(o.number) + '</h3><p class="ac-meta" style="margin:0 0 14px">' + r.days_left + ' day' + (r.days_left === 1 ? '' : 's') + ' left. What do you want to do?</p>' +
      '<div class="rt-kinds"><button type="button" class="rt-kind" data-kind="return"><span class="rt-ki"><i class="fa-solid fa-rotate-left"></i></span><span class="rt-in"><b>Return the whole order</b><small>Wrong item, damaged or leaking. We take back the full order.</small></span><i class="rt-go" aria-hidden="true"></i></button>' +
      '<button type="button" class="rt-kind" data-kind="exchange"><span class="rt-ki"><i class="fa-solid fa-repeat"></i></span><span class="rt-in"><b>Exchange a product</b><small>Pick 1 or 2 products to change for another perfume or size.</small></span><i class="rt-go" aria-hidden="true"></i></button></div>' +
      '<p class="ac-meta">You can send only one request for each order.</p></div>';
  }
  function retForm(o) {
    var r = o.return, ex = retKind === 'exchange', n = 0, sh = r.ship || {};
    function step(t) { n++; return '<div class="rt-step"><span class="rt-n">' + n + '</span><b>' + t + '</b></div>'; }
    var reasons = (r.reasons && r.reasons[retKind]) || [];
    var itemsHtml;
    if (ex) {
      itemsHtml = step('Which products do you want to exchange? <small>(up to 2)</small>') + '<div class="rt-items">' + r.items.map(function (i) {
        var opts = ''; for (var q = 1; q <= i.left; q++) { opts += '<option value="' + q + '">' + q + '</option>'; }
        return '<label class="rt-item"><input type="checkbox" name="i" value="' + i.id + '"><span class="rt-tick" aria-hidden="true"></span><span class="rt-th">' + thumbOf(o, i.title) + '</span>' +
          '<span class="rt-in"><b>' + esc(i.title) + '</b>' + (i.variant ? '<small>' + esc(i.variant) + '</small>' : '') + '</span>' +
          (i.left > 1 ? '<select data-q="' + i.id + '" aria-label="Quantity">' + opts + '</select>' : '<select data-q="' + i.id + '" hidden><option value="1">1</option></select>') + '</label>';
      }).join('') + '</div>' +
      step('Which perfume or size do you want instead?') + '<textarea name="want" rows="2" maxlength="300" placeholder="Example: Rasa &amp; Ice, 50 ml"></textarea>';
    } else {
      itemsHtml = step('Items we will take back') + '<div class="rt-items rt-all">' + r.items.map(function (i) {
        return '<div class="rt-item rt-fixed"><span class="rt-th">' + thumbOf(o, i.title) + '</span><span class="rt-in"><b>' + esc(i.title) + '</b>' + (i.variant ? '<small>' + esc(i.variant) + '</small>' : '') + '</span><em>× ' + i.left + '</em></div>';
      }).join('') + '</div><p class="ac-meta" style="margin:8px 0 0">A return is always for the whole order.</p>';
    }
    return '<form class="rt-form" data-order="' + esc(o.number) + '" data-kind="' + retKind + '" novalidate>' +
      '<button type="button" class="rt-back" data-to="kinds">‹ Back</button>' +
      '<h3 class="rt-h">' + (ex ? 'Exchange' : 'Return') + ' · Order #' + esc(o.number) + '</h3><p class="ac-meta" style="margin:0 0 14px">' + r.days_left + ' day' + (r.days_left === 1 ? '' : 's') + ' left. We reply within 24 hours. If we approve, a courier will come to your door.</p>' +
      itemsHtml +
      step('What is the problem?') + '<div class="rt-reasons">' + reasons.map(function (k) { return '<label class="rt-reason"><input type="radio" name="reason" value="' + esc(k.key) + '"><span>' + esc(k.text) + '</span></label>'; }).join('') + '</div>' +
      step('Photo of the product <u>required</u>') +
      '<label class="rt-video rt-photo" data-dt="<b>Add photo</b><small>Take a clear photo of the product (up to 10 MB)</small>"><input type="file" name="photo" accept="image/*"><span class="rt-vi" aria-hidden="true"><i class="fa-solid fa-camera"></i></span><span class="rt-vt"><b>Add photo</b><small>Take a clear photo of the product (up to 10 MB)</small></span></label>' +
      step('Video of opening the parcel <u>required</u>') +
      '<p class="ac-meta" style="margin:0 0 8px">Record the video while you open the parcel, so we can see the problem. Without photo and video we cannot take the request.</p>' +
      '<label class="rt-video" data-dt="<b>Add video</b><small>Tap to record or choose from your phone (up to ' + MAX_MB + ' MB)</small>"><input type="file" name="file" accept="video/*"><span class="rt-vi" aria-hidden="true"><i class="fa-solid fa-video"></i></span><span class="rt-vt"><b>Add video</b><small>Tap to record or choose from your phone (up to ' + MAX_MB + ' MB)</small></span></label>' +
      step('Pickup address') +
      '<div class="rt-addr"><div class="rt-addr-v"><i class="fa-solid fa-location-dot"></i><span><b class="rt-av-n">' + esc(sh.name) + ' · ' + esc(sh.phone) + '</b><span class="rt-av-a">' + esc(sh.line1) + ', ' + esc(sh.city) + ', ' + esc(sh.state) + ' - ' + esc(sh.pin) + '</span></span></div>' +
      '<p class="ac-meta" style="margin:8px 0">Is the courier to come to this address?</p><button type="button" class="rt-addr-chg">Use a different address</button>' +
      '<div class="rt-addr-f" hidden>' + ((data.customer.addresses || []).length ? '<select class="rt-saved" aria-label="Saved addresses"><option value="">Pick a saved address</option>' + data.customer.addresses.map(function (a) { return '<option value="' + a.id + '">' + esc(a.label) + ' · ' + esc(a.line1) + '</option>'; }).join('') + '</select>' : '') +
      '<input name="a_name" placeholder="Full name" maxlength="100" value="' + esc(sh.name) + '"><input name="a_phone" placeholder="10 digit phone" inputmode="numeric" maxlength="10" value="' + esc(sh.phone) + '">' +
      '<input name="a_line1" placeholder="House, street, area" maxlength="200" value="' + esc(sh.line1) + '"><input name="a_city" placeholder="City" maxlength="80" value="' + esc(sh.city) + '">' +
      '<input name="a_state" placeholder="State" maxlength="80" value="' + esc(sh.state) + '"><input name="a_pin" placeholder="6 digit pincode" inputmode="numeric" maxlength="6" value="' + esc(sh.pin) + '"></div></div>' +
      step('Anything else? <small>(optional)</small>') + '<textarea name="note" rows="3" maxlength="500" placeholder="Tell us more, if you want"></textarea>' +
      '<p class="ac-ret-err" hidden></p><div class="rt-prog" hidden><i></i></div>' +
      '<button type="submit" class="ac-btn rt-send">Send request</button></form>';
  }
  $('acOrders').addEventListener('click', function (e) {
    var g = e.target.closest('.ac-ret-go');
    if (g) { retOrder = g.getAttribute('data-order'); retKind = ''; renderReturns(); go('returns'); window.scrollTo(0, 0); return; }
    cancelClick(e);
  });
  function cancelClick(e) {
    var cancel = e.target.closest('.ac-ret-cancel');
    if (!cancel) { return; }
    cancel.disabled = true;
    call('return-cancel', { id: +cancel.getAttribute('data-id') }).then(function () { return call('me'); })
      .then(function (r) { data = r; home(); }, function (x) { cancel.disabled = false; if (x.status === 401) { show('login'); } alert(x.message); });
  }
  $('acReturns').addEventListener('click', function (e) {
    var o = e.target.closest('.rt-order');
    if (o) { retOrder = o.getAttribute('data-order'); retKind = ''; renderReturns(); window.scrollTo(0, 0); return; }
    var kd = e.target.closest('.rt-kind');
    if (kd) { retKind = kd.getAttribute('data-kind'); renderReturns(); window.scrollTo(0, 0); return; }
    var bk = e.target.closest('.rt-back');
    if (bk) { if (bk.getAttribute('data-to') === 'kinds') { retKind = ''; } else { retOrder = ''; retKind = ''; } renderReturns(); window.scrollTo(0, 0); return; }
    var ac = e.target.closest('.rt-addr-chg');
    if (ac) { var af = ac.parentNode.querySelector('.rt-addr-f'); af.hidden = !af.hidden; ac.textContent = af.hidden ? 'Use a different address' : 'Use the address above'; return; }
    cancelClick(e);
  });
  $('acReturns').addEventListener('change', function (e) {
    var sv = e.target.closest('.rt-saved');
    if (sv) {
      var a = (data.customer.addresses || []).filter(function (x) { return String(x.id) === sv.value; })[0], f = sv.closest('.rt-form');
      if (a) { f.a_name.value = a.name; f.a_phone.value = a.phone; f.a_line1.value = a.line1; f.a_city.value = a.city; f.a_state.value = a.state; f.a_pin.value = a.pin; }
      return;
    }
    var v = e.target.closest('input[type=file]');
    if (!v) { return; }
    var f = v.files && v.files[0], lab = v.closest('.rt-video'), ph = v.name === 'photo', lim = ph ? 10 : MAX_MB;
    if (f && f.size > lim * 1024 * 1024) { v.value = ''; f = null; alert('This ' + (ph ? 'photo' : 'video') + ' is bigger than ' + lim + ' MB. Please send a smaller one.'); }
    lab.classList.toggle('on', !!f);
    lab.querySelector('.rt-vt').innerHTML = f ? '<b>' + (ph ? 'Photo' : 'Video') + ' added ✓</b><small>' + esc(f.name) + ' · tap to change</small>' : lab.getAttribute('data-dt');
  });
  $('acReturns').addEventListener('submit', function (e) {
    var f = e.target.closest('.rt-form');
    if (!f) { return; }
    e.preventDefault();
    var er = f.querySelector('.ac-ret-err'), btn = f.querySelector('.rt-send'), num = f.getAttribute('data-order'), pg = f.querySelector('.rt-prog');
    var kind = f.getAttribute('data-kind'), ex = kind === 'exchange';
    var items = [].slice.call(f.querySelectorAll('input[name=i]:checked')).map(function (c) { return { id: +c.value, qty: +f.querySelector('select[data-q="' + c.value + '"]').value }; });
    var reason = f.querySelector('input[name=reason]:checked'), file = f.file.files && f.file.files[0], photo = f.photo.files && f.photo.files[0];
    function bad(m) { er.textContent = m; er.hidden = false; er.scrollIntoView({ block: 'center' }); }
    er.hidden = true;
    if (ex && !items.length) { return bad('Please choose the product you want to exchange.'); }
    if (ex && items.length > 2) { return bad('You can exchange up to 2 products in one request.'); }
    if (ex && !f.want.value.trim()) { return bad('Please write which perfume or size you want instead.'); }
    if (!reason) { return bad('Please choose the problem.'); }
    if (reason.value === 'other' && !f.note.value.trim()) { return bad('Please write a few words about the problem in the last box.'); }
    if (!photo) { return bad('Please add a clear photo of the product. It is compulsory.'); }
    if (!file) { return bad('Please add the video of opening the parcel. It is compulsory.'); }
    var addr = { name: f.a_name.value.trim(), phone: f.a_phone.value.replace(/\D/g, ''), line1: f.a_line1.value.trim(), city: f.a_city.value.trim(), state: f.a_state.value.trim(), pin: f.a_pin.value.trim() };
    if (!addr.name || addr.line1.length < 5 || !addr.city || !addr.state || !/^\d{6}$/.test(addr.pin) || !/^\d{10}$/.test(addr.phone)) {
      f.querySelector('.rt-addr-f').hidden = false; f.querySelector('.rt-addr-chg').textContent = 'Use the address above';
      return bad('Please check the pickup address: name, 10 digit phone, address, city, state and 6 digit pincode.');
    }
    var fd = new FormData();
    fd.append('order', num); fd.append('kind', kind); fd.append('reason', reason.value); fd.append('note', f.note.value); fd.append('items', JSON.stringify(items)); fd.append('addr', JSON.stringify(addr));
    if (ex) { fd.append('want', f.want.value); }
    fd.append('file', file); fd.append('photo', photo);
    btn.disabled = true; btn.textContent = 'Sending… please keep this page open'; pg.hidden = false;
    var x = new XMLHttpRequest();
    x.open('POST', '/tm-account/return'); x.withCredentials = true; x.setRequestHeader('Accept', 'application/json');
    x.upload.onprogress = function (ev) { if (ev.lengthComputable) { pg.firstChild.style.width = Math.round(ev.loaded / ev.total * 100) + '%'; } };
    function fail(m, st) { btn.disabled = false; btn.textContent = 'Send request'; pg.hidden = true; if (st === 401) { show('login'); } bad(m); }
    x.onerror = function () { fail('No internet connection. Please try again.'); };
    x.onload = function () {
      var j = {}; try { j = JSON.parse(x.responseText); } catch (z) { /* not JSON */ }
      if (!j.ok) { return fail(j.error || (x.status === 413 ? 'This video is too big. Please send a shorter video.' : 'Something went wrong. Please try again.'), x.status); }
      retOrder = ''; retKind = '';
      call('me').then(function (r) { data = r; home(); window.scrollTo(0, 0); }, function () { location.reload(); });
    };
    x.send(fd);
  });
  $('acProfileForm').addEventListener('submit', function (e) {
    e.preventDefault(); err('acPErr', ''); $('acPOk').hidden = true;
    var b = this.querySelector('button[type=submit]'); b.disabled = true;
    call('profile', { first_name: $('acFirst').value.trim(), last_name: $('acLast').value.trim(), email: $('acEmail').value.trim() })
      .then(function (r) { data = r; home(); $('acPOk').hidden = false; }, function (x) { if (x.status === 401) { show('login'); } err('acPErr', x.message); })
      .then(function () { b.disabled = false; });
  });
  function logout(all) {
    call('logout', { everywhere: !!all }).then(function () {}, function () {}).then(function () {
      data = null; $('acPhone').value = ''; $('acCodeForm').hidden = true; $('acPhoneForm').hidden = false; show('login');
    });
  }
  $('acLogout').addEventListener('click', function () { logout(false); });
  $('acAll').addEventListener('click', function () { if (confirm('Log out of every phone and computer?')) { logout(true); } });

  function soon() {
    // login by OTP not switched on yet (no SMS company in Settings > Customer login): offer tracking on WhatsApp
    $('acSoon').hidden = false; $('acPhoneForm').hidden = true; $('acCodeForm').hidden = true;
    $('acSub').textContent = 'See your orders and track them here.';
    $('acWa').href = 'https://wa.me/' + WA + '?text=' + encodeURIComponent('Hi TMPH, please share the tracking of my order. My order number / mobile number is: ');
  }
  call('me').then(function (r) { data = r; home(); }, function (e) {
    show('login');
    if (e.open === false) { soon(); return; }
    if (e.status && e.status !== 401) { err('acErr', e.message); }
  });
})();

/* footer menus open on desktop + floating WhatsApp button */
if (window.matchMedia('(min-width: 750px)').matches) { document.querySelectorAll('[data-desk-open]').forEach(function (d) { d.open = true; }); }

    (function () {
      var offers = [
        '🎁 Free 10ml with your First Order!',
        '🔥 5% OFF + Extra 10ml Free'
      ];

      var OPEN_MS   = 520;
      var CLOSE_MS  = 520;
      var TYPE_SPD  = 44;
      var DEL_SPD   = 28;
      var PAUSE_MS  = 3000;
      var PRE_TYPE  = 400;
      var CYCLE_GAP = 1000;

      var textEl   = document.getElementById('tmphPillText');
      var typedEl  = document.getElementById('tmphPillTyped');
      var cursorEl = document.getElementById('tmphPillCursor');

      var idx = 0, ci = 0, tmr;

      function openPanel(cb) {
        textEl.classList.add('tmph-open');
        tmr = setTimeout(cb, OPEN_MS);
      }

      function closePanel(cb) {
        cursorEl.style.display = 'none';
        textEl.classList.remove('tmph-open');
        tmr = setTimeout(cb, CLOSE_MS);
      }

      function typeOffer(offer, cb) {
        cursorEl.style.display = 'inline-block';
        ci = 0;
        (function tick() {
          if (ci <= offer.length) {
            typedEl.textContent = offer.slice(0, ci++);
            tmr = setTimeout(tick, TYPE_SPD);
          } else { cb(); }
        })();
      }

      function deleteOffer(offer, cb) {
        (function tick() {
          if (ci > 0) {
            typedEl.textContent = offer.slice(0, --ci);
            tmr = setTimeout(tick, DEL_SPD);
          } else { cb(); }
        })();
      }

      function runCycle() {
        var offer = offers[idx];
        idx = (idx + 1) % offers.length;
        typedEl.textContent = '';

        openPanel(function () {
          tmr = setTimeout(function () {
            typeOffer(offer, function () {
              tmr = setTimeout(function () {
                deleteOffer(offer, function () {
                  closePanel(function () {
                    tmr = setTimeout(runCycle, CYCLE_GAP);
                  });
                });
              }, PAUSE_MS);
            });
          }, PRE_TYPE);
        });
      }

      tmr = setTimeout(runCycle, 1500);
    })();

    // ── Hide pill when menu / drawer opens ──
    // SPEED: the check now runs at most once per frame instead of on every single class change.
    (function() {
      var pill = document.getElementById('tmphPill');
      if (!pill) return;

      function checkDrawer() {
        var drawerOpen =
          document.body.classList.contains('menu-open') ||
          document.body.classList.contains('overflow-hidden') ||
          !!document.querySelector('menu-drawer[open]') ||
          !!document.querySelector('.drawer--active') ||
          !!document.querySelector('.modal--active') ||
          !!document.querySelector('details[open] > .header__submenu');
        pill.style.display = drawerOpen ? 'none' : '';
      }

      var queued = false;
      function queueCheck() {
        if (queued) return;
        queued = true;
        requestAnimationFrame(function () { queued = false; checkDrawer(); });
      }

      var observer = new MutationObserver(queueCheck);
      observer.observe(document.body, { attributes: true, attributeFilter: ['class'] });
      observer.observe(document.documentElement, { subtree: true, attributes: true, attributeFilter: ['open', 'class'] });
      checkDrawer();
    })();
    