<?php

use App\Models\Items;
use App\Models\PaymentDate;
use App\Models\Sale_items;
use App\Models\Sales;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Shop;

// تقرير المبيعات بأرقام محسوبة باليد. الفواتير تُنشأ وتُرجع وتُحوَّل وتُدفع بمسارات الـ API نفسها التي يستعملها المحل.

beforeEach(function () {
    $this->user = Shop::signIn();
    $this->shoes = Shop::item($this->user, 100, 25000);
    $this->shirt = Shop::item($this->user, 100, 10000, 'قميص قطن');
    $this->customer = Shop::customer(['name' => 'علي حسن', 'phone' => '07901112233']);

    $this->at = fn (string $baghdad) => $this->travelTo(Carbon::parse($baghdad, 'Asia/Baghdad')->utc());

    // بيع بأسطر [صنف، كمية، سعر]. بلا عميل في النقد إن لم يُمرَّر غير ذلك.
    $this->sell = function (int $type, array $lines, array $data = []): Sales {
        $id = $this->postJson('/api/add_sales', $data + [
            'sale_type' => $type,
            'variants' => array_map(fn (array $line) => Shop::variant(...$line), $lines),
        ])->assertOk()->json('result.0.id');

        return Sales::find($id);
    };
    $this->sellCredit = fn (array $lines, float $paid) => ($this->sell)(Sales::CREDIT, $lines, [
        'customer_type' => 'existing', 'debtor_id' => $this->customer->id, 'payment_amount' => $paid,
    ]);
    $this->sellDelivery = fn (array $lines, string $name, ?string $phone = null) => ($this->sell)(Sales::DELIVERY, $lines, [
        'name' => $name, 'phone' => $phone, 'city' => 'الديوانية',
    ]);

    $this->line = fn (Sales $sale, Items $item) => Sale_items::where('sale_id', $sale->id)->where('item_id', $item->id)->sole();
    $this->account = fn (Sales $sale) => PaymentDate::where('sale_id', $sale->id)->sole();

    $this->returnItem = fn (Sales $sale, Items $item, int $quantity) => $this->postJson('/api/retrieve_item', [
        'sale_item_id' => ($this->line)($sale, $item)->id, 'quantity' => $quantity,
    ])->assertOk();
    $this->returnAll = fn (Sales $sale) => $this->postJson('/api/retrieve_all_items', ['sale_id' => $sale->id])->assertOk();
    $this->returnCredit = fn (Sales $sale, Items $item, int $quantity) => $this->postJson('/api/retrieve_item_debtor', [
        'sale_item_id' => ($this->line)($sale, $item)->id,
        'payment_date_id' => ($this->account)($sale)->id,
        'debtor_user_id' => $sale->debtor_user_id,
        'sale_id' => $sale->id,
        'quantity' => $quantity,
    ])->assertOk();
    $this->editPrice = fn (Sales $sale, Items $item, float $price) => $this->postJson('/api/update_sale', [
        'sale_id' => $sale->id,
        'items' => [['id' => ($this->line)($sale, $item)->id, 'quantity' => ($this->line)($sale, $item)->quantity, 'price' => $price]],
    ])->assertOk();
    $this->pay = fn (Sales $sale, float $amount) => $this->postJson('/api/add_new_payment', [
        'payment_date_id' => ($this->account)($sale)->id, 'debtor_user_id' => $sale->debtor_user_id, 'amount_paid' => $amount,
    ])->assertOk();
    $this->deliver = fn (Sales $sale) => $this->postJson('/api/change_type_delivery', ['sale_id' => $sale->id])->assertOk();
    $this->toCredit = fn (Sales $sale, float $paid) => $this->postJson('/api/change_sale_type', [
        'sale_id' => $sale->id, 'sale_type' => 1, 'debtor_id' => $this->customer->id, 'payment_amount' => $paid,
    ])->assertOk();
    $this->toCash = fn (Sales $sale) => $this->postJson('/api/change_debit_type', [
        'sale_id' => $sale->id, 'debtor_user_id' => $sale->debtor_user_id, 'payment_date_id' => ($this->account)($sale)->id,
    ])->assertOk();

    $this->fetch = fn (array $params = []) => $this->getJson('/api/sales_report?'.http_build_query($params + [
        'date_from' => '2026-12-01', 'date_to' => '2026-12-15',
    ]));
    $this->report = fn (array $params = []) => ($this->fetch)($params + ['per_page' => 100])->assertOk()->json('result');

    // محل فيه كل حالة، في 2026-12-10 بتوقيت بغداد، فاتورة كل دقيقة. يعيد معرّف كل فاتورة باسمها في الاختبار.
    $this->shop = function (): array {
        $minute = 0;
        $next = function () use (&$minute) {
            ($this->at)(sprintf('2026-12-10 10:%02d:00', ++$minute));
        };
        $ids = [];

        $next();
        $ids['cash'] = ($this->sell)(Sales::CASH, [[$this->shoes, 2, 25000], [$this->shirt, 3, 10000]])->id;

        $next();
        $edited = ($this->sell)(Sales::CASH, [[$this->shoes, 2, 25000], [$this->shirt, 3, 10000]]);
        $ids['edited'] = $edited->id;

        $next();
        $itemByItem = ($this->sell)(Sales::CASH, [[$this->shoes, 1, 25000]]);
        $ids['item_by_item'] = $itemByItem->id;

        $next();
        $returnAll = ($this->sell)(Sales::CASH, [[$this->shirt, 1, 10000]]);
        $ids['return_all'] = $returnAll->id;

        $next();
        $ids['credit_paid'] = ($this->sellCredit)([[$this->shoes, 1, 25000]], 25000)->id;

        $next();
        $partial = ($this->sellCredit)([[$this->shirt, 2, 10000]], 5000);
        $ids['credit_partial'] = $partial->id;

        $next();
        $ids['credit_unpaid'] = ($this->sellCredit)([[$this->shirt, 1, 10000]], 0)->id;

        $next();
        $delivered = ($this->sellDelivery)([[$this->shoes, 1, 25000]], 'أحمد', '07801234567');
        $ids['delivered'] = $delivered->id;

        $next();
        $ids['in_delivery'] = ($this->sellDelivery)([[$this->shirt, 1, 10000]], 'احمد')->id;

        $next();
        $toCredit = ($this->sell)(Sales::CASH, [[$this->shirt, 1, 10000]]);
        $ids['to_credit'] = $toCredit->id;

        $next();
        $toCash = ($this->sellCredit)([[$this->shoes, 1, 25000]], 0);
        $ids['to_cash'] = $toCash->id;

        // ما حدث بعد البيع، في يوم آخر
        ($this->at)('2026-12-12 12:00:00');
        ($this->returnItem)($edited, $this->shirt, 1);
        ($this->editPrice)($edited, $this->shirt, 12000);
        ($this->returnItem)($itemByItem, $this->shoes, 1);
        ($this->returnAll)($returnAll);
        ($this->pay)($partial, 3000);
        ($this->deliver)($delivered);
        ($this->toCredit)($toCredit, 4000);
        ($this->toCash)($toCash);

        return $ids;
    };

    // [الإجمالي، المرتجع، الصافي، المقبوض، المتبقي، الحالة، حالة الدفع، القطع، الأسطر] لكل فاتورة باسمها
    $this->figures = fn (array $report, array $ids) => collect($report['invoices'])->mapWithKeys(fn (array $invoice) => [
        array_search($invoice['id'], $ids, true) => [
            $invoice['gross'], $invoice['returned'], $invoice['net'], $invoice['collected'], $invoice['remaining'],
            $invoice['status'], $invoice['payment_status'], $invoice['pieces'], $invoice['lines'],
        ],
    ])->all();

    $this->names = fn (array $report, array $ids) => array_map(fn (array $invoice) => array_search($invoice['id'], $ids, true), $report['invoices']);
});

