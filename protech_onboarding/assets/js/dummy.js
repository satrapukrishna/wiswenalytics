/* Dummy Device Management: Virtual Sensor Mapping form (cascading pickers, live preview, map a whole device) and Dummy Device Monitor. */
(function () {
  'use strict';
  var esc = PO.esc, $ = PO.$, INIT = window.PO_INIT || {};
  var AJAX = 'dummy/ajax.php';
  var show = function (sel, on) { document.querySelectorAll(sel).forEach(function (e) { e.classList.toggle('d-none', !on); }); };

  // ================================================================ mappings
  function mappingsPage() {
    var f = INIT.form, first = true;

    function fillTargets() {
      $('mTarget').innerHTML = PO.options(INIT.dummySensors, 'id', 'label', f.TargetSensorID, 'Choose the dummy sensor that receives the value…');
    }
    function kindChanged() {
      var actual = $('mKind').value === 'ACTUAL';
      show('.src-actual', actual);
      if (actual) {
        $('mStore').innerHTML = PO.options(INIT.stores, 'StoreCodeID', function (s) { return s.StoreCode + (s.StoreName ? ' · ' + s.StoreName : ''); }, first ? INIT.srcStore : $('mStore').value, 'Choose store…');
        return loadDevices(first ? INIT.srcDevice : '');
      }
      var target = $('mTarget').value;
      $('mSource').innerHTML = PO.options(INIT.dummySensors.filter(function (s) { return String(s.id) !== target; }), 'id', 'label',
        first || f.SourceKind === 'DUMMY' ? f.SourceSensorID : '', 'Choose the source dummy sensor…');
      preview();
      return Promise.resolve();
    }
    function loadDevices(select) {
      var store = $('mStore').value;
      $('mDevice').innerHTML = '<option value="">' + (store ? 'Loading…' : 'Choose a store first') + '</option>';
      $('mSource').innerHTML = '<option value="">Choose a device first</option>';
      if (!store) return Promise.resolve();
      return PO.api(AJAX, undefined, { action: 'actual_devices', store: store }).then(function (d) {
        $('mDevice').innerHTML = PO.options(d.devices, 'DeviceID', function (x) { return x.DeviceName + ' (' + x.DeviceCode + ') · ' + x.SensorCount + ' sensors'; }, select, 'Choose device…');
        if ($('mDevice').value) return loadSensors(f.SourceKind === 'ACTUAL' ? f.SourceSensorID : '');
      }).catch(PO.fail('Devices'));
    }
    function loadSensors(select) {
      var dev = $('mDevice').value;
      if (!dev) { $('mSource').innerHTML = '<option value="">Choose a device first</option>'; return Promise.resolve(); }
      return PO.api(AJAX, undefined, { action: 'actual_sensors', device: dev }).then(function (d) {
        $('mSource').innerHTML = PO.options(d.sensors, 'SensorID', function (s) {
          return s.SensorName + (s.LineName ? ' / ' + s.LineName : '') + ' · ' + (s.LastReading === null ? 'no reading' : Number(s.LastReading) + (s.UomName ? ' ' + s.UomName : '') + ' @ ' + s.LastTxnDate) + (Number(s.IsActive) ? '' : ' (inactive)');
        }, select, 'Choose the source sensor…');
        preview();
      }).catch(PO.fail('Sensors'));
    }
    function methodChanged() { show('.tf', $('mMethod').value === 'TRANSFORM'); preview(); }

    var pvTimer = null;
    function preview() {
      clearTimeout(pvTimer);
      pvTimer = setTimeout(function () {
        var box = $('mPreview'), target = $('mTarget').value, src = $('mSource').value;
        if (!target || !src) { box.className = 'alert alert-light border small mt-3 mb-0'; box.textContent = 'Choose a destination and a source to see the resulting value.'; return; }
        PO.api(AJAX, undefined, { action: 'preview', target: target, SourceKind: $('mKind').value, SourceSensorID: src, Method: $('mMethod').value,
          Multiplier: $('mMult').value, ValueOffset: $('mOff').value, ClampToRange: $('mClamp').checked ? 1 : '', StaleMinutes: $('mStale').value }).then(function (d) {
          var r = d.result;
          box.className = 'alert small mt-3 mb-0 ' + (r.Source === 'MAPPED' ? 'alert-success' : 'alert-warning');
          box.innerHTML = r.Source === 'MAPPED'
            ? 'Source value <strong>' + PO.num(r.SourceValue) + '</strong> → this sensor will show <strong>' + PO.num(r.Value) + '</strong> ' + PO.sourceBadge('MAPPED') +
              (r.OutOfRange ? ' <span class="text-danger">outside the sensor\'s min/max (' + esc(r.OutOfRange) + ')</span>' : '') + '<div class="text-muted">' + esc(r.SourceRef) + '</div>'
            : 'Source unavailable now: ' + esc(r.Reason) + ' → ' + (r.Value === null ? 'no value' : '<strong>' + PO.num(r.Value) + '</strong>') + ' ' + PO.sourceBadge(r.Source);
        }).catch(function (e) { box.className = 'alert alert-danger small mt-3 mb-0'; box.textContent = e.message; });
      }, 250);
    }

    fillTargets();
    $('mKind').value = f.SourceKind || 'ACTUAL';
    $('mMethod').value = f.Method || 'DIRECT';
    $('mMult').value = Number(f.Multiplier); $('mOff').value = Number(f.ValueOffset);
    $('mClamp').checked = Number(f.ClampToRange) === 1; $('mStale').value = f.StaleMinutes; $('mOn').checked = Number(f.IsEnabled) === 1;
    methodChanged();
    kindChanged().then(function () { first = false; });
    $('mKind').onchange = function () { kindChanged(); };
    $('mTarget').onchange = function () { if ($('mKind').value === 'DUMMY') kindChanged(); else preview(); };
    $('mStore').onchange = function () { loadDevices(''); };
    $('mDevice').onchange = function () { loadSensors(''); };
    $('mSource').onchange = preview;
    $('mMethod').onchange = methodChanged;
    ['mMult', 'mOff', 'mStale'].forEach(function (id) { $(id).oninput = preview; });
    $('mClamp').onchange = preview;

    // ---------------------------------------------------- map a whole device
    $('bTarget').innerHTML = PO.options(INIT.dummyDevices, 'id', 'label', '', 'Choose dummy device…');
    $('bStore').innerHTML = PO.options(INIT.stores, 'StoreCodeID', 'StoreCode', '', 'Choose store…');
    function bKind() {
      var actual = $('bKind').value === 'ACTUAL';
      show('.bsrc-actual', actual);
      $('bApply').disabled = true; $('bResult').innerHTML = '';
      if (!actual) {
        $('bSource').innerHTML = PO.options(INIT.dummyDevices.filter(function (d) { return String(d.id) !== $('bTarget').value; }), 'id', 'label', '', 'Choose source dummy device…');
        return;
      }
      var store = $('bStore').value;
      $('bSource').innerHTML = '<option value="">' + (store ? 'Loading…' : 'Choose a store first') + '</option>';
      if (store) PO.api(AJAX, undefined, { action: 'actual_devices', store: store }).then(function (d) {
        $('bSource').innerHTML = PO.options(d.devices, 'DeviceID', function (x) { return x.DeviceName + ' (' + x.DeviceCode + ')'; }, '', 'Choose source device…');
      }).catch(PO.fail('Devices'));
    }
    function bRun(apply) {
      if (!$('bTarget').value || !$('bSource').value) { PO.alert('warning', 'Choose the dummy device and the source device.'); return; }
      if (apply && !confirm('Create / replace the matched mappings?')) return;
      PO.api(AJAX + '?action=map_device', { dummy_device: $('bTarget').value, kind: $('bKind').value, source_device: $('bSource').value, apply: apply ? 1 : 0 }).then(function (d) {
        if (apply) { PO.alert('success', esc(d.saved + ' mapping(s) saved.')); setTimeout(function () { location.reload(); }, 800); return; }
        var todo = d.pairs.filter(function (p) { return p.State === 'NEW' || p.State === 'REPLACE'; }).length;
        $('bResult').innerHTML = '<table class="table table-sm mb-1"><thead><tr><th>Dummy sensor</th><th>Source sensor</th><th></th></tr></thead><tbody>' +
          (d.pairs.map(function (p) {
            var c = { NEW: 'success', REPLACE: 'warning', SAME: 'secondary', ERROR: 'danger' }[p.State];
            return '<tr><td>' + esc(p.TargetName) + '</td><td>' + esc(p.SourceName) + '</td><td><span class="badge text-bg-' + c + '" title="' + esc(p.Error || '') + '">' + esc(p.State) + '</span></td></tr>';
          }).join('') || '<tr><td colspan="3" class="text-muted">No sensor names match.</td></tr>') + '</tbody></table>' +
          (d.unmatched.length ? '<div class="text-muted">Not matched (left as they are): ' + esc(d.unmatched.join(', ')) + '</div>' : '');
        $('bApply').disabled = !todo;
      }).catch(PO.fail('Map device'));
    }
    $('bKind').onchange = bKind; $('bStore').onchange = bKind;
    $('bTarget').onchange = function () { if ($('bKind').value === 'DUMMY') bKind(); $('bApply').disabled = true; $('bResult').innerHTML = ''; };
    $('bSource').onchange = function () { $('bApply').disabled = true; $('bResult').innerHTML = ''; };
    $('bPreview').onclick = function () { bRun(false); };
    $('bApply').onclick = function () { bRun(true); };
    bKind();
  }

  // ================================================================= monitor
  function monitorPage() {
    var st = { sensor: null, range: '1D', chart: null };
    $('fDevice').innerHTML = PO.options(INIT.devices, 'id', 'label', INIT.device, 'All dummy devices');

    function load() {
      return PO.api(AJAX, undefined, { action: 'overview', device: $('fDevice').value }).then(function (d) {
        $('srvTime').textContent = 'Server time ' + d.serverTime;
        $('cards').innerHTML = !d.devices.length ? '<div class="col-12 text-muted">No dummy devices. <a href="' + PO.url('dummy/add.php') + '">Add one</a>.</div>' :
          d.devices.map(function (dev) {
            return '<div class="col-xl-6"><div class="card h-100"><div class="card-header d-flex align-items-center gap-2">' + PO.kindBadge('DUMMY') +
              ' <strong>' + esc(dev.DeviceName) + '</strong> <code class="small">' + esc(dev.DeviceCode) + '</code>' +
              '<span class="small text-muted">store ' + esc(dev.StoreCode) + (dev.StationId ? ' · station ' + esc(dev.StationId) : '') + ' · ' + esc(dev.DeviceType || '') + '</span>' +
              (dev.Status !== 'ACTIVE' ? ' <span class="badge text-bg-secondary">INACTIVE</span>' : '') +
              '<a class="ms-auto small" href="' + PO.url('dummy/manual.php?device=' + dev.DummyDeviceID) + '">Manual update</a></div>' +
              '<div class="table-responsive"><table class="table table-sm table-hover mb-0 align-middle"><thead><tr><th>Sensor</th><th class="text-end">Current reading</th><th>Reading source</th><th>Last updated</th></tr></thead><tbody>' +
              (dev.sensors.map(function (s) {
                return '<tr class="sensor-row' + (st.sensor === String(s.DummySensorID) ? ' table-active' : '') + '" data-id="' + s.DummySensorID + '" style="cursor:pointer">' +
                  '<td><strong>' + esc(s.SensorName) + '</strong>' + (s.ParameterName ? ' <span class="small text-muted">' + esc(s.ParameterName) + '</span>' : '') +
                  (s.Status !== 'ACTIVE' ? ' <span class="badge text-bg-secondary">inactive</span>' : '') + '</td>' +
                  '<td class="text-end fw-semibold' + (s.OutOfRange ? ' text-danger' : '') + '" title="' + (s.OutOfRange ? 'Outside ' + esc(s.MinimumValue) + ' … ' + esc(s.MaximumValue) : '') + '">' +
                  (s.CurrentValue === null ? '–' : PO.num(s.CurrentValue)) + ' <span class="small text-muted fw-normal">' + esc(s.Unit) + '</span></td>' +
                  '<td>' + PO.sourceBadge(s.ReadingSource, [s.SourceRef, s.Reason].filter(Boolean).join(' · ')) +
                  (s.SourceRef || s.Reason ? '<div class="small text-muted text-truncate" style="max-width:240px">' + esc([s.SourceRef, s.Reason].filter(Boolean).join(' · ')) + '</div>' : '') + '</td>' +
                  '<td class="small text-nowrap">' + esc(s.LastUpdated || '–') + '</td></tr>';
              }).join('') || '<tr><td colspan="4" class="text-muted text-center py-2">No sensors. <a href="' + PO.url('dummy/sensors.php?device=' + dev.DummyDeviceID) + '">Add sensors</a></td></tr>') +
              '</tbody></table></div></div></div>';
          }).join('');
      }).catch(PO.fail('Dummy devices'));
    }

    function openSensor(id) {
      st.sensor = String(id);
      document.querySelectorAll('#cards tr.sensor-row').forEach(function (tr) { tr.classList.toggle('table-active', tr.dataset.id === st.sensor); });
      $('detail').classList.remove('d-none');
      loadHistory();
    }

    function loadHistory() {
      if (!st.sensor) return;
      PO.api(AJAX, undefined, { action: 'history', sensor: st.sensor, range: st.range }).then(function (d) {
        var s = d.sensor, sm = d.summary;
        $('sTitle').textContent = s.Label + (s.UomName ? ' (' + s.UomName + ')' : '') + ' · ' + s.DeviceName + ' · ' + d.filters.fromDate + (d.filters.toDate !== d.filters.fromDate ? ' → ' + d.filters.toDate : '');
        $('sSource').innerHTML = 'now ' + (s.LastReading === null ? '–' : '<strong>' + PO.num(s.LastReading) + '</strong>') + ' ' + PO.sourceBadge(s.ReadingSource, s.SourceRef || '');
        var stat = function (l, v) { return '<div class="col-6 col-md-3 col-xl"><div class="border rounded px-2 py-1 h-100"><div class="text-muted">' + esc(l) + '</div><div class="fw-semibold">' + v + '</div></div></div>'; };
        $('stats').innerHTML = stat('Readings', PO.num(sm.Readings, 0)) + stat('Min / Max', sm.Min === null ? '–' : PO.num(sm.Min) + ' / ' + PO.num(sm.Max)) +
          stat('Average', sm.Avg === null ? '–' : PO.num(sm.Avg)) + stat('Range', (s.MinThreshold === null ? '−∞' : PO.num(s.MinThreshold)) + ' … ' + (s.MaxThreshold === null ? '∞' : PO.num(s.MaxThreshold))) +
          stat('Recorded every', INIT.snapshotMinutes + ' min');
        var colors = { DEFAULT: '#6c757d', MANUAL: '#0d6efd', MAPPED: '#0dcaf0', FALLBACK: '#ffc107', UNAVAILABLE: '#dc3545' };
        if (st.chart) st.chart.destroy();
        if (typeof Chart !== 'undefined') {
          st.chart = new Chart($('chart'), {
            type: 'line',
            data: { labels: d.readings.map(function (r) { return r.TxnDate.substr(st.range === '1D' ? 11 : 5, st.range === '1D' ? 5 : 11); }),
              datasets: [{ label: s.Label + (s.UomName ? ' (' + s.UomName + ')' : ''), data: d.readings.map(function (r) { return r.Reading; }), spanGaps: false,
                borderColor: '#0d6efd', borderWidth: 1.5, tension: 0, pointRadius: d.readings.length > 300 ? 0 : 3,
                pointBackgroundColor: d.readings.map(function (r) { return colors[r.Source] || '#6c757d'; }) }] },
            options: { maintainAspectRatio: false, animation: false, interaction: { mode: 'index', intersect: false },
              plugins: { tooltip: { callbacks: { afterLabel: function (c) { var r = d.readings[c.dataIndex]; return r.Source + (r.SourceRef ? ' · ' + r.SourceRef : ''); } } } },
              scales: { x: { ticks: { maxTicksLimit: 12, autoSkip: true } } } }
          });
        }
        $('histTable').querySelector('tbody').innerHTML = !d.readings.length ? '<tr><td colspan="6" class="text-center text-muted py-3">No history in this period yet. It is recorded by the snapshot cron and on manual updates.</td></tr>' :
          d.readings.slice().reverse().map(function (r) {
            return '<tr><td class="small">' + esc(r.TxnDate) + '</td><td class="text-end">' + (r.Reading === null ? '–' : PO.num(r.Reading)) + '</td><td>' + PO.sourceBadge(r.Source) +
              '</td><td class="small text-muted">' + esc(r.SourceRef) + '</td><td class="small">' + esc(r.Note) + '</td><td class="small text-muted">' + esc(r.By) + '</td></tr>';
          }).join('');
      }).catch(PO.fail('History'));
    }

    $('fDevice').onchange = function () { st.sensor = null; $('detail').classList.add('d-none'); load(); };
    $('btnRefresh').onclick = function () { load(); loadHistory(); };
    $('btnSnapshot').onclick = function () {
      PO.api(AJAX + '?action=snapshot', {}).then(function (d) {
        PO.alert('success', esc('Snapshot ' + d.snapshot.at + ': ' + d.snapshot.inserted + ' of ' + d.snapshot.sensors + ' sensor value(s) recorded' + (d.snapshot.inserted < d.snapshot.sensors ? ' (the rest were already recorded this minute)' : '') + '.'));
        load(); loadHistory();
      }).catch(PO.fail('Snapshot'));
    };
    $('cards').addEventListener('click', function (ev) { var tr = ev.target.closest('tr.sensor-row'); if (tr && !ev.target.closest('a')) openSensor(tr.dataset.id); });
    $('ranges').addEventListener('click', function (ev) {
      var b = ev.target.closest('button[data-r]');
      if (!b) return;
      this.querySelectorAll('button').forEach(function (x) { x.classList.toggle('active', x === b); });
      st.range = b.dataset.r; loadHistory();
    });
    load();
    setInterval(function () { if (document.visibilityState === 'visible') load(); }, 60000);
  }

  if (INIT.page === 'mappings') mappingsPage();
  if (INIT.page === 'monitor') monitorPage();
})();
