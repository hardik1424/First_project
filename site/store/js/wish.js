/* Wishlist heart on a product page (top right of the photos). Saves into My account > Wishlist.
   Logged out: opens My account to log in. No library. */
(function () {
  'use strict';
  var m = location.pathname.match(/^\/products\/([a-z0-9][a-z0-9-]*)/);
  if (!m) { return; }
  var handle = m[1], on = false, busy = false, btn;
  var st = document.createElement('style');
  st.textContent = '.tm-wish{position:absolute;top:12px;right:12px;z-index:7;width:42px;height:42px;border-radius:50%;border:0;background:#fff;box-shadow:0 2px 10px rgba(0,0,0,.2);cursor:pointer;display:flex;align-items:center;justify-content:center;padding:0}' +
    '.tm-wish svg{width:22px;height:22px;fill:none;stroke:#C94C0A;stroke-width:2;transition:transform .2s}.tm-wish.on svg{fill:#C94C0A}.tm-wish:active svg{transform:scale(1.25)}' +
    'html.xms .tm-wish svg{stroke:#C8262E}html.xms .tm-wish.on svg{fill:#C8262E}';
  document.head.appendChild(st);
  function paint() { btn.classList.toggle('on', on); btn.setAttribute('aria-pressed', on ? 'true' : 'false'); btn.setAttribute('aria-label', on ? 'Remove from wishlist' : 'Save to wishlist'); }
  function start() {
    var host = document.querySelector('.media-gallery--carousel,media-gallery,[class*="media-gallery"]');
    if (!host || btn) { return; }
    if (getComputedStyle(host).position === 'static') { host.style.position = 'relative'; }
    btn = document.createElement('button');
    btn.type = 'button'; btn.className = 'tm-wish';
    btn.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21s-7.5-4.6-9.5-9.2C1.2 8.4 3 5 6.3 5c2 0 3.6 1.1 5.7 3.3C14.1 6.1 15.7 5 17.7 5 21 5 22.8 8.4 21.5 11.8 19.5 16.4 12 21 12 21z" stroke-linejoin="round"/></svg>';
    paint(); host.appendChild(btn);
    btn.addEventListener('click', function (e) {
      e.preventDefault(); e.stopPropagation();
      if (busy) { return; }
      busy = true;
      fetch('/tm-account/wishlist-toggle', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ handle: handle }) })
        .then(function (r) { return r.json().then(function (j) { return { s: r.status, j: j }; }); })
        .then(function (x) {
          busy = false;
          if (x.s === 401) { location.href = '/account#wishlist'; return; }
          if (x.j && x.j.ok) { on = !!x.j.data.on; paint(); }
        }, function () { busy = false; });
    });
    fetch('/tm-account/wishlist', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (j) { if (j && j.ok) { on = j.data.handles.indexOf(handle) >= 0; paint(); } }, function () { /* logged out: the heart stays empty */ });
  }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
  window.addEventListener('load', start);
})();