// ---------------------------------------------------------------- كل فاتورة وأرقامها

it('computes every invoice by hand', function () {
    $ids = ($this->shop)();
    $report = ($this->report)();

    expect(($this->figures)($report, $ids))->toBe([
        // من الأحدث
        'to_cash' => [25000, 0, 25000, 25000, 0, 'completed', 'paid', 1, 1],
        'to_credit' => [10000, 0, 10000, 4000, 6000, 'completed', 'partially_paid', 1, 1],
        'in_delivery' => [10000, 0, 10000, 0, 0, 'completed', 'in_delivery', 1, 1],
        'delivered' => [25000, 0, 25000, 25000, 0, 'completed', 'paid', 1, 1],
        'credit_unpaid' => [10000, 0, 10000, 0, 10000, 'completed', 'unpaid', 1, 1],
        'credit_partial' => [20000, 0, 20000, 8000, 12000, 'completed', 'partially_paid', 2, 1],
        'credit_paid' => [25000, 0, 25000, 25000, 0, 'completed', 'paid', 1, 1],
        // «إرجاع كامل» يُبقي 10,000 على الصف، وصافيها صفر
        'return_all' => [10000, 10000, 0, 0, 0, 'full_return', null, 0, 1],
        'item_by_item' => [25000, 25000, 0, 0, 0, 'full_return', null, 0, 1],
        // قميص رجع بسعر 10,000، ثم صار سعر القميصين الباقيين 12,000: الصافي 50,000 + 24,000
        'edited' => [84000, 10000, 74000, 74000, 0, 'partial_return', 'paid', 4, 2],
        'cash' => [80000, 0, 80000, 80000, 0, 'completed', 'paid', 5, 2],
    ])
        ->and($report['invoices'][0])->toHaveKeys([
            'id', 'invoice_number', 'created_at', 'sale_type', 'customer', 'lines', 'pieces', 'gross', 'returned', 'net',
            'collected', 'remaining', 'status', 'payment_status',
        ])
        ->and(array_column($report['invoices'], 'sale_type'))->toBe([
            'cash', 'credit', 'delivery', 'delivery', 'credit', 'credit', 'credit', 'cash', 'cash', 'cash', 'cash',
        ])
        ->and($report['invoices'][10]['created_at'])->toBe('2026-12-10T07:01:00.000000Z')
        ->and($report['invoices'][10]['invoice_number'])->toBe(Sales::find($ids['cash'])->invoice_number);
});

