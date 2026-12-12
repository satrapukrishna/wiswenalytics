/* Sensor Monitor: store -> device -> live sensors; sensor chart/readings/daily summary; Excel export. */
(function () {
  'use strict';
  var esc = PO.esc, $ = PO.$, INIT = window.PO_INIT || {};
  var st = { device: null, sensor: null, range: '1D', from: '', to: '', data: null, page: 1, chart: null, tab: 'chart', timer: null };

  function fillFilters() {
    $('fStore').innerHTML = PO.options(INIT.stores, 'StoreCodeID', function (s) { return s.StoreCode + (s.StoreName ? ' · ' + s.StoreName : ''); }, INIT.store, 'Choose store…');
    $('fCategory').innerHTML = PO.options(INIT.categories, 'CategoryID', 'CategoryName', '', 'All');
    fillTypes();
    if (['ALL', 'ACTUAL', 'DUMMY'].indexOf(INIT.kind) >= 0) $('fKind').value = INIT.kind;
    if (!INIT.store && INIT.stores.length === 1) $('fStore').value = INIT.stores[0].StoreCodeID;
  }
  function fillTypes() {
    var cat = $('fCategory').value;
    $('fType').innerHTML = PO.options(INIT.deviceTypes.filter(function (t) { return !cat || String(t.CategoryID) === cat; }), 'DeviceTypeID', 'DeviceType', '', 'All');
  }

  function loadDevices(selectId) {
    var store = $('fStore').value;
    $('fDevice').innerHTML = '<option value="">' + (store ? 'Loading…' : 'Choose a store first') + '</option>';
    if (!store) { showDevice(null); return Promise.resolve(); }
    return PO.api('sensor_monitor/today_data.php', undefined, { store: store, category: $('fCategory').value, type: $('fType').value, kind: $('fKind').value }).then(function (d) {
      $('fDevice').innerHTML = PO.options(d.devices, 'DeviceID', function (x) {
        return (x.Kind === 'DUMMY' ? '[DUMMY] ' : '') + x.DeviceName + ' (' + x.DeviceCode + ') · ' + x.SensorCount + ' sensors';
      }, selectId, d.devices.length ? 'Choose device…' : 'No active devices');
      if (selectId && $('fDevice').value) loadStatus(); else showDevice(null);
    }).catch(PO.fail('Devices'));
  }

  function isDummy(x) { return !!x && x.Kind === 'DUMMY'; }

  function showDevice(d) {
    st.device = d;
    $('btnExportDevice').disabled = !d || isDummy(d);
    $('btnExportDevice').title = isDummy(d) ? 'Excel export is for real devices only' : 'Excel: every sensor of this device for the selected period';
    if (!d) {
      $('devTitle').textContent = 'Choose a store and device'; $('devStatus').innerHTML = ''; $('devSummary').textContent = '';
      $('liveTable').querySelector('tbody').innerHTML = '<tr><td colspan="10" class="text-center text-muted py-3">No device selected.</td></tr>';
      $('detail').classList.add('d-none');
    }
  }

  function loadStatus() {
    var id = $('fDevice').value;
    if (!id) { showDevice(null); return Promise.resolve(); }
    return PO.api('sensor_monitor/today_data.php', undefined, { device: id }).then(function (d) {
      showDevice(d.device);
      $('devTitle').textContent = d.device.DeviceName + ' · ' + d.device.DeviceCode;
      $('devStatus').innerHTML = PO.kindBadge(isDummy(d.device) ? 'DUMMY' : 'ACTUAL') + ' ' + PO.badge(d.device.ConnectivityStatus) + ' <span class="small text-muted">' + esc(d.device.LastUpdatedText) + '</span>';
      var s = d.summary;
      $('devSummary').textContent = s.Sensors + ' sensors · ' + (isDummy(d.device) ? s.Simulated + ' simulated · ' + s.Offline + ' on fallback · ' + s.Disconnected + ' unavailable' :
        s.Online + ' online · ' + s.Offline + ' offline · ' + s.Disconnected + ' disconnected') + ' · server ' + d.serverTime;
      $('liveTable').querySelector('tbody').innerHTML = !d.sensors.length ? '<tr><td colspan="10" class="text-center text-muted py-3">No active sensors.</td></tr>' :
        d.sensors.map(function (x) {
          var src = isDummy(x) ? PO.sourceBadge(x.ReadingSource, x.SourceRef || '') + (x.SourceRef ? '<div class="small text-muted text-truncate" style="max-width:220px">' + esc(x.SourceRef) + '</div>' : '') : PO.sourceBadge('LIVE', 'Protech reading');
          return '<tr class="sensor-row' + (st.sensor && String(st.sensor.SensorID) === String(x.SensorID) ? ' table-active' : '') + '" data-id="' + x.SensorID + '">' +
            '<td><strong>' + esc(x.Label) + '</strong>' + (isDummy(x) ? ' ' + PO.kindBadge('DUMMY') : '') + '</td>' +
            '<td class="small">' + esc(x.MeterName || x.MeterSerial) + '<div class="text-muted">' + esc(x.LocationName) + '</div></td>' +
            '<td>' + esc(x.LineName) + '</td><td class="small">' + esc(x.SensorType || '–') + '</td>' +
            '<td class="text-end' + (x.OutOfRange ? ' text-danger fw-semibold' : '') + '">' + PO.num(x.LastReading) + '</td><td>' + esc(x.UomName) + '</td><td>' + src + '</td>' +
            '<td class="small text-nowrap">' + esc(x.LastTxnDate || '–') + '<div class="text-muted">' + esc(x.LastUpdatedText) + '</div></td>' +
            '<td class="small">' + esc(x.NoDataFor) + '</td><td>' + PO.badge(x.ConnectivityStatus) + '</td></tr>';
        }).join('');
      if (INIT.sensor) { var pre = INIT.sensor; INIT.sensor = null; openSensor(pre); }
    }).catch(PO.fail('Device status'));
  }

  // ----------------------------------------------------------------- sensor
  function rangeQuery() {
    var q = { sensor: st.sensor.SensorID };
    if (st.range === 'CUSTOM') { q.range = 'CUSTOM'; q.from = st.from; q.to = st.to; }
    else if (st.range === '15D' || st.range === '30D') q.range = st.range;
    return q;
  }

  function openSensor(id) {
    st.sensor = { SensorID: id };
    document.querySelectorAll('#liveTable tr.sensor-row').forEach(function (tr) { tr.classList.toggle('table-active', tr.dataset.id === String(id)); });
    $('detail').classList.remove('d-none');
    loadReadings();
  }

  function loadReadings() {
    if (!st.sensor) return;
    var ep = st.range === '1D' ? 'today_data.php' : st.range === '7D' ? 'weekly_data.php' : 'custom_data.php';
    PO.busy(true, 'Loading readings…');
    return PO.api('sensor_monitor/' + ep, undefined, rangeQuery()).then(function (d) {
      st.data = d; st.sensor = d.sensor; st.page = 1;
      var s = d.sensor, sm = d.summary, dummy = isDummy(s);
      // Dummy sensors: history comes from recorded snapshots; no daily summary / Excel (real data only).
      document.querySelector('#detail [data-tab="history"]').parentNode.classList.toggle('d-none', dummy);
      $('btnExportSensor').classList.toggle('d-none', dummy);
      $('readTable').querySelector('thead th:last-child').textContent = dummy ? 'Reading source' : 'Missing data before';
      if (dummy && st.tab === 'history') document.querySelector('#detail [data-tab="chart"]').click();
      $('sTitle').textContent = s.Label + (s.UomName ? ' (' + s.UomName + ')' : '') + ' · ' + d.filters.fromDate + (d.filters.toDate !== d.filters.fromDate ? ' → ' + d.filters.toDate : '');
      $('sStatus').innerHTML = PO.badge(s.ConnectivityStatus) + (dummy ? ' ' + PO.kindBadge('DUMMY') + ' ' + PO.sourceBadge(s.ReadingSource, s.SourceRef || '') : '');
      var stat = function (label, val, cls) { return '<div class="col-6 col-md-3 col-xl"><div class="border rounded px-2 py-1 h-100"><div class="text-muted">' + esc(label) + '</div><div class="fw-semibold ' + (cls || '') + '">' + val + '</div></div></div>'; };
      $('stats').innerHTML =
        stat('Readings', PO.num(sm.Readings, 0)) +
        stat(s.IsStatus ? 'Last state' : 'Min / Max', s.IsStatus ? esc(sm.Last ? d.readings[d.readings.length - 1].Reading : '–') : (sm.Readings ? PO.num(sm.Min) + ' / ' + PO.num(sm.Max) : '–')) +
        stat(s.IsStatus ? 'Readings ON' : 'Average', s.IsStatus ? d.readings.filter(function (r) { return Number(r.Reading) > 0; }).length : (sm.Avg === null ? '–' : PO.num(sm.Avg))) +
        stat('First / Last', sm.Readings ? esc(sm.First.substr(5, 11)) + ' / ' + esc(sm.Last.substr(5, 11)) : '–') +
        stat('Expected interval', sm.ExpectedIntervalMinutes + ' min' + (sm.ExpectedIntervalSource === 'DEFAULT' ? ' <span class="text-muted small">(default)</span>' : '')) +
        stat('Missing intervals', sm.MissingIntervals + (sm.TotalMissingText ? ' · ' + esc(sm.TotalMissingText) : ''), sm.MissingIntervals ? 'text-danger' : '') +
        stat('No data at end', sm.MissingAtEndText ? esc(sm.MissingAtEndText) : '–', sm.MissingAtEndText ? 'text-warning' : '');
      drawChart(); renderTable();
      if (st.tab === 'history') loadHistory();
    }).catch(PO.fail('Readings')).finally(function () { PO.busy(false); });
  }

  function drawChart() {
    var d = st.data, labels = [], values = [];
    d.readings.forEach(function (r) {
      if (r.MissingMinutes > 0 && labels.length) { labels.push(''); values.push(null); } // break the line at a gap
      labels.push(r.TxnDate.substr(st.range === '1D' ? 11 : 5, st.range === '1D' ? 5 : 11));
      values.push(r.Reading);
    });
    if (st.chart) st.chart.destroy();
    if (typeof Chart === 'undefined') return;
    st.chart = new Chart($('chart'), {
      type: 'line',
      data: { labels: labels, datasets: [{ label: d.sensor.Label + (d.sensor.UomName ? ' (' + d.sensor.UomName + ')' : ''), data: values,
        stepped: d.sensor.IsStatus ? 'before' : false, spanGaps: false, borderWidth: 1.5, pointRadius: values.length > 300 ? 0 : 2, fill: !!d.sensor.IsStatus,
        borderColor: '#0d6efd', backgroundColor: 'rgba(13,110,253,.12)', tension: 0 }] },
      options: { maintainAspectRatio: false, animation: false, interaction: { mode: 'index', intersect: false },
        scales: { x: { ticks: { maxTicksLimit: 12, autoSkip: true } },
          y: d.sensor.IsStatus ? { min: -0.1, max: 1.1, ticks: { stepSize: 1, callback: function (v) { return v === 1 ? 'ON' : v === 0 ? 'OFF' : ''; } } } : { beginAtZero: false } },
        plugins: { legend: { display: true } } }
    });
  }

  function renderTable() {
    var rows = st.data.readings.slice().reverse(), size = INIT.pageSize || 100;
    var pages = Math.max(1, Math.ceil(rows.length / size));
    st.page = Math.min(Math.max(1, st.page), pages);
    var start = (st.page - 1) * size;
    $('readTable').querySelector('tbody').innerHTML = !rows.length ? '<tr><td colspan="5" class="text-center text-muted py-3">No readings in this period.</td></tr>' :
      rows.slice(start, start + size).map(function (r, i) {
        return '<tr' + (r.MissingMinutes ? ' class="table-warning"' : '') + '><td class="text-muted">' + (start + i + 1) + '</td><td>' + esc(r.TxnDate) +
          '</td><td class="text-end">' + PO.num(r.Reading) + '</td><td class="text-end">' + PO.num(r.Consumption) + '</td><td>' +
          (r.Source ? PO.sourceBadge(r.Source, r.SourceRef || '') : esc(r.MissingText)) + '</td></tr>';
      }).join('');
    $('pager').innerHTML = rows.length <= size ? '<span class="text-muted">' + rows.length + ' readings, newest first</span>' :
      '<button class="btn btn-sm btn-outline-secondary" data-p="' + (st.page - 1) + '"' + (st.page === 1 ? ' disabled' : '') + '>‹ Newer</button>' +
      '<span class="mx-2">Page ' + st.page + ' / ' + pages + ' · ' + rows.length + ' readings</span>' +
      '<button class="btn btn-sm btn-outline-secondary" data-p="' + (st.page + 1) + '"' + (st.page === pages ? ' disabled' : '') + '>Older ›</button>';
  }

  function loadHistory() {
    if (!st.data) return;
    var f = st.data.filters, from = f.fromDate;
    if (from === f.toDate) { var d = new Date(f.toDate + 'T00:00:00'); d.setDate(d.getDate() - 29); from = PO.ymd(d); }
    PO.api('sensor_monitor/sensor_history.php', undefined, { sensor: st.sensor.SensorID, from: from, to: f.toDate }).then(function (h) {
      $('histTable').querySelector('tbody').innerHTML = !h.rows.length ? '<tr><td colspan="10" class="text-center text-muted py-3">No daily summaries for ' + esc(from) + ' → ' + esc(f.toDate) + '. They are built nightly.</td></tr>' :
        h.rows.map(function (r) {
          return '<tr><td>' + esc(r.SummaryDate) + '</td><td class="text-end">' + r.ReadingCount + '</td><td class="text-end">' + PO.num(r.Consumption) +
            '</td><td class="text-end">' + PO.num(r.MinValue) + '</td><td class="text-end">' + PO.num(r.MaxValue) + '</td><td class="text-end">' + PO.num(r.LatestValue) +
            '</td><td>' + esc(r.OnText) + '</td><td>' + esc(r.OffText) + '</td><td>' + esc(r.UnknownText) + '</td><td class="text-end">' + esc(r.EventCount === null ? '' : r.EventCount) + '</td></tr>';
        }).join('');
    }).catch(PO.fail('Daily summary'));
  }

  function exportUrl(scope) {
    var q = { mode: 'monitor', device: st.device.DeviceID, range: st.range };
    if (scope === 'sensor') q.sensor = st.sensor.SensorID;
    if (st.range === 'CUSTOM') { q.from = st.from; q.to = st.to; }
    return PO.url('reports/export_excel.php') + PO.qs(q);
  }

  // ----------------------------------------------------------------- events
  $('fStore').onchange = function () { loadDevices(); };
  $('fCategory').onchange = function () { fillTypes(); loadDevices(); };
  $('fType').onchange = function () { loadDevices(); };
  $('fKind').onchange = function () { loadDevices(); };
  $('fDevice').onchange = function () { st.sensor = null; $('detail').classList.add('d-none'); loadStatus(); };
  $('btnRefresh').onclick = function () { loadStatus(); if (st.sensor && st.data) loadReadings(); };
  $('liveTable').addEventListener('click', function (ev) { var tr = ev.target.closest('tr.sensor-row'); if (tr) openSensor(tr.dataset.id); });
  $('ranges').addEventListener('click', function (ev) {
    var b = ev.target.closest('button[data-r]');
    if (!b) return;
    this.querySelectorAll('button').forEach(function (x) { x.classList.toggle('active', x === b); });
    var custom = b.dataset.r === 'CUSTOM';
    $('customBox').classList.toggle('d-none', !custom); $('customBox').classList.toggle('d-flex', custom);
    if (custom) {
      if (!$('cTo').value) { var t = new Date(); $('cTo').value = PO.ymd(t); t.setDate(t.getDate() - 2); $('cFrom').value = PO.ymd(t); }
      return;
    }
    st.range = b.dataset.r; loadReadings();
  });
  $('cGo').onclick = function () {
    var f = $('cFrom').value, t = $('cTo').value;
    if (!f || !t) { PO.alert('warning', 'Choose both dates.'); return; }
    if (f > t) { PO.alert('warning', 'From date must not be after to date.'); return; }
    if ((new Date(t) - new Date(f)) / 86400000 + 1 > INIT.maxDays) { PO.alert('warning', 'Custom range is limited to ' + INIT.maxDays + ' days.'); return; }
    st.range = 'CUSTOM'; st.from = f; st.to = t; loadReadings();
  };
  document.querySelector('#detail .nav-tabs').addEventListener('click', function (ev) {
    var b = ev.target.closest('button[data-tab]');
    if (!b) return;
    st.tab = b.dataset.tab;
    this.querySelectorAll('.nav-link').forEach(function (x) { x.classList.toggle('active', x === b); });
    document.querySelectorAll('#detail [data-pane]').forEach(function (p) { p.classList.toggle('d-none', p.dataset.pane !== st.tab); });
    if (st.tab === 'history') loadHistory();
  });
  $('pager').addEventListener('click', function (ev) { var b = ev.target.closest('button[data-p]'); if (b) { st.page = Number(b.dataset.p); renderTable(); } });
  $('btnExportSensor').onclick = function () { if (st.sensor) location.href = exportUrl('sensor'); };
  $('btnExportDevice').onclick = function () { if (st.device) location.href = exportUrl('device'); };

  fillFilters();
  if ($('fStore').value) loadDevices(INIT.device);
  st.timer = setInterval(function () { if (document.visibilityState === 'visible' && st.device) loadStatus(); }, 60000);
})();
