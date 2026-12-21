<?php
/**
 * Ghi tệp Excel (.xlsx) không cần thư viện ngoài: nhiều trang tính, dòng tiêu đề, cố định hàng đầu, lọc, tô màu ô.
 * Ô: chuỗi / số, hoặc ['v' => giá trị, 's' => kiểu]. Kiểu: text, num (0,00), int, head, title, sub, good, mid, low, pct, bold.
 */
declare(strict_types=1);

const XLSX_STYLES = ['default' => 0, 'head' => 1, 'title' => 2, 'text' => 3, 'num' => 4, 'int' => 5, 'good' => 6, 'mid' => 7, 'low' => 8, 'sub' => 9, 'pct' => 10, 'bold' => 11, 'none' => 12, 'num_mid' => 13, 'num_low' => 14];

function xlsx_col(int $i): string
{
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) $s = chr(65 + ($i - 1) % 26) . $s;
    return $s;
}

function xlsx_esc(string $s): string
{
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', function_exists('uni_terms') ? uni_terms($s) : $s);
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/**
 * $sheets: [['name' => 'Tổng hợp', 'rows' => [[...], ...], 'widths' => [6, 28, ...], 'freeze' => 4 (số dòng cố định),
 *            'filter' => 'A4:P40', 'merge' => ['A1:P1'], 'heights' => [rowIndex => pt]]]
 */
function xlsx_build(array $sheets): string
{
    if (!class_exists('ZipArchive')) throw new RuntimeException('Máy chủ chưa bật tiện ích zip của PHP.');
    $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);
    $n = count($sheets);
    $ct = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>';
    for ($i = 1; $i <= $n; $i++) $ct .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
    $zip->addFromString('[Content_Types].xml', $ct . '</Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/></Relationships>');
    $zip->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
        . '<dc:creator>' . xlsx_esc(function_exists('site_name') ? site_name() : 'LMS') . '</dc:creator><dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created></cp:coreProperties>');
    $wb = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    $defined = '';
    foreach ($sheets as $i => $sh) {
        $name = mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/u', ' ', $sh['name']), 0, 31);
        $wb .= '<sheet name="' . xlsx_esc($name) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>';
        $rels .= '<Relationship Id="rId' . ($i + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . ($i + 1) . '.xml"/>';
        if (!empty($sh['filter'])) {
            [$a, $b] = explode(':', $sh['filter']);
            $abs = fn($r) => preg_replace('/^([A-Z]+)(\d+)$/', '\$$1\$$2', $r);
            $defined .= '<definedName name="_xlnm._FilterDatabase" localSheetId="' . $i . '" hidden="1">\'' . xlsx_esc(str_replace("'", "''", $name)) . '\'!' . $abs($a) . ':' . $abs($b) . '</definedName>';
        }
        $zip->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', xlsx_sheet_xml($sh));
    }
    $wb .= '</sheets>' . ($defined ? '<definedNames>' . $defined . '</definedNames>' : '') . '</workbook>';
    $rels .= '<Relationship Id="rId' . ($n + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
    $zip->addFromString('xl/workbook.xml', $wb);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $rels);
    $zip->addFromString('xl/styles.xml', xlsx_styles_xml());
    $zip->close();
    $data = (string)file_get_contents($tmp);
    @unlink($tmp);
    return $data;
}

function xlsx_sheet_xml(array $sh): string
{
    $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';
    $fr = (int)($sh['freeze'] ?? 0);
    $fc = (int)($sh['freeze_cols'] ?? 0);
    $x .= '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>';
    $x .= '<sheetViews><sheetView workbookViewId="0" zoomScale="100">';
    if ($fr || $fc) $x .= '<pane' . ($fc ? ' xSplit="' . $fc . '"' : '') . ($fr ? ' ySplit="' . $fr . '"' : '') . ' topLeftCell="' . xlsx_col($fc) . ($fr + 1) . '" activePane="' . ($fr && $fc ? 'bottomRight' : ($fr ? 'bottomLeft' : 'topRight')) . '" state="frozen"/>';
    $x .= '</sheetView></sheetViews><sheetFormatPr defaultRowHeight="15"/>';
    if (!empty($sh['widths'])) {
        $x .= '<cols>';
        foreach ($sh['widths'] as $i => $w) $x .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . (float)$w . '" customWidth="1"/>';
        $x .= '</cols>';
    }
    $x .= '<sheetData>';
    foreach ($sh['rows'] as $r => $row) {
        $ht = $sh['heights'][$r] ?? null;
        $x .= '<row r="' . ($r + 1) . '"' . ($ht ? ' ht="' . (float)$ht . '" customHeight="1"' : '') . '>';
        foreach (array_values($row) as $c => $cell) {
            if ($cell === null) continue;
            $v = is_array($cell) ? ($cell['v'] ?? '') : $cell;
            $s = is_array($cell) && isset($cell['s']) ? $cell['s'] : (is_int($v) ? 'int' : (is_float($v) ? 'num' : 'text'));
            $ref = xlsx_col($c) . ($r + 1);
            $si = XLSX_STYLES[$s] ?? 3;
            if ($v === null || $v === '') $x .= '<c r="' . $ref . '" s="' . $si . '"/>';
            elseif (is_int($v) || is_float($v)) $x .= '<c r="' . $ref . '" s="' . $si . '"><v>' . (is_float($v) ? rtrim(rtrim(sprintf('%.4F', $v), '0'), '.') : $v) . '</v></c>';
            else $x .= '<c r="' . $ref . '" s="' . $si . '" t="inlineStr"><is><t xml:space="preserve">' . xlsx_esc((string)$v) . '</t></is></c>';
        }
        $x .= '</row>';
    }
    $x .= '</sheetData>';
    if (!empty($sh['filter'])) $x .= '<autoFilter ref="' . $sh['filter'] . '"/>';
    if (!empty($sh['merge'])) { $x .= '<mergeCells count="' . count($sh['merge']) . '">'; foreach ($sh['merge'] as $m) $x .= '<mergeCell ref="' . $m . '"/>'; $x .= '</mergeCells>'; }
    $x .= '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.3" footer="0.3"/><pageSetup orientation="landscape" paperSize="9" fitToWidth="1" fitToHeight="0"/>';
    return $x . '</worksheet>';
}