it('reports what returned exactly as the customer statement does', function () {
    $ids = ($this->shop)();
    $report = collect(($this->report)()['invoices'])->keyBy('id');

    foreach ($ids as $id) {
        $window = $this->getJson("/api/get_sales_to_debtor_with_payments_items?id={$id}&returns=1")->assertOk()->json('result.0.returned_amount');
        expect($report[$id]['returned'])->toBe($window);
    }
});

it('returns part of a credit invoice that was paid more than its new net', function () {
    ($this->at)('2026-12-10 10:00:00');
    $sale = ($this->sellCredit)([[$this->shirt, 2, 10000]], 15000);
    ($this->returnCredit)($sale, $this->shirt, 1);

    // الصافي الجديد 10,000، فأُعيد للعميل 5,000 من 15,000
    expect(($this->figures)(($this->report)(), ['sale' => $sale->id]))->toBe([
        'sale' => [20000, 10000, 10000, 10000, 0, 'partial_return', 'paid', 1, 1],
    ]);
});

it('keeps fils exact', function () {
    ($this->at)('2026-12-10 10:00:00');
    ($this->sell)(Sales::CASH, [[$this->shirt, 3, 0.1]]);
    ($this->at)('2026-12-10 10:01:00');
    ($this->sell)(Sales::CASH, [[$this->shirt, 1, 0.2]]);

    $report = ($this->report)();

    // 0.1 × 3 + 0.2 = 0.5 بالضبط، لا 0.49999999999999994
    expect($report['summary']['net'])->toBe(0.5)
        ->and($report['summary']['average'])->toBe(0.25)
        ->and(array_column($report['invoices'], 'net'))->toBe([0.2, 0.3]);
});

// ---------------------------------------------------------------- الملخص والجداول

it('sums every invoice after the filters', function () {
    ($this->shop)();
    $report = ($this->report)();

    expect($report['period'])->toBe(['from' => '2026-12-01', 'to' => '2026-12-15', 'days' => 15])
        ->and($report['summary'])->toBe([
            'invoices' => 11,
            'pieces' => 17,
            'gross' => 324000,
            'returned' => 45000,
            'net' => 279000,
            'collected' => 241000,
            'remaining' => 28000,
            // 279,000 ÷ 11
            'average' => 25363.64,
            'in_delivery' => ['count' => 1, 'amount' => 10000],
            'named' => ['count' => 7, 'net' => 125000],
            'unnamed' => ['count' => 4, 'net' => 154000],
        ])
        // كل صافٍ إما قُبض أو بقي ديناً أو ما زال قيد التوصيل
        ->and($report['summary']['collected'] + $report['summary']['remaining'] + $report['summary']['in_delivery']['amount'])
        ->toBe($report['summary']['net'])
        ->and($report['by_type'])->toBe([
            ['type' => 'cash', 'invoices' => 5, 'net' => 179000, 'collected' => 179000, 'remaining' => 0],
            ['type' => 'credit', 'invoices' => 4, 'net' => 65000, 'collected' => 37000, 'remaining' => 28000],
            ['type' => 'delivery', 'invoices' => 2, 'net' => 35000, 'collected' => 25000, 'remaining' => 0],
        ]);
});

