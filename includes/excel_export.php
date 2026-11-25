<?php
declare(strict_types=1);

/**
 * Build an uncompressed (STORE) ZIP archive in memory from [path => bytes] entries.
 * Works without ext-zip or ext-zlib.
 *
 * @param array<string, string> $files
 */
function scms_build_stored_zip(array $files): string
{
    $localData = '';
    $centralDirectory = '';
    $offset = 0;
    $entryCount = 0;

    foreach ($files as $name => $content) {
        $nameBytes = str_replace('\\', '/', $name);
        $nameLen = strlen($nameBytes);
        $size = strlen($content);
        $crc = crc32($content);

        // Local file header (30 bytes + filename)
        $localHeader = pack(
            'VvvvvvVVVvv',
            0x04034B50, // Local file header signature
            20,         // Version needed to extract (2.0)
            0x0800,     // UTF-8 filename flag
            0,          // Compression method: 0 = STORE
            0,          // Last mod file time
            0x5421,     // Last mod file date
            $crc,
            $size,
            $size,
            $nameLen,
            0           // Extra field length
        );

        $localData .= $localHeader . $nameBytes . $content;

        // Central directory file header (46 bytes + filename)
        $centralDirectory .= pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014B50, // Central file header signature
            20,         // Version made by
            20,         // Version needed
            0x0800,     // UTF-8 filename flag
            0,          // Compression method: 0 = STORE
            0,          // Last mod file time
            0x5421,     // Last mod file date
            $crc,
            $size,
            $size,
            $nameLen,
            0,          // Extra field length
            0,          // File comment length
            0,          // Disk number start
            0,          // Internal file attributes
            0,          // External file attributes
            $offset     // Relative offset of local header
        ) . $nameBytes;

        $offset += strlen($localHeader) + $nameLen + $size;
        $entryCount++;
    }

    $centralSize = strlen($centralDirectory);
    $endOfCentralDir = pack(
        'VvvvvVVv',
        0x06054B50,   // End of central dir signature
        0,            // Number of this disk
        0,            // Disk where central dir starts
        $entryCount,  // Entries on this disk
        $entryCount,  // Total entries
        $centralSize, // Size of central directory
        $offset,      // Offset of start of central directory
        0             // Comment length
    );

    return $localData . $centralDirectory . $endOfCentralDir;
}

/**
 * Convert a 0-based column index to an Excel column reference (0 -> A, 25 -> Z, 26 -> AA).
 */
function scms_xlsx_col_letter(int $index): string
{
    $letter = '';
    $n = $index;
    while ($n >= 0) {
        $letter = chr(($n % 26) + 65) . $letter;
        $n = intdiv($n, 26) - 1;
    }
    return $letter;
}

/**
 * Sanitize a string for XML 1.0 text nodes and neutralize spreadsheet formula prefixes.
 */
function scms_xlsx_escape_cell(mixed $value, bool $neutralizeFormula = true): string
{
    $text = (string) ($value ?? '');
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text) ?? '';
    if ($neutralizeFormula && $text !== '' && preg_match('/^[\x00-\x20]*[=+\-@]/', $text) === 1) {
        $text = "'" . $text;
    }
    return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Generate an XLSX workbook with bold headings and auto-fitted column widths.
 *
 * @param array<int, string> $headers
 * @param array<int, array<int, mixed>> $rows
 */
