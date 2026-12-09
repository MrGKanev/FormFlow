<?php

declare(strict_types=1);

namespace formflow;

use RuntimeException;

final class ExportWriter
{
    /** @param resource $handle
     * @param iterable<array<string, mixed>> $entries
     * @param array<string, mixed> $config
     * @return array{count: int, content_checksum: string} */
    public static function write($handle, iterable $entries, array $config, string $timestamp): array
    {
        $format = $config['format'];
        $pretty = $config['pretty'];
        $metadata = $config['metadata'];
        $columns = array_map(static fn (string $field): string => $config['mapping'][$field] ?? $field, $config['fields']);
        if (($config['mode'] ?? 'full') === 'incremental') {
            $columns = ['_operation', '_id', '_cursor', '_base_cursor', ...$columns];
        }
        $hash = hash_init('sha256');
        // Timestamp is deliberately absent: it must never trigger a deployment by itself.
        hash_update($hash, json_encode([$format, $columns, $pretty, $metadata, $config['timestamp']], JSON_THROW_ON_ERROR));
        $write = static function (string $value) use ($handle): void {
            if (fwrite($handle, $value) !== strlen($value)) {
                throw new RuntimeException('Cannot write export file.');
            }
        };
        $xml = static fn (mixed $value): string => htmlspecialchars(
            (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) $value),
            ENT_QUOTES | ENT_XML1, 'UTF-8'
        );
        if ($format === 'json') {
            $write($metadata ? ($pretty ? "{\n  \"schema_version\": \"1.0\",\n  \"entries\": [\n" : '{"schema_version":"1.0","entries":[') : ($pretty ? "[\n" : '['));
        } elseif ($format === 'csv') {
            self::csv($handle, $columns);
        } elseif ($format === 'xml') {
            $write("<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<export><entries>");
        }
        $count = 0;
        foreach ($entries as $entry) {
            $json = json_encode((object) $entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            hash_update($hash, $json . "\n");
            if ($format === 'json') {
                if ($pretty) {
                    $json = json_encode((object) $entry, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $indent = $metadata ? '    ' : '  ';
                    $write(($count === 0 ? '' : ",\n") . $indent . str_replace("\n", "\n" . $indent, $json));
                } else {
                    $write(($count === 0 ? '' : ',') . $json);
                }
            } elseif ($format === 'jsonl') {
                $write($json . "\n");
            } elseif ($format === 'csv') {
                self::csv($handle, array_map(static fn (string $column): mixed => $entry[$column] ?? null, $columns));
            } else {
                $write('<entry>');
                foreach ($entry as $name => $value) {
                    $text = is_bool($value) ? ($value ? 'true' : 'false') : $value;
                    $write('<field name="' . $xml($name) . '"' . ($value === null ? ' null="true"' : ' type="' . get_debug_type($value) . '"') . '>' . $xml($text) . '</field>');
                }
                $write('</entry>');
            }
            $count++;
        }
        $meta = ['schema_version' => '1.0', 'total_records' => $count];
        if ($config['timestamp']) {
            $meta['exported_at'] = $timestamp;
        }
        if ($format === 'json') {
            if ($metadata) {
                $suffix = ($pretty ? "\n  ],\n  \"total_records\": " : '],"total_records":') . $count;
                if ($config['timestamp']) {
                    $suffix .= ($pretty ? ",\n  \"exported_at\": " : ',"exported_at":') . json_encode($timestamp, JSON_THROW_ON_ERROR);
                }
                $write($suffix . ($pretty ? "\n}\n" : "}\n"));
            } else {
                $write($pretty ? "\n]\n" : "]\n");
            }
        } elseif ($format === 'jsonl' && $metadata) {
            $write(json_encode(['_metadata' => $meta], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
        } elseif ($format === 'xml') {
            $write('</entries>');
            if ($metadata) {
                $write('<metadata>');
                foreach ($meta as $name => $value) {
                    $write('<' . $name . '>' . $xml($value) . '</' . $name . '>');
                }
                $write('</metadata>');
            }
            $write("</export>\n");
        }
        return ['count' => $count, 'content_checksum' => hash_final($hash)];
    }

    /** @param resource $handle
     * @param list<mixed> $values */
    private static function csv($handle, array $values): void
    {
        $values = array_map(static function (mixed $value): string {
            $text = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            return preg_match('/^[\x00-\x20]*[=+@-]|^[\t\r\n]/', $text) ? "'" . $text : $text;
        }, $values);
        if (fputcsv($handle, $values, ',', '"', '') === false) {
            throw new RuntimeException('Cannot write CSV export.');
        }
    }
}
