<?php

namespace App\Services;

use App\Models\CustomerPaymentHistories;
use App\Models\DebtorUsers;
use App\Models\PaymentDate;
use App\Models\Sale_items;
use App\Models\SaleReturn;
use App\Models\Sales;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * كشف حساب العميل: فواتيره ودفعاته ومرتجعاته بترتيب الزمن، ومعها الرصيد بعد كل حركة.
 *
 * مدين = ما يزيد دينه (قيمة الفاتورة، والنقد المُعاد إليه)، ودائن = ما ينقصه (ما دفعه، وقيمة ما أرجعه).
 * الرصيد يُحسب على الحساب كله، والفلاتر والصفحات تختار ما يُعرض فقط. ولا يظهر عمود الرصيد إلا إذا انتهت
 * الحركات إلى الرصيد المسجّل للعميل تماماً، وإلا ذُكر السبب في balance_note.
 *
 * المبالغ هنا أعداد صحيحة (المبلغ × 100) كي لا تترك الكسور العشرية فرقاً في الجمع أو المقارنة.
 */
final class CustomerStatementService
{
    public const TABS = [
        'all' => 'الكل',
        'sales' => 'المبيعات',
        'receipts' => 'قبض',
        'returns' => 'المرتجعات',
    ];

    public const PAYMENT_STATUSES = [
        'paid' => 'مدفوعة',
        'partially_paid' => 'مدفوعة جزئياً',
        'unpaid' => 'غير مدفوعة',
    ];

    public const SALE_LABELS = [
        Sales::CASH => 'فاتورة نقد',
        Sales::CREDIT => 'فاتورة آجل',
        Sales::DELIVERY => 'فاتورة توصيل',
    ];

    private const IN_DELIVERY_NOTE = 'قيد التوصيل — خارج الرصيد حتى التسليم';

    /** ترتيب الحركات التي في الثانية نفسها. */
    private const RANK = ['sale' => 0, 'payment' => 1, 'return' => 2];