function xlsx_styles_xml(): string
{
    $font = fn($extra = '') => '<font>' . $extra . '<sz val="11"/><color rgb="FF1F2937"/><name val="Calibri"/><family val="2"/></font>';
    $fonts = [$font(), '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/><family val="2"/></font>',
        '<font><b/><sz val="15"/><color rgb="FF111827"/><name val="Calibri"/><family val="2"/></font>',
        '<font><i/><sz val="10"/><color rgb="FF6B7280"/><name val="Calibri"/><family val="2"/></font>', $font('<b/>')];
    $fill = fn($rgb) => '<fill><patternFill patternType="solid"><fgColor rgb="FF' . $rgb . '"/><bgColor indexed="64"/></patternFill></fill>';
    $fills = ['<fill><patternFill patternType="none"/></fill>', '<fill><patternFill patternType="gray125"/></fill>', $fill('1F2937'), $fill('DCFCE7'), $fill('FEF3C7'), $fill('FEE2E2')];
    $b = '<border><left style="thin"><color rgb="FFD1D5DB"/></left><right style="thin"><color rgb="FFD1D5DB"/></right><top style="thin"><color rgb="FFD1D5DB"/></top><bottom style="thin"><color rgb="FFD1D5DB"/></bottom><diagonal/></border>';
    $borders = ['<border><left/><right/><top/><bottom/><diagonal/></border>', $b];
    $xf = fn(int $font, int $fill, int $border, int $num, string $align) => '<xf numFmtId="' . $num . '" fontId="' . $font . '" fillId="' . $fill . '" borderId="' . $border . '" xfId="0"'
        . ($num ? ' applyNumberFormat="1"' : '') . ($font ? ' applyFont="1"' : '') . ($fill ? ' applyFill="1"' : '') . ($border ? ' applyBorder="1"' : '') . ' applyAlignment="1"><alignment ' . $align . '/></xf>';
    $top = 'vertical="top" wrapText="1"';
    $ctr = 'horizontal="center" vertical="top" wrapText="1"';
    $xfs = [
        $xf(0, 0, 0, 0, 'vertical="top"'),            // default
        $xf(1, 2, 1, 0, 'horizontal="center" vertical="center" wrapText="1"'), // head
        $xf(2, 0, 0, 0, 'vertical="center"'),         // title
        $xf(0, 0, 1, 0, $top),                        // text
        $xf(0, 0, 1, 164, $ctr),                      // num 0.00
        $xf(0, 0, 1, 1, $ctr),                        // int
        $xf(4, 3, 1, 0, $ctr),                        // good
        $xf(4, 4, 1, 0, $ctr),                        // mid
        $xf(4, 5, 1, 0, $ctr),                        // low
        $xf(3, 0, 0, 0, 'vertical="top" wrapText="1"'), // sub
        $xf(0, 0, 1, 9, $ctr),                        // pct
        $xf(4, 0, 1, 0, $top),                        // bold
        $xf(0, 0, 0, 0, $top),                        // none (không viền)
        $xf(4, 4, 1, 164, $ctr),                      // num_mid
        $xf(4, 5, 1, 164, $ctr),                      // num_low
    ];
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="1"><numFmt numFmtId="164" formatCode="0.00"/></numFmts>'
        . '<fonts count="' . count($fonts) . '">' . implode('', $fonts) . '</fonts>'
        . '<fills count="' . count($fills) . '">' . implode('', $fills) . '</fills>'
        . '<borders count="' . count($borders) . '">' . implode('', $borders) . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="' . count($xfs) . '">' . implode('', $xfs) . '</cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
}

/** Gửi tệp về trình duyệt */
function xlsx_download(string $filename, array $sheets): void
{
    $data = xlsx_build($sheets);
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '-', $filename) . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
    header('Content-Length: ' . strlen($data));
    header('Cache-Control: no-store');
    echo $data;
    exit;
}