it('takes a written name and its phone from the same invoice, the newest', function () {
    ($this->at)('2026-12-10 10:00:00');
    $withPhone = ($this->sellDelivery)([[$this->shirt, 1, 10000]], 'أحمد', '07801234567');
    ($this->at)('2026-12-10 11:00:00');
    $withoutPhone = ($this->sellDelivery)([[$this->shirt, 1, 10000]], 'احمد');
    $group = fn () => collect(($this->report)()['customers'])->firstWhere('kind', 'name_only');

    // الأحدث بلا هاتف: لا يُستعار هاتف فاتورة أقدم
    expect($group())->toMatchArray(['key' => 'name:احمد', 'name' => 'احمد', 'phone' => null, 'invoices' => 2]);

    // وإن صارت ذات الهاتف هي الأحدث فالاسم والهاتف منها
    $withPhone->forceFill(['created_at' => $withoutPhone->created_at->addMinute()])->save();
    expect($group())->toMatchArray(['key' => 'name:احمد', 'name' => 'أحمد', 'phone' => '07801234567', 'invoices' => 2]);
});

it('groups invoices by customer, the nameless last', function () {
    $ids = ($this->shop)();
    $report = ($this->report)();

    expect($report['customers'])->toBe([
        [
            'key' => "debtor:{$this->customer->id}", 'kind' => 'account', 'debtor_id' => $this->customer->id,
            'name' => 'علي حسن', 'phone' => '07901112233',
            'invoices' => 5, 'gross' => 90000, 'returned' => 0, 'net' => 90000, 'collected' => 62000, 'remaining' => 28000,
            'last_sale_at' => '2026-12-10T07:11:00.000000Z',
        ],
        [
            // «أحمد» و«احمد» اسم واحد. الاسم والهاتف من أحدث فاتورة، ولا هاتف عليها
            'key' => 'name:احمد', 'kind' => 'name_only', 'debtor_id' => null,
            'name' => 'احمد', 'phone' => null,
            'invoices' => 2, 'gross' => 35000, 'returned' => 0, 'net' => 35000, 'collected' => 25000, 'remaining' => 0,
            'last_sale_at' => '2026-12-10T07:09:00.000000Z',
        ],
        [
            'key' => 'unnamed', 'kind' => 'unnamed', 'debtor_id' => null, 'name' => null, 'phone' => null,
            'invoices' => 4, 'gross' => 199000, 'returned' => 45000, 'net' => 154000, 'collected' => 154000, 'remaining' => 0,
            'last_sale_at' => '2026-12-10T07:04:00.000000Z',
        ],
    ]);

    $customers = collect($report['invoices'])->mapWithKeys(fn ($invoice) => [array_search($invoice['id'], $ids, true) => $invoice['customer']]);
    expect($customers['to_cash'])->toBe(['debtor_id' => $this->customer->id, 'name' => 'علي حسن', 'phone' => '07901112233'])
        ->and($customers['delivered'])->toBe(['debtor_id' => null, 'name' => 'أحمد', 'phone' => '07801234567'])
        ->and($customers['in_delivery'])->toBe(['debtor_id' => null, 'name' => 'احمد', 'phone' => null])
        ->and($customers['cash'])->toBeNull();
});

it('shows the current name of a customer and the name written on an unlinked invoice', function () {
    ($this->at)('2026-12-10 10:00:00');
    $sale = ($this->sellCredit)([[$this->shirt, 1, 10000]], 0);
    $this->customer->update(['name' => 'علي حسن الجديد']);

    // نقد بلا عميل، ثم كُتب اسم على نسخة الفاتورة فقط، ومعه محارف خفية ومسافات
    $named = ($this->sell)(Sales::CASH, [[$this->shirt, 1, 10000]]);
    $named->update(['name' => "  \u{200F}زينب   كاظم ", 'phone' => '']);
    $blank = ($this->sell)(Sales::CASH, [[$this->shirt, 1, 10000]]);
    $blank->update(['name' => " \u{200E} ", 'phone' => '07700000000']);

    $report = ($this->report)();
    $customers = collect($report['invoices'])->pluck('customer', 'id');

    expect($customers[$sale->id]['name'])->toBe('علي حسن الجديد')
        ->and($customers[$named->id])->toBe(['debtor_id' => null, 'name' => 'زينب كاظم', 'phone' => null])
        // اسم من محارف خفية ليس اسماً
        ->and($customers[$blank->id])->toBeNull()
        // الصافي متساوٍ، فالترتيب بالاسم: «زينب» قبل «علي»
        ->and(array_column($report['customers'], 'key'))->toBe(['name:زينب كاظم', "debtor:{$this->customer->id}", 'unnamed']);
});

