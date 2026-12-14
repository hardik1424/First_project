/* Orders > Store credit: add (or take away) a customer's store credit. The customer sees it in My account. */
document.addEventListener('tm:ready', function () {
  'use strict';
  var api = window.api;
  var $ = function (id) { return document.getElementById(id); }, flashT = null;
  function mk(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text != null) { e.textContent = text; } return e; }
  function flash(msg, bad) {
    $('err').style.display = bad ? 'block' : 'none'; $('ok').style.display = bad ? 'none' : 'block';
    (bad ? $('err') : $('ok')).textContent = msg; window.scrollTo({ top: 0, behavior: 'smooth' });
    clearTimeout(flashT); if (!bad) { flashT = setTimeout(function () { $('ok').style.display = 'none'; }, 4000); }
  }
  function fail(e) { flash(e.message || 'Something went wrong.', true); }
  function rs(n) { return '₹' + Number(n).toLocaleString('en-IN', { maximumFractionDigits: 2 }); }
  function when(s) { var d = new Date(String(s).replace(' ', 'T') + '+05:30'); return isNaN(d) ? s : d.toLocaleString('en-IN', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }); }
  function table(head, rows) {
    var t = mk('table', 'rq-tbl'), tr = mk('tr'); head.forEach(function (h) { tr.appendChild(mk('th', null, h)); }); t.appendChild(tr);
    rows.forEach(function (r) { var x = mk('tr'); r.forEach(function (c) { var td = mk('td'); if (c && c.nodeType) { td.appendChild(c); } else { td.textContent = c; } x.appendChild(td); }); t.appendChild(x); });
    return t;
  }
  function draw(d) {
    var app = $('app'); app.textContent = '';
    var c = mk('div', 'rq-card');
    c.appendChild(mk('h2', null, 'Add store credit'));
    c.appendChild(mk('p', 'rq-help', 'Use this after a return, or as a gift. The customer sees the balance and your reason in My account > Store credit. Use a minus sign (for example -200) to take credit away. Using the credit at checkout is not built yet.'));
    var f = mk('form', 'rq-form');
    function field(lbl, type, ph, w) { var l = mk('label', null, lbl), i = document.createElement('input'); i.type = type; i.placeholder = ph || ''; i.className = 'adm-inp'; i.style.width = w; l.appendChild(i); f.appendChild(l); return i; }
    var ph = field('Customer mobile', 'tel', '10 digit number', '150px'), am = field('Amount (₹)', 'number', 'e.g. 500', '110px'), nt = field('Reason (customer sees it)', 'text', 'Refund for order TM10010', '280px');
    am.step = '0.01'; nt.maxLength = 200;
    var b = mk('button', 'adm-btn primary', 'Save'); b.type = 'submit'; f.appendChild(b);
    f.onsubmit = function (e) {
      e.preventDefault(); b.disabled = true;
      api.post('credit.add', { phone: ph.value, amount: Number(am.value), note: nt.value }).then(function (r) { flash('Saved. Balance of ' + r.phone + ' is now ' + rs(r.balance) + '.'); draw(r); }, function (x) { b.disabled = false; fail(x); });
    };
    c.appendChild(f); app.appendChild(c);
    var c2 = mk('div', 'rq-card'); c2.appendChild(mk('h2', null, 'Customers with credit (total ' + rs(d.total) + ')'));
    c2.appendChild(d.people.length ? table(['Mobile', 'Balance', 'Last change'], d.people.map(function (p) { return [p.phone, rs(p.balance), when(p.updated)]; })) : mk('p', 'rq-help', 'Nobody has store credit yet.'));
    app.appendChild(c2);
    var c3 = mk('div', 'rq-card'); c3.appendChild(mk('h2', null, 'Latest entries'));
    c3.appendChild(d.recent.length ? table(['When', 'Mobile', 'Amount', 'Balance after', 'Reason', 'By'], d.recent.map(function (r) { var a = mk('span', r.amount > 0 ? 'rq-pos' : 'rq-neg', (r.amount > 0 ? '+' : '') + rs(r.amount)); return [when(r.date), r.phone, a, rs(r.after), r.note, r.by]; })) : mk('p', 'rq-help', 'No entries yet.'));
    app.appendChild(c3);
  }
  api.get('credit.list').then(draw, fail);
});
