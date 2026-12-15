<?php

namespace App\Services;

use App\Models\DebtorUsers;
use App\Models\Sales;
use App\Support\ArabicText;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * تقرير مبيعات المستخدم الحالي لفترة: الملخص، وحسب نوع البيع، وحسب العميل، والفواتير.
 * هو المصدر الوحيد للشاشة ولملفي PDF وExcel، فلا يختلف رقم بينها.
 *
 * الفاتورة في الفترة بتاريخ بيعها بتوقيت بغداد، ومرتجعاتها معها مهما كان تاريخ الإرجاع، كما في قائمتي المبيعات.
 * المبالغ داخل هذا الصنف بالفلس (المبلغ × 100) كي لا تترك الكسور فرقاً في الجمع، وتصير ديناراً عند العرض فقط.
 */
final class SalesReportService
{
    public const SALE_TYPES = ['all' => 'الكل', 'cash' => 'نقد', 'credit' => 'آجل', 'delivery' => 'توصيل'];

    // الأسماء كما في شاشة التقرير (reportLabels.js في الواجهة)، فيقرأ صاحب المحل في الملف ما اختاره فيها.
    public const CUSTOMERS = ['all' => 'الكل', 'named' => 'لهم اسم', 'unnamed' => 'بدون اسم', 'one' => 'عميل محدد'];

    public const STATUSES = ['all' => 'الكل', 'completed' => 'مكتملة', 'partial_return' => 'راجعة جزئياً', 'full_return' => 'راجعة كلياً'];

    public const PAYMENT_STATUSES = [
        'all' => 'الكل',
        'paid' => 'مدفوعة',
        'partially_paid' => 'مدفوعة جزئياً',
        'unpaid' => 'غير مدفوعة',
        'in_delivery' => 'قيد التوصيل',
    ];

    /** sale_type المحفوظ واسمه في التقرير، بترتيب جدول «حسب النوع». */
    public const TYPES = [Sales::CASH => 'cash', Sales::CREDIT => 'credit', Sales::DELIVERY => 'delivery'];

    public const KINDS = ['account' => 'عميل مسجّل', 'name_only' => 'اسم على الفاتورة فقط', 'unnamed' => '—'];

    public const NAMELESS = 'بدون اسم';

    /** الفلاتر الغائبة تعني «الكل». */
    public const DEFAULTS = ['sale_type' => 'all', 'customer' => 'all', 'debtor_id' => null, 'status' => 'all', 'payment_status' => 'all'];

    private const MONEY = ['gross', 'returned', 'net', 'collected', 'remaining'];

    public function __construct(private readonly CustomerStatementService $statements) {}

    /**
     * التقرير كله بعد الفلاتر. الفواتير فيه بالفلس ومن الأحدث، وتُعرض بـ invoice().
     * عدد الاستعلامات ثابت مهما كثرت الفواتير.
     *
     * @param  array{date_from: string, date_to: string, sale_type: string, customer: string, debtor_id: ?string, status: string, payment_status: string}  $filters
     */
    public function report(string $userId, array $filters): array
    {
        $filters += self::DEFAULTS;
        $from = $this->dayStart($filters['date_from']);
        $to = $this->dayStart($filters['date_to'])->addDay();
        $scope = $this->scope($userId, $filters);

        // معاملة واحدة، فتُقرأ الفواتير وأسطرها ودفعاتها ومرتجعاتها من اللحظة نفسها ولو سُجّل شيء أثناء القراءة.
        [$invoices, $customerName] = DB::transaction(function () use ($scope, $filters) {
            $ids = DB::table('sales')->select('sales.id')->where($scope);
            $returned = $this->statements->returnedAmounts($ids);
            $lines = $this->lineTotals($scope);
            $accounts = $this->accountTotals($ids);

            $invoices = [];
            foreach ($this->rows($scope)->cursor() as $row) {
                $invoice = $this->build($row, $lines[$row->id] ?? null, $accounts[$row->id] ?? null, $returned[$row->id] ?? 0);
                if ($this->matches($invoice, $filters)) {
                    $invoices[] = $invoice;
                }
            }

            $customerName = $filters['customer'] === 'one' ? DebtorUsers::whereKey($filters['debtor_id'])->value('name') : null;

            return [$invoices, $customerName];
        });

        return [
            'period' => [
                'from' => $filters['date_from'],
                'to' => $filters['date_to'],
                'days' => (int) round($from->diffInDays($to)),
            ],
            ...$this->totals($invoices),
            'invoices' => $invoices,
            'filters' => $this->describe($filters, $customerName),
        ];
    }