it('orders customers by net, then by name', function () {
    ($this->at)('2026-12-10 10:00:00');
    foreach (['يوسف' => 10000, 'باسم' => 10000, 'إيمان' => 20000, 'ابراهيم' => 10000] as $name => $price) {
        ($this->sellDelivery)([[$this->shirt, 1, $price]], $name);
    }

    expect(array_column(($this->report)()['customers'], 'name'))->toBe(['إيمان', 'ابراهيم', 'باسم', 'يوسف']);
});

// ---------------------------------------------------------------- الفلاتر

it('filters', function (array $params, array $expected) {
    $ids = ($this->shop)();

    expect(($this->names)(($this->report)($params), $ids))->toBe($expected);
})->with([
    'cash' => [['sale_type' => 'cash'], ['to_cash', 'return_all', 'item_by_item', 'edited', 'cash']],
    'credit' => [['sale_type' => 'credit'], ['to_credit', 'credit_unpaid', 'credit_partial', 'credit_paid']],
    'delivery' => [['sale_type' => 'delivery'], ['in_delivery', 'delivered']],
    'named' => [['customer' => 'named'], ['to_cash', 'to_credit', 'in_delivery', 'delivered', 'credit_unpaid', 'credit_partial', 'credit_paid']],
    'unnamed' => [['customer' => 'unnamed'], ['return_all', 'item_by_item', 'edited', 'cash']],
    'completed' => [['status' => 'completed'], ['to_cash', 'to_credit', 'in_delivery', 'delivered', 'credit_unpaid', 'credit_partial', 'credit_paid', 'cash']],
    'partial return' => [['status' => 'partial_return'], ['edited']],
    'full return' => [['status' => 'full_return'], ['return_all', 'item_by_item']],
    'paid' => [['payment_status' => 'paid'], ['to_cash', 'delivered', 'credit_paid', 'edited', 'cash']],
    'partially paid' => [['payment_status' => 'partially_paid'], ['to_credit', 'credit_partial']],
    'unpaid' => [['payment_status' => 'unpaid'], ['credit_unpaid']],
    'in delivery' => [['payment_status' => 'in_delivery'], ['in_delivery']],
    'all said' => [['sale_type' => 'all', 'customer' => 'all', 'status' => 'all', 'payment_status' => 'all'], [
        'to_cash', 'to_credit', 'in_delivery', 'delivered', 'credit_unpaid', 'credit_partial', 'credit_paid',
        'return_all', 'item_by_item', 'edited', 'cash',
    ]],
    'unpaid credit' => [['sale_type' => 'credit', 'payment_status' => 'unpaid'], ['credit_unpaid']],
    'named deliveries' => [['customer' => 'named', 'sale_type' => 'delivery'], ['in_delivery', 'delivered']],
    'nameless returns' => [['customer' => 'unnamed', 'status' => 'full_return'], ['return_all', 'item_by_item']],
    'paid cash with a return' => [['sale_type' => 'cash', 'status' => 'partial_return', 'payment_status' => 'paid'], ['edited']],
    'nothing matches' => [['sale_type' => 'delivery', 'payment_status' => 'unpaid'], []],
]);

it('filters one customer', function () {
    $ids = ($this->shop)();
    $other = Shop::customer(['name' => 'سجاد', 'phone' => '07711111111']);

    $report = ($this->report)(['customer' => 'one', 'debtor_id' => $this->customer->id]);

    expect(($this->names)($report, $ids))->toBe(['to_cash', 'to_credit', 'credit_unpaid', 'credit_partial', 'credit_paid'])
        ->and($report['summary']['net'])->toBe(90000)
        ->and($report['customers'])->toHaveCount(1)
        ->and(($this->report)(['customer' => 'one', 'debtor_id' => $other->id])['invoices'])->toBe([])
        // معرّف عميل بقي من اختيار سابق لا أثر له مع غير «عميل محدد»
        ->and(($this->report)(['customer' => 'named', 'debtor_id' => 'not-a-uuid'])['summary']['invoices'])->toBe(7);
});

