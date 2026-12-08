/* Device onboarding: fetch a store's sensors from Protech, select, type and register them. */
(function () {
  'use strict';
  var esc = PO.esc, $ = PO.$, INIT = window.PO_INIT || {};
  var SELECTABLE = { PENDING: 1, PARTIAL: 1, INACTIVE: 1 };
  var STATUS_BADGE = {
    ONBOARDED: ['success', 'Onboarded'],
    ONBOARDED_NO_DATA: ['secondary', 'Onboarded · no data'],
    INACTIVE: ['dark', 'Inactive'],
    PARTIAL: ['warning', 'New (meter known)'],
    PENDING: ['info', 'New']
  };
  var state = { stores: INIT.stores || [], deviceTypes: INIT.deviceTypes || [], sensorTypes: INIT.sensorTypes || [],
    store: null, storeRow: null, sensors: [], edits: {}, selected: {}, filter: 'ALL', search: '' };

  var dtLabel = function (t) { return t.CategoryName + ' › ' + t.DeviceType + ' (' + t.DeviceTypeCode + ')'; };
  var stLabel = function (t) { return t.SensorType + ' · ' + t.AggregationMode; };

  function typeName(list, idField, id, label) {
    for (var i = 0; i < list.length; i++) if (String(list[i][idField]) === String(id)) return label(list[i]);
    return '';
  }

  function renderHint() {
    var s = state.storeRow;
    $('storeHint').innerHTML = !state.store ? 'Enter a store code to fetch its sensors from Protech, then select and register them.'
      : !s ? 'Store <b>' + esc(state.store) + '</b> is new — registering at least one sensor creates it and switches its sync on.'
      : 'Store <b>' + esc(s.StoreCode) + '</b> · sync ' + (Number(s.SyncEnabled) ? '<span class="text-success">on</span>' : '<span class="text-danger">off</span>') +
        ' · last sync ' + esc(s.LastSyncAt || 'never') + ' · <a href="' + PO.url('onboarding/device_list.php?store=' + s.StoreCodeID) + '">devices</a>';
  }

  function visible() {
    var q = state.search.toLowerCase();
    return state.sensors.filter(function (s) {
      if (state.filter === 'PENDING' && !SELECTABLE[s.Status]) return false;
      if (state.filter === 'ONBOARDED' && SELECTABLE[s.Status]) return false;
      if (!q) return true;
      return [s.StationId, s.StationName, s.UtilityName, s.LocationName, s.MeterName, s.MeterSerial, s.MeterType, s.LineName,
        s.LineConnected, s.DeviceCode, s.DeviceName].join(' ').toLowerCase().indexOf(q) !== -1;
    });
  }

  function render() {
    var tb = $('sensorTable').querySelector('tbody');
    var rows = visible();
    if (!state.sensors.length) {
      tb.innerHTML = '<tr><td colspan="16" class="text-center text-muted py-4">' + (state.store ? 'No sensors found.' : 'No store fetched yet.') + '</td></tr>';
    } else if (!rows.length) {
      tb.innerHTML = '<tr><td colspan="16" class="text-center text-muted py-4">No sensors match the filter.</td></tr>';
    } else {
      tb.innerHTML = rows.map(function (s) {
        var sel = SELECTABLE[s.Status], e = state.edits[s.key] || {};
        var b = STATUS_BADGE[s.Status] || ['secondary', s.Status];
        var cells;
        if (sel && s.Status !== 'INACTIVE') {
          cells = '<td><select class="form-select form-select-sm ed" data-f="DeviceTypeID">' + PO.options(state.deviceTypes, 'DeviceTypeID', dtLabel, e.DeviceTypeID, '—') + '</select></td>' +
            '<td><select class="form-select form-select-sm ed" data-f="SensorTypeID">' + PO.options(state.sensorTypes, 'SensorTypeID', stLabel, e.SensorTypeID, '—') + '</select></td>' +
            '<td><input class="form-control form-control-sm ed" style="min-width:160px" maxlength="255" data-f="DeviceName" value="' + esc(e.DeviceName || '') + '" placeholder="auto" title="Name of the new device (blank = generated from utility, location and meter)"></td>';
        } else {
          cells = '<td class="small">' + esc(typeName(state.deviceTypes, 'DeviceTypeID', s.DeviceTypeID, dtLabel)) +
            (s.DeviceCode ? '<div class="text-muted"><a href="' + PO.url('onboarding/device_details.php?id=' + s.DeviceID) + '">' + esc(s.DeviceCode) + '</a></div>' : '') + '</td>' +
            '<td class="small">' + esc(typeName(state.sensorTypes, 'SensorTypeID', s.SensorTypeID, stLabel)) + '</td>' +
            '<td class="small">' + esc(s.DeviceName || '') + '</td>';
        }
        return '<tr data-key="' + esc(s.key) + '" class="' + (state.selected[s.key] ? 'table-primary' : '') + '">' +
          '<td>' + (sel ? '<input type="checkbox" class="form-check-input sel"' + (state.selected[s.key] ? ' checked' : '') + '>' : '') + '</td>' +
          '<td><span class="badge text-bg-' + b[0] + '">' + esc(b[1]) + '</span></td>' +
          '<td title="' + esc(s.StationName) + '">' + esc(s.StationId) + '</td>' +
          '<td>' + esc(s.UtilityName) + (s.UtilityId ? ' <span class="text-muted">#' + esc(s.UtilityId) + '</span>' : '') + '</td>' +
          '<td>' + esc(s.LocationName) + (s.LocationGroup ? '<div class="text-muted small">' + esc(s.LocationGroup) + '</div>' : '') + '</td>' +
          '<td>' + esc(s.MeterName) + '</td><td>' + esc(s.MeterSerial) + (s.MeterType ? ' / ' + esc(s.MeterType) : '') + '</td>' +
          '<td>' + esc(s.LineName) + '</td><td><strong>' + esc(s.LineConnected) + '</strong></td><td>' + esc(s.UomName) + '</td>' +
          '<td class="text-end">' + PO.num(s.LatestReading) + '</td><td class="text-nowrap small">' + esc(s.LatestAt || s.LastTxnDate || '') + '</td>' +
          '<td class="text-end">' + esc(s.Readings) + '</td>' + cells + '</tr>';
      }).join('');
    }
    var n = Object.keys(state.selected).length;
    $('selCount').textContent = n;
    $('btnRegister').disabled = n === 0;
    var selectable = rows.filter(function (s) { return SELECTABLE[s.Status]; });
    $('selAll').checked = selectable.length > 0 && selectable.every(function (s) { return state.selected[s.key]; });
    renderHint();
  }

  function fetchSensors(code) {
    state.store = code;
    PO.busy(true, 'Fetching sensors from Protech for ' + code + '… (can take ~30 s)');
    return PO.api('onboarding/fetch_devices.php', { storeCode: code, date: $('queryDate').value || null }).then(function (d) {
      state.sensors = d.sensors; state.storeRow = d.store; state.selected = {}; state.edits = {};
      d.sensors.forEach(function (s) {
        if (SELECTABLE[s.Status]) state.edits[s.key] = { DeviceTypeID: s.DeviceTypeID || '', SensorTypeID: s.SensorTypeID || '', DeviceName: '' };
      });
      var sm = d.summary;
      $('sensorMeta').textContent = d.rowCount + ' readings on ' + d.queryDate + ' · ' + d.sensors.length + ' sensors (' +
        (sm.ONBOARDED + sm.ONBOARDED_NO_DATA) + ' onboarded, ' + (sm.PENDING + sm.PARTIAL) + ' new' + (sm.INACTIVE ? ', ' + sm.INACTIVE + ' inactive' : '') + ')';
      if (!d.rowCount) PO.alert('warning', 'Protech returned no readings for <b>' + esc(code) + '</b> on ' + esc(d.queryDate) + '.');
      render();
    }).catch(PO.fail('Fetch failed')).finally(function () { PO.busy(false); });
  }

  function register() {
    var keys = Object.keys(state.selected), missing = [];
    var selections = keys.map(function (k) {
      var e = state.edits[k] || {};
      var s = state.sensors.find(function (x) { return x.key === k; });
      if (s && s.Status !== 'INACTIVE' && !e.DeviceTypeID) missing.push(s.LineConnected);
      return { key: k, DeviceTypeID: e.DeviceTypeID || (s && s.DeviceTypeID) || '', SensorTypeID: e.SensorTypeID || '', DeviceName: e.DeviceName || '' };
    });
    if (missing.length) {
      PO.alert('warning', 'Choose a device type for: ' + esc(missing.slice(0, 8).join(', ')) + (missing.length > 8 ? '…' : ''));
      return;
    }
    var grouped = $('groupByMeter').checked;
    if (!confirm('Register ' + keys.length + ' sensor(s) for store ' + state.store + (grouped ? ' (one device per meter)' : ' (one device per line)') + '?')) return;
    PO.busy(true, 'Registering ' + keys.length + ' sensor(s)…');
    PO.api('onboarding/register_devices.php', { storeCode: state.store, selections: selections, groupByMeter: grouped }).then(function (d) {
      var c = d.counts;
      var syncNote = c.sync_auto_enabled === 1 ? ' Sync and daily rollup were switched ON for this new store; the cron picks up readings on its next run.'
        : c.sync_auto_enabled === 0 ? ' This store code already existed in the BMS, so sync and rollup stay OFF (to avoid pulling it twice) - switch them on in the dashboard if this module should sync it.'
        : ' The cron picks up their readings on its next run if sync is on for this store.';
      PO.alert(c.sync_auto_enabled === 0 ? 'warning' : 'success', 'Registered <b>' + c.registered + '</b> new, ' + c.reactivated + ' reactivated, ' + c.already +
        ' already onboarded; ' + c.devices_created + ' device(s) created.' + syncNote);
      return fetchSensors(state.store);
    }).catch(PO.fail('Registration failed (nothing was saved)')).finally(function () { PO.busy(false); });
  }

  // ------------------------------------------------------------------ init
  $('storeList').innerHTML = state.stores.map(function (s) { return '<option value="' + esc(s.StoreCode) + '">' + esc(s.StoreName || '') + '</option>'; }).join('');
  $('bulkDeviceType').innerHTML = PO.options(state.deviceTypes, 'DeviceTypeID', dtLabel, '', 'Set device type for selected…');
  $('bulkSensorType').innerHTML = PO.options(state.sensorTypes, 'SensorTypeID', stLabel, '', 'Set sensor type for selected…');

  $('storeForm').addEventListener('submit', function (ev) {
    ev.preventDefault();
    var code = $('storeCode').value.trim();
    if (code) fetchSensors(code);
  });
  $('btnRegister').onclick = register;
  $('search').addEventListener('input', function () { state.search = this.value; render(); });
  $('statusFilter').addEventListener('click', function (ev) {
    var b = ev.target.closest('button[data-f]');
    if (!b) return;
    state.filter = b.dataset.f;
    this.querySelectorAll('button').forEach(function (x) { x.classList.toggle('active', x === b); });
    render();
  });
  $('selAll').addEventListener('change', function () {
    var on = this.checked;
    visible().forEach(function (s) {
      if (!SELECTABLE[s.Status]) return;
      if (on) state.selected[s.key] = true; else delete state.selected[s.key];
    });
    render();
  });
  $('sensorTable').addEventListener('change', function (ev) {
    var tr = ev.target.closest('tr[data-key]');
    if (!tr) return;
    var key = tr.dataset.key;
    if (ev.target.classList.contains('sel')) {
      if (ev.target.checked) state.selected[key] = true; else delete state.selected[key];
      render();
    } else if (ev.target.classList.contains('ed')) {
      state.edits[key] = state.edits[key] || {};
      state.edits[key][ev.target.dataset.f] = ev.target.value;
      if (!state.selected[key]) { state.selected[key] = true; render(); }
    }
  });
  $('sensorTable').addEventListener('input', function (ev) {
    var tr = ev.target.closest('tr[data-key]');
    if (tr && ev.target.dataset.f === 'DeviceName') {
      state.edits[tr.dataset.key] = state.edits[tr.dataset.key] || {};
      state.edits[tr.dataset.key].DeviceName = ev.target.value;
    }
  });
  function bulkSet(field, value) {
    if (!value) return;
    Object.keys(state.selected).forEach(function (k) { state.edits[k] = state.edits[k] || {}; state.edits[k][field] = value; });
    render();
  }
  $('bulkDeviceType').onchange = function () { bulkSet('DeviceTypeID', this.value); this.value = ''; };
  $('bulkSensorType').onchange = function () { bulkSet('SensorTypeID', this.value); this.value = ''; };

  if (INIT.store) {
    var st = state.stores.find(function (s) { return String(s.StoreCodeID) === String(INIT.store) || s.StoreCode === INIT.store; });
    if (st) { $('storeCode').value = st.StoreCode; }
  }
  render();
})();