    /**
     * الكشف بكل حركاته بعد الفلاتر، من الأقدم إلى الأحدث. يعيد null إن لم يوجد العميل.
     *
     * @param  array{tab: string, date_from: ?string, date_to: ?string, payment_status: ?string}  $filters
     */
    public function statement(string $customerId, array $filters): ?array
    {
        // معاملة واحدة، فتُقرأ الحركات والرصيد المسجّل من اللحظة نفسها حتى لو سُجّلت دفعة أثناء القراءة.
        [$customer, $ledger] = DB::transaction(function () use ($customerId) {
            $customer = DebtorUsers::find($customerId);

            return [$customer, $customer ? $this->ledger($customer->id) : []];
        });

        if (! $customer) {
            return null;
        }

        $tab = $filters['tab'];
        $status = in_array($tab, ['all', 'sales'], true) ? $filters['payment_status'] : null;
        $from = $filters['date_from'] ? $this->dayStart($filters['date_from'])->getTimestamp() : null;
        $to = $filters['date_to'] ? $this->dayStart($filters['date_to'])->addDay()->getTimestamp() : null;

        $closing = self::cents($customer->remaining_amount);
        $difference = $closing - ($ledger ? end($ledger)['balance'] : 0);
        $available = $tab === 'all' && $status === null && $difference === 0;

        $opening = 0;
        foreach ($ledger as $row) {
            if ($from === null || $row['at'] >= $from) {
                break;
            }
            $opening = $row['balance'];
        }

        $rows = array_filter(
            $this->tabRows($ledger, $tab),
            fn (array $row) => ($from === null || $row['at'] >= $from)
                && ($to === null || $row['at'] < $to)
                && ($status === null || $row['invoice_status'] === $status)
        );
        $totals = $this->totals($rows);

        return [
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $customer->phone,
                'city' => $customer->city,
                'remaining_amount' => self::money($closing),
                'created_at' => $customer->created_at?->toJSON(),
            ],
            'summary' => $this->summary($ledger, $closing, $difference),
            'rows' => array_map(fn (array $row) => $this->present($row, $available), array_values($rows)),
            'totals' => array_map(self::money(...), $totals),
            'opening_balance' => $available && $from !== null ? self::money($opening) : null,
            'closing_balance' => $available ? self::money($opening + $totals['debit'] - $totals['credit']) : null,
            'balance_available' => $available,
            'balance_note' => match (true) {
                $tab !== 'all' => null,
                $status !== null => 'عمود الرصيد لا يظهر مع فلتر حالة الدفع لأن الحركات المعروضة جزء من الحساب.',
                $difference !== 0 => 'مجموع الحركات لا يطابق الرصيد المسجّل للعميل، والفرق '.self::text(abs($difference)).'.',
                default => null,
            },
        ];
    }

    /** صفحة من الكشف للشاشة. */
    public function page(array $statement, string $sort, int $page, int $perPage): array
    {
        $rows = $sort === 'oldest' ? $statement['rows'] : array_reverse($statement['rows']);
        $lastPage = max(1, (int) ceil(count($rows) / $perPage));

        return [
            ...$statement,
            'rows' => $page <= $lastPage ? array_slice($rows, ($page - 1) * $perPage, $perPage) : [],
            'page' => $page,
            'per_page' => $perPage,
            'total' => count($rows),
            'last_page' => $lastPage,
        ];
    }

    /** قيمة ما رجع من فاتورة واحدة كما في الكشف: بسعر يوم الإرجاع، ولو عُدِّل سعر السطر بعده. */
    public function returnedAmount(string $saleId): int|float
    {
        return self::money($this->returnedAmounts([$saleId])[$saleId] ?? 0);
    }

    /**
     * قيمة ما رجع من كل فاتورة بالفلس (المبلغ × 100)، بالحساب نفسه الذي يكتب مرتجعات الكشف.
     * الفاتورة التي لم يرجع منها شيء لا مفتاح لها. استعلامان مهما كثرت الفواتير.
     *
     * @param  array|Closure|Builder  $saleIds  معرّفات، أو استعلام يختارها (select id from sales ...)
     * @return array<string, int>
     */
    public function returnedAmounts(array|Closure|Builder $saleIds): array
    {
        [$lines, $recorded] = $this->returnRecords($saleIds);

        $amounts = [];
        foreach ($lines as $saleId => $saleLines) {
            $amount = array_sum(array_column($this->returns($saleLines, $recorded, refundLegacy: false), 'amount'));
            if ($amount !== 0) {
                $amounts[$saleId] = $amount;
            }
        }

        return $amounts;
    }

    /** المبلغ كما يُكتب: 1,250,000 أو 1,250.50 */
    public static function format(int|float $amount): string
    {
        return number_format($amount, fmod($amount, 1) == 0 ? 0 : 2);
    }

    /** كل حركات الحساب من الأقدم إلى الأحدث. عدد الاستعلامات ثابت مهما كثرت الفواتير. */
    private function ledger(string $customerId): array
    {
        $ofCustomer = fn ($query) => $query->select('id')->from('sales')->where('debtor_user_id', $customerId);

        $sales = Sales::where('debtor_user_id', $customerId)->toBase()
            ->get(['id', 'invoice_number', 'total', 'retrieve', 'sale_type', 'sale_type_delivery', 'created_at']);

        [$lines, $recorded] = $this->returnRecords($ofCustomer);

        $accounts = PaymentDate::whereIn('sale_id', $ofCustomer)->groupBy('sale_id')->toBase()
            ->selectRaw('sale_id, sum(amount_paid) as paid, sum(remaining_amount) as remaining')
            ->selectRaw('min(created_at) as created_at, max(updated_at) as updated_at')
            ->get()
            ->keyBy('sale_id');

        $payments = CustomerPaymentHistories::query()
            ->join('payment_dates', 'payment_dates.id', '=', 'customer_payment_histories.payment_date_id')
            ->whereIn('payment_dates.sale_id', $ofCustomer)
            ->where('customer_payment_histories.amount_paid', '>', 0)
            ->toBase()
            ->get([
                'customer_payment_histories.id',
                'customer_payment_histories.amount_paid',
                'customer_payment_histories.created_at',
                'payment_dates.sale_id',
            ])
            ->groupBy('sale_id');

        $rows = [];
        foreach ($sales as $sale) {
            array_push($rows, ...$this->invoiceRows(
                $sale,
                $lines->get($sale->id, collect()),
                $recorded,
                $accounts->get($sale->id),
                $payments->get($sale->id, collect()),
            ));
        }

        usort($rows, fn (array $a, array $b) => [$a['at'], self::RANK[$a['type']], $a['key']]
            <=> [$b['at'], self::RANK[$b['type']], $b['key']]);

        $balance = 0;
        foreach ($rows as &$row) {
            $balance += $row['debit'] - $row['credit'];
            $row['balance'] = $balance;
        }

        return $rows;
    }

    /** حركات فاتورة واحدة، ومجموعها (مدين − دائن) هو المتبقي عليها. */
    private function invoiceRows(object $sale, Collection $lines, Collection $recorded, ?object $account, Collection $payments): array
    {
        $saleType = (int) $sale->sale_type;
        $isCredit = $saleType === Sales::CREDIT;
        $inDelivery = $saleType === Sales::DELIVERY && (int) $sale->sale_type_delivery !== Sales::DELIVERED;
        $isReturned = (int) $sale->retrieve === 1;

        // «إرجاع كامل» يُبقي المجموع القديم على الفاتورة، ولم يبقَ منها شيء.
        $net = $isReturned ? 0 : self::cents($sale->total);
        $returns = $this->returns($lines, $recorded, refundLegacy: ! $isCredit && ! $inDelivery);
        $gross = $net + array_sum(array_column($returns, 'amount'));
        $refunded = array_sum(array_column($returns, 'refund'));
        $received = $isCredit || $inDelivery ? 0 : $net + $refunded;

        $paid = self::cents($account?->paid);
        $status = match (true) {
            $isReturned, $inDelivery => null,
            ! $isCredit, $account && self::cents($account->remaining) <= 0 => 'paid',
            $paid > 0 => 'partially_paid',
            default => 'unpaid',
        };

        $saleAt = self::at($sale->created_at);
        $row = fn (string $type, string $key, string $label, int $at, array $values) => [
            'key' => $key,
            'type' => $type,
            'label' => $label,
            // الدفعة الأولى تُحفظ قبل فاتورتها بلحظة، ولا حركة تسبق البيع.
            'at' => max($at, $saleAt),
            'sale_id' => $sale->id,
            'invoice_number' => $sale->invoice_number,
            'sale_type' => $saleType,
            'payment_status' => null,
            'invoice_status' => $status,
            'in_balance' => ! $inDelivery,
            'debit' => null,
            'credit' => null,
            'refund' => 0,
            'notes' => '',
            ...$values,
        ];

        $rows = [$row('sale', "sale:{$sale->id}", self::SALE_LABELS[$saleType], $saleAt, [
            'payment_status' => $status,
            'debit' => $inDelivery ? null : $gross,
            'credit' => $received ?: null,
            'amount' => $gross,
            'net' => $net,
            'notes' => match (true) {
                $inDelivery => self::IN_DELIVERY_NOTE,
                $received === 0 => '',
                $saleType === Sales::DELIVERY => 'مدفوعة عند التوصيل',
                default => 'مدفوعة نقداً عند البيع',
            },
        ])];

        if ($isCredit) {
            $recordedPaid = 0;
            foreach ($payments as $payment) {
                $amount = self::cents($payment->amount_paid);
                $recordedPaid += $amount;
                $rows[] = $row('payment', "payment:{$payment->id}", 'دفعة', self::at($payment->created_at), [
                    'credit' => $amount,
                    'amount' => $amount,
                ]);
            }

            // ما زاد في سجل الدفعات عن المدفوع الآن أُعيد في مرتجع قديم بلا سجل، وما نقص دفعة لا سجل لها.
            $gap = $recordedPaid - $paid - $refunded;
            if ($gap > 0) {
                $key = collect($returns)->where('legacy', true)->sortBy('at')->keys()->last() ?? 'refund';
                $returns[$key] ??= ['at' => self::at($account?->updated_at), 'amount' => 0, 'refund' => 0];
                $returns[$key]['refund'] += $gap;
            } elseif ($gap < 0) {
                $rows[] = $row('payment', "legacy-payment:{$sale->id}", 'دفعة', self::at($account?->created_at), [
                    'credit' => -$gap,
                    'amount' => -$gap,
                    'notes' => 'دفعة سابقة بلا تفاصيل',
                ]);
            }
        }

        foreach ($returns as $key => $return) {
            $rows[] = $row('return', "{$key}:{$sale->id}", 'مرتجع', $return['at'], [
                'debit' => $inDelivery ? null : ($return['refund'] ?: null),
                'credit' => $inDelivery ? null : ($return['amount'] ?: null),
                'amount' => $return['amount'],
                'refund' => $return['refund'],
                'notes' => $inDelivery ? self::IN_DELIVERY_NOTE : $this->returnNote($return['amount'], $return['refund'], $isCredit),
            ]);
        }

        return $rows;
    }

    /**
     * أسطر الفواتير التي رجع منها شيء (حسب الفاتورة)، وسجل مرتجعاتها بترتيبه (حسب السطر): كل ما يلزم returns().
     *
     * @return array{0: Collection, 1: Collection}
     */
    private function returnRecords(array|Closure|Builder $saleIds): array
    {
        // الأسطر الراجعة تُعرف من الفهرس sale_items_report_index وحده، ثم يُقرأ صف كل منها بمعرّفه. شرط
        // returned_quantity مع sale_id مباشرة جعل MariaDB يقرأ صف كل سطر في الفواتير ليفحصه.
        $returnedLines = fn ($query) => $query->select('id')->from('sale_items')
            ->whereIn('sale_id', $saleIds)->where('returned_quantity', '>', 0);
        $lines = Sale_items::whereIn('id', $returnedLines)->toBase()
            ->get(['id', 'sale_id', 'price', 'returned_quantity', 'updated_at'])
            ->groupBy('sale_id');

        $recorded = SaleReturn::whereIn('sale_id', $saleIds)->orderBy('created_at')->orderBy('id')->toBase()
            ->get(['sale_item_id', 'quantity', 'amount', 'refund_amount', 'created_at'])
            ->groupBy('sale_item_id');

        return [$lines, $recorded];
    }

    /**
     * مرتجعات فاتورة: المسجّلة في sale_returns، ثم القديمة التي سبقت ذلك السجل، وهي ما زاد في الكمية المُرجعة عن
     * المسجّل. وما رجع من الفاتورة في الثانية نفسها حركة واحدة.
     */
    private function returns(Collection $lines, Collection $recorded, bool $refundLegacy): array
    {
        $returns = [];
        $add = function (bool $legacy, ?string $date, int $amount, int $refund) use (&$returns) {
            $at = self::at($date);
            $key = ($legacy ? 'legacy' : 'return').":{$at}";
            $returns[$key] ??= ['legacy' => $legacy, 'at' => $at, 'amount' => 0, 'refund' => 0];
            $returns[$key]['amount'] += $amount;
            $returns[$key]['refund'] += $refund;
        };

        foreach ($lines as $line) {
            $left = (int) $line->returned_quantity;

            foreach ($recorded->get($line->id, []) as $return) {
                // استرجاع نسخة احتياطية قديمة يُبقي هذا السجل، فلا يُحسب منه أكثر مما هو مُرجع الآن.
                $quantity = min((int) $return->quantity, $left);
                if ($quantity > 0) {
                    $share = $quantity / $return->quantity;
                    $add(false, $return->created_at, (int) round(self::cents($return->amount) * $share), (int) round(self::cents($return->refund_amount) * $share));
                    $left -= $quantity;
                }
            }

            if ($left > 0) {
                $amount = $left * self::cents($line->price);
                $add(true, $line->updated_at, $amount, $refundLegacy ? $amount : 0);
            }
        }

        return $returns;
    }

    private function returnNote(int $amount, int $refund, bool $isCredit): string
    {
        return match (true) {
            $amount === 0 => $refund > 0 ? 'مبلغ أُعيد للعميل بلا تفاصيل' : '',
            $refund === 0 => $isCredit ? 'خُصم من الرصيد' : 'أُرجع قبل التسليم ولم يُدفع ثمنه',
            $refund === $amount => 'أُعيد المبلغ نقداً',
            $refund < $amount => 'أُعيد منه نقداً '.self::text($refund).' والباقي خُصم من الرصيد',
            default => 'أُعيد نقداً '.self::text($refund),
        };
    }

    /** حركات التبويب من حركات الحساب كله. */
    private function tabRows(array $ledger, string $tab): array
    {
        if ($tab === 'receipts') {
            // فاتورة النقد والتوصيل تُقبض مع بيعها، فيظهر قبضها هنا حركةً مستقلة.
            $ledger = array_map(fn (array $row) => $row['type'] === 'sale' && $row['credit'] ? [
                ...$row,
                'key' => "receipt:{$row['sale_id']}",
                'type' => 'payment',
                'label' => "قبض {$row['label']}",
                'payment_status' => null,
                'debit' => null,
                'amount' => $row['credit'],
            ] : $row, $ledger);
        }

        $type = ['all' => null, 'sales' => 'sale', 'receipts' => 'payment', 'returns' => 'return'][$tab];

        return $type ? array_filter($ledger, fn (array $row) => $row['type'] === $type) : $ledger;
    }

    /** مجاميع ما يدخل في الرصيد فقط؛ قيد التوصيل يُعرض ولا يُجمع. */
    private function totals(array $rows): array
    {
        $counted = array_filter($rows, fn (array $row) => $row['in_balance']);

        return [
            'debit' => array_sum(array_column($counted, 'debit')),
            'credit' => array_sum(array_column($counted, 'credit')),
            'amount' => array_sum(array_column($counted, 'amount')),
            'refund' => array_sum(array_column($counted, 'refund')),
        ];
    }

    /** ملخص الحساب كله، مهما كانت الفلاتر. */
    private function summary(array $ledger, int $closing, int $difference): array
    {
        $sales = $this->tabRows($ledger, 'sales');
        $returns = $this->totals($this->tabRows($ledger, 'returns'));
        $inDelivery = array_column(array_filter($sales, fn (array $row) => ! $row['in_balance'] && $row['net'] > 0), 'net');

        return [
            'sales' => self::money($this->totals($sales)['amount']),
            'receipts' => self::money($this->totals($this->tabRows($ledger, 'receipts'))['amount']),
            'returns' => self::money($returns['amount']),
            'refunds' => self::money($returns['refund']),
            'difference' => self::money($difference),
            'closing' => self::money($closing),
            'side' => $closing > 0 ? 'owed' : 'settled',
            'sales_count' => count(array_filter($sales, fn (array $row) => $row['in_balance'])),
            'in_delivery' => [
                'count' => count($inDelivery),
                'amount' => self::money(array_sum($inDelivery)),
            ],
        ];
    }

    private function present(array $row, bool $withBalance): array
    {
        return [
            'key' => $row['key'],
            'type' => $row['type'],
            'label' => $row['label'],
            'date' => CarbonImmutable::createFromTimestampUTC($row['at'])->toJSON(),
            'sale_id' => $row['sale_id'],
            'invoice_number' => $row['invoice_number'],
            'sale_type' => $row['sale_type'],
            'payment_status' => $row['payment_status'],
            'in_balance' => $row['in_balance'],
            'debit' => $row['debit'] === null ? null : self::money($row['debit']),
            'credit' => $row['credit'] === null ? null : self::money($row['credit']),
            'balance' => $withBalance ? self::money($row['balance']) : null,
            'amount' => self::money($row['amount']),
            'refund' => self::money($row['refund']),
            'notes' => $row['notes'],
        ];
    }

    /** بداية اليوم في بغداد. */
    private function dayStart(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, config('store.timezone'));
    }

    private static function at(?string $date): int
    {
        return (int) strtotime((string) $date);
    }

    private static function cents(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    private static function money(int $cents): int|float
    {
        return $cents / 100;
    }

    private static function text(int $cents): string
    {
        return self::format(self::money($cents)).' '.config('store.currency');
    }
}