it('computes the summary and tables of the filtered invoices only', function () {
    ($this->shop)();
    $report = ($this->report)(['sale_type' => 'credit', 'payment_status' => 'partially_paid']);

    expect($report['summary'])->toMatchArray([
        'invoices' => 2, 'pieces' => 3, 'gross' => 30000, 'returned' => 0, 'net' => 30000, 'collected' => 12000, 'remaining' => 18000,
        'average' => 15000, 'in_delivery' => ['count' => 0, 'amount' => 0], 'named' => ['count' => 2, 'net' => 30000],
        'unnamed' => ['count' => 0, 'net' => 0],
    ])
        ->and($report['by_type'])->toBe([
            ['type' => 'cash', 'invoices' => 0, 'net' => 0, 'collected' => 0, 'remaining' => 0],
            ['type' => 'credit', 'invoices' => 2, 'net' => 30000, 'collected' => 12000, 'remaining' => 18000],
            ['type' => 'delivery', 'invoices' => 0, 'net' => 0, 'collected' => 0, 'remaining' => 0],
        ])
        ->and(array_column($report['customers'], 'key'))->toBe(["debtor:{$this->customer->id}"]);
});

it('says nothing was sold with zeros', function () {
    expect(($this->report)())->toBe([
        'period' => ['from' => '2026-12-01', 'to' => '2026-12-15', 'days' => 15],
        'summary' => [
            'invoices' => 0, 'pieces' => 0, 'gross' => 0, 'returned' => 0, 'net' => 0, 'collected' => 0, 'remaining' => 0, 'average' => 0,
            'in_delivery' => ['count' => 0, 'amount' => 0], 'named' => ['count' => 0, 'net' => 0], 'unnamed' => ['count' => 0, 'net' => 0],
        ],
        'by_type' => [
            ['type' => 'cash', 'invoices' => 0, 'net' => 0, 'collected' => 0, 'remaining' => 0],
            ['type' => 'credit', 'invoices' => 0, 'net' => 0, 'collected' => 0, 'remaining' => 0],
            ['type' => 'delivery', 'invoices' => 0, 'net' => 0, 'collected' => 0, 'remaining' => 0],
        ],
        'customers' => [],
        'invoices' => [],
        'page' => 1,
        'per_page' => 100,
        'total' => 0,
        'last_page' => 1,
    ]);
});

// ---------------------------------------------------------------- الفترة والمستخدم

it('counts Baghdad days, both ends included', function () {
    $at = function (string $baghdad) {
        ($this->at)($baghdad);

        return ($this->sell)(Sales::CASH, [[$this->shirt, 1, 10000]])->id;
    };
    $before = $at('2026-11-30 23:55:00');
    $first = $at('2026-12-01 00:05:00');
    $last = $at('2026-12-15 23:30:00');
    $after = $at('2026-12-16 00:10:00');

    $ids = compact('before', 'first', 'last', 'after');

    expect(($this->names)(($this->report)(), $ids))->toBe(['last', 'first'])
        ->and(($this->names)(($this->report)(['date_from' => '2026-12-16', 'date_to' => '2026-12-16']), $ids))->toBe(['after'])
        ->and(($this->names)(($this->report)(['date_from' => '2026-11-30', 'date_to' => '2026-11-30']), $ids))->toBe(['before'])
        ->and(($this->report)(['date_from' => '2026-12-15', 'date_to' => '2026-12-15'])['period'])->toBe(['from' => '2026-12-15', 'to' => '2026-12-15', 'days' => 1]);
});

it('keeps a return with its invoice whatever the day it came back', function () {
    ($this->at)('2026-12-15 12:00:00');
    $sale = ($this->sell)(Sales::CASH, [[$this->shirt, 2, 10000]]);
    ($this->at)('2026-12-20 12:00:00');
    ($this->returnItem)($sale, $this->shirt, 1);

    expect(($this->report)()['summary'])->toMatchArray(['invoices' => 1, 'gross' => 20000, 'returned' => 10000, 'net' => 10000])
        ->and(($this->report)(['date_from' => '2026-12-20', 'date_to' => '2026-12-20'])['summary']['invoices'])->toBe(0);
});

