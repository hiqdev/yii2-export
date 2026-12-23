<?php declare(strict_types=1);

namespace hiqdev\yii2\export\exporters;

use Exception;
use Generator;
use hipanel\grid\ColspanColumn;
use hipanel\hiart\hiapi\HiapiConnectionInterface;
use hipanel\hiart\QueryBuilder;
use hiqdev\hiart\ActiveDataProvider;
use hiqdev\hiart\guzzle\Request;
use hiqdev\yii2\export\models\ExportJob;
use hiqdev\yii2\menus\grid\MenuColumn;
use NumberFormatter;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Exception\InvalidArgumentException;
use OpenSpout\Common\Exception\IOException;
use OpenSpout\Writer\Exception\WriterNotOpenedException;
use OpenSpout\Writer\WriterInterface;
use Yii;
use yii\grid\ActionColumn;
use yii\grid\CheckboxColumn;
use yii\grid\Column;
use yii\grid\DataColumn;
use yii\grid\GridView;
use yii\i18n\Formatter;

abstract class AbstractExporter implements ExporterInterface
{
    use GridViewTrait;

    public ?GridView $grid = null;
    public bool $exportFooter = true;
    public int $batchSize = 500;
    public string $target;
    public ExportType $exportType;
    protected ?string $gridClassName = null;
    protected ActiveDataProvider $dataProvider;
    protected bool $hasColspanColumn = false;
    protected array $representationColumns = [];
    protected ?ExportJob $exportJob = null;

    public function __sleep(): array
    {
        $attributes = array_keys(get_object_vars($this));
        unset($attributes['grid'], $attributes['dataProvider']);

        return $attributes;
    }

    public function __wakeup(): void
    {
        $this->initExportOptions();
    }

    public function setDataProvider(ActiveDataProvider $dataProvider): void
    {
        $this->dataProvider = $dataProvider;
        $this->dataProvider->enableSynchronousCount();
        $this->dataProvider->pagination->pageSize = $this->batchSize;
    }

    public function setRepresentationColumns(array $representationColumns): void
    {
        $this->representationColumns = $representationColumns;
    }

    public function setGridClassName(?string $gridClassName): void
    {
        $this->gridClassName = $gridClassName;
    }

    public function initExportOptions(): void
    {
        $grid = $this->createGridView();
        $columns = [];
        foreach ($grid->columns as $column) {
            if ($column instanceof CheckboxColumn || $column instanceof ActionColumn || $column instanceof MenuColumn) {
                continue;
            }
            if ($column instanceof \hiqdev\higrid\DataColumn && !empty($column->exportedColumns)) {
                $fakeGrid = Yii::createObject([
                    'class' => get_class($grid),
                    'dataProvider' => $grid->dataProvider,
                    'columns' => $column->exportedColumns,
                ]);
                foreach ($fakeGrid->columns as $exportedColumn) {
                    $columns[] = $exportedColumn;
                }
            } else {
                $columns[] = $column;
            }
        }
        $grid->columns = $columns;
        $this->grid = $grid;
        $this->hasColspanColumn = array_filter($columns, static fn($column) => $column instanceof ColspanColumn) !== [];
    }

    abstract protected function getWriter(): ?WriterInterface;

    /**
     * Get default export sections
     *
     * @return array Array of section name => callable pairs
     */
    protected function getExportSections(): array
    {

        return array_filter([
            'header' => fn() => $this->generateHeader(),
            'colspan-sub-headers' => fn() => $this->hasColspanColumn ? $this->generateSubHeaders() : null,
            'body' => fn() => $this->generateBody(),
            'footer' => fn() => $this->generateFooter(),
        ]);
    }

    /**
     * Rows are flushed to the writer in chunks of this size instead of all at once,
     * so peak memory for a section stays bounded regardless of export size.
     */
    private const WRITE_CHUNK_SIZE = 500;

    /**
     * Export data to a file with flexible sections
     *
     * @param string $filePath Path to the output file
     * @param array|null $sections Array of section generators (callables). If null, uses getExportSections()
     * @throws IOException
     * @throws InvalidArgumentException
     * @throws WriterNotOpenedException
     */
    public function exportToFile(string $filePath, ?array $sections = null): void
    {
        $sections = $sections ?? $this->getExportSections();

        $writer = $this->getWriter();
        $writer->openToFile($filePath);

        foreach ($sections as $sectionGenerator) {
            $this->writeSection($writer, $sectionGenerator());
        }

        $this->beforeClose($writer);

        $writer->close();
    }

