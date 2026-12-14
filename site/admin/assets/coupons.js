/* Discounts > Coupons: list of codes (used how many times) and one form to make / change a code.
   Types: percentage (with an optional maximum discount), fixed amount, final amount (the perfumes cost exactly this), free shipping.
   The website checks every rule again on the server when the customer applies the code. */
document.addEventListener('tm:ready', function () {
  'use strict';
  var api = window.api;
  var $ = function (id) { return document.getElementById(id); }, flashT = null;
  var cols = [], items = [], F = null, pickedProducts = {};
  function mk(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text != null) { e.textContent = text; } return e; }
  function flash(msg, bad) {
    $('err').style.display = bad ? 'block' : 'none'; $('ok').style.display = bad ? 'none' : 'block';
    (bad ? $('err') : $('ok')).textContent = msg; window.scrollTo({ top: 0, behavior: 'smooth' });
    clearTimeout(flashT); if (!bad) { flashT = setTimeout(function () { $('ok').style.display = 'none'; }, 4000); }
  }
  function fail(e) { flash(e.message || 'Something went wrong.', true); }
  function rs(n) { return '₹' + Number(n).toLocaleString('en-IN', { maximumFractionDigits: 2 }); }
  function field(label, el, cls) { var d = mk('div', cls || ''); var l = mk('label', 'cp-l', label); d.appendChild(l); d.appendChild(el); return d; }
  function inp(type, ph, cls) { var i = document.createElement('input'); i.type = type; i.className = 'adm-inp'; if (ph) { i.placeholder = ph; } if (cls) { i.id = cls; } i.autocomplete = 'off'; return i; }
  var TYPE = { percent: 'Percentage', fixed: 'Fixed amount', final: 'Final amount', free_shipping: 'Free shipping' };
  var PAY = { both: 'Online and COD', online: 'Online payment only', cod: 'COD only' };

  function what(c) {
    var t = c.type === 'percent' ? c.value + '% off' + (c.max_discount ? ' (max ' + rs(c.max_discount) + ')' : '')
      : c.type === 'fixed' ? rs(c.value) + ' off' : c.type === 'final' ? 'Perfumes cost ' + rs(c.value) : 'Free shipping';
    return t;
  }
  function rules(c) {
    var a = [PAY[c.pay_on] || PAY.both];
    if (c.min_subtotal) { a.push('min order ' + rs(c.min_subtotal)); }
    if (c.collections.length || c.products.length) { a.push('selected ' + [c.collections.length ? c.collections.length + ' collection(s)' : '', c.products.length ? c.products.length + ' product(s)' : ''].filter(Boolean).join(' + ')); }
    if (c.per_customer) { a.push(c.per_customer + ' per customer'); }
    if (c.starts) { a.push('from ' + c.starts); }
    if (c.ends) { a.push('till ' + c.ends); }
    return a.join(' · ');
  }

  function load() {
    return Promise.all([api.get('coupons.list'), api.get('coupons.choices')]).then(function (r) { items = r[0].items; cols = r[1].collections; draw(); }, fail);
  }

  function draw() {
    var app = $('app'); app.textContent = '';
    var top = mk('div', 'cp-card');
    top.appendChild(mk('h2', null, 'Coupons'));
    top.appendChild(mk('p', 'cp-help', 'A customer types the code in the cart or at checkout. Every rule is checked again by the website, so a code cannot be misused by changing the page. A coupon does not stack on a bundle price or free gift offer unless you switched that on in Bundle deals. A use is counted when an order is placed and given back if the order is cancelled.'));
    var add = mk('button', 'adm-btn primary', '+ New coupon'); add.type = 'button'; add.onclick = function () { form(null); };
    top.appendChild(add);
    app.appendChild(top);
    var fh = mk('div'); fh.id = 'formhost'; app.appendChild(fh);
    var lc = mk('div', 'cp-card');
    if (!items.length) { lc.appendChild(mk('p', 'cp-help', 'No coupons yet. Tap "+ New coupon".')); }
    items.forEach(function (c) {
      var r = mk('div', 'cp-row');
      var a = mk('div'); a.appendChild(mk('div', 'cp-code', c.code)); a.appendChild(mk('div', 'cp-sub', TYPE[c.type] || c.type));
      var b = mk('div'); b.appendChild(mk('div', null, what(c))); b.appendChild(mk('div', 'cp-sub', rules(c) + (c.note ? ' · ' + c.note : '')));
      var u = mk('div'); u.appendChild(mk('div', null, c.used + (c.max_uses ? ' / ' + c.max_uses : '') + ' used')); u.appendChild(mk('div', 'cp-sub', c.saved ? 'saved ' + rs(c.saved) : ''));
      var st = mk('span', 'cp-pill' + (c.active && !c.expired ? ' on' : (c.expired ? ' bad' : '')), c.expired ? 'Ended' : (c.active ? 'On' : 'Off'));
      var ac = mk('div', 'cp-acts');
      var e = mk('button', 'adm-btn', 'Edit'); e.type = 'button'; e.onclick = function () { form(c); };
      var t = mk('button', 'adm-btn', c.active ? 'Switch off' : 'Switch on'); t.type = 'button';
      t.onclick = function () { api.post('coupons.toggle', { id: c.id, on: !c.active }).then(function () { flash('Saved.'); load(); }, fail); };
      var d = mk('button', 'adm-btn', 'Delete'); d.type = 'button';
      d.onclick = function () { if (confirm('Delete the code ' + c.code + '? Orders already placed with it stay as they are.')) { api.post('coupons.delete', { id: c.id }).then(function () { flash('Deleted.'); load(); }, fail); } };
      ac.appendChild(e); ac.appendChild(t); ac.appendChild(d);
      r.appendChild(a); r.appendChild(b); r.appendChild(u); r.appendChild(st); r.appendChild(ac);
      lc.appendChild(r);
    });
    app.appendChild(lc);
  }

  function form(c) {
    var host = $('formhost'); host.textContent = ''; pickedProducts = {};
    var card = mk('div', 'cp-card'); host.appendChild(card);
    card.appendChild(mk('h2', null, c ? 'Change ' + c.code : 'New coupon'));
    var g = mk('div', 'cp-g'); card.appendChild(g);
    var code = inp('text', 'Leave empty to make one'); code.value = c ? c.code : ''; code.style.textTransform = 'uppercase';
    var type = document.createElement('select'); type.className = 'adm-inp';
    ['percent', 'fixed', 'final', 'free_shipping'].forEach(function (k) { var o = mk('option', null, TYPE[k]); o.value = k; type.appendChild(o); });
    type.value = c ? c.type : 'percent';
    var val = inp('number', ''); val.min = '0'; val.step = '0.01'; val.value = c ? c.value : '';
    var maxd = inp('number', 'No limit'); maxd.min = '0'; maxd.value = c && c.max_discount ? c.max_discount : '';
    var min = inp('number', 'No minimum'); min.min = '0'; min.value = c && c.min_subtotal ? c.min_subtotal : '';
    var st = inp('date'); st.value = c ? c.starts : '';
    var en = inp('date'); en.value = c ? c.ends : '';
    var mu = inp('number', 'Unlimited'); mu.min = '0'; mu.value = c && c.max_uses ? c.max_uses : '';
    var pc = inp('number', 'Unlimited'); pc.min = '0'; pc.value = c && c.per_customer ? c.per_customer : '';
    var pay = document.createElement('select'); pay.className = 'adm-inp';
    ['both', 'online', 'cod'].forEach(function (k) { var o = mk('option', null, PAY[k]); o.value = k; pay.appendChild(o); }); pay.value = c ? c.pay_on : 'both';
    var note = inp('text', 'Only for you, e.g. Diwali WhatsApp offer'); note.value = c ? c.note : ''; note.maxLength = 200;
    var vL = mk('span'), mdW = field('Maximum discount (₹)', maxd);
    var vW = field('Value', val); vW.querySelector('label').textContent = 'Value';
    g.appendChild(field('Code (not case sensitive)', code)); g.appendChild(field('Type', type)); g.appendChild(vW);
    g.appendChild(mdW); g.appendChild(field('Minimum order amount (₹)', min)); g.appendChild(field('Works for', pay));
    g.appendChild(field('Start date', st)); g.appendChild(field('End date (last day)', en)); g.appendChild(field('Total uses allowed', mu));
    g.appendChild(field('Uses per customer (by phone number)', pc)); g.appendChild(field('Note (only you see it)', note, 'full'));
    // applies to
    var ap = mk('div', 'cp-g'); var apb = mk('div', 'full'); ap.appendChild(apb); card.appendChild(ap);
    apb.appendChild(mk('label', 'cp-l', 'Applies to'));
    var scope = document.createElement('select'); scope.className = 'adm-inp'; scope.style.maxWidth = '320px';
    [['all', 'Whole order'], ['sel', 'Only selected collections / products']].forEach(function (x) { var o = mk('option', null, x[1]); o.value = x[0]; scope.appendChild(o); });
    var hasScope = c && (c.collections.length || c.products.length); scope.value = hasScope ? 'sel' : 'all';
    apb.appendChild(scope);
    var sel = mk('div'); sel.style.display = hasScope ? 'block' : 'none'; apb.appendChild(sel);
    sel.appendChild(mk('p', 'cp-help', 'Collections (the discount is only on the perfumes in these collections):'));
    var colBox = mk('div', 'cp-cols'); sel.appendChild(colBox);
    var chosen = {}; (c ? c.collections : []).forEach(function (i) { chosen[i] = true; });
    cols.forEach(function (k) { var l = mk('label'); var cb = document.createElement('input'); cb.type = 'checkbox'; cb.checked = !!chosen[k.id]; cb.onchange = function () { chosen[k.id] = cb.checked; }; l.appendChild(cb); l.appendChild(mk('span', null, k.title)); colBox.appendChild(l); });
    sel.appendChild(mk('p', 'cp-help', 'Products:')); sel.lastChild.style.marginTop = '10px';
    var ps = inp('text', 'Type a perfume name to add it'); sel.appendChild(ps);
    var hits = mk('div', 'cp-hits'); hits.style.display = 'none'; sel.appendChild(hits);
    var chips = mk('div', 'cp-chips'); sel.appendChild(chips);
    function chipsDraw() { chips.textContent = ''; Object.keys(pickedProducts).forEach(function (id) { var ch = mk('span', 'cp-chip', pickedProducts[id]); var x = mk('button', null, '×'); x.type = 'button'; x.onclick = function () { delete pickedProducts[id]; chipsDraw(); }; ch.appendChild(x); chips.appendChild(ch); }); }
    if (c && c.products.length) { api.get('coupons.products', { ids: c.products }).then(function (r) { r.products.forEach(function (p) { pickedProducts[p.id] = p.title; }); chipsDraw(); }); }
    var tm = null;
    ps.oninput = function () { clearTimeout(tm); tm = setTimeout(function () { api.get('coupons.products', { q: ps.value }).then(function (r) { hits.textContent = ''; hits.style.display = r.products.length ? 'block' : 'none'; r.products.forEach(function (p) { var b = mk('button', null, p.title); b.type = 'button'; b.onclick = function () { pickedProducts[p.id] = p.title; chipsDraw(); hits.style.display = 'none'; ps.value = ''; }; hits.appendChild(b); }); }, fail); }, 250); };
    scope.onchange = function () { sel.style.display = scope.value === 'sel' ? 'block' : 'none'; };

    function sync() {
      var t = type.value;
      vW.style.display = t === 'free_shipping' ? 'none' : '';
      vW.querySelector('label').textContent = t === 'percent' ? 'Percentage (%)' : (t === 'final' ? 'Final amount the customer pays (₹)' : 'Discount amount (₹)');
      mdW.style.display = t === 'percent' ? '' : 'none';
      ap.style.display = t === 'final' || t === 'free_shipping' ? 'none' : '';
    }
    type.onchange = sync; sync();
    var bar = mk('div'); bar.style.cssText = 'display:flex;gap:8px;margin-top:6px';
    var save = mk('button', 'adm-btn primary', 'Save coupon'); save.type = 'button';
    var cancel = mk('button', 'adm-btn', 'Cancel'); cancel.type = 'button'; cancel.onclick = function () { host.textContent = ''; };
    save.onclick = function () {
      save.disabled = true;
      var body = { id: c ? c.id : 0, code: code.value, type: type.value, value: val.value, max_discount: maxd.value, min_subtotal: min.value,
        starts: st.value, ends: en.value, max_uses: mu.value, per_customer: pc.value, pay_on: pay.value, note: note.value,
        collections: scope.value === 'sel' ? cols.filter(function (k) { return chosen[k.id]; }).map(function (k) { return k.id; }) : [],
        products: scope.value === 'sel' ? Object.keys(pickedProducts).map(Number) : [] };
      api.post('coupons.save', body).then(function (r) { flash('Saved. The code is ' + r.coupon.code + '.'); host.textContent = ''; load(); }, function (e) { save.disabled = false; fail(e); });
    };
    bar.appendChild(save); bar.appendChild(cancel); card.appendChild(bar);
    card.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  load();
});
