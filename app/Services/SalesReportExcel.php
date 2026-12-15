<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\File;
use RuntimeException;
use XMLWriter;
use ZipArchive;

/**
 * تقرير المبيعات ملف Excel (xlsx) بثلاث أوراق: الملخص، وحسب العميل، والفواتير. بأرقام SalesReportService نفسها.
 *
 * يُكتب الملف هنا مباشرة (XMLWriter داخل ZipArchive): مكتبة openspout 4.28 التي تعمل على PHP 8.2 تكتب صفة
 * «showZeroes» في الورقة المقلوبة من اليمين إلى اليسار، وهي ليست في مواصفة الملف، فترفضه برامج تقرؤه.
 *
 * - الصفوف تُكتب واحداً واحداً إلى ملف مؤقت لكل ورقة، فلا تُبنى الورقة في الذاكرة.
 * - كل نص خلية نصية (inlineStr)، ونص المستخدم بنمط «يبدأ بعلامة اقتباس» (quotePrefix)، فاسم مثل =HYPERLINK(…)
 *   يُعرض كما كُتب ولا يعمل معادلة، ولا حين يعدّل أحدهم الخلية في Excel.
 * - الأوقات أرقام Excel حقيقية بساعة بغداد، والمبالغ أرقام بفاصل الآلاف.
 */
final class SalesReportExcel
{
    public const MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** أقصى صفوف ورقة Excel، والحد الذي في المتحكم (50,000 فاتورة) أقل منه بكثير. */
    public const MAX_ROWS = 1048576;

    /** أرقام الأنماط في cellXfs من styles(). */
    private const PLAIN = 0;

    private const TITLE = 1;

    private const LABEL = 2;

    private const HEADER = 3;

    private const COUNT = 4;

    private const MONEY = 5;

    private const DATE = 6;

    private const TOTAL = 7;

    private const TOTAL_COUNT = 8;

    private const TOTAL_MONEY = 9;

    private const MEMO = 10;

    private const MEMO_COUNT = 11;

    private const MEMO_MONEY = 12;

    private const MEMO_DATE = 13;

    /** نص كتبه مستخدم. */
    private const TYPED = 14;

    private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const RELATIONSHIPS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** @var list<string> ملفات مؤقتة تُحذف في النهاية */
    private array $temporary = [];

    private XMLWriter $xml;

    /** الورقة التي تُكتب الآن، وآخر صف كُتب فيها. */
    private string $sheet = '';

    private int $row = 0;

    public function __construct(private readonly SalesReportService $reports) {}

    public function render(array $report, string $userName): string
    {
        $folder = storage_path('app/xlsx');
        File::ensureDirectoryExists($folder);

        try {
            $sheets = [
                ['الملخص', $this->summary($folder, $report, $userName), null],
                ['حسب العميل', ...$this->customers($folder, $report)],
                ['الفواتير', ...$this->invoices($folder, $report)],
            ];

            $path = $this->temporaryFile($folder);
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException("تعذّر إنشاء ملف Excel في {$folder}");
            }
            $zip->addFromString('[Content_Types].xml', $this->contentTypes(count($sheets)));
            $zip->addFromString('_rels/.rels', $this->rootRelationships());
            $zip->addFromString('docProps/core.xml', $this->properties($report));
            $zip->addFromString('xl/workbook.xml', $this->workbook($sheets));
            $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRelationships(count($sheets)));
            $zip->addFromString('xl/styles.xml', $this->styles($report['whole']));
            foreach ($sheets as $i => [, $sheet]) {
                $zip->addFile($sheet, 'xl/worksheets/sheet'.($i + 1).'.xml');
            }
            if (! $zip->close()) {
                throw new RuntimeException('تعذّرت كتابة ملف Excel');
            }

