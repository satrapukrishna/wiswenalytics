<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Minimal .xlsx writer on ZipArchive (no PhpSpreadsheet in this project).
 *
 * Column types: 's' text, 'n' number, 'f2' number with 2 decimals,
 * 'dt' datetime ('Y-m-d H:i:s'), 'd' date ('Y-m-d').
 *
 * Small sheets: add_sheet(). Large sheets: open_sheet() / add_row() / close_sheet();
 * rows are streamed to disk and a sheet past Excel's row limit continues in
 * "<name> 2", "<name> 3", ...
 */
class Xlsx_writer {

	public $max_rows = 1048575; // data rows per sheet (Excel limit minus header)

	private $sheets = array();   // finished sheet parts
	private $open = array();     // handle => streaming sheet state
	private $strings = array();  // shared strings: text => index
	private $tmp_files = array();
	private $seq = 0;

	// style ids in styles.xml cellXfs
	private $style = array('h' => 1, 'dt' => 2, 'd' => 3, 'f2' => 4, 's' => 0, 'n' => 0);

	public function add_sheet($name, $headers, $rows, $types, $widths = array(), $order = 0){
		$h = $this->open_sheet($name, $headers, $types, $widths, $order);
		foreach ($rows as $row) {
			$this->add_row($h, $row);
		}
		$this->close_sheet($h);
	}

	public function open_sheet($name, $headers, $types, $widths = array(), $order = 0){
		$h = ++$this->seq;
		$this->open[$h] = array(
			'name' => $name, 'headers' => $headers, 'types' => $types, 'widths' => $widths,
			'order' => $order, 'parts' => array(), 'fh' => null, 'rows' => 0,
		);
		$this->start_part($h);
		return $h;
	}

	public function add_row($h, $row){
		$s = &$this->open[$h];
		if ($s['rows'] >= $this->max_rows) {
			$this->end_part($h);
			$this->start_part($h);
		}
		$s['rows']++;
		fwrite($s['fh'], $this->row_xml($s['rows'] + 1, array_values($row), $s['types']));
	}

	public function close_sheet($h){
		$this->end_part($h);
		$s = $this->open[$h];
		$n = count($s['parts']);
		foreach ($s['parts'] as $i => $file) {
			$this->sheets[] = array(
				'name'  => $this->sheet_name($n > 1 ? $s['name'].' '.($i + 1) : $s['name']),
				'file'  => $file,
				'order' => $s['order'],
				'seq'   => $h * 10000 + $i,
			);
		}
		unset($this->open[$h]);
	}

	public function save($path){
		foreach (array_keys($this->open) as $h) $this->close_sheet($h);
		usort($this->sheets, function($a, $b){
			return $a['order'] === $b['order'] ? $a['seq'] <=> $b['seq'] : $a['order'] <=> $b['order'];
		});

		$zip = new ZipArchive();
		if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== TRUE) {
			throw new RuntimeException('Cannot create '.$path);
		}
		$ct = ''; $wb = ''; $rels = '';
		foreach ($this->sheets as $i => $s) {
			$n = $i + 1;
			$zip->addFile($s['file'], "xl/worksheets/sheet$n.xml");
			$ct   .= '<Override PartName="/xl/worksheets/sheet'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
			$wb   .= '<sheet name="'.$this->esc($s['name']).'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
			$rels .= '<Relationship Id="rId'.$n.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$n.'.xml"/>';
		}
		$sid = count($this->sheets) + 1;

		$sst = tempnam(sys_get_temp_dir(), 'xlsx');
		$this->tmp_files[] = $sst;
		$fh = fopen($sst, 'w');
		fwrite($fh, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			.'<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" uniqueCount="'.count($this->strings).'">');
		foreach ($this->strings as $text => $i) {
			fwrite($fh, '<si><t xml:space="preserve">'.$this->esc($text).'</t></si>');
		}
		fwrite($fh, '</sst>');
		fclose($fh);
		$zip->addFile($sst, 'xl/sharedStrings.xml');

