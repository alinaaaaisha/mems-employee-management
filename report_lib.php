<?php
/**
 * report_lib.php - Excel (.xlsx) and PDF report writers for MEMS.
 *
 * NO LIBRARIES. Both formats are produced with plain PHP:
 *
 *   - XLSX is a zip of XML files. The zip is written by MemsZip below
 *     rather than ZipArchive, because the zip extension is switched off
 *     in a default XAMPP php.ini and cannot be relied on for shared
 *     hosting either.
 *   - PDF uses the built-in Helvetica font every PDF reader already has,
 *     so nothing is embedded and the file stays small. Column wrapping
 *     uses Helvetica's published character widths (the table at the
 *     bottom), so text never runs over a cell edge.
 *
 * Only gzdeflate()/gzcompress() are used when present, to shrink the
 * output. Without zlib both writers fall back to uncompressed output,
 * which is still valid, just larger.
 *
 * COLUMN SPEC used by both writers:
 *   ['key' => 'emp_name', 'label' => 'Employee', 'type' => 'text',
 *    'pdf' => 12, 'xlsx' => 24]
 *   type: text | date | datetime | number | money | int
 *   pdf : relative width weight in the PDF table
 *   xlsx: column width in Excel character units
 */

// =====================================================================
// Shared helpers
// =====================================================================

/** Strip characters that are illegal in XML 1.0 (they corrupt the xlsx). */
function memsXmlSafe($s)
{
    $s = (string) $s;
    $s = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $s) ?? '';
    return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/** 'YYYY-MM-DD[ HH:MM:SS]' -> unix timestamp in UTC terms, or null. */
function memsDateToTs($value)
{
    if ($value === null || $value === '' || strpos((string) $value, '0000-00-00') === 0) {
        return null;
    }
    $dt = DateTime::createFromFormat('Y-m-d H:i:s', substr($value . ' 00:00:00', 0, 19), new DateTimeZone('UTC'));
    return $dt ? $dt->getTimestamp() : null;
}

/** Stream a finished file to the browser as a download and stop. */
function memsSendDownload($bytes, $filename, $mime)
{
    // Anything already buffered (a stray space after a closing PHP tag in an
    // included file, a PHP notice) would be glued to the front of the
    // file and corrupt it. Throw it away first.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: ' . $mime);
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($bytes));
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    echo $bytes;
    exit;
}

// =====================================================================
// Zip writer (for .xlsx)
// =====================================================================

final class MemsZip
{
    private $entries = [];

    public function add($name, $data)
    {
        $this->entries[] = [$name, (string) $data];
    }

    public function build()
    {
        $out     = '';
        $central = '';
        $count   = 0;

        // DOS date/time for "now"
        $t    = getdate();
        $time = ($t['hours'] << 11) | ($t['minutes'] << 5) | intdiv($t['seconds'], 2);
        $date = (($t['year'] - 1980) << 9) | ($t['mon'] << 5) | $t['mday'];

        foreach ($this->entries as [$name, $data]) {
            $crc  = crc32($data);
            $size = strlen($data);

            $method = 0;
            $body   = $data;
            if (function_exists('gzdeflate')) {
                $z = gzdeflate($data, 6);
                if ($z !== false && strlen($z) < $size) {
                    $method = 8;
                    $body   = $z;
                }
            }
            $csize  = strlen($body);
            $offset = strlen($out);

            $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, $method, $time, $date,
                         $crc, $csize, $size, strlen($name), 0)
                  . $name . $body;

            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, $method, $time, $date,
                             $crc, $csize, $size, strlen($name), 0, 0, 0, 0, 0, $offset)
                      . $name;
            $count++;
        }

        return $out . $central
             . pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count,
                    strlen($central), strlen($out), 0);
    }
}

// =====================================================================
// XLSX
// =====================================================================

/**
 * Sum a column, leaving out rows whose skip_col value starts with one of
 * the skip words. Shared by the XLSX cached value and the PDF totals row,
 * so both formats always print the same figure.
 */