            return File::get($path);
        } finally {
            // يُغلق ملف الورقة المفتوح والملف المضغوط إن توقف شيء في منتصفهما، وإلا بقيت الملفات على Windows.
            unset($this->xml, $zip);
            File::delete($this->temporary);
            $this->temporary = [];
        }
    }

    // ---------------------------------------------------------------- الأوراق

    private function summary(string $folder, array $report, string $userName): string
    {
        $summary = $report['summary'];
        $period = $report['period'];
        $filters = implode(' · ', array_map(fn (array $filter) => "{$filter[0]}: {$filter[1]}", $report['filters'])) ?: 'كل المبيعات';

        $this->startSheet($folder, [26, 22, 16, 16, 16], frozen: false, selected: true);
        $this->writeRow([['s', 'تقرير المبيعات', self::TITLE]]);
        $this->writeRow([['s', 'المحل', self::LABEL], ['s', (string) config('store.name')]]);
        $this->writeRow([['s', 'الفترة', self::LABEL], ['s', "من {$period['from']} إلى {$period['to']} (".SalesReportService::days($period['days']).')']]);
        $this->writeRow([['s', 'الفلاتر', self::LABEL], ['s', $filters, self::TYPED]]);
        $this->writeRow([['s', 'أُنشئ في', self::LABEL], ['d', now()->getTimestamp(), self::DATE]]);
        $this->writeRow([['s', 'المستخدم', self::LABEL], ['s', $userName, self::TYPED]]);
        $this->writeRow([]);

        $this->writeRow($this->header(['البند', 'القيمة']));
        foreach ([
            ['عدد الفواتير', $summary['invoices'], self::COUNT],
            ['القطع المباعة', $summary['pieces'], self::COUNT],
            ['الإجمالي قبل المرتجعات', $summary['gross'], self::MONEY],
            ['المرتجعات', $summary['returned'], self::MONEY],
            ['صافي المبيعات', $summary['net'], self::MONEY],
            ['المقبوض', $summary['collected'], self::MONEY],
            ['المتبقي ديناً', $summary['remaining'], self::MONEY],
            ['متوسط الفاتورة', $summary['average'], self::MONEY],
            ['فواتير قيد التوصيل', $summary['in_delivery']['count'], self::COUNT],
            ['قيمة ما هو قيد التوصيل', $summary['in_delivery']['amount'], self::MONEY],
            ['فواتير لها اسم', $summary['named']['count'], self::COUNT],
            ['صافي الفواتير التي لها اسم', $summary['named']['net'], self::MONEY],
            ['فواتير بدون اسم', $summary['unnamed']['count'], self::COUNT],
            ['صافي الفواتير بدون اسم', $summary['unnamed']['net'], self::MONEY],
        ] as [$label, $value, $style]) {
            $this->writeRow([['s', $label], ['n', $value, $style]]);
        }
        $this->writeRow([]);

        $this->writeRow($this->header(['النوع', 'الفواتير', 'الصافي', 'المقبوض', 'المتبقي']));
        foreach ($report['by_type'] as $type) {
            $this->writeRow([
                ['s', SalesReportService::SALE_TYPES[$type['type']]],
                ['n', $type['invoices'], self::COUNT],
                ['n', $type['net'], self::MONEY],
                ['n', $type['collected'], self::MONEY],
                ['n', $type['remaining'], self::MONEY],
            ]);
        }
        $this->writeRow([
            ['s', 'الإجمالي', self::TOTAL],
            ['n', $summary['invoices'], self::TOTAL_COUNT],
            ['n', $summary['net'], self::TOTAL_MONEY],
            ['n', $summary['collected'], self::TOTAL_MONEY],
            ['n', $summary['remaining'], self::TOTAL_MONEY],
        ]);

        return $this->endSheet(null);
    }

    /** @return array{0: string, 1: string} الملف، ومدى الفلتر */
    private function customers(string $folder, array $report): array
    {
        $columns = [
            'العميل' => 28, 'الهاتف' => 15, 'الصفة' => 20, 'عدد الفواتير' => 12, 'الإجمالي' => 15,
            'المرتجعات' => 14, 'الصافي' => 15, 'المقبوض' => 15, 'المتبقي' => 14, 'آخر بيع' => 17,
        ];

        $this->startSheet($folder, array_values($columns));
        $this->writeRow($this->header(array_keys($columns)));
        foreach ($report['customers'] as $group) {
            $memo = $group['kind'] === 'unnamed';
            $money = $memo ? self::MEMO_MONEY : self::MONEY;
            $this->writeRow([
                $memo ? ['s', SalesReportService::NAMELESS, self::MEMO] : ['s', $group['name'], self::TYPED],
                ['s', $group['phone'], $memo ? self::MEMO : self::TYPED],
                ['s', SalesReportService::KINDS[$group['kind']], $memo ? self::MEMO : self::PLAIN],
                ['n', $group['invoices'], $memo ? self::MEMO_COUNT : self::COUNT],
                ['n', $group['gross'], $money],
                ['n', $group['returned'], $money],
                ['n', $group['net'], $money],
                ['n', $group['collected'], $money],
                ['n', $group['remaining'], $money],
                ['d', CarbonImmutable::parse($group['last_sale_at'])->getTimestamp(), $memo ? self::MEMO_DATE : self::DATE],
            ]);
        }
        $filter = $this->range(count($columns), $this->row);

        $summary = $report['summary'];
        $this->writeRow([
            ['s', 'الإجمالي', self::TOTAL], [null, null, self::TOTAL], [null, null, self::TOTAL],
            ['n', $summary['invoices'], self::TOTAL_COUNT],
            ...$this->totals($summary),
            [null, null, self::TOTAL],
        ]);

        return [$this->endSheet($filter), $filter];
    }

    /** @return array{0: string, 1: string} الملف، ومدى الفلتر */
    private function invoices(string $folder, array $report): array
    {
        $columns = [
            'التاريخ' => 17, 'رقم الفاتورة' => 14, 'النوع' => 9, 'العميل' => 26, 'الهاتف' => 15, 'الأسطر' => 8,
            'القطع' => 8, 'الإجمالي' => 14, 'المرتجع' => 13, 'الصافي' => 14, 'المقبوض' => 14, 'المتبقي' => 13,
            'الحالة' => 15, 'حالة الدفع' => 15,
        ];

        $this->startSheet($folder, array_values($columns));
        $this->writeRow($this->header(array_keys($columns)));
        foreach ($report['invoices'] as $row) {
            $invoice = $this->reports->invoice($row);
            $customer = $invoice['customer'];
            $this->writeRow([
                ['d', $row['at'], self::DATE],
                ['s', $invoice['invoice_number'], self::TYPED],
                ['s', SalesReportService::SALE_TYPES[$invoice['sale_type']]],
                $customer ? ['s', $customer['name'], self::TYPED] : ['s', SalesReportService::NAMELESS, self::MEMO],
                ['s', $customer['phone'] ?? null, self::TYPED],
                ['n', $invoice['lines'], self::COUNT],
                ['n', $invoice['pieces'], self::COUNT],
                ['n', $invoice['gross'], self::MONEY],
                ['n', $invoice['returned'], self::MONEY],
                ['n', $invoice['net'], self::MONEY],
                ['n', $invoice['collected'], self::MONEY],
                ['n', $invoice['remaining'], self::MONEY],
                ['s', SalesReportService::STATUSES[$invoice['status']]],
                ['s', SalesReportService::PAYMENT_STATUSES[$invoice['payment_status']] ?? '—'],
            ]);
        }
        $filter = $this->range(count($columns), $this->row);

        $summary = $report['summary'];
        $this->writeRow([
            ['s', 'الإجمالي', self::TOTAL],
            ...array_fill(0, 5, [null, null, self::TOTAL]),
            ['n', $summary['pieces'], self::TOTAL_COUNT],
            ...$this->totals($summary),
            [null, null, self::TOTAL],
            [null, null, self::TOTAL],
        ]);

        return [$this->endSheet($filter), $filter];
    }

    private function header(array $titles): array
    {
        return array_map(fn (string $title) => ['s', $title, self::HEADER], $titles);
    }

    private function totals(array $summary): array
    {
        return array_map(fn (string $field) => ['n', $summary[$field], self::TOTAL_MONEY], ['gross', 'returned', 'net', 'collected', 'remaining']);
    }

    // ---------------------------------------------------------------- كتابة الورقة

    /** ورقة من اليمين إلى اليسار بعرض أعمدتها، وصف عناوينها ثابت عند التمرير. */
    private function startSheet(string $folder, array $widths, bool $frozen = true, bool $selected = false): void
    {
        $this->sheet = $this->temporaryFile($folder);
        $this->xml = new XMLWriter;
        $this->xml->openUri($this->sheet);
        $this->xml->startDocument('1.0', 'UTF-8', 'yes');
        $this->xml->startElement('worksheet');
        $this->xml->writeAttribute('xmlns', self::MAIN);
        $this->xml->writeAttribute('xmlns:r', self::RELATIONSHIPS);

        $this->xml->startElement('sheetViews');
        $this->xml->startElement('sheetView');
        $this->xml->writeAttribute('rightToLeft', '1');
        if ($selected) {
            $this->xml->writeAttribute('tabSelected', '1');
        }
        $this->xml->writeAttribute('workbookViewId', '0');
        if ($frozen) {
            $this->element('pane', ['ySplit' => '1', 'topLeftCell' => 'A2', 'activePane' => 'bottomLeft', 'state' => 'frozen']);
            $this->element('selection', ['pane' => 'bottomLeft', 'activeCell' => 'A2', 'sqref' => 'A2']);
        }
        $this->xml->endElement();
        $this->xml->endElement();

        $this->xml->startElement('cols');
        foreach ($widths as $i => $width) {
            $this->element('col', ['min' => $i + 1, 'max' => $i + 1, 'width' => $width, 'customWidth' => '1']);
        }
        $this->xml->endElement();

        $this->xml->startElement('sheetData');
        $this->row = 0;
    }

    /**
     * صف من خلايا [النوع، القيمة، النمط]: s نص، n رقم، d وقت (طابع زمني)، null خلية فارغة بنمطها.
     */
    private function writeRow(array $cells): void
    {
        $this->row++;
        if ($this->row > self::MAX_ROWS) {
            throw new RuntimeException('عدد الصفوف أكبر مما تحمله ورقة Excel');
        }

        $this->xml->startElement('row');
        $this->xml->writeAttribute('r', (string) $this->row);
        foreach ($cells as $column => $cell) {
            [$type, $value, $style] = $cell + [null, null, self::PLAIN];
            if ($type === 's' && ($value === null || $value === '')) {
                $type = null;
            }

            $this->xml->startElement('c');
            $this->xml->writeAttribute('r', self::column($column).$this->row);
            $this->xml->writeAttribute('s', (string) $style);
            match ($type) {
                's' => $this->text($value),
                'n' => $this->xml->writeElement('v', self::number($value)),
                'd' => $this->xml->writeElement('v', self::serial($value)),
                default => null,
            };
            $this->xml->endElement();
        }
        $this->xml->endElement();

        // الصفوف إلى القرص كل حين، فلا يكبر ما في الذاكرة مع آلاف الفواتير.
        if ($this->row % 500 === 0) {
            $this->xml->flush();
        }
    }

    private function text(string $value): void
    {
        $this->xml->writeAttribute('t', 'inlineStr');
        $this->xml->startElement('is');
        $this->xml->startElement('t');
        $this->xml->writeAttribute('xml:space', 'preserve');
        // XML لا يقبل محارف التحكم، وExcel لا يقبل في الخلية أكثر من 32,767 حرفاً.
        $this->xml->text(mb_substr((string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_scrub($value)), 0, 32767));
        $this->xml->endElement();
        $this->xml->endElement();
    }

    private function endSheet(?string $filter): string
    {
        $this->xml->endElement();
        if ($filter !== null) {
            $this->element('autoFilter', ['ref' => $filter]);
        }
        $this->element('pageMargins', ['left' => '0.5', 'right' => '0.5', 'top' => '0.75', 'bottom' => '0.75', 'header' => '0.3', 'footer' => '0.3']);
        $this->xml->endElement();
        $this->xml->endDocument();
        $this->xml->flush();

        return $this->sheet;
    }

    /** الفلتر على العناوين والبيانات. صف الإجمالي بعدها خارجه، فلا يُفرز معها. */
    private function range(int $columns, int $lastRow): string
    {
        return 'A1:'.self::column($columns - 1).max(1, $lastRow);
    }

    private function element(string $name, array $attributes): void
    {
        $this->xml->startElement($name);
        foreach ($attributes as $attribute => $value) {
            $this->xml->writeAttribute($attribute, (string) $value);
        }
        $this->xml->endElement();
    }

    // ---------------------------------------------------------------- أجزاء الملف الصغيرة

    private function contentTypes(int $sheets): string
    {
        $overrides = [
            '/xl/workbook.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml',
            '/xl/styles.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml',
            '/docProps/core.xml' => 'application/vnd.openxmlformats-package.core-properties+xml',
        ];
        for ($i = 1; $i <= $sheets; $i++) {
            $overrides["/xl/worksheets/sheet{$i}.xml"] = 'application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml';
        }

        return $this->document('Types', 'http://schemas.openxmlformats.org/package/2006/content-types', function () use ($overrides) {
            $this->element('Default', ['Extension' => 'rels', 'ContentType' => 'application/vnd.openxmlformats-package.relationships+xml']);
            $this->element('Default', ['Extension' => 'xml', 'ContentType' => 'application/xml']);
            foreach ($overrides as $part => $type) {
                $this->element('Override', ['PartName' => $part, 'ContentType' => $type]);
            }
        });
    }

    private function rootRelationships(): string
    {
        return $this->relationships([
            'rId1' => ['http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument', 'xl/workbook.xml'],
            'rId2' => ['http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties', 'docProps/core.xml'],
        ]);
    }

    private function workbookRelationships(int $sheets): string
    {
        $relationships = [];
        for ($i = 1; $i <= $sheets; $i++) {
            $relationships["rId{$i}"] = [self::RELATIONSHIPS.'/worksheet', "worksheets/sheet{$i}.xml"];
        }
        $relationships['rId'.($sheets + 1)] = [self::RELATIONSHIPS.'/styles', 'styles.xml'];

        return $this->relationships($relationships);
    }

    private function relationships(array $relationships): string
    {
        return $this->document('Relationships', 'http://schemas.openxmlformats.org/package/2006/relationships', function () use ($relationships) {
            foreach ($relationships as $id => [$type, $target]) {
                $this->element('Relationship', ['Id' => $id, 'Type' => $type, 'Target' => $target]);
            }
        });
    }

    private function properties(array $report): string
    {
        $now = now()->utc()->format('Y-m-d\TH:i:s\Z');

        return $this->document('cp:coreProperties', 'http://schemas.openxmlformats.org/package/2006/metadata/core-properties', function () use ($report, $now) {
            $this->xml->writeAttribute('xmlns:dc', 'http://purl.org/dc/elements/1.1/');
            $this->xml->writeAttribute('xmlns:dcterms', 'http://purl.org/dc/terms/');
            $this->xml->writeAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
            $this->xml->writeElement('dc:title', "تقرير المبيعات {$report['period']['from']} إلى {$report['period']['to']}");
            $this->xml->writeElement('dc:creator', (string) config('store.name'));
            $this->xml->writeElement('dc:language', 'ar-IQ');
            foreach (['dcterms:created', 'dcterms:modified'] as $name) {
                $this->xml->startElement($name);
                $this->xml->writeAttribute('xsi:type', 'dcterms:W3CDTF');
                $this->xml->text($now);
                $this->xml->endElement();
            }
        }, 'xmlns:cp');
    }

    /** @param  list<array{0: string, 1: string, 2: ?string}>  $sheets  [الاسم، الملف، مدى الفلتر] */
    private function workbook(array $sheets): string
    {
        return $this->document('workbook', self::MAIN, function () use ($sheets) {
            $this->xml->writeAttribute('xmlns:r', self::RELATIONSHIPS);
            $this->xml->startElement('bookViews');
            $this->element('workbookView', ['activeTab' => '0']);
            $this->xml->endElement();

            $this->xml->startElement('sheets');
            foreach ($sheets as $i => [$name]) {
                $this->element('sheet', ['name' => $name, 'sheetId' => $i + 1, 'r:id' => 'rId'.($i + 1)]);
            }
            $this->xml->endElement();

            // اسم الفلتر الذي يكتبه Excel نفسه لكل ورقة فيها فلتر.
            $this->xml->startElement('definedNames');
            foreach ($sheets as $i => [$name, , $filter]) {
                if ($filter !== null) {
                    $this->xml->startElement('definedName');
                    $this->xml->writeAttribute('name', '_xlnm._FilterDatabase');
                    $this->xml->writeAttribute('localSheetId', (string) $i);
                    $this->xml->writeAttribute('hidden', '1');
                    $this->xml->text("'{$name}'!".preg_replace('/([A-Z]+)(\d+)/', '\$$1\$$2', $filter));
                    $this->xml->endElement();
                }
            }
            $this->xml->endElement();
        });
    }

    /** الخطوط والتعبئة والحدود، ثم الأنماط بترتيب الثوابت في أعلى الصنف. */
    private function styles(bool $wholeDinars): string
    {
        // أرقام Excel الجاهزة: 3 = ‎#,##0 و4 = ‎#,##0.00، و164 تنسيقنا للوقت.
        $money = $wholeDinars ? 3 : 4;
        $xfs = [
            self::PLAIN => [0, 0, 0, 0],
            self::TITLE => [0, 1, 0, 0],
            self::LABEL => [0, 2, 0, 0],
            self::HEADER => [0, 3, 2, 1],
            self::COUNT => [3, 0, 0, 0],
            self::MONEY => [$money, 0, 0, 0],
            self::DATE => [164, 0, 0, 0],
            self::TOTAL => [0, 3, 3, 0],
            self::TOTAL_COUNT => [3, 3, 3, 0],
            self::TOTAL_MONEY => [$money, 3, 3, 0],
            self::MEMO => [0, 2, 4, 0],
            self::MEMO_COUNT => [3, 2, 4, 0],
            self::MEMO_MONEY => [$money, 2, 4, 0],
            self::MEMO_DATE => [164, 2, 4, 0],
            self::TYPED => [0, 0, 0, 0, true],
        ];
        ksort($xfs);

        return $this->document('styleSheet', self::MAIN, function () use ($xfs) {
            $this->xml->startElement('numFmts');
            $this->xml->writeAttribute('count', '1');
            $this->element('numFmt', ['numFmtId' => '164', 'formatCode' => 'yyyy-mm-dd hh:mm']);
            $this->xml->endElement();

            $fonts = [[], ['b' => true, 'sz' => 14, 'color' => 'FF4A3A9E'], ['color' => 'FF64607D'], ['b' => true]];
            $this->xml->startElement('fonts');
            $this->xml->writeAttribute('count', (string) count($fonts));
            foreach ($fonts as $font) {
                $this->xml->startElement('font');
                if ($font['b'] ?? false) {
                    $this->element('b', []);
                }
                $this->element('sz', ['val' => $font['sz'] ?? 11]);
                $this->element('color', ['rgb' => $font['color'] ?? 'FF1A1A2E']);
                $this->element('name', ['val' => 'Arial']);
                $this->element('family', ['val' => '2']);
                $this->xml->endElement();
            }
            $this->xml->endElement();

            $fills = ['none', 'gray125', 'FFECE9F8', 'FFF1EFF9', 'FFF6F5F9'];
            $this->xml->startElement('fills');
            $this->xml->writeAttribute('count', (string) count($fills));
            foreach ($fills as $fill) {
                $this->xml->startElement('fill');
                $this->xml->startElement('patternFill');
                if (strlen($fill) === 8) {
                    $this->xml->writeAttribute('patternType', 'solid');
                    $this->element('fgColor', ['rgb' => $fill]);
                    $this->element('bgColor', ['indexed' => '64']);
                } else {
                    $this->xml->writeAttribute('patternType', $fill);
                }
                $this->xml->endElement();
                $this->xml->endElement();
            }
            $this->xml->endElement();

            $this->xml->startElement('borders');
            $this->xml->writeAttribute('count', '2');
            foreach ([false, true] as $line) {
                $this->xml->startElement('border');
                foreach (['left', 'right', 'top', 'bottom', 'diagonal'] as $side) {
                    $this->xml->startElement($side);
                    if ($line && $side === 'bottom') {
                        $this->xml->writeAttribute('style', 'thin');
                        $this->element('color', ['rgb' => 'FFC9C3E6']);
                    }
                    $this->xml->endElement();
                }
                $this->xml->endElement();
            }
            $this->xml->endElement();

            $this->xml->startElement('cellStyleXfs');
            $this->xml->writeAttribute('count', '1');
            $this->element('xf', ['numFmtId' => '0', 'fontId' => '0', 'fillId' => '0', 'borderId' => '0']);
            $this->xml->endElement();

            $this->xml->startElement('cellXfs');
            $this->xml->writeAttribute('count', (string) count($xfs));
            foreach ($xfs as $xf) {
                [$format, $font, $fill, $border, $quoted] = $xf + [4 => false];
                $this->element('xf', [
                    'numFmtId' => $format, 'fontId' => $font, 'fillId' => $fill, 'borderId' => $border, 'xfId' => '0',
                    'applyNumberFormat' => $format ? '1' : '0', 'applyFont' => $font ? '1' : '0',
                    'applyFill' => $fill ? '1' : '0', 'applyBorder' => $border ? '1' : '0',
                    ...$quoted ? ['quotePrefix' => '1'] : [],
                ]);
            }
            $this->xml->endElement();

            $this->xml->startElement('cellStyles');
            $this->xml->writeAttribute('count', '1');
            $this->element('cellStyle', ['name' => 'Normal', 'xfId' => '0', 'builtinId' => '0']);
            $this->xml->endElement();
        });
    }

    /** جزء XML صغير في الذاكرة. */
    private function document(string $root, string $namespace, callable $body, string $namespaceAttribute = 'xmlns'): string
    {
        $this->xml = new XMLWriter;
        $this->xml->openMemory();
        $this->xml->startDocument('1.0', 'UTF-8', 'yes');
        $this->xml->startElement($root);
        $this->xml->writeAttribute($namespaceAttribute, $namespace);
        $body();
        $this->xml->endElement();
        $this->xml->endDocument();

        return $this->xml->outputMemory();
    }

    private function temporaryFile(string $folder): string
    {
        $path = tempnam($folder, 'report');
        if ($path === false) {
            throw new RuntimeException("تعذّر إنشاء ملف مؤقت في {$folder}");
        }

        return $this->temporary[] = $path;
    }

    // ---------------------------------------------------------------- القيم

    /** A، B، … Z، AA… من رقم العمود (من الصفر). */
    private static function column(int $index): string
    {
        $letters = '';
        for ($index++; $index > 0; $index = intdiv($index - 1, 26)) {
            $letters = chr(65 + ($index - 1) % 26).$letters;
        }

        return $letters;
    }

    private static function number(int|float $value): string
    {
        return is_int($value) ? (string) $value : rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /** وقت Excel: أيام منذ 1899-12-30 بساعة بغداد، والكسر جزء من اليوم. */
    private static function serial(int $timestamp): string
    {
        static $zone;
        $zone ??= new DateTimeZone(config('store.timezone'));
        $local = $timestamp + $zone->getOffset(new DateTimeImmutable("@{$timestamp}"));

        return number_format($local / 86400 + 25569, 10, '.', '');
    }
}
