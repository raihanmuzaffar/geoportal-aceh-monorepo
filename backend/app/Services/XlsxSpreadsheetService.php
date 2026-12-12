<?php

namespace App\Services;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Pure-PHP OOXML (.xlsx) reader and writer using ext-zip and libxml without macro execution.
 */
class XlsxSpreadsheetService
{
    private const MAX_UNCOMPRESSED_XML_BYTES = 26_214_400; // 25 MiB guard against zip bombs

    /**
     * Assert that the uploaded file is a macro-free, readable OOXML workbook.
     */
    public function assertSafeWorkbook(string $path): void
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Ekstensi PHP ZipArchive tidak tersedia untuk membaca berkas XLSX.');
        }

        $handle = @fopen($path, 'rb');
        $magic = $handle ? fread($handle, 4) : '';
        if (is_resource($handle)) {
            fclose($handle);
        }
        if ($magic !== "PK\x03\x04" && $magic !== "PK\x05\x06") {
            throw new RuntimeException('Signature berkas XLSX tidak valid (bukan arsip OpenXML).');
        }

        $zip = new ZipArchive();
        $opened = $zip->open($path);
        if ($opened !== true) {
            throw new RuntimeException('Berkas XLSX tidak dapat dibuka sebagai arsip OpenXML yang valid.');
        }

        try {
            $hasWorkbook = false;
            $hasWorksheet = false;
            $totalUncompressed = 0;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (! is_array($stat)) {
                    continue;
                }
                $name = strtolower((string) ($stat['name'] ?? ''));
                if (str_contains($name, '..') || str_starts_with($name, '/')) {
                    throw new RuntimeException('Struktur path di dalam berkas XLSX tidak aman.');
                }
                if (str_ends_with($name, 'vbaproject.bin') || str_contains($name, 'macros')) {
                    throw new RuntimeException('Berkas XLSX mengandung macro VBA yang tidak diizinkan.');
                }

                $size = (int) ($stat['size'] ?? 0);
                $totalUncompressed += max(0, $size);
                if ($totalUncompressed > self::MAX_UNCOMPRESSED_XML_BYTES) {
                    throw new RuntimeException('Ukuran isi XML terdekompresi pada XLSX melebihi batas keamanan 25 MB.');
                }

                if ($name === 'xl/workbook.xml') {
                    $hasWorkbook = true;
                }
                if (preg_match('#^xl/worksheets/sheet\d+\.xml$#', $name) === 1) {
                    $hasWorksheet = true;
                }
            }

            if (! $hasWorkbook || ! $hasWorksheet) {
                throw new RuntimeException('Berkas XLSX tidak memiliki workbook atau worksheet standar.');
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Read the first worksheet of a .xlsx file into normalized headers and associative row arrays.
     *
     * @return array{headers: array<int, string>, rows: array<int, array<string, mixed>>}
     */
    public function read(string $path, int $maxRows = 50000): array
    {
        $this->assertSafeWorkbook($path);

        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('Berkas XLSX gagal dibuka.');
        }

        try {
            $sharedStrings = $this->readSharedStrings($zip);
            $sheetPath = $this->resolveFirstWorksheetPath($zip);
            $sheetXml = $zip->getFromName($sheetPath);
            if (! is_string($sheetXml) || $sheetXml === '') {
                throw new RuntimeException('Worksheet pertama pada berkas XLSX kosong.');
            }

            $xml = $this->loadSafeXml($sheetXml);
            $namespaces = $xml->getNamespaces(true);
            $mainNs = $namespaces[''] ?? 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
            $sheetData = $xml->children($mainNs)->sheetData;
            if (! $sheetData) {
                throw new RuntimeException('Struktur sheetData XLSX tidak ditemukan.');
            }

            $parsedRows = [];
            foreach ($sheetData->row as $rowNode) {
                $rowCells = [];
                $colCursor = 0;
                $maxColIndex = -1;

                foreach ($rowNode->c as $cellNode) {
                    $attrs = $cellNode->attributes();
                    $ref = isset($attrs['r']) ? (string) $attrs['r'] : '';
                    $colIndex = $ref !== '' ? $this->columnLettersToIndex($ref) : $colCursor;
                    $colCursor = $colIndex + 1;
                    $maxColIndex = max($maxColIndex, $colIndex);

                    $rowCells[$colIndex] = $this->extractCellValue($cellNode, $attrs, $sharedStrings, $mainNs);
                }

                if ($maxColIndex < 0) {
                    continue;
                }

                $dense = [];
                $hasNonEmpty = false;
                for ($c = 0; $c <= $maxColIndex; $c++) {
                    $val = $rowCells[$c] ?? null;
                    if ($val !== null && trim((string) $val) !== '') {
                        $hasNonEmpty = true;
                    }
                    $dense[] = $val;
                }

                if ($hasNonEmpty) {
                    $parsedRows[] = $dense;
                }

                if (count($parsedRows) > $maxRows + 1) {
                    throw new RuntimeException("Jumlah baris XLSX melebihi batas maksimum {$maxRows} baris.");
                }
            }

            if ($parsedRows === []) {
                throw new RuntimeException('Header worksheet XLSX tidak tersedia.');
            }

            $rawHeaders = array_shift($parsedRows);
            $headers = array_map(fn ($h) => $this->normalizeHeader((string) ($h ?? '')), $rawHeaders);
            while ($headers !== [] && end($headers) === '') {
                array_pop($headers);
            }

            if ($headers === [] || count(array_filter($headers, fn (string $h) => $h !== '')) === 0) {
                throw new RuntimeException('Header kolom XLSX tidak valid atau kosong.');
            }

            $rows = [];
            foreach ($parsedRows as $denseRow) {
                $assoc = [];
                $allBlank = true;
                foreach ($headers as $idx => $header) {
                    if ($header === '') {
                        continue;
                    }
                    $val = $denseRow[$idx] ?? null;
                    if ($val !== null && trim((string) $val) !== '') {
                        $allBlank = false;
                    }
                    $assoc[$header] = $val;
                }
                if (! $allBlank) {
                    $rows[] = $assoc;
                }
            }

            return [
                'headers' => $headers,
                'rows' => $rows,
            ];
        } finally {
            $zip->close();
        }
    }

    /**
     * Build a standards-compliant macro-free .xlsx binary string with one or more sheets.
     *
     * @param  array<int, array{name: string, headers: array<int, string>, rows: array<int, array<int, string|int|float|bool|null>>}>  $sheets
     */
    public function buildXlsxBinary(array $sheets): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Ekstensi PHP ZipArchive tidak tersedia untuk membuat template XLSX.');
        }
        if ($sheets === []) {
            throw new RuntimeException('Minimal satu sheet diperlukan untuk membuat berkas XLSX.');
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'gp_xlsx_');
        if ($tmpFile === false) {
            throw new RuntimeException('Gagal membuat berkas sementara XLSX.');
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpFile, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
            @unlink($tmpFile);
            throw new RuntimeException('Gagal menginisialisasi arsip XLSX.');
        }

        try {
            $sheetOverrides = '';
            $workbookSheets = '';
            $workbookRels = '';

            foreach (array_values($sheets) as $idx => $sheet) {
                $sheetNum = $idx + 1;
                $safeName = $this->escapeXml(mb_substr(preg_replace('/[:\\\\\/?*\[\]]/', '_', $sheet['name']) ?: "Sheet{$sheetNum}", 0, 31));
                $sheetOverrides .= "<Override PartName=\"/xl/worksheets/sheet{$sheetNum}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
                $workbookSheets .= "<sheet name=\"{$safeName}\" sheetId=\"{$sheetNum}\" r:id=\"rId{$sheetNum}\"/>";
                $workbookRels .= "<Relationship Id=\"rId{$sheetNum}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet{$sheetNum}.xml\"/>";

                $zip->addFromString(
                    "xl/worksheets/sheet{$sheetNum}.xml",
                    $this->buildWorksheetXml($sheet['headers'], $sheet['rows']),
                );
            }

            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . $sheetOverrides
                . '</Types>');

            $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>');

            $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
                . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets>' . $workbookSheets . '</sheets>'
                . '</workbook>');

            $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . $workbookRels
                . '</Relationships>');

            $zip->close();
            $binary = file_get_contents($tmpFile);
            if (! is_string($binary) || $binary === '') {
                throw new RuntimeException('Berkas XLSX hasil generasi kosong.');
            }

            return $binary;
        } finally {
            @unlink($tmpFile);
        }
    }

    /**
     * @return array<int, string>
     */
    private function readSharedStrings(ZipArchive $zip): array
    {
        $raw = $zip->getFromName('xl/sharedStrings.xml');
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        $xml = $this->loadSafeXml($raw);
        $strings = [];
        foreach ($xml->si as $si) {
            if (isset($si->t)) {
                $strings[] = (string) $si->t;
            } elseif (isset($si->r)) {
                $buf = '';
                foreach ($si->r as $run) {
                    $buf .= (string) ($run->t ?? '');
                }
                $strings[] = $buf;
            } else {
                $strings[] = '';
            }
        }

        return $strings;
    }

    private function resolveFirstWorksheetPath(ZipArchive $zip): string
    {
        if ($zip->locateName('xl/worksheets/sheet1.xml') !== false) {
            return 'xl/worksheets/sheet1.xml';
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (is_string($name) && preg_match('#^xl/worksheets/sheet\d+\.xml$#i', $name) === 1) {
                return $name;
            }
        }

        throw new RuntimeException('Worksheet tidak ditemukan dalam berkas XLSX.');
    }

    private function loadSafeXml(string $xmlContent): SimpleXMLElement
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xmlContent) === 1) {
            throw new RuntimeException('Dokumen XML di dalam XLSX mengandung deklarasi DTD yang ditolak.');
        }

        $prev = libxml_use_internal_errors(true);
        try {
            $element = simplexml_load_string($xmlContent, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR);
            if (! $element instanceof SimpleXMLElement) {
                throw new RuntimeException('XML di dalam berkas XLSX tidak dapat di-parse.');
            }

            return $element;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }
    }

    /**
     * @param  array<int, string>  $sharedStrings
     */
    private function extractCellValue(
        SimpleXMLElement $cellNode,
        ?SimpleXMLElement $attrs,
        array $sharedStrings,
        string $mainNs,
    ): mixed {
        $type = $attrs && isset($attrs['t']) ? (string) $attrs['t'] : '';
        $children = $cellNode->children($mainNs);

        if ($type === 'inlineStr') {
            if (isset($children->is->t)) {
                return (string) $children->is->t;
            }
            if (isset($children->is->r)) {
                $buf = '';
                foreach ($children->is->r as $run) {
                    $buf .= (string) ($run->t ?? '');
                }
                return $buf;
            }
            return null;
        }

        if (! isset($children->v)) {
            return null;
        }

        $raw = (string) $children->v;
        if ($type === 's') {
            $idx = (int) $raw;
            return $sharedStrings[$idx] ?? '';
        }
        if ($type === 'b') {
            return $raw === '1';
        }
        if ($type === 'str' || $type === 'e') {
            return $raw;
        }

        return $raw;
    }

    private function columnLettersToIndex(string $cellRef): int
    {
        if (preg_match('/^([A-Z]+)\d+$/i', $cellRef, $m) !== 1) {
            return 0;
        }
        $letters = strtoupper($m[1]);
        $index = 0;
        for ($i = 0; $i < strlen($letters); $i++) {
            $index = $index * 26 + (ord($letters[$i]) - ord('A') + 1);
        }

        return max(0, $index - 1);
    }

    private function indexToColumnLetters(int $index): string
    {
        $n = $index + 1;
        $letters = '';
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $letters = chr(65 + $rem) . $letters;
            $n = intdiv($n - 1, 26);
        }

        return $letters;
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, string|int|float|bool|null>>  $rows
     */
    private function buildWorksheetXml(array $headers, array $rows): string
    {
        $allRows = array_merge([$headers], $rows);
        $xmlRows = '';

        foreach (array_values($allRows) as $rowIdx => $row) {
            $rNum = $rowIdx + 1;
            $cells = '';
            foreach (array_values($row) as $colIdx => $val) {
                $ref = $this->indexToColumnLetters($colIdx) . $rNum;
                if ($val === null) {
                    continue;
                }
                if ($rowIdx > 0 && (is_int($val) || is_float($val)) && is_finite((float) $val)) {
                    $cells .= "<c r=\"{$ref}\"><v>{$val}</v></c>";
                } else {
                    $text = $this->escapeXml($this->neutralizeFormulaText((string) $val));
                    $cells .= "<c r=\"{$ref}\" t=\"inlineStr\"><is><t xml:space=\"preserve\">{$text}</t></is></c>";
                }
            }
            $xmlRows .= "<row r=\"{$rNum}\">{$cells}</row>";
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetData>' . $xmlRows . '</sheetData>'
            . '</worksheet>';
    }

    private function escapeXml(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function neutralizeFormulaText(string $value): string
    {
        $trimmed = ltrim($value);
        if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            if (! is_numeric($trimmed)) {
                return "'" . $value;
            }
        }

        return $value;
    }

    private function normalizeHeader(string $header): string
    {
        $header = trim($header);
        $header = preg_replace('/^\xEF\xBB\xBF/', '', $header);
        $header = strtolower($header);
        $header = str_replace([' ', '-'], '_', $header);

        return trim(preg_replace('/[^a-z0-9_]/', '', $header) ?? '');
    }
}