    /**
     * Writes one section's rows to the writer as they are produced instead of
     * buffering the whole export in memory first. A Generator (e.g. generateBody(),
     * or a custom $sections callable like DataExportAction's) is flushed in
     * WRITE_CHUNK_SIZE batches; a plain array is a single row (header/footer/
     * sub-headers all produce one row of column values, not a list of rows).
     */
    private function writeSection(WriterInterface $writer, $result): void
    {
        if ($result instanceof Generator) {
            $buffer = [];
            foreach ($result as $row) {
                if (empty($row)) {
                    continue;
                }
                $buffer[] = Row::fromValues($row);
                if (count($buffer) >= self::WRITE_CHUNK_SIZE) {
                    $writer->addRows($buffer);
                    $buffer = [];
                }
            }
            if (!empty($buffer)) {
                $writer->addRows($buffer);
            }

            return;
        }

        if (!is_array($result) || empty($result)) {
            return;
        }

        $writer->addRows([Row::fromValues($result)]);
    }

    protected function beforeClose(WriterInterface $writer): void
    {
        // Override this method to add additional logic before closing the writer
    }

    /**
     * Render file content
     */
    public function export(ExportJob $job): void
    {
        static::applyExportFormatting();
        $this->exportToFile($job->getSaver()->getFilePath());
    }

    /**
     * Generate the row array
     *
     * @return array|void
     */
    protected function generateHeader()
    {
        if (empty($this->grid->columns)) {
            return;
        }

        $rows = [];
        foreach ($this->grid->columns as $column) {
            /** @var Column $column */
            if (($column instanceof DataColumn)) {
                $head = $this->getColumnHeader($column);
            } else {
                $head = $column->header;
            }
            $rows[] = $this->sanitizeRow($head);
            if ($column instanceof ColspanColumn) {
                $rows = array_pad($rows, count($rows) + count($column->columns) - 1, '');
            }
        }

        return $rows;
    }

    private function generateSubHeaders(): array
    {
        $rows = [];
        foreach ($this->grid->columns as $column) {
            if (!($column instanceof ColspanColumn)) {
                $rows[] = '';
                continue;
            }
            foreach ($column->columns as $subColumn) {
                $rows[] = $this->sanitizeRow($subColumn['label']);
            }
        }

        return $rows;
    }

    /**
     * @return Generator<int, array> yields one compiled row at a time instead of
     *     collecting the whole export in memory, so exportToFile() can stream rows
     *     to the writer as they are produced.
     */
    private const int EXPORT_REQUEST_TIMEOUT = 120;

    protected function generateBody(): Generator
    {
        $connection = Yii::$container->get(HiapiConnectionInterface::class);
        if (empty($this->grid->columns)) {
            return;
        }

        $originalTimeout = $connection->config['timeout'] ?? null;
        $connection->config['timeout'] = self::EXPORT_REQUEST_TIMEOUT;
        try {
            yield from $this->generateBodyRows($connection);
        } finally {
            $connection->config['timeout'] = $originalTimeout;
        }
    }

    private function generateBodyRows($connection): Generator
    {
        $dp = $this->grid->dataProvider;
        if (!$dp instanceof ActiveDataProvider) {
            throw new Exception('DataProvider must be an instance of ActiveDataProvider');
        }
        $totalCount = $dp->getTotalCount();
        $job = $this->exportJob;
        $dp->pagination->setPageSize($this->batchSize);
        $dp->pagination->page = 0;
        $pageCount = ceil($totalCount / $this->batchSize);

        $allRequests = [];
        foreach (range(1, $pageCount) as $page) {
            $allRequests[] = $this->composeRequest($connection, $dp);
            $dp->pagination->page = $page;
            $dp->refresh(keepTotalCount: true);
        }
        $responses = [];
        $chunks = array_chunk($allRequests, 5, true);
        $job->setTaskName(Yii::t('hiqdev.export', 'Getting data from the DB'))->setTotal(count($chunks))->setUnit('reqs')->commit();
        foreach ($chunks as $requests) {
            foreach ($connection->sendPool($requests) as $response) {
                $responses[] = $response;
            }
            $job->increaseProgress()->commit();
        }
        $job->setTaskName(Yii::t('hiqdev.export', 'Generating a report'))->setTotal($dp->getTotalCount())->setUnit('rows')->commit();
        foreach ($responses as $response) {
            $data = $response->getData();
            $query = $response->getRequest()->getQuery();
            $models = $query->populate($data);
            foreach ($models as $index => $model) {
                yield $this->compileRow($model, $model->id, $index);
                $job->increaseProgress()->commitThrottled();
            }
        }
    }

