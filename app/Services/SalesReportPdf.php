<?php

namespace App\Services;

use App\Support\ArabicText;
use Carbon\CarbonImmutable;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/** تقرير المبيعات على A4 بالعرض، بأرقام SalesReportService نفسها. */
final class SalesReportPdf
{
    /** حيث تقسم الصفحة HTML إلى أجزاء: جدول واحد بآلاف الصفوف يستهلك مئات الميغابايت. */
    private const SPLIT = '<!--split-->';

    /** صفوف كل جدول قبل أن يُقسم، كما في كشف الحساب. */
    public const ROWS_PER_TABLE = 150;

    private const NO_FIGURE = '—';

    public function __construct(private readonly SalesReportService $reports) {}

    public function render(array $report, string $userName): string
    {
        $html = view('pdf.sales-report', $this->sheet($report, $userName))->render();

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4-L',
            'default_font' => 'xbriyaz',
            'tempDir' => storage_path('app/mpdf'),
        ]);
        $mpdf->SetDirectionality('rtl');
        // عنوان القسم لا يبقى وحده أسفل صفحة وجدوله في التالية.
        $mpdf->use_kwt = true;
        $mpdf->SetTitle("تقرير المبيعات {$report['period']['from']} إلى {$report['period']['to']}");
        $mpdf->SetAuthor(config('store.name'));

        foreach (explode(self::SPLIT, $html) as $part) {
            $mpdf->WriteHTML($part);
        }

        return $mpdf->Output('', Destination::STRING_RETURN);
    }

    /** ما تعرضه الصفحة: نصوص جاهزة فقط، وكل خلية تمر في القالب على $typed. */
    private function sheet(array $report, string $userName): array
    {
        $summary = $report['summary'];
        $money = fn (int|float $amount) => CustomerStatementService::format($amount);
        $count = fn (int $number) => number_format($number);
        $currency = config('store.currency');

        $invoices = array_map($this->reports->invoice(...), $report['invoices']);

        return [
            'split' => self::SPLIT,
            'perTable' => self::ROWS_PER_TABLE,
            'store' => config('store'),
            'period' => $report['period'],
            'filters' => $report['filters'],
            'printedAt' => ArabicText::dateTime(now(config('store.timezone'))),
            'userName' => $userName,
            'figures' => [
                ['عدد الفواتير', $count($summary['invoices']), ''],
                ['القطع المباعة', $count($summary['pieces']), ''],
                ['الإجمالي قبل المرتجعات', $money($summary['gross']), $currency],
                ['المرتجعات', $money($summary['returned']), $currency],
                ['صافي المبيعات', $money($summary['net']), $currency],
                ['المقبوض', $money($summary['collected']), $currency],
                ['المتبقي ديناً', $money($summary['remaining']), $currency],
                ['متوسط الفاتورة', $money($summary['average']), $currency],
            ],
            'notes' => array_values(array_filter([
                $summary['in_delivery']['count']
                    ? 'قيد التوصيل: '.SalesReportService::invoices($summary['in_delivery']['count'])." بقيمة {$money($summary['in_delivery']['amount'])} {$currency}، وهي في الصافي ولم يُقبض ثمنها بعد."
                    : null,
                'لهم اسم: '.SalesReportService::invoices($summary['named']['count'])." بصافي {$money($summary['named']['net'])} {$currency}"
                    .' — بدون اسم: '.SalesReportService::invoices($summary['unnamed']['count'])." بصافي {$money($summary['unnamed']['net'])} {$currency}",
            ])),
            'types' => [
                'rows' => array_map(fn (array $type) => [
                    SalesReportService::SALE_TYPES[$type['type']],
                    $count($type['invoices']),
                    $money($type['net']),
                    $money($type['collected']),
                    $money($type['remaining']),
                ], $report['by_type']),
                'total' => ['الإجمالي', $count($summary['invoices']), $money($summary['net']), $money($summary['collected']), $money($summary['remaining'])],
            ],
            'customerColumns' => [
                ['العميل', 18, 'text'], ['الهاتف', 10, 'ref'], ['الصفة', 11, 'mid'], ['الفواتير', 6, 'num'],
                ['الإجمالي', 9, 'num'], ['المرتجعات', 8.5, 'num'], ['الصافي', 9, 'num'], ['المقبوض', 9, 'num'],
                ['المتبقي', 8.5, 'num'], ['آخر بيع', 7, 'ref'],
            ],
            'customers' => array_map(fn (array $group) => [
                'memo' => $group['kind'] === 'unnamed',
                'cells' => [
                    $group['name'] ?? SalesReportService::NAMELESS,
                    $group['phone'] ?? self::NO_FIGURE,
                    SalesReportService::KINDS[$group['kind']],
                    $count($group['invoices']),
                    $money($group['gross']),
                    $money($group['returned']),
                    $money($group['net']),
                    $money($group['collected']),
                    $money($group['remaining']),
                    $this->day($group['last_sale_at']),
                ],
            ], $report['customers']),
            'customerTotal' => [
                $count($summary['invoices']), $money($summary['gross']), $money($summary['returned']), $money($summary['net']),
                $money($summary['collected']), $money($summary['remaining']),
            ],
            'invoiceColumns' => [
                ['التاريخ', 12, 'when'], ['رقم الفاتورة', 8, 'ref'], ['النوع', 5.5, 'mid'], ['العميل', 13, 'text'],
                ['القطع', 4.5, 'num'], ['الإجمالي', 7.5, 'num'], ['المرتجع', 7, 'num'], ['الصافي', 7.5, 'num'],
                ['المقبوض', 7.5, 'num'], ['المتبقي', 7, 'num'], ['الحالة', 8, 'mid'], ['الدفع', 8.5, 'mid'],
            ],
            'invoices' => array_map(fn (array $invoice) => [
                'cells' => [
                    $this->time($invoice['created_at']),
                    $invoice['invoice_number'],
                    SalesReportService::SALE_TYPES[$invoice['sale_type']],
                    $invoice['customer']['name'] ?? SalesReportService::NAMELESS,
                    $count($invoice['pieces']),
                    $money($invoice['gross']),
                    $money($invoice['returned']),
                    $money($invoice['net']),
                    $money($invoice['collected']),
                    $money($invoice['remaining']),
                    SalesReportService::STATUSES[$invoice['status']],
                    SalesReportService::PAYMENT_STATUSES[$invoice['payment_status']] ?? self::NO_FIGURE,
                ],
            ], $invoices),
            'invoiceTotal' => [
                $count($summary['pieces']), $money($summary['gross']), $money($summary['returned']), $money($summary['net']),
                $money($summary['collected']), $money($summary['remaining']),
            ],
        ];
    }

    private function day(string $date): string
    {
        return CarbonImmutable::parse($date)->timezone(config('store.timezone'))->format('Y-m-d');
    }

    private function time(string $date): string
    {
        return ArabicText::dateTime(CarbonImmutable::parse($date)->timezone(config('store.timezone')));
    }
}
