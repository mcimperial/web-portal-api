<?php

namespace Modules\ClientMasterlist\App\Support\Exports;

use RuntimeException;
use UnexpectedValueException;

class CsvAttachmentMerger
{
    public static function merge(string $currentCsv, string $additionalCsv): array
    {
        [$currentHeaders, $currentRows] = self::parse($currentCsv);
        [$additionalHeaders, $additionalRows] = self::parse($additionalCsv);

        if (empty($additionalRows)) {
            return ['csv' => $currentCsv, 'current_rows' => count($currentRows), 'additional_rows' => 0];
        }

        $currentKeys = self::headerKeys($currentHeaders);
        $additionalKeys = self::headerKeys($additionalHeaders);
        $headers = $currentHeaders;
        $keys = $currentKeys;

        foreach ($additionalKeys as $index => $key) {
            if (in_array($key, $keys, true)) {
                continue;
            }

            $insertAt = count($keys);
            for ($next = $index + 1; $next < count($additionalKeys); $next++) {
                $position = array_search($additionalKeys[$next], $keys, true);
                if ($position !== false) {
                    $insertAt = $position;
                    break;
                }
            }

            array_splice($keys, $insertAt, 0, [$key]);
            array_splice($headers, $insertAt, 0, [$additionalHeaders[$index]]);
        }

        $lines = [self::encodeRow($headers)];
        foreach ([[$currentKeys, $currentRows], [$additionalKeys, $additionalRows]] as [$sourceKeys, $rows]) {
            foreach ($rows as $row) {
                $values = array_combine($sourceKeys, $row);
                $lines[] = self::encodeRow(array_map(fn ($key) => $values[$key] ?? '', $keys));
            }
        }

        return [
            'csv' => "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n",
            'current_rows' => count($currentRows),
            'additional_rows' => count($additionalRows),
        ];
    }

    private static function parse(string $csv): array
    {
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $csv = substr($csv, 3);
        }

        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new RuntimeException('Unable to read CSV attachment.');
        }
        if (fwrite($stream, $csv) !== strlen($csv)) {
            fclose($stream);
            throw new RuntimeException('Unable to read CSV attachment.');
        }
        rewind($stream);
        $headers = fgetcsv($stream, 0, ',', '"', '');
        if ($headers === false || $headers === [null]) {
            fclose($stream);
            throw new UnexpectedValueException('CSV attachment is missing its header.');
        }

        $rows = [];
        while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
            if ($row === [null]) {
                continue;
            }
            if (count($row) !== count($headers)) {
                fclose($stream);
                throw new UnexpectedValueException('CSV attachment row does not match its header.');
            }
            $rows[] = $row;
        }
        fclose($stream);

        return [$headers, $rows];
    }

    private static function headerKeys(array $headers): array
    {
        $counts = [];
        return array_map(function ($header) use (&$counts) {
            $counts[$header] = ($counts[$header] ?? 0) + 1;
            return json_encode([$header, $counts[$header]], JSON_THROW_ON_ERROR);
        }, $headers);
    }

    private static function encodeRow(array $row): string
    {
        return implode(',', array_map(fn ($value) => '"' . str_replace('"', '""', $value) . '"', $row));
    }
}