		$zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
			.'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
			.'<Default Extension="xml" ContentType="application/xml"/>'
			.'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
			.'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
			.'<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
			.$ct.'</Types>');
		$zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
			.'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
			.'</Relationships>');
		$zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			.'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
			.'<sheets>'.$wb.'</sheets></workbook>');
		$zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$rels
			.'<Relationship Id="rId'.$sid.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
			.'<Relationship Id="rId'.($sid + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>'
			.'</Relationships>');
		$zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			.'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
			.'<numFmts count="2"><numFmt numFmtId="164" formatCode="yyyy-mm-dd hh:mm:ss"/><numFmt numFmtId="165" formatCode="yyyy-mm-dd"/></numFmts>'
			.'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>'
			.'<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
			.'<fill><patternFill patternType="solid"><fgColor rgb="FF3C8DBC"/><bgColor indexed="64"/></patternFill></fill></fills>'
			.'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
			.'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
			.'<cellXfs count="5">'
			.'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
			.'<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
			.'<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
			.'<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
			.'<xf numFmtId="2" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
			.'</cellXfs></styleSheet>');
		$zip->close();
		foreach ($this->tmp_files as $f) @unlink($f);
		$this->tmp_files = array();
		$this->sheets = array();
		$this->strings = array();
	}

	private function start_part($h){
		$s = &$this->open[$h];
		$file = tempnam(sys_get_temp_dir(), 'xlsx');
		$this->tmp_files[] = $file;
		$s['fh'] = fopen($file, 'w');
		$s['parts'][] = $file;
		$s['rows'] = 0;
		$xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
			.'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
			.'<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
			.'<cols>';
		foreach ($s['headers'] as $i => $hd) {
			$w = isset($s['widths'][$i]) ? $s['widths'][$i] : max(10, min(40, strlen($hd) + 4));
			$xml .= '<col min="'.($i + 1).'" max="'.($i + 1).'" width="'.$w.'" customWidth="1"/>';
		}
		fwrite($s['fh'], $xml.'</cols><sheetData>');
		fwrite($s['fh'], $this->row_xml(1, $s['headers'], array_fill(0, count($s['headers']), 'h')));
	}

	private function end_part($h){
		$s = &$this->open[$h];
		if (!$s['fh']) return;
		$last = $this->col(count($s['headers']) - 1).($s['rows'] + 1);
		fwrite($s['fh'], '</sheetData><autoFilter ref="A1:'.$last.'"/></worksheet>');
		fclose($s['fh']);
		$s['fh'] = null;
	}

	// Cells carry no r= reference; empty values are written as <c/> to keep positions.
	private function row_xml($r, $values, $types){
		$xml = '<row r="'.$r.'">';
		foreach ($values as $i => $v) {
			$t = isset($types[$i]) ? $types[$i] : 's';
			if ($v === null || $v === '') {
				$xml .= '<c/>';
				continue;
			}
			if ($t === 'dt' || $t === 'd') {
				$serial = $this->serial($v);
				if ($serial !== null) {
					$xml .= '<c s="'.$this->style[$t].'"><v>'.$serial.'</v></c>';
					continue;
				}
				$t = 's';
			}
			if (($t === 'n' || $t === 'f2') && is_numeric($v)) {
				$xml .= '<c s="'.$this->style[$t].'"><v>'.$v.'</v></c>';
			} else {
				$v = (string) $v;
				if (!isset($this->strings[$v])) $this->strings[$v] = count($this->strings);
				$xml .= '<c t="s"'.($t === 'h' ? ' s="1"' : '').'><v>'.$this->strings[$v].'</v></c>';
			}
		}
		return $xml.'</row>';
	}

	// Excel serial date from a wall-clock 'Y-m-d[ H:i:s]' string (timezone-free).
	private function serial($v){
		$t = strtotime($v.' UTC');
		return $t === false ? null : round($t / 86400 + 25569, 8);
	}

	private function sheet_name($name){
		return substr(preg_replace('/[\\\\\/\?\*\[\]:]/', '', $name), 0, 31);
	}

	private function col($i){
		$s = '';
		for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
			$s = chr(65 + ($i - 1) % 26).$s;
		}
		return $s;
	}

	private function esc($v){
		$v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $v);
		return htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
	}
}