    /**
     * عدد الفواتير قبل حساب التقرير، باستعلام COUNT واحد على ما تحسمه قاعدة البيانات من الفلاتر.
     * exact: لا فلتر بعده يُسقط فواتير (العميل لهم اسم أو بدون اسم، والحالة غير «راجعة كلياً»، وحالة الدفع)،
     * فالعدد هو عدد التقرير نفسه. وإلا فهو حد أعلى فقط.
     *
     * @return array{count: int, exact: bool}
     */
    public function count(string $userId, array $filters): array
    {
        $filters += self::DEFAULTS;

        return [
            'count' => DB::table('sales')->where($this->scope($userId, $filters))->count(),
            'exact' => in_array($filters['customer'], ['all', 'one'], true)
                && in_array($filters['status'], ['all', 'full_return'], true)
                && $filters['payment_status'] === 'all',
        ];
    }

    /** ما تعرضه الشاشة: الملخص والجداول كلها، وصفحة واحدة من الفواتير. */
    public function page(array $report, int $page, int $perPage): array
    {
        $total = count($report['invoices']);
        $lastPage = max(1, (int) ceil($total / $perPage));
        // صفحة بعد الأخيرة فارغة بلا حساب إزاحتها: رقم صفحة كبير جداً كان يتجاوز حدود العدد الصحيح.
        $invoices = $page > $lastPage ? [] : array_slice($report['invoices'], ($page - 1) * $perPage, $perPage);

        return [
            'period' => $report['period'],
            'summary' => $report['summary'],
            'by_type' => $report['by_type'],
            'customers' => $report['customers'],
            'invoices' => array_map($this->invoice(...), $invoices),
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => $lastPage,
        ];
    }

    /** فاتورة كما تصل الواجهة، والمبالغ بالدينار. */
    public function invoice(array $invoice): array
    {
        return [
            'id' => $invoice['id'],
            'invoice_number' => $invoice['invoice_number'],
            'created_at' => CarbonImmutable::createFromTimestampUTC($invoice['at'])->toJSON(),
            'sale_type' => $invoice['sale_type'],
            'customer' => $invoice['customer'],
            'lines' => $invoice['lines'],
            'pieces' => $invoice['pieces'],
            ...$this->money($invoice),
            'status' => $invoice['status'],
            'payment_status' => $invoice['payment_status'],
        ];
    }

