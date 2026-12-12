/* Shared helpers: PO.api, PO.alert, PO.busy, PO.esc, PO.num, PO.url */
(function () {
  'use strict';
  var meta = function (n) { var m = document.querySelector('meta[name="' + n + '"]'); return m ? m.content : ''; };
  var CSRF = meta('csrf-token');
  var BASE = meta('po-base') || '/';

  var PO = {
    base: BASE,
    url: function (p) { return BASE + String(p || '').replace(/^\//, ''); },
    $: function (id) { return document.getElementById(id); },

    esc: function (v) {
      return String(v === null || v === undefined ? '' : v)
        .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    },

    num: function (v, digits) {
      if (v === '' || v === null || v === undefined) return '';
      var n = Number(v);
      return isNaN(n) ? PO.esc(v) : n.toLocaleString(undefined, { maximumFractionDigits: digits === undefined ? 4 : digits });
    },

    qs: function (obj) {
      var parts = [];
      Object.keys(obj || {}).forEach(function (k) {
        if (obj[k] !== '' && obj[k] !== null && obj[k] !== undefined) parts.push(encodeURIComponent(k) + '=' + encodeURIComponent(obj[k]));
      });
      return parts.length ? '?' + parts.join('&') : '';
    },

    /** GET when body is undefined, POST JSON (with CSRF) otherwise. Resolves with the JSON payload (ok=true). */
    api: function (path, body, query) {
      var opt = { method: body === undefined ? 'GET' : 'POST', headers: { 'Accept': 'application/json' }, credentials: 'same-origin' };
      if (body !== undefined) {
        opt.headers['Content-Type'] = 'application/json';
        opt.headers['X-CSRF-Token'] = CSRF;
        opt.body = JSON.stringify(body);
      }
      return fetch(PO.url(path) + PO.qs(query), opt).then(function (r) {
        if (r.status === 401) { location.reload(); throw new Error('Session expired - please log in again'); }
        return r.text().then(function (t) {
          var d;
          try { d = JSON.parse(t); } catch (e) { throw new Error('Server error (HTTP ' + r.status + ')'); }
          if (!d.ok) throw new Error(d.error || ('HTTP ' + r.status));
          return d;
        });
      });
    },

    alert: function (type, html, sticky) {
      var box = PO.$('alerts');
      if (!box) return;
      var div = document.createElement('div');
      div.className = 'alert alert-' + type + ' alert-dismissible py-2 small';
      div.innerHTML = html + '<button type="button" class="btn-close" aria-label="Close"></button>';
      div.querySelector('.btn-close').onclick = function () { div.remove(); };
      box.prepend(div);
      if (!sticky) setTimeout(function () { div.remove(); }, 12000);
    },

    fail: function (prefix) {
      return function (e) { PO.alert('danger', PO.esc((prefix ? prefix + ': ' : '') + e.message), true); };
    },

    busy: function (on, text) {
      var b = PO.$('busy');
      if (!b) return;
      b.classList.toggle('d-none', !on);
      PO.$('busyText').textContent = text || 'Working…';
    },

    badge: function (status) {
      var c = { SUCCESS: 'success', PARTIAL: 'warning', FAILED: 'danger', SKIPPED: 'secondary', RUNNING: 'info',
        ONLINE: 'success', OFFLINE: 'warning', DISCONNECTED: 'danger', SIMULATED: 'info' }[status] || 'secondary';
      return '<span class="badge text-bg-' + c + '">' + PO.esc(status) + '</span>';
    },

    /** Where a reading comes from: LIVE (real sensor), DEFAULT, MANUAL, MAPPED, FALLBACK, UNAVAILABLE, INACTIVE. */
    sourceBadge: function (source, title) {
      var c = { LIVE: 'success', DEFAULT: 'secondary', MANUAL: 'primary', MAPPED: 'info', FALLBACK: 'warning', UNAVAILABLE: 'danger', INACTIVE: 'light border' }[source] || 'secondary';
      return '<span class="badge text-bg-' + c + '"' + (title ? ' title="' + PO.esc(title) + '"' : '') + '>' + PO.esc(source) + '</span>';
    },

    kindBadge: function (kind) {
      return kind === 'DUMMY' ? '<span class="badge text-bg-dark">DUMMY</span>' : '<span class="badge text-bg-light border">ACTUAL</span>';
    },

    options: function (list, idField, label, selected, empty) {
      return (empty === false ? '' : '<option value="">' + PO.esc(empty || 'All') + '</option>') + list.map(function (r) {
        return '<option value="' + PO.esc(r[idField]) + '"' + (String(selected) === String(r[idField]) ? ' selected' : '') + '>' +
          PO.esc(typeof label === 'function' ? label(r) : r[label]) + '</option>';
      }).join('');
    },

    ymd: function (d) {
      return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }
  };

  window.PO = PO;

  var t = document.getElementById('poNavToggle');
  if (t) t.onclick = function () { document.querySelector('.po-sidebar').classList.toggle('show'); };

  // Forms with data-confirm ask before submitting.
  document.addEventListener('submit', function (ev) {
    var msg = ev.target.getAttribute('data-confirm');
    if (msg && !confirm(msg)) ev.preventDefault();
  });
})();
