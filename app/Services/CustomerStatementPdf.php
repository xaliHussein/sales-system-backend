<?php

namespace App\Services;

use App\Support\ArabicText;
use Carbon\CarbonImmutable;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use Symfony\Component\HttpFoundation\HeaderUtils;

/** كشف حساب العميل على A4. الطباعة والتنزيل وملف واتساب هي هذا الملف نفسه. */
final class CustomerStatementPdf
{
    /** حيث تقسم الصفحة HTML إلى أجزاء: جدول واحد بآلاف الحركات يستهلك مئات الميغابايت. */
    private const SPLIT = '<!--split-->';

    private const NO_FIGURE = '—';

    /**
     * @param  array  $statement  من CustomerStatementService::statement()
     * @param  array{tab: string, date_from: ?string, date_to: ?string, payment_status: ?string}  $filters
     */
    public function render(array $statement, array $filters): string
    {
        $html = view('pdf.customer-statement', $this->sheet($statement, $filters))->render();

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'default_font' => 'xbriyaz',
            'tempDir' => storage_path('app/mpdf'),
        ]);
        $mpdf->SetDirectionality('rtl');
        $mpdf->SetTitle("كشف حساب {$statement['customer']['name']}");
        $mpdf->SetAuthor(config('store.name'));

        foreach (explode(self::SPLIT, $html) as $part) {
            $mpdf->WriteHTML($part);
        }

        return $mpdf->Output('', Destination::STRING_RETURN);
    }

    /** ترويسة Content-Disposition: الاسم العربي، ومعه بديل لاتيني للمتصفحات القديمة. */
    public function disposition(array $statement, array $filters): string
    {
        $tab = CustomerStatementService::TABS[$filters['tab']];
        $today = now(config('store.timezone'))->format('Y-m-d');
        $name = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F\x7F]/u', '-', "كشف حساب {$statement['customer']['name']} {$tab} {$today}");

        return HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_INLINE,
            "{$name}.pdf",
            "statement-{$filters['tab']}-{$today}.pdf",
        );
    }

    /** ما تعرضه الصفحة: نصوص جاهزة فقط. */
    private function sheet(array $statement, array $filters): array
    {
        $columns = $this->columns($statement, $filters['tab']);

        return [
            'split' => self::SPLIT,
            'store' => config('store'),
            'customer' => $statement['customer'],
            'summary' => $statement['summary'],
            'tab' => CustomerStatementService::TABS[$filters['tab']],
            'printedAt' => ArabicText::dateTime(now(config('store.timezone'))),
            'dateFrom' => $filters['date_from'],
            'dateTo' => $filters['date_to'],
            'paymentStatus' => CustomerStatementService::PAYMENT_STATUSES[$filters['payment_status']] ?? null,
            'note' => $statement['balance_note'],
            'hasOpening' => $statement['opening_balance'] !== null,
            'columns' => $columns,
            'rows' => array_map(fn (array $row) => [
                'memo' => ! $row['in_balance'],
                'cells' => array_map(fn (array $column) => $column['cell']($row), $columns),
            ], $statement['rows']),
        ];
    }

    /**
     * أعمدة كل تبويب من اليمين بعد «ت». في عمود المبلغ: total لصف «الإجمالي»، وopening لصف «رصيد أول المدة».
     */
    private function columns(array $statement, string $tab): array
    {
        $money = fn (int|float|null $amount) => $amount === null ? self::NO_FIGURE : CustomerStatementService::format($amount);
        $text = fn (string $title, float $width, string $class, callable $cell) => compact('title', 'width', 'class', 'cell');
        $figure = fn (string $title, float $width, string $key, int|float|null $total, int|float|null $opening = null) => [
            ...$text($title, $width, 'num', fn (array $row) => $money($row[$key])),
            'total' => $money($total),
            'opening' => $money($opening),
        ];
        $status = fn (array $row) => CustomerStatementService::PAYMENT_STATUSES[$row['payment_status']]
            ?? ($row['in_balance'] ? 'مُرجعة بالكامل' : 'قيد التوصيل');
        $totals = $statement['totals'];

        $columns = [
            $text('التاريخ', 12, 'ref', fn (array $row) => $this->day($row['date'])),
            $tab === 'returns'
                ? $text('نوع الفاتورة', 13, 'mid', fn (array $row) => CustomerStatementService::SALE_LABELS[$row['sale_type']])
                : $text('البيان', $tab === 'receipts' ? 17 : 12, 'mid', fn (array $row) => $row['label']),
            $text('رقم الفاتورة', 14, 'ref', fn (array $row) => $row['invoice_number']),
            ...match ($tab) {
                'all' => [
                    $figure('مدين', 12, 'debit', $totals['debit']),
                    $figure('دائن', 12, 'credit', $totals['credit']),
                    ...$statement['balance_available']
                        ? [$figure('الرصيد', 12, 'balance', $statement['closing_balance'], $statement['opening_balance'])]
                        : [],
                ],
                'sales' => [
                    $text('حالة الدفع', 13, 'mid', $status),
                    $figure('المبلغ', 13, 'amount', $totals['amount']),
                ],
                'receipts' => [$figure('المبلغ المقبوض', 15, 'amount', $totals['amount'])],
                'returns' => [
                    $figure('قيمة المرتجع', 13, 'amount', $totals['amount']),
                    $figure('المُعاد نقداً', 13, 'refund', $totals['refund']),
                ],
            },
        ];

        $columns[] = $text('الملاحظات', 95 - array_sum(array_column($columns, 'width')), 'notes', fn (array $row) => $tab === 'all' && ! $row['in_balance']
            ? "القيمة {$money($row['amount'])} ".config('store.currency').". {$row['notes']}"
            : $row['notes']);

        return $columns;
    }

    private function day(string $date): string
    {
        return CarbonImmutable::parse($date)->timezone(config('store.timezone'))->format('Y-m-d');
    }
}