function memsReportTotal(array $rows, $key, $rule = [])
{
    $sum = 0.0;
    foreach ($rows as $row) {
        if (!empty($rule['skip_col'])) {
            $v = (string) ($row[$rule['skip_col']] ?? '');
            foreach ($rule['skip'] as $word) {
                if (stripos($v, $word) === 0) { continue 2; }
            }
        }
        $sum += (float) ($row[$key] ?? 0);
    }
    return round($sum, 2);
}

/** 0 -> A, 25 -> Z, 26 -> AA */
function memsColLetter($i)
{
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
        $s = chr(65 + ($i - 1) % 26) . $s;
    }
    return $s;
}

/**
 * Build an .xlsx workbook.
 *
 * @param array $meta    title, subtitle, generated_line
 * @param array $columns column specs (see top of file)
 * @param array $rows    assoc arrays keyed by column key
 * @param array $totals  key => true to SUM that column in a totals row, or
 *                       key => ['skip_col' => 'status', 'skip' => ['Cancelled', 'Rejected']]
 *                       to leave out rows whose status STARTS WITH one of those
 * @return string binary xlsx
 */
function memsBuildXlsx(array $meta, array $columns, array $rows, array $totals = [])
{
    // Style indexes into cellXfs below
    $S = [
        'title' => 1, 'meta' => 2, 'head' => 3,
        'text' => 4, 'date' => 5, 'money' => 6, 'number' => 7, 'int' => 8, 'datetime' => 12,
        'tot_label' => 9, 'tot_money' => 10, 'tot_number' => 11, 'tot_blank' => 13,
    ];

    $nCols    = count($columns);
    $lastCol  = memsColLetter($nCols - 1);
    $headRow  = 5;
    $firstRow = $headRow + 1;
    $lastRow  = $headRow + count($rows);

    $xmlRows = [];

    // Title block
    $xmlRows[] = '<row r="1" ht="22" customHeight="1"><c r="A1" t="inlineStr" s="' . $S['title'] . '"><is><t>'
               . memsXmlSafe($meta['title'] ?? 'Report') . '</t></is></c></row>';
    $xmlRows[] = '<row r="2"><c r="A2" t="inlineStr" s="' . $S['meta'] . '"><is><t>'
               . memsXmlSafe($meta['subtitle'] ?? '') . '</t></is></c></row>';
    $xmlRows[] = '<row r="3"><c r="A3" t="inlineStr" s="' . $S['meta'] . '"><is><t>'
               . memsXmlSafe($meta['generated_line'] ?? '') . '</t></is></c></row>';

    // Header
    $cells = '';
    foreach ($columns as $i => $col) {
        $hs = in_array($col['type'] ?? 'text', ['money', 'number'], true) ? 14 : $S['head'];
        $cells .= '<c r="' . memsColLetter($i) . $headRow . '" t="inlineStr" s="' . $hs . '"><is><t>'
                . memsXmlSafe($col['label']) . '</t></is></c>';
    }
    $xmlRows[] = '<row r="' . $headRow . '" ht="20" customHeight="1">' . $cells . '</row>';

    // Data
    $r = $firstRow;
    foreach ($rows as $row) {
        $cells = '';
        foreach ($columns as $i => $col) {
            $ref  = memsColLetter($i) . $r;
            $v    = $row[$col['key']] ?? null;
            $type = $col['type'] ?? 'text';

            if (in_array($type, ['date', 'datetime'], true)) {
                $ts = memsDateToTs($v);
                if ($ts === null) {
                    $cells .= '<c r="' . $ref . '" s="' . $S['text'] . '"/>';
                } else {
                    // Excel serial date: days since 1899-12-30
                    $serial = $ts / 86400 + 25569;
                    if ($type === 'date') { $serial = floor($serial); }
                    $cells .= '<c r="' . $ref . '" s="' . $S[$type] . '"><v>' . round($serial, 6) . '</v></c>';
                }
            } elseif (in_array($type, ['money', 'number', 'int'], true)) {
                if ($v === null || $v === '') {
                    $cells .= '<c r="' . $ref . '" s="' . $S[$type] . '"/>';
                } else {
                    $cells .= '<c r="' . $ref . '" s="' . $S[$type] . '"><v>' . (0 + $v) . '</v></c>';
                }
            } else {
                $cells .= '<c r="' . $ref . '" t="inlineStr" s="' . $S['text'] . '"><is><t xml:space="preserve">'
                        . memsXmlSafe($v) . '</t></is></c>';
            }
        }
        $xmlRows[] = '<row r="' . $r . '">' . $cells . '</row>';
        $r++;
    }

    // Totals - real SUM formulas, so they stay right if HR edits a cell
    if ($totals && $rows) {
        $cells = '';
        foreach ($columns as $i => $col) {
            $L   = memsColLetter($i);
            $ref = $L . $r;
            // The label goes in the SECOND column: the first is usually a
            // narrow "No." column, where "Total" would be cut off.
            if ($i === min(1, $nCols - 1)) {
                $cells .= '<c r="' . $ref . '" t="inlineStr" s="' . $S['tot_label'] . '"><is><t>'
                        . memsXmlSafe($meta['total_label'] ?? 'Total') . '</t></is></c>';
            } elseif (!empty($totals[$col['key']])) {
                $st    = ($col['type'] ?? '') === 'money' ? $S['tot_money'] : $S['tot_number'];
                $rule  = is_array($totals[$col['key']]) ? $totals[$col['key']] : [];
                $range = $L . $firstRow . ':' . $L . $lastRow;
                $f     = 'SUM(' . $range . ')';

                // Excluded statuses come off with SUMIF on the status column,
                // so the total stays right if HR edits a status in Excel.
                $skipIdx = null;
                foreach ($columns as $j => $cc) {
                    if (($cc['key'] ?? '') === ($rule['skip_col'] ?? null)) { $skipIdx = $j; }
                }
                if ($skipIdx !== null) {
                    $sr = memsColLetter($skipIdx) . $firstRow . ':' . memsColLetter($skipIdx) . $lastRow;
                    foreach ($rule['skip'] as $word) {
                        $f .= '-SUMIF(' . $sr . ',"' . str_replace('"', '', $word) . '*",' . $range . ')';
                    }
                }
                $sum = memsReportTotal($rows, $col['key'], $rule);
                $cells .= '<c r="' . $ref . '" s="' . $st . '"><f>' . memsXmlSafe($f) . '</f><v>' . $sum . '</v></c>';
            } else {
                $cells .= '<c r="' . $ref . '" s="' . $S['tot_blank'] . '"/>';
            }
        }
        $xmlRows[] = '<row r="' . $r . '">' . $cells . '</row>';
    }

    $colsXml = '';
    foreach ($columns as $i => $col) {
        $n = $i + 1;
        $colsXml .= '<col min="' . $n . '" max="' . $n . '" width="' . ($col['xlsx'] ?? 14) . '" customWidth="1"/>';
    }

    $autoFilter = $rows ? '<autoFilter ref="A' . $headRow . ':' . $lastCol . $lastRow . '"/>' : '';

    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheetViews><sheetView workbookViewId="0" showGridLines="0">'
        . '<pane ySplit="' . $headRow . '" topLeftCell="A' . $firstRow . '" activePane="bottomLeft" state="frozen"/>'
        . '</sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="15"/>'
        . '<cols>' . $colsXml . '</cols>'
        . '<sheetData>' . implode('', $xmlRows) . '</sheetData>'
        . $autoFilter
        . '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/>'
        . '<pageSetup paperSize="9" orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
        . '</worksheet>';

    $border = '<border><left style="thin"><color rgb="FFDCE3EE"/></left><right style="thin"><color rgb="FFDCE3EE"/></right>'
            . '<top style="thin"><color rgb="FFDCE3EE"/></top><bottom style="thin"><color rgb="FFDCE3EE"/></bottom><diagonal/></border>';

    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="3">'
        .   '<numFmt numFmtId="164" formatCode="dd mmm yyyy"/>'
        .   '<numFmt numFmtId="165" formatCode="0.0"/>'
        .   '<numFmt numFmtId="166" formatCode="dd mmm yyyy h:mm AM/PM"/>'
        . '</numFmts>'
        . '<fonts count="5">'
        .   '<font><sz val="10"/><name val="Calibri"/></font>'
        .   '<font><b/><sz val="14"/><color rgb="FF17376F"/><name val="Calibri"/></font>'
        .   '<font><i/><sz val="9"/><color rgb="FF6B7A90"/><name val="Calibri"/></font>'
        .   '<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
        .   '<font><b/><sz val="10"/><name val="Calibri"/></font>'
        . '</fonts>'
        . '<fills count="4">'
        .   '<fill><patternFill patternType="none"/></fill>'
        .   '<fill><patternFill patternType="gray125"/></fill>'
        .   '<fill><patternFill patternType="solid"><fgColor rgb="FF2468E8"/><bgColor indexed="64"/></patternFill></fill>'
        .   '<fill><patternFill patternType="solid"><fgColor rgb="FFEAF2FF"/><bgColor indexed="64"/></patternFill></fill>'
        . '</fills>'
        . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border>' . $border . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="15">'
        /* 0 default  */ . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        /* 1 title    */ . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        /* 2 meta     */ . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        /* 3 head     */ . '<xf numFmtId="0" fontId="3" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
        /* 4 text     */ . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
        /* 5 date     */ . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="top"/></xf>'
        /* 6 money    */ . '<xf numFmtId="4" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment vertical="top"/></xf>'
        /* 7 number   */ . '<xf numFmtId="165" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment vertical="top"/></xf>'
        /* 8 int      */ . '<xf numFmtId="1" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="top"/></xf>'
        /* 9 tot lbl  */ . '<xf numFmtId="0" fontId="4" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
        /* 10 tot RM  */ . '<xf numFmtId="4" fontId="4" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"/>'
        /* 11 tot num */ . '<xf numFmtId="165" fontId="4" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"/>'
        /* 12 dt      */ . '<xf numFmtId="166" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="top"/></xf>'
        /* 13 tot --  */ . '<xf numFmtId="0" fontId="4" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'
        /* 14 head R  */ . '<xf numFmtId="0" fontId="3" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="center" wrapText="1"/></xf>'
        . '</cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>';

    $sheetName = memsXmlSafe(mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', '', $meta['sheet'] ?? 'Report'), 0, 31));

    $zip = new MemsZip();
    $zip->add('[Content_Types].xml',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
        . '</Types>');
    $zip->add('_rels/.rels',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
        . '</Relationships>');
    $zip->add('docProps/core.xml',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" '
        . 'xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" '
        . 'xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
        . '<dc:title>' . memsXmlSafe($meta['title'] ?? 'Report') . '</dc:title>'
        . '<dc:creator>MEMS</dc:creator>'
        . '<dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created>'
        . '</cp:coreProperties>');
    $zip->add('xl/workbook.xml',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="' . $sheetName . '" sheetId="1" r:id="rId1"/></sheets>'
        . ($rows ? '<definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">\''
                   . $sheetName . '\'!$A$' . $headRow . ':$' . $lastCol . '$' . $lastRow . '</definedName></definedNames>' : '')
        . '</workbook>');
    $zip->add('xl/_rels/workbook.xml.rels',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>');
    $zip->add('xl/styles.xml', $styles);
    $zip->add('xl/worksheets/sheet1.xml', $sheet);

    return $zip->build();
}

// =====================================================================
// PDF
// =====================================================================

final class MemsPdfTable
{
    // A4 landscape, points
    const W = 841.89;
    const H = 595.28;
    const M = 28;                   // page margin

    private $pages = [];            // each page: array of content-stream ops
    private $ops;                   // ops of the page being filled
    private $y;                     // current baseline cursor (from top)

    private $meta;
    private $columns;
    private $colW = [];

    private $fsBody = 7.2;
    private $fsHead = 7.4;
    private $lead   = 9.0;           // line height
    private $pad    = 3.5;
    private $maxLines = 7;           // tallest a single cell may grow

    public function __construct(array $meta, array $columns)
    {
        $this->meta    = $meta;
        $this->columns = $columns;

        $usable = self::W - 2 * self::M;
        $sum    = array_sum(array_map(fn($c) => $c['pdf'] ?? 8, $columns));
        foreach ($columns as $c) {
            $this->colW[] = $usable * ($c['pdf'] ?? 8) / $sum;
        }
    }

    // ---------- text utilities ----------

    /** UTF-8 -> Windows-1252, which is what WinAnsiEncoding means. */
    private static function enc($s)
    {
        $s = (string) $s;
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s);
        $s = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", ' '], $s);
        $out = @iconv('UTF-8', 'CP1252//TRANSLIT', $s);
        if ($out === false) {
            $out = mb_convert_encoding($s, 'Windows-1252', 'UTF-8');
        }
        return $out;
    }

    private static function width($s, $size, $bold = false)
    {
        $w = MEMS_PDF_WIDTHS[$bold ? 'bold' : 'regular'];
        $t = 0;
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $t += $w[ord($s[$i])];
        }
        return $t * $size / 1000;
    }

    private static function esc($s)
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
    }

    /** Word-wrap an already-encoded string to a width. Breaks long words. */
    private function wrap($s, $maxW, $size, $bold = false)
    {
        $lines = [];
        foreach (explode("\n", $s) as $para) {
            $line = '';
            foreach (preg_split('/ +/', trim($para)) as $word) {
                if ($word === '') { continue; }
                $try = $line === '' ? $word : $line . ' ' . $word;
                if (self::width($try, $size, $bold) <= $maxW) {
                    $line = $try;
                    continue;
                }
                if ($line !== '') {
                    $lines[] = $line;
                    $line = '';
                }
                // A single word wider than the cell: cut it by characters
                while (self::width($word, $size, $bold) > $maxW) {
                    $cut = 1;
                    while ($cut < strlen($word) && self::width(substr($word, 0, $cut + 1), $size, $bold) <= $maxW) {
                        $cut++;
                    }
                    $lines[] = substr($word, 0, $cut);
                    $word = substr($word, $cut);
                }
                $line = $word;
            }
            if ($line !== '' || !$lines) {
                $lines[] = $line;
            }
        }
        if (count($lines) > $this->maxLines) {
            $lines = array_slice($lines, 0, $this->maxLines);
            $last  = $lines[$this->maxLines - 1];
            while ($last !== '' && self::width($last . '...', $size, $bold) > $maxW) {
                $last = substr($last, 0, -1);
            }
            $lines[$this->maxLines - 1] = $last . '...';
        }
        return $lines;
    }

    // ---------- drawing primitives (y measured from the TOP) ----------

    private function rgb($hex)
    {
        $hex = ltrim($hex, '#');
        return sprintf('%.3F %.3F %.3F',
            hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255, hexdec(substr($hex, 4, 2)) / 255);
    }

    private function rect($x, $yTop, $w, $h, $fill)
    {
        $this->ops[] = sprintf('%s rg %.2F %.2F %.2F %.2F re f', $this->rgb($fill), $x, self::H - $yTop - $h, $w, $h);
    }

    private function hline($x1, $x2, $yTop, $color, $width = 0.5)
    {
        $y = self::H - $yTop;
        $this->ops[] = sprintf('%s RG %.2F w %.2F %.2F m %.2F %.2F l S', $this->rgb($color), $width, $x1, $y, $x2, $y);
    }

    private function text($x, $baselineTop, $s, $size, $bold = false, $color = '#1F2A3D')
    {
        $this->ops[] = sprintf('BT /%s %.2F Tf %s rg %.2F %.2F Td (%s) Tj ET',
            $bold ? 'F2' : 'F1', $size, $this->rgb($color), $x, self::H - $baselineTop, self::esc($s));
    }

    // ---------- page structure ----------

    private function newPage()
    {
        if ($this->ops !== null) {
            $this->pages[] = $this->ops;
        }
        $this->ops = [];
        $isFirst   = count($this->pages) === 0;
        $x         = self::M;

        // Brand bar
        $this->rect(0, 0, self::W, 6, '#2468E8');

        $y = self::M + 8;
        $this->text($x, $y, self::enc($this->meta['title'] ?? 'Report'), $isFirst ? 15 : 11, true, '#17376F');
        $right = self::enc($this->meta['subtitle'] ?? '');
        $this->text(self::W - self::M - self::width($right, 8), $y, $right, 8, false, '#6B7A90');
        $y += $isFirst ? 14 : 11;

        if ($isFirst && !empty($this->meta['generated_line'])) {
            $this->text($x, $y, self::enc($this->meta['generated_line']), 8, false, '#6B7A90');
            $y += 12;
        }
        $this->y = $y + 4;
        $this->headerRow();
    }

    private function headerRow()
    {
        $x = self::M;
        $lineSets = [];
        $h = 0;
        foreach ($this->columns as $i => $c) {
            $lineSets[$i] = $this->wrap(self::enc($c['label']), $this->colW[$i] - 2 * $this->pad, $this->fsHead, true);
            $h = max($h, count($lineSets[$i]));
        }
        $rowH = $h * $this->lead + 2 * $this->pad;
        $this->rect($x, $this->y, self::W - 2 * self::M, $rowH, '#2468E8');
        foreach ($this->columns as $i => $c) {
            $by    = $this->y + $this->pad + $this->fsHead;
            // Numeric headings sit right, over their right-aligned figures
            $right = in_array($c['type'] ?? 'text', ['money', 'number'], true);
            foreach ($lineSets[$i] as $ln) {
                $tx = $right
                    ? $x + $this->colW[$i] - $this->pad - self::width($ln, $this->fsHead, true)
                    : $x + $this->pad;
                $this->text($tx, $by, $ln, $this->fsHead, true, '#FFFFFF');
                $by += $this->lead;
            }
            $x += $this->colW[$i];
        }
        $this->y += $rowH;
    }

    /** Prepare one row: wrapped lines per cell and its height. */
    private function layoutRow(array $row, $bold = false)
    {
        $cells = [];
        $h = 1;
        foreach ($this->columns as $i => $c) {
            $lines = $this->wrap(self::enc($row[$c['key']] ?? ''), $this->colW[$i] - 2 * $this->pad, $this->fsBody, $bold);
            $cells[$i] = $lines;
            $h = max($h, count($lines));
        }
        return [$cells, $h * $this->lead + 2 * $this->pad];
    }

    private function drawRow(array $cells, $rowH, $fill, $bold = false)
    {
        if ($fill) {
            $this->rect(self::M, $this->y, self::W - 2 * self::M, $rowH, $fill);
        }
        $x = self::M;
        foreach ($this->columns as $i => $c) {
            $right = in_array($c['type'] ?? 'text', ['money', 'number'], true);
            $by    = $this->y + $this->pad + $this->fsBody;
            foreach ($cells[$i] as $ln) {
                $tx = $right
                    ? $x + $this->colW[$i] - $this->pad - self::width($ln, $this->fsBody, $bold)
                    : $x + $this->pad;
                $this->text($tx, $by, $ln, $this->fsBody, $bold);
                $by += $this->lead;
            }
            $x += $this->colW[$i];
        }
        $this->y += $rowH;
        $this->hline(self::M, self::W - self::M, $this->y, '#DCE3EE', 0.4);
    }

    private function bottomLimit()
    {
        return self::H - self::M - 14;          // leaves room for the footer
    }

    /**
     * @param array $rows     display-ready rows (strings), keyed by column key
     * @param array|null $totalRow display-ready totals row, or null
     */
    public function build(array $rows, $totalRow = null)
    {
        $this->newPage();

        if (!$rows) {
            $this->text(self::M, $this->y + 18, 'No rows were selected.', 9, false, '#6B7A90');
        }

        $i = 0;
        foreach ($rows as $row) {
            [$cells, $h] = $this->layoutRow($row);
            if ($this->y + $h > $this->bottomLimit()) {
                $this->newPage();               // header row repeats
            }
            $this->drawRow($cells, $h, ($i++ % 2) ? '#F4F7FC' : null);
        }

        if ($totalRow !== null && $rows) {
            [$cells, $h] = $this->layoutRow($totalRow, true);
            if ($this->y + $h > $this->bottomLimit()) {
                $this->newPage();
            }
            $this->hline(self::M, self::W - self::M, $this->y, '#2468E8', 0.9);
            $this->drawRow($cells, $h, '#EAF2FF', true);
        }

        $this->pages[] = $this->ops;
        $this->ops = null;

        // Footers, now that the page count is known
        $n = count($this->pages);
        $foot = self::enc($this->meta['footer'] ?? 'MEMS');
        foreach ($this->pages as $p => &$ops) {
            $this->ops = [];
            $fy = self::H - self::M + 6;
            $this->hline(self::M, self::W - self::M, $fy - 9, '#DCE3EE', 0.5);
            $this->text(self::M, $fy, $foot, 7, false, '#8A97AB');
            $pg = 'Page ' . ($p + 1) . ' of ' . $n;
            $this->text(self::W - self::M - self::width($pg, 7), $fy, $pg, 7, false, '#8A97AB');
            $ops = array_merge($ops, $this->ops);
        }
        unset($ops);

        return $this->serialize();
    }

    private function serialize()
    {
        $objs = [];
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $title   = self::esc(self::enc($this->meta['title'] ?? 'Report'));
        $objs[5] = '<< /Title (' . $title . ') /Producer (MEMS) /Creator (MEMS - Micro-CTL Employee Management System)'
                 . ' /CreationDate (D:' . gmdate('YmdHis') . 'Z) >>';

        $kids = [];
        $next = 6;
        foreach ($this->pages as $ops) {
            $content = implode("\n", $ops);
            $filter  = '';
            if (function_exists('gzcompress')) {
                $z = gzcompress($content, 6);
                if ($z !== false) {
                    $content = $z;
                    $filter  = ' /Filter /FlateDecode';
                }
            }
            $pageId    = $next++;
            $contentId = $next++;
            $objs[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] '
                . '/Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>',
                self::W, self::H, $contentId);
            $objs[$contentId] = "<< /Length " . strlen($content) . $filter . " >>\nstream\n" . $content . "\nendstream";
            $kids[] = $pageId . ' 0 R';
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        ksort($objs);

        $pdf     = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objs as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $size = max(array_keys($objs)) + 1;
        $pdf .= "xref\n0 " . $size . "\n0000000000 65535 f \n";
        for ($i = 1; $i < $size; $i++) {
            $pdf .= isset($offsets[$i]) ? sprintf("%010d 00000 n \n", $offsets[$i]) : "0000000000 65535 f \n";
        }
        $pdf .= "trailer\n<< /Size " . $size . " /Root 1 0 R /Info 5 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
        return $pdf;
    }
}