    /** ترويسة Content-Disposition للملف: الاسم العربي، ومعه بديل لاتيني للمتصفحات القديمة. */
    public function disposition(array $period, string $extension): string
    {
        return HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            "تقرير المبيعات {$period['from']} إلى {$period['to']}.{$extension}",
            "sales-report-{$period['from']}-{$period['to']}.{$extension}",
        );
    }

    /** ما يُحسم في قاعدة البيانات بلا شك؛ وبقية الفلاتر تحتاج أرقام الفاتورة فتُطبَّق بعد حسابها. */
    private function scope(string $userId, array $filters): Closure
    {
        $from = $this->dayStart($filters['date_from'])->utc();
        $to = $this->dayStart($filters['date_to'])->addDay()->utc();

        return function (Builder $query) use ($userId, $filters, $from, $to) {
            $query->where('sales.user_id', $userId)
                ->where('sales.created_at', '>=', $from)
                ->where('sales.created_at', '<', $to);

            if ($filters['sale_type'] !== 'all') {
                $query->where('sales.sale_type', array_search($filters['sale_type'], self::TYPES, true));
            }
            if ($filters['customer'] === 'one') {
                $query->where('sales.debtor_user_id', $filters['debtor_id']);
            }
            if ($filters['status'] === 'full_return') {
                $query->where('sales.retrieve', 1);
            }
        };
    }

    /**
     * الفواتير بعميلها، من الأحدث. أسطرها ودفعاتها في استعلامين منفصلين: ربطها هنا جدولاً مشتقاً جعل
     * MariaDB يقرأ أسطر كل فاتورة وحدها (LATERAL DERIVED)، فبلغت سنة 40,000 فاتورة أكثر من 20 ثانية.
     */
    private function rows(Closure $scope): Builder
    {
        return DB::table('sales')->where($scope)
            ->leftJoin('debtor_users', 'debtor_users.id', '=', 'sales.debtor_user_id')
            ->orderByDesc('sales.created_at')
            ->orderBy('sales.id')
            ->select([
                'sales.id', 'sales.invoice_number', 'sales.created_at', 'sales.sale_type', 'sales.sale_type_delivery',
                'sales.retrieve', 'sales.total', 'sales.name', 'sales.phone',
                'debtor_users.id as debtor_id', 'debtor_users.name as debtor_name', 'debtor_users.phone as debtor_phone',
            ]);
    }

    /**
     * عدد أسطر كل فاتورة وقطعها والأسطر التي رجع منها شيء: [sale_id => صف].
     * الأعمدة كلها في الفهرس sale_items_report_index، فيُقرأ وحده بلا صفوف الجدول.
     */
    private function lineTotals(Closure $scope): array
    {
        return DB::table('sales')->where($scope)
            ->join('sale_items', 'sale_items.sale_id', '=', 'sales.id')
            ->groupBy('sale_items.sale_id')
            ->selectRaw('sale_items.sale_id, count(*) as line_count, sum(sale_items.quantity - sale_items.returned_quantity) as pieces')
            ->selectRaw('sum(case when sale_items.returned_quantity > 0 then 1 else 0 end) as returned_lines')
            ->get()->keyBy('sale_id')->all();
    }

    /** المدفوع والمتبقي على كل فاتورة لها حساب آجل: [sale_id => صف]. */
    private function accountTotals(Builder $ids): array
    {
        return DB::table('payment_dates')->whereIn('sale_id', $ids)->groupBy('sale_id')
            ->selectRaw('sale_id, sum(amount_paid) as paid, sum(remaining_amount) as remaining')
            ->get()->keyBy('sale_id')->all();
    }

    /** أرقام فاتورة واحدة بالتعريفات المكتوبة في docs/modules/reports.md. */
    private function build(object $row, ?object $lines, ?object $account, int $returned): array
    {
        $saleType = (int) $row->sale_type;
        $isCredit = $saleType === Sales::CREDIT;
        $isReturned = (int) $row->retrieve === 1;
        $inDelivery = $saleType === Sales::DELIVERY && (int) $row->sale_type_delivery !== Sales::DELIVERED;

        // «إرجاع كامل» يُبقي المجموع القديم على الفاتورة، ولم يبقَ منها شيء.
        $net = $isReturned ? 0 : self::cents($row->total);
        $paid = self::cents($account?->paid);
        $remaining = $isCredit ? self::cents($account?->remaining) : 0;

        return [
            'id' => $row->id,
            'invoice_number' => $row->invoice_number,
            'at' => (int) strtotime($row->created_at.' UTC'),
            'sale_type' => self::TYPES[$saleType],
            'customer' => $this->customer($row),
            'lines' => (int) $lines?->line_count,
            'pieces' => (int) $lines?->pieces,
            'gross' => $net + $returned,
            'returned' => $returned,
            'net' => $net,
            'collected' => match (true) {
                $isCredit => $paid,
                $inDelivery => 0,
                default => $net,
            },
            'remaining' => $remaining,
            'status' => match (true) {
                $isReturned => 'full_return',
                (int) $lines?->returned_lines > 0 => 'partial_return',
                default => 'completed',
            },
            // كما في كشف الحساب وفي Sales::getPaymentStatusAttribute().
            'payment_status' => match (true) {
                $isReturned => null,
                $isCredit => match (true) {
                    $account !== null && $remaining <= 0 => 'paid',
                    $paid > 0 => 'partially_paid',
                    default => 'unpaid',
                },
                $inDelivery => 'in_delivery',
                default => 'paid',
            },
        ];
    }

    /** عميل الفاتورة: سجله الحالي إن رُبطت به، وإلا الاسم المكتوب عليها، وإلا null أي «بدون اسم». */
    private function customer(object $row): ?array
    {
        if ($row->debtor_id !== null) {
            return ['debtor_id' => $row->debtor_id, 'name' => $row->debtor_name, 'phone' => $row->debtor_phone ?: null];
        }

        $name = ArabicText::clean((string) $row->name);
        if ($name === '') {
            return null;
        }

        return ['debtor_id' => null, 'name' => $name, 'phone' => ArabicText::clean((string) $row->phone) ?: null];
    }

    private function matches(array $invoice, array $filters): bool
    {
        return match ($filters['customer']) {
            'named' => $invoice['customer'] !== null,
            'unnamed' => $invoice['customer'] === null,
            default => true,
        }
        && ($filters['status'] === 'all' || $invoice['status'] === $filters['status'])
        && ($filters['payment_status'] === 'all' || $invoice['payment_status'] === $filters['payment_status']);
    }

    /** الملخص والجدولان لكل الفواتير بعد الفلاتر، لا للصفحة وحدها. */
    private function totals(array $invoices): array
    {
        $zero = ['invoices' => 0, 'pieces' => 0, 'gross' => 0, 'returned' => 0, 'net' => 0, 'collected' => 0, 'remaining' => 0];
        $all = $zero;
        $types = array_fill_keys(self::TYPES, $zero);
        $groups = [];
        $inDelivery = $named = $unnamed = ['count' => 0, 'amount' => 0];
        $whole = true;

        foreach ($invoices as $invoice) {
            $customer = $invoice['customer'];
            $key = match (true) {
                $customer === null => 'unnamed',
                $customer['debtor_id'] !== null => "debtor:{$customer['debtor_id']}",
                default => 'name:'.ArabicText::fold($customer['name']),
            };

            // الفواتير من الأحدث، فاسم المجموعة وهاتفها معاً من أحدث فواتيرها، ولو لم يُكتب عليها هاتف:
            // لا يُجمع اسم من فاتورة وهاتف من أخرى قد تكون لشخص آخر بالاسم نفسه.
            $groups[$key] ??= [
                'key' => $key,
                'kind' => match (true) {
                    $customer === null => 'unnamed',
                    $customer['debtor_id'] !== null => 'account',
                    default => 'name_only',
                },
                'debtor_id' => $customer['debtor_id'] ?? null,
                'name' => $customer['name'] ?? null,
                'phone' => $customer['phone'] ?? null,
                ...$zero,
                'last_at' => $invoice['at'],
            ];
            $groups[$key]['last_at'] = max($groups[$key]['last_at'], $invoice['at']);

            self::add($all, $invoice);
            self::add($types[$invoice['sale_type']], $invoice);
            self::add($groups[$key], $invoice);

            if ($customer === null) {
                $unnamed['count']++;
                $unnamed['amount'] += $invoice['net'];
            } else {
                $named['count']++;
                $named['amount'] += $invoice['net'];
            }
            if ($invoice['payment_status'] === 'in_delivery') {
                $inDelivery['count']++;
                $inDelivery['amount'] += $invoice['net'];
            }

            foreach (self::MONEY as $field) {
                $whole = $whole && $invoice[$field] % 100 === 0;
            }
        }

        $last = $groups['unnamed'] ?? null;
        unset($groups['unnamed']);
        $order = array_map(fn (array $group) => [-$group['net'], ArabicText::fold((string) $group['name']), $group['name'], $group['key']], $groups);
        uksort($groups, fn (string $a, string $b) => $order[$a] <=> $order[$b]);
        if ($last) {
            $groups['unnamed'] = $last;
        }
        $average = $all['invoices'] ? (int) round($all['net'] / $all['invoices']) : 0;

        return [
            'summary' => [
                'invoices' => $all['invoices'],
                'pieces' => $all['pieces'],
                ...$this->money($all),
                'average' => self::dinars($average),
                'in_delivery' => ['count' => $inDelivery['count'], 'amount' => self::dinars($inDelivery['amount'])],
                'named' => ['count' => $named['count'], 'net' => self::dinars($named['amount'])],
                'unnamed' => ['count' => $unnamed['count'], 'net' => self::dinars($unnamed['amount'])],
            ],
            'by_type' => array_map(fn (string $type) => [
                'type' => $type,
                'invoices' => $types[$type]['invoices'],
                'net' => self::dinars($types[$type]['net']),
                'collected' => self::dinars($types[$type]['collected']),
                'remaining' => self::dinars($types[$type]['remaining']),
            ], array_values(self::TYPES)),
            'customers' => array_map(fn (array $group) => [
                'key' => $group['key'],
                'kind' => $group['kind'],
                'debtor_id' => $group['debtor_id'],
                'name' => $group['name'],
                'phone' => $group['phone'],
                'invoices' => $group['invoices'],
                ...$this->money($group),
                'last_sale_at' => CarbonImmutable::createFromTimestampUTC($group['last_at'])->toJSON(),
            ], array_values($groups)),
            // كل المبالغ والمتوسط دنانير بلا كسور: يكفي Excel تنسيق بلا خانات عشرية.
            'whole' => $whole && $average % 100 === 0,
        ];
    }

    /**
     * الفلاتر المختارة بالكلمات للملفين، كل واحد [العنوان، القيمة]. اسم العميل نص كتبه المستخدم.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function describe(array $filters, ?string $customerName): array
    {
        return array_values(array_filter([
            $filters['sale_type'] !== 'all' ? ['النوع', self::SALE_TYPES[$filters['sale_type']]] : null,
            match ($filters['customer']) {
                'all' => null,
                'one' => ['العميل', (string) $customerName],
                default => ['العميل', self::CUSTOMERS[$filters['customer']]],
            },
            $filters['status'] !== 'all' ? ['الحالة', self::STATUSES[$filters['status']]] : null,
            $filters['payment_status'] !== 'all' ? ['الدفع', self::PAYMENT_STATUSES[$filters['payment_status']]] : null,
        ]));
    }

    private static function add(array &$sum, array $invoice): void
    {
        $sum['invoices']++;
        $sum['pieces'] += $invoice['pieces'];
        foreach (self::MONEY as $field) {
            $sum[$field] += $invoice[$field];
        }
    }

    /** حقول المال بالدينار، بالترتيب الذي في العقد. */
    private function money(array $sums): array
    {
        $money = [];
        foreach (self::MONEY as $field) {
            $money[$field] = self::dinars($sums[$field]);
        }

        return $money;
    }

    /** بداية اليوم في بغداد. */
    private function dayStart(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, config('store.timezone'))->startOfDay();
    }

    private static function cents(mixed $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    public static function dinars(int $cents): int|float
    {
        return $cents / 100;
    }

    /** عدد الفواتير كما يُقرأ: لا فواتير، فاتورة واحدة، فاتورتان، 5 فواتير، 1,250 فاتورة. */
    public static function invoices(int $count): string
    {
        $number = number_format($count);

        return match (true) {
            $count === 0 => 'لا فواتير',
            $count === 1 => 'فاتورة واحدة',
            $count === 2 => 'فاتورتان',
            $count % 100 >= 3 && $count % 100 <= 10 => "{$number} فواتير",
            default => "{$number} فاتورة",
        };
    }

    /** طول الفترة كما يُقرأ: يوم واحد، يومان، 5 أيام، 31 يوماً. */
    public static function days(int $days): string
    {
        return match (true) {
            $days === 1 => 'يوم واحد',
            $days === 2 => 'يومان',
            $days <= 10 => "{$days} أيام",
            default => "{$days} يوماً",
        };
    }
}
