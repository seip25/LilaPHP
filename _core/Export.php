<?php

declare(strict_types=1);

namespace Core;

/**
 * Formula-injection-safe CSV exporter with UTF-8 BOM for Excel.
 *
 *   Export::csv('clientes.csv', $rows, ['id' => 'ID', 'name' => 'Nombre', 'total' => 'Total']);
 */
class Export
{
    /**
     * Builds a CSV string from rows and optional column mapping (`['key' => 'Header']`).
     *
     * @param array<int, array<string, mixed>|object> $rows
     * @param array<string|int, string> $columns
     */
    public static function csvString(array $rows, array $columns = [], string $delimiter = ',', bool $bom = true): string
    {
        $normalized = array_map(static function ($row): array {
            if (is_object($row)) {
                return method_exists($row, 'toArray') ? $row->toArray() : get_object_vars($row);
            }
            return (array) $row;
        }, $rows);

        if ($columns === [] && $normalized !== []) {
            $keys = array_keys($normalized[0]);
            $columns = array_combine($keys, $keys);
        }

        $fp = fopen('php://temp', 'r+');
        if ($fp === false) {
            throw new \RuntimeException('Failed to open temporary CSV buffer.');
        }

        try {
            if ($columns !== []) {
                fputcsv($fp, array_map([self::class, 'sanitizeCell'], array_values($columns)), $delimiter, '"', '');
            }

            $keys = array_keys($columns);
            foreach ($normalized as $row) {
                $line = [];
                foreach ($keys as $key) {
                    $line[] = self::sanitizeCell($row[$key] ?? '');
                }
                fputcsv($fp, $line, $delimiter, '"', '');
            }

            rewind($fp);
            $csv = (string) stream_get_contents($fp);
        } finally {
            fclose($fp);
        }

        return ($bom ? "\xEF\xBB\xBF" : '') . $csv;
    }

    /**
     * Sends a CSV download response and halts request execution.
     *
     * @param array<int, array<string, mixed>|object> $rows
     * @param array<string|int, string> $columns
     */
    public static function csv(string $filename, array $rows, array $columns = [], string $delimiter = ','): never
    {
        $name = trim(str_replace(['"', "\r", "\n", "\0", '/', '\\'], '', $filename));
        if ($name === '') {
            $name = 'export.csv';
        } elseif (!str_ends_with(strtolower($name), '.csv')) {
            $name .= '.csv';
        }

        $csv = self::csvString($rows, $columns, $delimiter, true);

        Response::send($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => "attachment; filename=\"{$name}\"; filename*=UTF-8''" . rawurlencode($name),
            'Content-Length' => (string) strlen($csv),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Neutralizes spreadsheet formula injection (`=`, `+`, `-`, `@`, `\t`, `\r`) unless numeric.
     */
    public static function sanitizeCell(mixed $value): string
    {
        if ($value === null || is_bool($value)) {
            return $value === true ? '1' : ($value === false ? '0' : '');
        }
        if (is_array($value) || is_object($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $str = (string) $value;
        if ($str === '') {
            return '';
        }

        $first = $str[0];
        if (in_array($first, ['=', '+', '-', '@', "\t", "\r"], true) && !is_numeric($str)) {
            return "'" . $str;
        }

        return $str;
    }
}