function scms_build_xlsx_bytes(array $headers, array $rows, string $sheetName = 'Export'): string
{
    $colCount = count($headers);
    $colWidths = [];
    for ($c = 0; $c < $colCount; $c++) {
        $colWidths[$c] = mb_strlen((string) $headers[$c], 'UTF-8');
    }

    foreach ($rows as $row) {
        for ($c = 0; $c < $colCount; $c++) {
            $cellStr = (string) ($row[$c] ?? '');
            $len = mb_strlen($cellStr, 'UTF-8');
            if ($len > $colWidths[$c]) {
                $colWidths[$c] = $len;
            }
        }
    }

    $colsXml = '<cols>';
    for ($c = 0; $c < $colCount; $c++) {
        $width = min(55.0, max(10.0, (float) $colWidths[$c] + 4.0));
        $colNum = $c + 1;
        $colsXml .= '<col min="' . $colNum . '" max="' . $colNum . '" width="' . number_format($width, 2, '.', '') . '" customWidth="1"/>';
    }
    $colsXml .= '</cols>';

    $sheetData = '<sheetData>';

    // Header row (row 1, style s="1" = bold + shaded header)
    $sheetData .= '<row r="1" ht="22" customHeight="1">';
    for ($c = 0; $c < $colCount; $c++) {
        $ref = scms_xlsx_col_letter($c) . '1';
        $sheetData .= '<c r="' . $ref . '" t="inlineStr" s="1"><is><t>'
            . scms_xlsx_escape_cell($headers[$c], false)
            . '</t></is></c>';
    }
    $sheetData .= '</row>';

    // Data rows (style s="2" = bordered regular cell)
    $rowNum = 2;
    foreach ($rows as $row) {
        $sheetData .= '<row r="' . $rowNum . '">';
        for ($c = 0; $c < $colCount; $c++) {
            $ref = scms_xlsx_col_letter($c) . $rowNum;
            $sheetData .= '<c r="' . $ref . '" t="inlineStr" s="2"><is><t>'
                . scms_xlsx_escape_cell($row[$c] ?? '', true)
                . '</t></is></c>';
        }
        $sheetData .= '</row>';
        $rowNum++;
    }
    $sheetData .= '</sheetData>';

    $safeSheetName = scms_xlsx_escape_cell(mb_substr($sheetName, 0, 31, 'UTF-8'), false);
    if ($safeSheetName === '') {
        $safeSheetName = 'Export';
    }

    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>';

    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="' . $safeSheetName . '" sheetId="1" r:id="rId1"/></sheets>'
        . '</workbook>';

    $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>';

    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="2">'
        . '<font><sz val="11"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="11"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
        . '</fonts>'
        . '<fills count="3">'
        . '<fill><patternFill patternType="none"/></fill>'
        . '<fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFE2E8F0"/></patternFill></fill>'
        . '</fills>'
        . '<borders count="2">'
        . '<border><left/><right/><top/><bottom/><diagonal/></border>'
        . '<border>'
        . '<left style="thin"><color rgb="FFCBD5E1"/></left>'
        . '<right style="thin"><color rgb="FFCBD5E1"/></right>'
        . '<top style="thin"><color rgb="FFCBD5E1"/></top>'
        . '<bottom style="thin"><color rgb="FFCBD5E1"/></bottom>'
        . '<diagonal/></border>'
        . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="3">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"><alignment vertical="center"/></xf>'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"><alignment vertical="center"/></xf>'
        . '</cellXfs>'
        . '</styleSheet>';

    $worksheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . $colsXml
        . $sheetData
        . '</worksheet>';

    return scms_build_stored_zip([
        '[Content_Types].xml' => $contentTypes,
        '_rels/.rels' => $rels,
        'xl/workbook.xml' => $workbook,
        'xl/_rels/workbook.xml.rels' => $workbookRels,
        'xl/styles.xml' => $styles,
        'xl/worksheets/sheet1.xml' => $worksheet,
    ]);
}

/**
 * Stream an XLSX file download to the browser and exit.
 *
 * @param array<int, string> $headers
 * @param array<int, array<int, mixed>> $rows
 */
function scms_export_xlsx(string $filename, array $headers, array $rows, string $sheetName = 'Export'): never
{
    $safeFilename = preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename) ?? 'export.xlsx';
    if (!str_ends_with(strtolower($safeFilename), '.xlsx')) {
        $safeFilename .= '.xlsx';
    }

    $bytes = scms_build_xlsx_bytes($headers, $rows, $sheetName);

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
    header('Content-Length: ' . strlen($bytes));
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');

    echo $bytes;
    exit;
}
