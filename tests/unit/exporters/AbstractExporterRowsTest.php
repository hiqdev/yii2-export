<?php declare(strict_types=1);

namespace hiqdev\yii2\export\tests\unit\exporters;

use hiqdev\hiart\ActiveDataProvider;
use hiqdev\yii2\export\tests\fixtures\ExposedCsvExporter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Yii;

/**
 * Covers the parts of AbstractExporter that only depend on $this->grid
 * (built by initExportOptions() from a plain ActiveDataProvider + column
 * config), not on a live HiAPI connection: header/footer generation, row
 * compilation, and CSV-injection sanitization. generateBody() itself (the
 * HiAPI-backed part) is exercised indirectly by ExportStreamingSmokeTest via
 * the same Generator-based writer path, without needing a real API call.
 */
final class AbstractExporterRowsTest extends TestCase
{
    private function makeExporter(array $columns): ExposedCsvExporter
    {
        $exporter = new ExposedCsvExporter();

        $dataProvider = new ActiveDataProvider();
        $exporter->setDataProvider($dataProvider);
        $exporter->setGridClassName(\yii\grid\GridView::class);
        $exporter->setRepresentationColumns($columns);
        $exporter->initExportOptions();

        return $exporter;
    }

    public function testGenerateHeaderUsesColumnLabels(): void
    {
        $exporter = $this->makeExporter([
            ['attribute' => 'id', 'label' => 'ID'],
            ['attribute' => 'name', 'label' => 'Name'],
        ]);

        $this->assertSame(['ID', 'Name'], $exporter->generateHeaderPublic());
    }

    public function testCompileRowReadsAttributesFromModel(): void
    {
        $exporter = $this->makeExporter([
            ['attribute' => 'id', 'label' => 'ID'],
            ['attribute' => 'name', 'label' => 'Name'],
        ]);

        $model = ['id' => 42, 'name' => 'DTG1148'];

        $this->assertSame(['42', 'DTG1148'], $exporter->compileRowPublic($model, 42, 0));
    }

    public function testGenerateFooterIsEmptyByDefault(): void
    {
        $exporter = $this->makeExporter([
            ['attribute' => 'id', 'label' => 'ID'],
        ]);

        $this->assertSame([null], $exporter->generateFooterPublic());
    }

    public function testSanitizeRowStripsTagsAndCsvInjectionPrefix(): void
    {
        $exporter = $this->makeExporter([['attribute' => 'id', 'label' => 'ID']]);

        $this->assertSame('alert', $exporter->sanitizeRowPublic('<b>alert</b>'));
        $this->assertSame('SUM(A1:A9)', $exporter->sanitizeRowPublic('=SUM(A1:A9)'));
        $this->assertNull($exporter->sanitizeRowPublic(null));
        $this->assertNull($exporter->sanitizeRowPublic(''));
    }

    #[DataProvider('htmlValues')]
    public function testSanitizeRowTurnsHtmlIntoReadableText(string $html, string $text): void
    {
        $exporter = $this->makeExporter([['attribute' => 'id', 'label' => 'ID']]);

        $this->assertSame($text, $exporter->sanitizeRowPublic($html));
    }

    public static function htmlValues(): array
    {
        return [
            'blocks and breaks separate words' => ['<div>VIP client</div><div>call first<br>then mail</div>', 'VIP client call first then mail'],
            'inline tags do not'               => ['<b>12</b>34', '1234'],
            'a no-break space is a space'      => ["10&nbsp;servers\u{00A0}in total", '10 servers in total'],
            'a run of spaces is one space'     => ["one\n    two", 'one two'],
            'entities are decoded'             => ['R&amp;D &#8734;', 'R&D ∞'],
            'an escaped tag stays as text'     => ['a &lt;b&gt; c', 'a <b> c'],
            'an escaped formula is no formula' => ['&#61;SUM(A1:A9)', 'SUM(A1:A9)'],
            'an escaped @ is no formula'       => ['&#64;SUM(A1:A9)', "'@SUM(A1:A9)"],
            'an escaped minus is no formula'   => ['&#45;2+3+cmd|A0', "'-2+3+cmd|A0"],
            'a negative sum stays a number'    => ['-12,50', '-12,50'],
            'a negative sum with a currency'   => ['<b>-&euro;1 200.50</b>', '-€1 200.50'],
            'a negative sum and its currency'  => ['-12.50 USD', '-12.50 USD'],
            'a dash stays a dash'              => ['-', '-'],
            'zero is a value'                  => ['0', '0'],
            'less than is no tag'              => ['load <5% and < 3 days', 'load <5% and < 3 days'],
            'text in other alphabets'          => ['<p>Клиент&nbsp;платит</p><p>раз в квартал</p>', 'Клиент платит раз в квартал'],
        ];
    }
}