it('never shows the sales of another cashier', function () {
    ($this->at)('2026-12-10 10:00:00');
    $mine = ($this->sell)(Sales::CASH, [[$this->shirt, 1, 10000]]);

    $other = User::factory()->create();
    Shop::signIn($other);
    $item = Shop::item($other, 10, 30000);
    ($this->sell)(Sales::CASH, [[$item, 1, 30000]]);
    ($this->sell)(Sales::CREDIT, [[$item, 1, 30000]], ['customer_type' => 'existing', 'debtor_id' => $this->customer->id, 'payment_amount' => 0]);

    $theirs = ($this->report)();
    Shop::signIn($this->user);
    $report = ($this->report)();

    expect(array_column($report['invoices'], 'id'))->toBe([$mine->id])
        ->and($report['summary']['net'])->toBe(10000)
        ->and(($this->report)(['customer' => 'one', 'debtor_id' => $this->customer->id])['invoices'])->toBe([])
        ->and($theirs['summary']['invoices'])->toBe(2)
        ->and($theirs['summary']['net'])->toBe(60000);
});

// ---------------------------------------------------------------- الصفحات والترتيب

it('pages the invoices only, newest first then by id', function () {
    ($this->at)('2026-12-10 10:00:00');
    $now = now();
    $ids = array_map(fn () => (string) Str::uuid(), range(1, 30));
    DB::table('sales')->insert(array_map(fn (string $id) => [
        'id' => $id, 'user_id' => $this->user->id, 'invoice_number' => Str::random(10), 'total' => 1000,
        'sale_type' => Sales::CASH, 'created_at' => $now, 'updated_at' => $now,
    ], $ids));
    ($this->at)('2026-12-11 10:00:00');
    $newest = ($this->sell)(Sales::CASH, [[$this->shirt, 1, 10000]])->id;

    sort($ids, SORT_STRING);
    $first = ($this->fetch)()->assertOk()->json('result');
    $second = ($this->fetch)(['page' => 2])->assertOk()->json('result');

    expect($first['per_page'])->toBe(25)
        ->and($first['total'])->toBe(31)
        ->and($first['last_page'])->toBe(2)
        ->and(array_column($first['invoices'], 'id'))->toBe([$newest, ...array_slice($ids, 0, 24)])
        ->and($second['page'])->toBe(2)
        ->and(array_column($second['invoices'], 'id'))->toBe(array_slice($ids, 24))
        // الملخص للفواتير كلها في كل صفحة
        ->and($second['summary']['invoices'])->toBe(31)
        ->and($second['summary']['net'])->toBe(40000)
        ->and(($this->fetch)(['page' => 3])->json('result.invoices'))->toBe([])
        ->and(($this->fetch)(['per_page' => 7, 'page' => 5])->json('result'))->toMatchArray(['page' => 5, 'per_page' => 7, 'last_page' => 5])
        ->and(($this->fetch)(['per_page' => 7, 'page' => 5])->json('result.invoices'))->toHaveCount(3);
});

it('answers any page number without failing', function (string $page, ?string $error) {
    ($this->at)('2026-12-10 10:00:00');
    ($this->sell)(Sales::CASH, [[$this->shirt, 1, 10000]]);

    $response = $this->getJson("/api/sales_report?date_from=2026-12-01&date_to=2026-12-15&per_page=100&page={$page}");

    if ($error) {
        $response->assertStatus(400)->assertJsonPath('errors.page.0', $error);
    } else {
        // بعد الأخيرة: لا فواتير، والملخص كاملاً
        $response->assertOk()->assertJsonPath('result.invoices', [])->assertJsonPath('result.total', 1)
            ->assertJsonPath('result.last_page', 1)->assertJsonPath('result.summary.net', 10000);
    }
})->with([
    'past the last' => ['2', null],
    'the largest integer' => [(string) PHP_INT_MAX, null],
    'beyond it' => ['9223372036854775808', 'رقم الصفحة غير صالح'],
    'a fraction' => ['1.5', 'رقم الصفحة غير صالح'],
]);

