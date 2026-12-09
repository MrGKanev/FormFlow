<?php

declare(strict_types=1);

namespace formflow\Tests;

use DOMDocument;
use formflow\ExportConfig;
use formflow\ExportWriter;
use PHPUnit\Framework\TestCase;

final class ExportWriterTest extends TestCase
{
    private function write(array $entries, array $options): array
    {
        $config = ExportConfig::normalize($options + ['fields' => ['name', 'value']]);
        $handle = fopen('php://temp', 'w+b');
        try {
            $summary = ExportWriter::write($handle, $entries, $config, '2026-12-09T12:00:00+00:00');
            rewind($handle);
            return [$summary, stream_get_contents($handle)];
        } finally {
            fclose($handle);
        }
    }

    public function testPrettyJsonWithAndWithoutMetadataAndEmptyRecords(): void
    {
        foreach ([true, false] as $metadata) {
            foreach ([[], [['name' => 'България', 'value' => null]]] as $entries) {
                [$summary, $content] = $this->write($entries, ['pretty' => true, 'metadata' => $metadata, 'timestamp' => true]);
                $data = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
                self::assertSame($entries, $metadata ? $data['entries'] : $data);
                self::assertSame(count($entries), $summary['count']);
                self::assertStringContainsString("\n", $content);
                if ($metadata) {
                    self::assertSame('2026-12-09T12:00:00+00:00', $data['exported_at']);
                }
            }
        }
    }

    public function testCsvQuotesAndNeutralizesSpreadsheetFormulas(): void
    {
        [$summary, $content] = $this->write([
            ['name' => '=HYPERLINK("secret")', 'value' => '  +SUM(1,2)'],
            ['name' => "line\nbreak", 'value' => false],
        ], ['format' => 'csv']);
        $handle = fopen('php://temp', 'w+b');
        fwrite($handle, $content);
        rewind($handle);
        self::assertSame(['name', 'value'], fgetcsv($handle, escape: ''));
        self::assertSame(['\'=HYPERLINK("secret")', "'  +SUM(1,2)"], fgetcsv($handle, escape: ''));
        self::assertSame(["line\nbreak", 'false'], fgetcsv($handle, escape: ''));
        fclose($handle);
        self::assertSame(2, $summary['count']);
    }

    public function testXmlEscapesContentAndRemovesInvalidXmlControls(): void
    {
        [$summary, $content] = $this->write([['name' => 'A & <B>', 'value' => "safe\x01text"], ['name' => null, 'value' => 42]], ['format' => 'xml', 'timestamp' => true]);
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($content));
        self::assertSame('A & <B>', $document->getElementsByTagName('field')->item(0)->textContent);
        self::assertSame('safetext', $document->getElementsByTagName('field')->item(1)->textContent);
        self::assertSame('true', $document->getElementsByTagName('field')->item(2)->getAttribute('null'));
        self::assertSame(2, $summary['count']);
    }
}
