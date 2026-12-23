<?php declare(strict_types=1);

namespace hiqdev\yii2\export\tests\unit\exporters;

use hiqdev\yii2\export\exporters\TSVExporter;
use PHPUnit\Framework\TestCase;

final class TSVExporterTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'yii2-export-tsv-');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    public function testColumnsAreSeparatedByTabs(): void
    {
        $exporter = new TSVExporter();

        $exporter->exportToFile($this->path, [
            'data' => static fn() => yield from [['1', 'first'], ['2', 'second']],
        ]);

        $this->assertStringEndsWith("1\tfirst\n2\tsecond\n", file_get_contents($this->path));
    }
}
