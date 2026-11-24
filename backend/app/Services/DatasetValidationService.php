<?php

namespace App\Services;

use App\Models\DatasetVersion;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class DatasetValidationService
{
    public function readRows(DatasetVersion $version): array
    {
        $format = strtolower($version->format);

        if ($format === 'csv') {
            return $this->readCsv($version);
        }

        if (in_array($format, ['json', 'geojson'], true)) {
            return $this->readJson($version);
        }

        throw new RuntimeException('Format dataset belum didukung untuk pembacaan baris.');
    }

    public function preview(DatasetVersion $version, int $limit = 10): array
    {
        $format = strtolower($version->format);

        if ($format === 'csv') {
            return $this->previewCsv($version, $limit);
        }

        if (in_array($format, ['json', 'geojson'], true)) {
            return $this->previewJson($version, $limit);
        }

        throw new RuntimeException('Format dataset belum didukung untuk preview.');
    }

    public function validate(DatasetVersion $version): array
    {
        $format = strtolower($version->format);
        $startedAt = now();

        if ($format === 'csv') {
            $rows = $this->readCsv($version);
        } elseif (in_array($format, ['json', 'geojson'], true)) {
            $rows = $this->readJson($version);
        } else {
            throw new RuntimeException('Format dataset belum didukung untuk validasi.');
        }

        $category = $version->dataset->category;
        $schema = config("datasets.schemas.{$category}");

        if (! is_array($schema)) {
            throw new RuntimeException("Skema validasi untuk kategori {$category} belum dikonfigurasi.");
        }

        $headers = $rows['headers'];
        $data = $rows['rows'];
        $required = $schema['required_columns'] ?? [];
        $numeric = $schema['numeric_columns'] ?? [];
        $positive = $schema['positive_columns'] ?? [];
        $regionColumn = $schema['region_column'] ?? null;

        $missingColumns = array_values(array_diff($required, $headers));
        $duplicateHeaders = $this->findDuplicateValues($headers);
        $invalidRows = [];
        $validRows = 0;
        $columnProblems = [];

        foreach ($headers as $header) {
            $columnProblems[$header] = [
                'empty' => 0,
                'invalid_type' => 0,
                'duplicates' => 0,
            ];
        }

        $seenRows = [];

        foreach ($data as $index => $row) {
            $rowProblems = [];
            $serialized = json_encode($row, JSON_UNESCAPED_UNICODE);

            if (isset($seenRows[$serialized])) {
                $rowProblems[] = 'duplikat';
                $columnProblems['_duplikat'] ??= [
                    'empty' => 0,
                    'invalid_type' => 0,
                    'duplicates' => 0,
                ];
                $columnProblems['_duplikat']['duplicates']++;
            } else {
                $seenRows[$serialized] = true;
            }

            foreach ($headers as $column) {
                $value = trim((string) ($row[$column] ?? ''));

                if ($value === '') {
                    $columnProblems[$column]['empty']++;
                    $rowProblems[] = "{$column}: kosong";
                    continue;
                }

                if (in_array($column, $numeric, true)) {
                    $normalized = $this->normalizeNumericValue(
                        $value,
                        $category,
                        $column,
                    );
                    if (! is_numeric($normalized)) {
                        $columnProblems[$column]['invalid_type']++;
                        $rowProblems[] = "{$column}: bukan angka";
                        continue;
                    }

                    if (in_array($column, $positive, true) && (float) $normalized <= 0) {
                        $columnProblems[$column]['invalid_type']++;
                        $rowProblems[] = "{$column}: harus lebih dari nol";
                    }
                }

                if ($regionColumn === $column) {
                    $validRegionCodes = config('datasets.aceh_region_codes', []);
                    if (! in_array($value, $validRegionCodes, true)) {
                        $columnProblems[$column]['invalid_type']++;
                        $rowProblems[] = "{$column}: kode wilayah Aceh tidak dikenal";
                    }
                }
            }

            foreach ($missingColumns as $missingColumn) {
                $rowProblems[] = "{$missingColumn}: kolom wajib tidak tersedia";
            }

            if ($rowProblems === []) {
                $validRows++;
            } else {
                $invalidRows[] = [
                    'row' => $index + 2,
                    'problems' => array_values(array_unique($rowProblems)),
                ];
            }
        }

        $anomalies = [];

        if ($missingColumns !== []) {
            $anomalies[] = [
                'type' => 'missing_columns',
                'columns' => $missingColumns,
            ];
        }

        if ($duplicateHeaders !== []) {
            $anomalies[] = [
                'type' => 'duplicate_headers',
                'columns' => $duplicateHeaders,
            ];
        }

        if ($invalidRows !== []) {
            $anomalies[] = [
                'type' => 'invalid_rows',
                'count' => count($invalidRows),
                'examples' => array_slice($invalidRows, 0, 20),
            ];
        }

        $checkedRows = count($data);
        $invalidCount = count($invalidRows);
        $status = $checkedRows > 0
            && $missingColumns === []
            && $duplicateHeaders === []
            && $invalidCount === 0
            ? 'passed'
            : 'failed';

        $recommendations = [];
        if ($missingColumns !== []) {
            $recommendations[] = 'Lengkapi atau ganti nama kolom wajib sebelum import.';
        }
        if ($duplicateHeaders !== []) {
            $recommendations[] = 'Perbaiki nama header duplikat.';
        }
        if ($invalidCount > 0) {
            $recommendations[] = 'Perbaiki baris bermasalah atau pisahkan sebagai needs_review.';
        }

        return [
            'status' => $status,
            'checked_rows' => $checkedRows,
            'valid_rows' => $validRows,
            'invalid_rows' => $invalidCount,
            'column_report' => $columnProblems,
            'anomalies' => $anomalies,
            'recommendations' => $recommendations,
            'started_at' => $startedAt,
            'finished_at' => now(),
        ];
    }

    private function previewCsv(DatasetVersion $version, int $limit): array
    {
        $rows = $this->readCsv($version);

        return [
            'headers' => $rows['headers'],
            'rows' => array_slice($rows['rows'], 0, $limit),
        ];
    }

    private function previewJson(DatasetVersion $version, int $limit): array
    {
        $rows = $this->readJson($version);

        return [
            'headers' => $rows['headers'],
            'rows' => array_slice($rows['rows'], 0, $limit),
        ];
    }

    private function readCsv(DatasetVersion $version): array
    {
        $stream = Storage::disk($version->disk === 'private' ? 'local' : $version->disk)
            ->readStream($version->stored_path);

        if (! is_resource($stream)) {
            throw new RuntimeException('Berkas CSV tidak dapat dibaca.');
        }

        $firstLine = fgets($stream);
        if (! is_string($firstLine) || trim($firstLine) === '') {
            fclose($stream);
            throw new RuntimeException('Header CSV tidak tersedia.');
        }

        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',')
            ? ';'
            : ',';
        rewind($stream);

        $headers = fgetcsv($stream, 0, $delimiter);
        if (! is_array($headers) || $headers === []) {
            fclose($stream);
            throw new RuntimeException('Header CSV tidak tersedia.');
        }

        $headers = array_map(
            fn ($header) => $this->normalizeHeader((string) $header),
            $headers,
        );

        $rows = [];
        while (($values = fgetcsv($stream, 0, $delimiter)) !== false) {
            if (count(array_filter($values, fn ($value) => trim((string) $value) !== '')) === 0) {
                continue;
            }

            $row = [];
            foreach ($headers as $index => $header) {
                $row[$header] = $values[$index] ?? null;
            }
            $rows[] = $row;
        }

        fclose($stream);

        return ['headers' => $headers, 'rows' => $rows];
    }

    private function readJson(DatasetVersion $version): array
    {
        $contents = Storage::disk($version->disk === 'private' ? 'local' : $version->disk)
            ->get($version->stored_path);

        if (! is_string($contents)) {
            throw new RuntimeException('Berkas JSON tidak dapat dibaca.');
        }

        try {
            $payload = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException('Berkas JSON tidak valid.');
        }

        $items = is_array($payload) && array_is_list($payload)
            ? $payload
            : ($payload['features'] ?? $payload['data'] ?? []);

        if (! is_array($items)) {
            throw new RuntimeException('Struktur JSON tidak memiliki daftar data.');
        }

        $headers = [];
        $rows = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            $row = $item['properties'] ?? $item;
            if (! is_array($row)) {
                continue;
            }

            $normalized = [];
            foreach ($row as $key => $value) {
                $header = $this->normalizeHeader((string) $key);
                $headers[$header] = true;
                $normalized[$header] = is_array($value) ? json_encode($value) : $value;
            }
            $rows[] = $normalized;
        }

        return [
            'headers' => array_keys($headers),
            'rows' => $rows,
        ];
    }

    private function normalizeNumericValue(
        string $value,
        string $category,
        string $column,
    ): string {
        $normalized = trim($value);

        if ($category === 'pendidikan'
            && str_starts_with($column, 'jumlah_')) {
            if (str_contains($normalized, ',')) {
                $normalized = str_replace('.', '', $normalized);
                $normalized = str_replace(',', '.', $normalized);
            } elseif (preg_match('/^\d{1,3}(?:\.\d{3})+$/', $normalized)) {
                $normalized = str_replace('.', '', $normalized);
            }

            return $normalized;
        }

        return str_replace(',', '.', $normalized);
    }

    private function normalizeHeader(string $header): string
    {
        $header = trim($header);
        $header = preg_replace('/^\xEF\xBB\xBF/', '', $header);
        $header = strtolower($header);
        $header = str_replace([' ', '-'], '_', $header);

        return trim(preg_replace('/[^a-z0-9_]/', '', $header) ?? '');
    }

    private function findDuplicateValues(array $values): array
    {
        $counts = array_count_values($values);

        return array_values(array_keys(array_filter(
            $counts,
            fn (int $count) => $count > 1,
        )));
    }
}
