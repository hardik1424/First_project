/* Orders > Returns: customer return requests. Approve -> Shiprocket books the courier pickup at the customer's door.
   The refund is done by hand (UPI / bank / original payment), then press "Done". */
document.addEventListener('tm:ready', function () {
  'use strict';
  var api = window.api;
  var $ = function (id) { return document.getElementById(id); }, flashT = null;
  var state = { tab: 'open', data: null };
  function mk(tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text != null) { e.textContent = text; } return e; }
  function flash(msg, bad) {
    $('err').style.display = bad ? 'block' : 'none'; $('ok').style.display = bad ? 'none' : 'block';
    (bad ? $('err') : $('ok')).textContent = msg; window.scrollTo({ top: 0, behavior: 'smooth' });
    clearTimeout(flashT); if (!bad) { flashT = setTimeout(function () { $('ok').style.display = 'none'; }, 4000); }
  }
  function fail(e) { flash(e.message || 'Something went wrong.', true); }
  function rs(n) { return '₹' + Number(n).toLocaleString('en-IN', { maximumFractionDigits: 2 }); }
  function when(s) { var d = new Date(String(s).replace(' ', 'T') + '+05:30'); return isNaN(d) ? s : d.toLocaleString('en-IN', { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }); }
  var TABS = [['open', 'Open'], ['requested', 'Waiting for me'], ['approved', 'Approved'], ['booked', 'Pickup booked'], ['in_transit', 'On the way'], ['received', 'Received'], ['completed', 'Done'], ['rejected', 'Rejected'], ['cancelled', 'Cancelled'], ['all', 'All']];

  function load() {
    return api.get('returns.list', { status: state.tab }).then(function (d) { state.data = d; draw(); }, fail);
  }
  function act(btn, action, body, msg) {
    btn.disabled = true;
    api.post(action, body).then(function () { flash(msg); return load(); }, function (e) { btn.disabled = false; fail(e); load(); });
  }
  function pillClass(st) { return st === 'completed' || st === 'received' || st === 'booked' || st === 'in_transit' ? 'go' : st === 'rejected' || st === 'cancelled' ? 'bad' : 'wait'; }

  function settingsCard() {
    var s = state.data.settings, c = mk('div', 'rq-card');
    c.appendChild(mk('h2', null, 'How it works'));
    c.appendChild(mk('p', 'rq-help', '1. The customer asks for a return in My account (only after the parcel is delivered, within the days below). 2. You press Approve: Shiprocket books a courier who picks the parcel up at the customer\'s door and brings it to your warehouse. Nothing is charged before you press Approve. 3. When the parcel reaches you, check it, refund by hand (UPI / bank / original payment), then press Done.'));
    var row = mk('div', 'rq-set');
    var lab = mk('label', null); var cb = document.createElement('input'); cb.type = 'checkbox'; cb.checked = s.on; lab.appendChild(cb); lab.appendChild(document.createTextNode(' Customers can ask for returns'));
    var dl = mk('label', null, 'Return time (days after delivery): '); var di = document.createElement('input'); di.type = 'number'; di.min = 1; di.max = 365; di.value = s.days; di.className = 'adm-inp'; dl.appendChild(di);
    var sv = mk('button', 'adm-btn primary', 'Save'); sv.type = 'button';
    sv.onclick = function () { sv.disabled = true; api.post('returns.settings', { on: cb.checked, days: Number(di.value) }).then(function () { flash('Saved.'); return load(); }, function (e) { sv.disabled = false; fail(e); }); };
    row.appendChild(lab); row.appendChild(dl); row.appendChild(sv); c.appendChild(row);
    if (!s.on) { c.appendChild(mk('p', 'rq-help', 'It is OFF now: customers do not see the Return button. Switch it on after you tried one request yourself.')); }
    return c;
  }

  function card(r) {
    var c = mk('div', 'rq-card');
    var top = mk('div', 'rq-top');
    var a = mk('a', null, '#' + r.order_number); a.href = 'view.html?id=' + r.order_id; a.style.fontWeight = '800';
    top.appendChild(a); top.appendChild(mk('span', 'rq-pill ' + pillClass(r.status), r.label));
    top.appendChild(mk('span', 'rq-sub', when(r.created)));
    c.appendChild(top);
    c.appendChild(mk('div', 'rq-sub', r.name + ' · ' + r.phone + ' · order ' + rs(r.order_total) + ' (' + r.order_pay + ')'));
    c.appendChild(mk('div', 'rq-sub', (r.kind === 'exchange' ? 'EXCHANGE (send the new parcel after we receive the old one)' : 'RETURN (whole order)') + (r.want ? ' · wants: ' + r.want : '')));
    c.appendChild(mk('div', 'rq-sub', 'Pickup from: ' + (r.pickup_address || r.address)));
    if (r.photo && /^\/uploads\/returns\/[0-9a-f]+\.(jpg|png|webp)$/.test(r.photo)) {
      var pa = mk('a'); pa.href = r.photo; pa.target = '_blank'; pa.rel = 'noopener';
      var pi = mk('img'); pi.src = r.photo; pi.alt = 'Photo from the customer'; pi.style.cssText = 'max-width:200px;max-height:200px;margin:8px 0;border-radius:10px;display:block'; pa.appendChild(pi); c.appendChild(pa);
    } else { c.appendChild(mk('div', 'rq-sub', 'No photo (old request)')); }
    c.appendChild(mk('div', 'rq-sub', 'Reason: ' + r.reason + (r.note ? ' - "' + r.note + '"' : '')));
    if (r.video && /^\/uploads\/returns\/[0-9a-f]+\.(mp4|mov|webm)$/.test(r.video)) {
      var vd = mk('video'); vd.src = r.video; vd.controls = true; vd.preload = 'metadata'; vd.playsInline = true; vd.style.cssText = 'width:100%;max-width:360px;max-height:260px;margin:8px 0;border-radius:10px;background:#000;display:block';
      c.appendChild(vd);
      var dl = mk('a', 'rq-sub', 'Open the unboxing video in a new tab'); dl.href = r.video; dl.target = '_blank'; dl.rel = 'noopener'; c.appendChild(dl);
    } else { c.appendChild(mk('div', 'rq-sub', 'No video (old request)')); }
    var ul = mk('ul', 'rq-items'); r.items.forEach(function (i) { ul.appendChild(mk('li', null, i.title + (i.variant ? ' (' + i.variant + ')' : '') + ' × ' + i.qty)); }); c.appendChild(ul);
    if (r.awb) {
      var t = mk('div', 'rq-sub', 'Courier: ' + (r.courier || '-') + ' · AWB ' + r.awb + (r.pickup_at ? ' · pickup ' + r.pickup_at : '') + (r.sr_status ? ' · ' + r.sr_status : '') + ' · ');
      var l = mk('a', null, 'Track'); l.href = r.track_url; l.target = '_blank'; l.rel = 'noopener'; t.appendChild(l); c.appendChild(t);
    }
    if (r.reply) { c.appendChild(mk('div', 'rq-sub', 'Message to customer: ' + r.reply)); }
    if (r.admin_note) { c.appendChild(mk('div', 'rq-sub', 'Your note: ' + r.admin_note)); }
    if (r.error) { c.appendChild(mk('div', 'rq-err', r.error)); }
    if (r.scans && r.scans.length) { var sc = mk('ul', 'rq-scans'); r.scans.slice(0, 8).forEach(function (x) { sc.appendChild(mk('li', null, x.at + ' · ' + x.status + (x.place ? ' · ' + x.place : ''))); }); c.appendChild(sc); }

    var acts = mk('div', 'rq-acts'), st = r.status;
    function btn(label, cls, fn) { var b = mk('button', 'adm-btn' + (cls ? ' ' + cls : ''), label); b.type = 'button'; b.onclick = function () { fn(b); }; acts.appendChild(b); return b; }
    if (st === 'requested') {
      btn('Approve and book pickup', 'primary', function (b) {
        var m = prompt('Message for the customer (optional):', '');
        if (m === null) { return; }
        act(b, 'returns.approve', { id: r.id, reply: m }, 'Approved.');
      });
      btn('Reject', '', function (b) {
        var m = prompt('Why is it rejected? The customer will see this:', '');
        if (m === null) { return; }
        if (!m.trim()) { flash('Write the reason: the customer will see it.', true); return; }
        act(b, 'returns.reject', { id: r.id, reason: m }, 'Rejected.');
      });
    }
    if (st === 'approved') {
      btn('Try again', 'primary', function (b) { act(b, 'returns.retry', { id: r.id }, 'Done. Check the status below.'); });
    }
    if (st === 'booked' || st === 'in_transit') {
      btn('Refresh tracking', '', function (b) { act(b, 'returns.refresh', { id: r.id }, 'Tracking updated.'); });
    }
    if (st === 'approved' || st === 'booked' || st === 'in_transit' || st === 'received') {
      [['booked', 'Set: Pickup booked'], ['in_transit', 'Set: On the way'], ['received', 'Set: Received']].forEach(function (x) {
        if (x[0] !== st) { btn(x[1], '', function (b) { if (confirm('Change this return to "' + x[1].slice(5) + '"? The customer gets the WhatsApp message for it.')) { act(b, 'returns.setstatus', { id: r.id, to: x[0] }, 'Status changed.'); } }); }
      });
    }
    if (st === 'approved' || st === 'booked' || st === 'in_transit' || st === 'received') {
      btn('Done (refunded / replaced)', st === 'received' ? 'primary' : '', function (b) {
        var n = prompt('Your note (private), e.g. "Refunded Rs 499 by UPI":', '');
        if (n === null) { return; }
        var m = prompt('Message for the customer (optional):', 'Your refund / replacement is done. Thank you.');
        if (m === null) { return; }
        act(b, 'returns.complete', { id: r.id, admin_note: n, reply: m }, 'Marked done.');
      });
    }
    if (st === 'requested' || st === 'approved' || st === 'booked') {
      btn('Cancel', '', function (b) {
        var m = prompt('Message for the customer (optional):', '');
        if (m === null) { return; }
        if (confirm('Cancel this return? A booked pickup is cancelled in Shiprocket too.')) { act(b, 'returns.cancel', { id: r.id, reply: m }, 'Cancelled.'); }
      });
    }
    if (acts.children.length) { c.appendChild(acts); }
    return c;
  }

  function draw() {
    var host = $('app'); host.textContent = '';
    host.appendChild(settingsCard());
    var tabs = mk('div', 'rq-tabs'), cn = state.data.counts;
    TABS.forEach(function (t) {
      var n = cn[t[0]] || 0, b = mk('button', 'rq-tab' + (state.tab === t[0] ? ' is-on' : ''), t[1] + (n ? ' (' + n + ')' : '')); b.type = 'button';
      b.onclick = function () { state.tab = t[0]; load(); }; tabs.appendChild(b);
    });
    host.appendChild(tabs);
    if (!state.data.items.length) { host.appendChild(mk('div', 'rq-card adm-muted', 'No return requests here.')); return; }
    state.data.items.forEach(function (r) { host.appendChild(card(r)); });
  }
  load();
});