it('asks the database the same number of times for few and many invoices', function () {
    $queries = function (int $invoices): int {
        DB::table('sales')->delete();
        ($this->at)('2026-12-10 10:00:00');
        for ($i = 0; $i < $invoices; $i++) {
            $sale = ($this->sell)($i % 2 ? Sales::CREDIT : Sales::CASH, [[$this->shirt, 2, 10000]], $i % 2 ? [
                'customer_type' => 'existing', 'debtor_id' => $this->customer->id, 'payment_amount' => 0,
            ] : []);
            if ($i % 3 === 0) {
                $i % 2 ? ($this->returnCredit)($sale, $this->shirt, 1) : ($this->returnItem)($sale, $this->shirt, 1);
            }
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->report)(['customer' => 'one', 'debtor_id' => $this->customer->id]);
        ($this->report)(['status' => 'partial_return']);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $few = $queries(2);

    // لكل تقرير خمسة: الفواتير، والأسطر، والدفعات، والأسطر الراجعة، وسجل المرتجعات. ومع العميل الواحد
    // استعلام للتحقق منه وآخر لاسمه.
    expect($queries(12))->toBe($few)->and($few)->toBe(12);
});

// ---------------------------------------------------------------- المدخلات

it('refuses what it cannot read', function (array $params, string $field, string $message) {
    ($this->fetch)($params)
        ->assertStatus(400)
        ->assertJsonPath('code', 400)
        ->assertJsonPath('message', 'حصل خطأ في المدخلات')
        ->assertJsonPath("errors.{$field}.0", $message);
})->with([
    'no start' => [['date_from' => ''], 'date_from', 'اختر تاريخ البداية'],
    'no end' => [['date_to' => ''], 'date_to', 'اختر تاريخ النهاية'],
    'a day that does not exist' => [['date_from' => '2026-02-30'], 'date_from', 'تاريخ البداية غير صالح'],
    'a month that does not exist' => [['date_to' => '2026-13-01'], 'date_to', 'تاريخ النهاية غير صالح'],
    'another format' => [['date_from' => '01/12/2026'], 'date_from', 'تاريخ البداية غير صالح'],
    'a list' => [['date_to' => ['2026-12-15']], 'date_to', 'تاريخ النهاية غير صالح'],
    'reversed' => [['date_from' => '2026-12-15', 'date_to' => '2026-12-14'], 'date_to', 'تاريخ النهاية يسبق تاريخ البداية'],
    '367 days' => [['date_from' => '2026-01-01', 'date_to' => '2027-01-02'], 'date_to', 'الفترة أطول من سنة. اختر فترة أقصر.'],
    'a sale type' => [['sale_type' => 'debt'], 'sale_type', 'نوع البيع غير صالح'],
    'a sale type number' => [['sale_type' => '0'], 'sale_type', 'نوع البيع غير صالح'],
    'a customer filter' => [['customer' => 'some'], 'customer', 'فلتر العميل غير صالح'],
    'a status' => [['status' => 'returned'], 'status', 'حالة الفاتورة غير صالحة'],
    'a payment status' => [['payment_status' => 'delivered'], 'payment_status', 'حالة الدفع غير صالحة'],
    'a list of statuses' => [['payment_status' => ['paid']], 'payment_status', 'حالة الدفع غير صالحة'],
    'one without a customer' => [['customer' => 'one'], 'debtor_id', 'اختر العميل'],
    'one with no such customer' => [['customer' => 'one', 'debtor_id' => '9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d'], 'debtor_id', 'العميل غير موجود'],
    'one with a bad id' => [['customer' => 'one', 'debtor_id' => 'x'], 'debtor_id', 'العميل غير موجود'],
    'page zero' => [['page' => 0], 'page', 'رقم الصفحة غير صالح'],
    'page words' => [['page' => 'two'], 'page', 'رقم الصفحة غير صالح'],
    'too many per page' => [['per_page' => 101], 'per_page', 'عدد الفواتير في الصفحة يجب أن يكون من 1 إلى 100'],
    'none per page' => [['per_page' => 0], 'per_page', 'عدد الفواتير في الصفحة يجب أن يكون من 1 إلى 100'],
]);

it('accepts a whole year, a leap one included', function () {
    expect(($this->report)(['date_from' => '2026-01-01', 'date_to' => '2026-12-31'])['period']['days'])->toBe(365)
        ->and(($this->report)(['date_from' => '2027-06-01', 'date_to' => '2028-05-31'])['period']['days'])->toBe(366);
});

it('needs a signed in user', function () {
    $this->app['auth']->forgetGuards();

    ($this->fetch)()->assertUnauthorized();
});
