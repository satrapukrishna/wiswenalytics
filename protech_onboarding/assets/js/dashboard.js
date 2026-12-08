(function () {
  'use strict';
  var esc = PO.esc, $ = PO.$;
  var stores = [];

  function render(d) {
    var k = d.kpi;
    $('kpiStores').textContent = k.Stores;
    $('kpiDevices').textContent = k.Devices;
    $('kpiSensors').textContent = k.Sensors;
    $('kpiOnline').textContent = k.Online;
    $('kpiOnlineSub').textContent = k.Sensors ? Math.round(k.Online * 100 / k.Sensors) + '% of active sensors' : '';
    $('kpiReadingsToday').textContent = PO.num(k.ReadingsToday, 0);
    $('kpiReadingsTodaySub').textContent = d.today.Runs + ' sync runs today';
    $('kpiCron').innerHTML = { OK: '<span class="text-success">OK</span>', LATE: '<span class="text-warning">Late</span>',
      FAILING: '<span class="text-danger">Failing</span>', NEVER: '<span class="text-muted">Never run</span>' }[d.cronHealth];
    $('kpiCronSub').textContent = d.cron ? 'Last ' + d.cron.StartedAt + ' · every ' + d.interval + ' min' : 'Every ' + d.interval + ' min';
    $('todayTotals').textContent = 'Today: ' + d.today.Inserted + ' inserted, ' + d.today.Duplicate + ' duplicates, ' +
      d.today.FailedRuns + ' failed / ' + d.today.PartialRuns + ' partial runs';

    stores = d.stores;
    var tb = $('storesTable').querySelector('tbody');
    tb.innerHTML = !stores.length ? '<tr><td colspan="9" class="text-muted text-center py-3">No store onboarded yet.</td></tr>' :
      stores.map(function (s) {
        return '<tr data-id="' + s.StoreCodeID + '" data-code="' + esc(s.StoreCode) + '">' +
          '<td><a href="' + PO.url('onboarding/device_list.php?store=' + s.StoreCodeID) + '"><strong>' + esc(s.StoreCode) + '</strong></a>' +
          (Number(s.IsActive) ? '' : ' <span class="badge text-bg-secondary">Inactive</span>') + '</td>' +
          '<td>' + esc(s.StoreName || '') + '</td>' +
          '<td class="text-end">' + esc(s.ActiveDevices) + '</td><td class="text-end">' + esc(s.ActiveSensors) + '</td>' +
          '<td class="small text-nowrap">' + esc(s.LastReadingAt || '–') + '</td>' +
          '<td class="small text-nowrap">' + esc(s.LastSyncAt || '–') + ' ' + (s.LastSyncStatus ? PO.badge(s.LastSyncStatus) : '') + '</td>' +
          '<td><div class="form-check form-switch m-0"><input class="form-check-input flag" type="checkbox" data-f="SyncEnabled"' + (Number(s.SyncEnabled) ? ' checked' : '') + '></div></td>' +
          '<td><div class="form-check form-switch m-0"><input class="form-check-input flag" type="checkbox" data-f="RollupEnabled"' + (Number(s.RollupEnabled) ? ' checked' : '') + '></div></td>' +
          '<td class="text-end text-nowrap">' +
          '<button class="btn btn-sm btn-outline-primary act" data-a="sync" title="Fetch today from Protech now"><i class="bi bi-arrow-repeat"></i> Sync</button> ' +
          '<button class="btn btn-sm btn-outline-secondary act" data-a="rollup" title="Build yesterday\'s daily summary"><i class="bi bi-collection"></i> Rollup</button> ' +
          '<a class="btn btn-sm btn-outline-dark" href="' + PO.url('sensor_monitor/?store=' + s.StoreCodeID) + '"><i class="bi bi-activity"></i></a></td></tr>';
      }).join('');

    $('runsTable').querySelector('tbody').innerHTML = !d.runs.length ? '<tr><td colspan="13" class="text-muted text-center py-3">No runs yet.</td></tr>' :
      d.runs.map(function (r) {
        return '<tr><td>' + r.RunID + '</td><td>' + esc(r.RunType) + '</td><td>' + esc(r.StoreCode) + '</td><td>' + esc(r.QueryDate) +
          '</td><td class="text-nowrap small">' + esc(r.StartedAt) + '</td><td class="small">' + esc(r.TriggeredBy) + '</td><td>' + PO.badge(r.Status) +
          '</td><td class="text-end">' + r.Fetched + '</td><td class="text-end">' + r.Inserted + '</td><td class="text-end">' + r.Duplicate +
          '</td><td class="text-end">' + r.Unregistered + '</td><td class="text-end">' + r.Invalid + '</td><td class="msg small" title="' +
          esc(r.ErrorMessage || '') + '">' + esc(r.ErrorMessage || '') + '</td></tr>';
      }).join('');
  }

  function load() { return PO.api('dashboard/dashboard_ajax.php').then(render); }

  function report(results) {
    results.forEach(function (r) {
      var c = r.counts;
      var detail = r.type === 'ROLLUP' ? c.Matched + ' sensor(s), ' + c.Inserted + ' new, ' + c.Duplicate + ' updated'
        : r.type === 'PURGE' ? c.Inserted + ' old rows purged'
        : 'fetched ' + c.Fetched + ', inserted <b>' + c.Inserted + '</b>, duplicate ' + c.Duplicate + ', unregistered ' + c.Unregistered + ', invalid ' + c.Invalid;
      PO.alert(r.status === 'SUCCESS' ? 'success' : r.status === 'SKIPPED' ? 'secondary' : 'danger',
        '<b>' + esc((r.type || 'SYNC') + ' ' + r.store + ' ' + r.date) + '</b>: ' + esc(r.status) + ' — ' + detail +
        (r.error ? '<br>' + esc(r.error) : ''), r.status !== 'SUCCESS');
    });
  }

  $('storesTable').addEventListener('click', function (ev) {
    var b = ev.target.closest('button.act');
    if (!b) return;
    var tr = b.closest('tr'), code = tr.dataset.code, action = b.dataset.a;
    var body = { action: action, storeCode: code };
    if (action === 'rollup') {
      var y = new Date(); y.setDate(y.getDate() - 1);
      var date = prompt('Build the daily summary for which date? (YYYY-MM-DD)', PO.ymd(y));
      if (!date) return;
      body.date = date;
    }
    PO.busy(true, (action === 'sync' ? 'Synchronising ' : 'Rolling up ') + code + '…');
    PO.api('api/sync_data.php', body).then(function (d) { report(d.results); return load(); })
      .catch(PO.fail(action)).finally(function () { PO.busy(false); });
  });

  $('storesTable').addEventListener('change', function (ev) {
    if (!ev.target.classList.contains('flag')) return;
    var tr = ev.target.closest('tr');
    var body = { action: 'store_flags', storeCodeId: tr.dataset.id };
    body[ev.target.dataset.f] = ev.target.checked;
    PO.api('api/sync_data.php', body).then(function () {
      PO.alert('info', 'Saved settings for store <b>' + esc(tr.dataset.code) + '</b>.');
    }).catch(function (e) { PO.fail('Save')(e); load(); });
  });

  load().catch(PO.fail('Could not load dashboard'));
  setInterval(function () { if (document.visibilityState === 'visible') load().catch(function () {}); }, 60000);
})();