    public function composeRequest($connection, $dataProvider): Request
    {
        $query = $dataProvider->prepareQuery();
        $query->from = $query->modelClass::tableName();
        $query->addAction('search');
        $query->addOption('batch', true);

        return new Request(new QueryBuilder($connection), $query);
    }

    protected function compileRow($model, $key, $index): array
    {
        $row = [];
        foreach ($this->grid->columns as $column) {
            if ($column instanceof ColspanColumn) {
                foreach ($column->columns as $subColumn) {
                    $subColumnInstance = Yii::createObject(['class' => DataColumn::class, ...$subColumn]);
                    $value = $this->getColumnValue($model, $key, $index, $subColumnInstance);
                    $row[] = is_string($value) ? $this->sanitizeRow($value) : $value;
                }
                continue;
            }
            $value = $this->getColumnValue($model, $key, $index, $column);
            $row[] = is_string($value) ? $this->sanitizeRow($value) : $value;
        }

        return $row;
    }

    protected function getColumnValue($model, $key, $index, Column $column): ?string
    {
        if ($column instanceof ActionColumn || $column instanceof CheckboxColumn) {
            return null;
        }
        $savedValue = $column->value;
        $hasExportedValue = @isset($column->exportedValue) && !empty($column->exportedValue);
        if ($hasExportedValue) {
            $column->value = $column->exportedValue;
            $column->content = $column->exportedValue;
        }
        if (method_exists($column, 'getDataCellValue') && !$hasExportedValue) {
            $cellValue = $column->getDataCellValue($model, $key, $index);
            $output = $this->grid->formatter->format($cellValue, $column->format);
        } else {
            $output = $column->renderDataCell($model, $key, $index);
        }
        $column->value = $savedValue;

        return is_string($output) || $output === null ? $output : (string)$output;
    }

    /**
     * generate a footer row array
     *
     * @return array|void
     */
    protected function generateFooter()
    {
        if (!$this->exportFooter) {
            return;
        }

        if (empty($this->grid->columns)) {
            return;
        }

        $rows = [];
        foreach ($this->grid->columns as $column) {
            /** @var Column $column */
            $rows[] = $column->footer !== '' ? $this->sanitizeRow($column->footer) : '';
        }

        return $rows;
    }

    protected function sanitizeRow(?string $value): ?string
    {
        if ($value !== null && $value !== '') {
            // `<` that opens no tag is text, strip_tags() would drop everything after it
            $value = preg_replace('~<(?![a-z/!?])~i', '&lt;', $value);
            // a line break or the edge of a block separates words, its tag must not glue them
            $value = preg_replace('~<(?:br|/?(?:div|p|li|dt|dd|tr|td|pre|blockquote|h[1-6]))\b~i', ' $0', $value);
            $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $value = trim(preg_replace('/\s+/', ' ', str_replace("\u{00A0}", ' ', $value)));

            return $this->escapeFormula(ltrim($value, '=+'));
        }

        return null;
    }

    /** A spreadsheet runs a text starting with `@` or `-` as a formula, unless it is a plain number or a lone dash. */
    private function escapeFormula(string $value): string
    {
        $isNumber = preg_match('~^-\s*(?:\p{Sc}\s*)?\d[\d\s.,]*(?:%|\p{Sc}|[a-z]{2,4})?$~iu', $value) === 1;

        return preg_match('~^(?:@|-.)~u', $value) === 1 && !$isNumber ? "'" . $value : $value;
    }

    public function setExportJob(?ExportJob $exportJob): void
    {
        $exportJob->mimeType = $this->getMimeType();
        $exportJob->extension = $this->getExportType()->value;
        $this->exportJob = $exportJob;
    }

    private function createGridView(): GridView
    {
        $dataProvider = $this->dataProvider;
        /** @var GridView $grid */
        $grid = Yii::createObject([
            'class' => $this->gridClassName,
            'dataProvider' => $dataProvider,
            'columns' => $this->representationColumns,
        ]);
        $grid->dataColumnClass = DataColumn::class;

        return $grid;
    }

    public static function applyExportFormatting(): Formatter
    {
        $formatter = Yii::$app->formatter;
        $formatter->currencyDecimalSeparator = ',';
        $formatter->decimalSeparator = ',';
        $formatter->thousandSeparator = '';
        $formatter->numberFormatterOptions = [
            NumberFormatter::MIN_FRACTION_DIGITS => 2,
            NumberFormatter::MAX_FRACTION_DIGITS => 2,
        ];

        return $formatter;
    }
}
