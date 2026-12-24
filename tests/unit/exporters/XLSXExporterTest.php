<?php declare(strict_types=1);

namespace hiqdev\yii2\export\tests\unit\exporters;

use hipanel\grid\ColspanColumn;
use hiqdev\hiart\ActiveDataProvider;
use hiqdev\higrid\GridView;
use hiqdev\yii2\export\exporters\XLSXExporter;
use PHPUnit\Framework\TestCase;
use Yii;
use ZipArchive;

final class XLSXExporterTest extends TestCase
{
    private string $path;
    private array $params;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'yii2-export-xlsx-');
        $this->params = Yii::$app->params;
    }

    protected function tearDown(): void
    {
        Yii::$app->params = $this->params;
        unlink($this->path);
    }

    public function testWorkbookKeepsReportPropertiesAndMergedHeader(): void
    {
        Yii::$app->params['organization.name'] = 'Example Org';
        $exporter = $this->makeExporter([
            ['attribute' => 'name', 'label' => 'Name'],
            [
                'class' => ColspanColumn::class,
                'label' => 'Traffic',
                'columns' => [
                    ['attribute' => 'in', 'label' => 'In'],
                    ['attribute' => 'out', 'label' => 'Out'],
                    ['attribute' => 'total', 'label' => 'Total'],
                ],
            ],
        ]);

        $exporter->exportToFile($this->path, [
            'data' => static fn() => yield from [
                ['Name', 'Traffic', '', ''],
                ['', 'In', 'Out', 'Total'],
            ],
        ]);

        $properties = $this->readFromWorkbook('docProps/core.xml');
        $this->assertStringContainsString('<dc:title>HiPanel Report</dc:title>', $properties);
        $this->assertStringContainsString('<dc:creator>Example Org</dc:creator>', $properties);
        $this->assertStringContainsString('<cp:lastModifiedBy>Example Org</cp:lastModifiedBy>', $properties);
        $this->assertStringContainsString(
            '<mergeCells count="1"><mergeCell ref="B1:D1"/></mergeCells>',
            $this->readFromWorkbook('xl/worksheets/sheet1.xml'),
        );
    }

    private function makeExporter(array $columns): XLSXExporter
    {
        $exporter = new XLSXExporter();
        $exporter->setDataProvider(new ActiveDataProvider());
        $exporter->setGridClassName(GridView::class);
        $exporter->setRepresentationColumns($columns);
        $exporter->initExportOptions();

        return $exporter;
    }

    private function readFromWorkbook(string $entry): string
    {
        $archive = new ZipArchive();
        $this->assertTrue($archive->open($this->path));
        $content = $archive->getFromName($entry);
        $archive->close();
        $this->assertIsString($content);

        return $content;
    }
}
