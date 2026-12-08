<html>
<head>
    <?php $this->load->view('common/css3') ?>
<style>
.dlr-table { width:100%; border-collapse:collapse; font-size:13px; margin-bottom:20px; }
.dlr-table th { background:#3c8dbc; color:#fff; padding:6px; text-align:left; position:sticky; top:0; }
.dlr-table td { border-bottom:1px solid #ddd; padding:5px 6px; }
.dlr-wrap { max-height:520px; overflow:auto; margin-bottom:20px; }
.dlr-kpi { display:inline-block; background:#fff; border:1px solid #ddd; padding:10px 16px; margin:0 10px 10px 0; }
.dlr-kpi b { display:block; font-size:20px; }
.dlr-warn { background:#fcf8e3; border:1px solid #faebcc; color:#8a6d3b; padding:10px; margin-bottom:15px; }
.dlr-ok { background:#dff0d8; border:1px solid #d6e9c6; color:#3c763d; padding:10px; margin-bottom:15px; }
.dlr-err { background:#f2dede; border:1px solid #ebccd1; color:#a94442; padding:10px; margin-bottom:15px; }
.loss-high { color:#a94442; font-weight:bold; }
</style>
</head>
<body>
	<div class="loader" id="loader" style="display:none"></div>
    <div id="MnCtnr" class="DshMnCtnr">
		<?php $this->load->view('common/left_menu3') ?>
		<?php $this->load->view('common/header2') ?>
        <div id="DshbrdRgtCtnr" class="DshBrdCtnr">
			<div class="DshBrdSctn">
				<div class="DshBrdSctnDtls">
					<form name="reports" id="myForm" action="<?php echo site_url('Admin/Home/mumbai_data_loss_report') ?>" method="post" onSubmit="return formValidation();">
						<div class=SrchFullBx>
							<h2 class="report-text">Data Loss Report</h2>
							<span id="error"></span>
							<div class="search_box">
								<div class="form-control1">
									<?php echo form_dropdown('utility', $utilities, $utility, 'class="form-control" id="utility"'); ?>
								</div>
								<div class="form-control1">
									<input class="form-control" type="date" value="<?php echo html_escape($fromdate) ?>" name="fromdate" id="fromdate">
								</div>
								<div class="form-control1">
									<input class="form-control" type="date" value="<?php echo html_escape($todate) ?>" name="todate" id="todate">
								</div>
							</div>
							<div class="SrchBtnHldr">
								<button type="submit" id="filter" class="btn filter-success">Generate</button>
								<a href="<?php echo site_url('Admin/Home/mumbai_data_loss_report') ?>" class="btn btn-info reset">Reset</a>
								<input type="button" class="btn btn-info" onclick="exportXlsx()" value="ExportToExcel" />
							</div>
						</div>
					</form>
				</div>

				<div class="DshBrdSctnDtls" id="content">
				<?php if ($error) { ?>
					<div class="dlr-err"><?php echo html_escape($error) ?></div>
				<?php } ?>
				<?php if (!empty($report)) { $r = $report; ?>
					<p>Period <b><?php echo $r['from'] ?></b> to <b><?php echo $r['to'] ?></b> (IST) &middot; generated <?php echo $r['generated'] ?></p>

					<?php if ($r['uncovered']) { ?>
						<div class="dlr-warn"><b><?php echo count($r['uncovered']) ?> day(s) have no data in any source table:</b>
							<?php echo implode(', ', $r['uncovered']) ?></div>
					<?php } else { ?>
						<div class="dlr-ok">Every day of the period has data in at least one source table.</div>
					<?php } ?>

					<?php
					$tot_exp = 0; $tot_miss = 0;
					foreach ($r['summary'] as $s) { $tot_exp += $s['expected']; $tot_miss += $s['missing']; }
					?>
					<div class="dlr-kpi">Sensors<b><?php echo count($r['summary']) ?></b></div>
					<div class="dlr-kpi">Overall loss<b><?php echo $tot_exp ? round($tot_miss * 100 / $tot_exp, 2) : 0 ?>%</b></div>
					<div class="dlr-kpi">Missing readings<b><?php echo number_format($tot_miss) ?></b></div>
					<div class="dlr-kpi">Gaps<b><?php echo number_format(count($r['gaps'])) ?></b></div>
					<div class="dlr-kpi">Unique readings<b><?php echo number_format($r['unique_rows']) ?></b></div>
					<div class="dlr-kpi">Duplicates removed<b><?php echo number_format($r['duplicates']) ?></b></div>

					<h3>Source table coverage</h3>
					<table class="dlr-table">
						<tr><th>Source</th><th>Table</th><th>Table range</th><th>Rows in period</th><th>Days in period</th><th>First / last in period</th></tr>
						<?php foreach ($r['coverage'] as $c) { ?>
						<tr>
							<td><?php echo html_escape($c['label']) ?></td>
							<td><?php echo html_escape($c['table']) ?></td>
							<td><?php echo $c['exists'] ? ($c['table_from'] ?: '-').' to '.($c['table_to'] ?: '-') : '<span class="loss-high">Table not found</span>' ?></td>
							<td><?php echo number_format($c['rows']) ?></td>
							<td><?php echo $c['days'] ?></td>
							<td><?php echo ($c['period_from'] ?: '-').' / '.($c['period_to'] ?: '-') ?></td>
						</tr>
						<?php } ?>
					</table>

					<h3>Sensor summary</h3>
					<div class="dlr-wrap">
					<table class="dlr-table">
						<tr><th>Utility</th><th>Location</th><th>Group</th><th>Serial</th><th>Line</th><th>Interval (min)</th>
							<th>Expected</th><th>Received</th><th>Missing</th><th>Loss %</th><th>Gaps</th><th>Longest gap (min)</th><th>Downtime (hrs)</th>
							<th>Avg / Max interval (min)</th><th>Early</th><th>Delayed</th><th>Gap intervals</th><th>Avg device vs actual (min)</th><th>Last reading</th></tr>
						<?php foreach ($r['summary'] as $s) { ?>
						<tr>
							<td><?php echo html_escape($s['utility']) ?></td>
							<td><?php echo html_escape($s['location']) ?></td>
							<td><?php echo html_escape($s['group']) ?></td>
							<td><?php echo html_escape($s['serial']) ?></td>
							<td><?php echo html_escape($s['line']) ?></td>
							<td><?php echo $s['step'].($s['assumed'] ? ' (assumed)' : '') ?></td>
							<td><?php echo $s['expected'] ?></td>
							<td><?php echo $s['received'] ?></td>
							<td><?php echo $s['missing'] ?></td>
							<td class="<?php echo $s['loss_pct'] >= 10 ? 'loss-high' : '' ?>"><?php echo $s['loss_pct'] ?></td>
							<td><?php echo $s['gap_count'] ?></td>
							<td><?php echo $s['longest'] ?></td>
							<td><?php echo $s['downtime'] ?></td>
							<td><?php echo $s['avg_interval'] !== '' ? $s['avg_interval'].' / '.$s['max_interval'] : '-' ?></td>
							<td><?php echo $s['early'] ?></td>
							<td><?php echo $s['delayed'] ?></td>
							<td><?php echo $s['gap_intervals'] ?></td>
							<td><?php echo $s['avg_device_diff'] !== '' ? $s['avg_device_diff'] : '-' ?></td>
							<td><?php echo $s['last'] ?: '-' ?></td>
						</tr>
						<?php } ?>
					</table>
					</div>
					<p>Every reading interval (actual vs expected difference, device-reported interval, source table),
						gap details, daily loss and daily coverage per source table are in the Excel export.
						<?php if (!empty($r['intervals'])) echo '('.number_format(array_sum($r['intervals'])).' intervals)'; ?></p>
				<?php } ?>
				</div>
			</div>
			<?php $this->load->view('common/footer3') ?>
		</div>
    </div>
</body>
<script>
function formValidation() {
	var f = document.getElementById('fromdate').value, t = document.getElementById('todate').value;
	if (f === '' || t === '') { document.getElementById('error').innerHTML = '<span style="color:red">Select From and To dates</span>'; return false; }
	if (f > t) { document.getElementById('error').innerHTML = '<span style="color:red">From date must be before To date</span>'; return false; }
	document.getElementById('loader').style.display = 'block';
	return true;
}
function exportXlsx() {
	if (!formValidation()) return;
	document.getElementById('loader').style.display = 'none';
	var q = 'fromdate=' + encodeURIComponent(document.getElementById('fromdate').value)
		+ '&todate=' + encodeURIComponent(document.getElementById('todate').value)
		+ '&utility=' + encodeURIComponent(document.getElementById('utility').value);
	window.location = '<?php echo site_url('Admin/Home/mumbai_data_loss_export') ?>?' + q;
}
</script>
</html>
