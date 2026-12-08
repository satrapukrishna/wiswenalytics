/* Reports: cascading filters, preview (500 rows) and Excel export. */
(function () {
  'use strict';
  var esc = PO.esc, $ = PO.$, INIT = window.PO_INIT || {};

  function filters() {
    return { kind: $('rKind').value, store: $('rStore').value, category: $('rCategory').value, type: $('rType').value,
      device: $('rDevice').value, sensor: $('rSensor').value, from: $('rFrom').value, to: $('rTo').value };
  }
  function fillTypes() {
    var cat = $('rCategory').value;
    $('rType').innerHTML = PO.options(INIT.deviceTypes.filter(function (t) { return !cat || String(t.CategoryID) === cat; }), 'DeviceTypeID', 'DeviceType', '', 'All');
  }
  function loadOptions(keepDevice) {
    var f = filters();
    if (!f.store) { $('rDevice').innerHTML = '<option value="">All</option>'; $('rSensor').innerHTML = '<option value="">All</option>'; return; }
    PO.api('reports/report_filters.php', undefined, { action: 'options', store: f.store, category: f.category, type: f.type, device: keepDevice ? f.device : '' }).then(function (d) {
      $('rDevice').innerHTML = PO.options(d.devices, 'DeviceID', function (x) { return x.DeviceName + ' (' + x.DeviceCode + ')'; }, keepDevice ? f.device : '', 'All');
      $('rSensor').innerHTML = PO.options(d.sensors, 'SensorID', 'Label', '', d.sensors.length ? 'All' : (f.device && keepDevice ? 'No sensors' : 'All (choose a device to pick one)'));
    }).catch(PO.fail('Filters'));
  }
  function preset(days) {
    var t = new Date(); $('rTo').value = PO.ymd(t); t.setDate(t.getDate() - days); $('rFrom').value = PO.ymd(t);
  }
  function validate(f) {
    if (!f.store) { PO.alert('warning', 'Choose a store.'); return false; }
    if (f.from && f.to && f.from > f.to) { PO.alert('warning', 'From date must not be after to date.'); return false; }
    return true;
  }

  $('rStore').innerHTML = PO.options(INIT.stores, 'StoreCodeID', function (s) { return s.StoreCode + (s.StoreName ? ' · ' + s.StoreName : ''); }, '', 'Choose store…');
  $('rCategory').innerHTML = PO.options(INIT.categories, 'CategoryID', 'CategoryName', '', 'All');
  fillTypes();
  $('rDevice').innerHTML = $('rSensor').innerHTML = '<option value="">All</option>';
  if (INIT.stores.length === 1) { $('rStore').value = INIT.stores[0].StoreCodeID; loadOptions(); }
  preset(6);

  $('rStore').onchange = function () { loadOptions(); };
  $('rCategory').onchange = function () { fillTypes(); loadOptions(); };
  $('rType').onchange = function () { loadOptions(); };
  $('rDevice').onchange = function () { loadOptions(true); };
  document.querySelectorAll('[data-preset]').forEach(function (b) { b.onclick = function () { preset(Number(b.dataset.preset)); }; });

  $('repForm').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var f = filters();
    if (!validate(f)) return;
    f.action = 'preview';
    PO.busy(true, 'Building report…');
    PO.api('reports/report_filters.php', undefined, f).then(function (d) {
      $('repTable').querySelector('thead').innerHTML = '<tr>' + d.headers.map(function (h) { return '<th>' + esc(h) + '</th>'; }).join('') + '</tr>';
      $('repTable').querySelector('tbody').innerHTML = !d.rows.length ? '<tr><td colspan="' + d.headers.length + '" class="text-center text-muted py-3">No data for these filters.' +
        (d.filters.kind === 'daily' ? ' Daily summaries are built nightly — try Raw readings for today.' : '') + '</td></tr>' :
        d.rows.map(function (r) {
          return '<tr>' + r.map(function (v, i) {
            var num = d.types[i] === 'number' || d.types[i] === 'int';
            return '<td' + (num ? ' class="text-end"' : '') + '>' + (num ? PO.num(v) : esc(v)) + '</td>';
          }).join('') + '</tr>';
        }).join('');
      $('repMeta').textContent = d.filters.fromDate + ' → ' + d.filters.toDate + ' · ' + d.rows.length + (d.more ? '+ rows (first 500 shown — export for all)' : ' rows');
    }).catch(PO.fail('Report')).finally(function () { PO.busy(false); });
  });

  $('btnExport').onclick = function () {
    var f = filters();
    if (!validate(f)) return;
    f.mode = 'report';
    location.href = PO.url('reports/export_excel.php') + PO.qs(f);
  };
})();
