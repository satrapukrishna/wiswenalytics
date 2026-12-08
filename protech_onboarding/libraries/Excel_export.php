<?php
/**
 * Minimal streaming .xlsx writer (Office Open XML via ZipArchive, no library).
 *
 *   $x = new Excel_export();
 *   $x->sheet('Readings', ['Sensor', 'Reading', 'Timestamp'], ['string', 'number', 'datetime']);
 *   $x->row(['kWh', 12.5, '2026-12-08 10:00:00']);
 *   $x->download('Protech_report.xlsx');
 *
 * Rows are streamed to temp files, so memory stays flat for large exports.
 * A sheet that reaches Excel's row limit continues on "<name> 2", "<name> 3", ...
 * Column types: string | number | int | datetime (Y-m-d H:i:s) | date (Y-m-d).
 */
class Excel_export
{
    const MAX_ROWS = 1048576;

    private $sheets = [];
    private $current = null;
    private $tmpDir;

    public function __construct()
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('PHP zip extension (ZipArchive) is required for Excel export');
        }
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'po_xlsx_' . bin2hex(random_bytes(6));
        if (!@mkdir($this->tmpDir, 0700, true) && !is_dir($this->tmpDir)) {
            throw new RuntimeException('Cannot create temp folder for Excel export');
        }
    }

    public function __destruct()
    {
        $this->cleanup();
    }

    /**
     * Start a new sheet.
     * @param array $preamble optional rows written above the header (e.g. report info), as [label, value] pairs
     */
    public function sheet($name, array $headers, array $types = [], array $preamble = [])
    {
        $this->closeSheet();
        $base = $this->safeName($name);
        $n = 1;
        $final = $base;
        while (isset($this->sheets[$final])) {
            $final = substr($base, 0, 28) . ' ' . (++$n);
        }
        $file = $this->tmpDir . DIRECTORY_SEPARATOR . 'sheet' . (count($this->sheets) + 1) . '.xml';
        $fh = fopen($file, 'w');
        $this->current = [
            'name' => $final, 'base' => $base, 'file' => $file, 'fh' => $fh, 'headers' => $headers,
            'types' => $types, 'rows' => 0, 'headerRow' => 0, 'part' => 1, 'preamble' => $preamble,
            'widths' => array_map(function ($h) { return max(10, min(50, strlen((string) $h) + 2)); }, $headers),
        ];
        $this->sheets[$final] = &$this->current;
        foreach ($preamble as $p) {
            $this->writeRow(array_values($p), ['string', 'string'], 1);
        }
        if ($preamble) {
            $this->writeRow([], [], 0);
        }
        $this->writeRow($headers, array_fill(0, count($headers), 'string'), 1);
        $this->current['headerRow'] = $this->current['rows'];
        return $this;
    }

    public function row(array $values)
    {
        if ($this->current === null) {
            throw new LogicException('Call sheet() before row()');
        }
        if ($this->current['rows'] >= self::MAX_ROWS) {
            $c = $this->current;
            $this->sheet($c['base'] . ' ' . ($c['part'] + 1), $c['headers'], $c['types']);
            $this->current['part'] = $c['part'] + 1;
        }
        $this->writeRow(array_values($values), $this->current['types'], 0);
        return $this;
    }

    /** Send the workbook to the browser and finish the request. */
    public function download($filename)
    {
        $path = $this->build();
        $filename = preg_replace('/[^A-Za-z0-9_.\-]+/', '_', $filename);
        while (ob_get_level()) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: no-store');
        readfile($path);
        $this->cleanup();
        exit;
    }

    /** Build the .xlsx and return its temp path (used by download() and tests). */
    public function build()
    {
        $this->closeSheet();
        if (!$this->sheets) {
            $this->sheet('Sheet1', ['No data']);
            $this->closeSheet();
        }
        $zipPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'book.xlsx';
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create xlsx file');
        }
        $names = array_keys($this->sheets);
        $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        $wbSheets = '';
        $wbRels = '';
        foreach ($names as $i => $name) {
            $n = $i + 1;
            $ct .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $wbSheets .= '<sheet name="' . $this->x($name) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            $wbRels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
            $zip->addFile($this->finalizeSheet($this->sheets[$name], $n), 'xl/worksheets/sheet' . $n . '.xml');
        }
        $ct .= '</Types>';
        $zip->addFromString('[Content_Types].xml', $ct);
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $wbSheets . '</sheets></workbook>');
        $styleRel = count($names) + 1;
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $wbRels
            . '<Relationship Id="rId' . $styleRel . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/styles.xml', $this->styles());
        $zip->close();
        return $zipPath;
    }

    // ------------------------------------------------------------- internals

    /** Style ids: 0 normal, 1 bold, 2 datetime, 3 number, 4 date, 5 integer */
    private function styles()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="3"><numFmt numFmtId="164" formatCode="yyyy-mm-dd hh:mm:ss"/><numFmt numFmtId="165" formatCode="0.####"/><numFmt numFmtId="166" formatCode="yyyy-mm-dd"/></numFmts>'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFE9ECEF"/><bgColor indexed="64"/></patternFill></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="6">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="166" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="1" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '</cellXfs></styleSheet>';
    }

    private function writeRow(array $values, array $types, $forceStyle)
    {
        $c = &$this->current;
        $c['rows']++;
        $r = $c['rows'];
        $xml = '<row r="' . $r . '">';
        foreach ($values as $i => $v) {
            if ($v === null || $v === '') {
                continue;
            }
            $ref = $this->col($i) . $r;
            $type = $forceStyle ? 'string' : (isset($types[$i]) ? $types[$i] : 'string');
            $len = strlen((string) $v);
            if (isset($c['widths'][$i]) && $len + 2 > $c['widths'][$i]) {
                $c['widths'][$i] = min(60, $len + 2);
            }
            if (($type === 'number' || $type === 'int') && is_numeric($v)) {
                $xml .= '<c r="' . $ref . '" s="' . ($type === 'int' ? 5 : 3) . '"><v>' . (0 + $v) . '</v></c>';
            } elseif (($type === 'datetime' || $type === 'date') && ($serial = $this->serial($v)) !== null) {
                $xml .= '<c r="' . $ref . '" s="' . ($type === 'date' ? 4 : 2) . '"><v>' . $serial . '</v></c>';
            } else {
                $xml .= '<c r="' . $ref . '" t="inlineStr"' . ($forceStyle ? ' s="1"' : '') . '><is><t xml:space="preserve">' . $this->x($v) . '</t></is></c>';
            }
        }
        fwrite($c['fh'], $xml . '</row>');
    }

    private function closeSheet()
    {
        if ($this->current !== null && is_resource($this->current['fh'])) {
            fclose($this->current['fh']);
        }
        unset($this->current);
        $this->current = null;
    }

    private function finalizeSheet(array $s, $n)
    {
        $out = $this->tmpDir . DIRECTORY_SEPARATOR . 'final' . $n . '.xml';
        $fh = fopen($out, 'w');
        $cols = '';
        $w = $s['widths'];
        if ($s['preamble']) {
            $w[0] = max(isset($w[0]) ? $w[0] : 10, 22);
            $w[1] = max(isset($w[1]) ? $w[1] : 10, 40);
        }
        foreach ($w as $i => $width) {
            $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $width . '" customWidth="1"/>';
        }
        $hr = $s['headerRow'];
        $lastCol = $this->col(max(0, count($s['headers']) - 1));
        fwrite($fh, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="' . $hr . '" topLeftCell="A' . ($hr + 1) . '" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . ($cols ? '<cols>' . $cols . '</cols>' : '') . '<sheetData>');
        $in = fopen($s['file'], 'r');
        stream_copy_to_stream($in, $fh);
        fclose($in);
        fwrite($fh, '</sheetData><autoFilter ref="A' . $hr . ':' . $lastCol . max($hr, $s['rows']) . '"/></worksheet>');
        fclose($fh);
        return $out;
    }

    private function serial($v)
    {
        $ts = strtotime((string) $v . ' UTC');
        if ($ts === false) {
            return null;
        }
        return round($ts / 86400 + 25569, 8);
    }

    private function col($i)
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26) . $s;
        }
        return $s;
    }

    private function safeName($name)
    {
        $name = preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', (string) $name);
        return substr(trim($name) ?: 'Sheet', 0, 31);
    }

    private function x($v)
    {
        $v = preg_replace('/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', (string) $v);
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function cleanup()
    {
        $this->closeSheet();
        if ($this->tmpDir && is_dir($this->tmpDir)) {
            foreach (glob($this->tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->tmpDir);
        }
        $this->tmpDir = null;
    }
}