/**
 * Helvetica and Helvetica-Bold advance widths (1/1000 em), indexed by
 * Windows-1252 byte. From the Adobe standard font metrics that every PDF
 * reader ships, so measured text matches what is drawn.
 */
const MEMS_PDF_WIDTHS = [
        'regular' => [761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584,761,556,0,222,556,333,1000,556,556,333,1000,667,333,1000,0,611,0,0,222,222,333,333,350,556,1000,333,1000,500,333,944,0,500,667,278,333,556,556,556,556,260,556,333,737,370,556,584,333,737,333,400,584,333,333,333,556,537,278,333,333,365,556,834,834,834,611,667,667,667,667,667,667,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,500,556,556,556,556,278,278,278,278,556,556,556,556,556,556,556,584,611,556,556,556,556,500,556,500],
        'bold' => [761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,761,278,333,474,556,556,889,722,238,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,333,333,584,584,584,611,975,722,722,722,722,667,611,778,722,278,556,722,611,833,722,778,667,778,722,667,611,722,667,944,667,667,611,333,278,333,584,556,333,556,611,556,611,556,333,611,611,278,278,556,278,889,611,611,611,611,389,556,333,611,556,778,556,556,500,389,280,389,584,761,556,0,278,556,500,1000,556,556,333,1000,667,333,1000,0,611,0,0,278,278,500,500,350,556,1000,333,1000,556,333,944,0,500,667,278,333,556,556,556,556,280,556,333,737,370,556,584,333,737,333,400,584,333,333,333,611,556,278,333,333,365,556,834,834,834,611,722,722,722,722,722,722,1000,722,667,667,667,667,278,278,278,278,722,722,778,778,778,778,778,584,778,722,722,722,722,667,667,611,556,556,556,556,556,556,889,556,556,556,556,556,278,278,278,278,611,611,611,611,611,611,611,584,611,611,611,611,611,556,611,556]
];
