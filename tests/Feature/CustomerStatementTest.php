<?php

use App\Models\CustomerPaymentHistories;
use App\Models\DebtorUsers;
use App\Models\PaymentDate;
use App\Models\Sale_items;
use App\Models\SaleReturn;
use App\Models\Sales;
use App\Models\User;
use App\Services\CustomerStatementService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\Shop;

// كشف حساب العميل بأرقام محسوبة باليد. الصفوف تُبنى هنا بالنماذج وفق قواعد الحفظ، ومنها ما تركته النسخة القديمة:
// مرتجع بلا سجل (recorded: false)، ومدفوع لا يساوي سجل دفعاته، ودفعة محفوظة قبل فاتورتها بثانية.

beforeEach(function () {
    $this->user = Shop::signIn();
    $this->customer = Shop::customer(['phone' => '07801234567', 'city' => 'الديوانية']);

    $this->at = fn (string $baghdad) => $this->travelTo(Carbon::parse($baghdad, 'Asia/Baghdad')->utc());
    ($this->at)('2026-03-01 10:00:00');

    // سطران: حذاءان بسعر 25,000 وثلاثة قمصان بسعر 10,000، والمجموع 80,000
    $this->sell = function (int $type, float $paid = 0, array $lines = [[25000, 2], [10000, 3]], ?DebtorUsers $customer = null): Sales {
        $customer ??= $this->customer;
        $total = array_sum(array_map(fn ($line) => $line[0] * $line[1], $lines));
        $sale = Sales::create([
            'user_id' => $this->user->id,
            'debtor_user_id' => $customer->id,
            'invoice_number' => Str::upper(Str::random(10)),
            'total' => $total,
            'sale_type' => $type,
            'sale_type_delivery' => $type === Sales::DELIVERY ? Sales::IN_DELIVERY : null,
        ]);
        foreach ($lines as $i => [$price, $quantity]) {
            Sale_items::create([
                'user_id' => $this->user->id, 'sale_id' => $sale->id, 'item_id' => Str::uuid(), 'price' => $price,
                'quantity' => $quantity, 'size' => $i, 'color' => 'أسود', 'product_name' => 'صنف', 'barcode' => 'X',
            ]);
        }
        if ($type === Sales::CREDIT) {
            ($this->openCredit)($sale, $paid);
        }

        return $sale;
    };

    $this->account = fn (Sales $sale) => PaymentDate::where('sale_id', $sale->id)->sole();

    // المدفوع والمتبقي على الفاتورة، ثم دين العميل
    $this->setAccount = function (Sales $sale, float $paid, float $remaining) {
        ($this->account)($sale)->update(['amount_paid' => $paid, 'remaining_amount' => $remaining]);
        DebtorUsers::whereKey($sale->debtor_user_id)->update([
            'remaining_amount' => PaymentDate::where('debtor_user_id', $sale->debtor_user_id)->sum('remaining_amount'),
        ]);
    };

    $this->openCredit = function (Sales $sale, float $paid) {
        $account = PaymentDate::create(['debtor_user_id' => $sale->debtor_user_id, 'sale_id' => $sale->id, 'amount_paid' => 0, 'remaining_amount' => 0]);
        CustomerPaymentHistories::create(['debtor_user_id' => $sale->debtor_user_id, 'payment_date_id' => $account->id, 'amount_paid' => $paid]);
        ($this->setAccount)($sale, $paid, $sale->fresh()->total - $paid);
    };

    $this->pay = function (Sales $sale, float $amount) {
        $account = ($this->account)($sale);
        CustomerPaymentHistories::create(['debtor_user_id' => $sale->debtor_user_id, 'payment_date_id' => $account->id, 'amount_paid' => $amount]);
        ($this->setAccount)($sale, $account->amount_paid + $amount, $account->remaining_amount - $amount);
    };

    // يعيد ما رُدّ للعميل نقداً
    $this->giveBack = function (Sales $sale, int $line, int $quantity, bool $recorded = true): float {
        $sale = $sale->fresh();
        $item = Sale_items::where('sale_id', $sale->id)->where('size', $line)->sole();
        $item->timestamps = ! $recorded;
        $item->update(['returned_quantity' => $item->returned_quantity + $quantity]);
        $amount = round($item->price * $quantity, 2);

        $allReturned = Sale_items::where('sale_id', $sale->id)->whereColumn('returned_quantity', '<', 'quantity')->doesntExist();
        $net = $allReturned ? 0 : round($sale->total - $amount, 2);
        $sale->update(['total' => $net, 'retrieve' => $allReturned ? 1 : 0]);

        if ($sale->sale_type === Sales::CREDIT) {
            $paid = ($this->account)($sale)->amount_paid;
            $refund = $net == 0 ? (float) $paid : min(max(0, round($paid - $net, 2)), $amount);
            ($this->setAccount)($sale, $paid - $refund, $net - ($paid - $refund));
        } else {
            $refund = $sale->sale_type === Sales::DELIVERY && $sale->sale_type_delivery === Sales::IN_DELIVERY ? 0 : $amount;
        }
        if ($recorded) {
            SaleReturn::create([
                'user_id' => $this->user->id, 'sale_id' => $sale->id, 'sale_item_id' => $item->id,
                'quantity' => $quantity, 'price' => $item->price, 'amount' => $amount, 'refund_amount' => $refund,
            ]);
        }

        return $refund;
    };

    $this->deliver = fn (Sales $sale) => $sale->update(['sale_type_delivery' => Sales::DELIVERED]);

    $this->toCredit = function (Sales $sale, float $paid) {
        $sale->update(['sale_type' => Sales::CREDIT]);
        $sale->saleReturns()->update(['refund_amount' => 0]);
        ($this->openCredit)($sale, $paid);
    };

    $this->toCash = function (Sales $sale) {
        ($this->setAccount)($sale, 0, 0);
        $account = ($this->account)($sale);
        CustomerPaymentHistories::where('payment_date_id', $account->id)->delete();
        $account->delete();
        $sale->update(['sale_type' => Sales::CASH]);
        $sale->saleReturns()->update(['refund_amount' => DB::raw('amount')]);
    };

    $this->fetch = fn (array $params = []) => $this->getJson('/api/get_customer_statement?'.http_build_query($params + ['id' => $this->customer->id]));

    // من الأقدم إلى الأحدث في صفحة واحدة
    $this->statement = fn (array $params = []) => ($this->fetch)($params + ['sort' => 'oldest', 'per_page' => 100])->assertOk()->json('result');

    // [البيان، مدين، دائن، الرصيد] لكل حركة
    $this->ledger = fn (array $statement) => array_map(
        fn ($row) => [$row['label'], $row['debit'], $row['credit'], $row['balance']],
        $statement['rows']
    );
});

// ---------------------------------------------------------------- كل نوع بيع وحده

it('shows a cash invoice as paid when it was sold', function () {
    $sale = ($this->sell)(Sales::CASH);

    ($this->fetch)()->assertOk()->assertJson(['code' => 200, 'errors' => []]);

    expect(($this->fetch)()->json('result'))->toBe([
        'customer' => [
            'id' => $this->customer->id,
            'name' => 'أحمد علي',
            'phone' => '07801234567',
            'city' => 'الديوانية',
            'remaining_amount' => 0,
            'created_at' => $this->customer->created_at->toJSON(),
        ],
        'summary' => [
            'sales' => 80000, 'receipts' => 80000, 'returns' => 0, 'refunds' => 0, 'difference' => 0, 'closing' => 0,
            'side' => 'settled', 'sales_count' => 1, 'in_delivery' => ['count' => 0, 'amount' => 0],
        ],
        'rows' => [[
            'key' => "sale:{$sale->id}",
            'type' => 'sale',
            'label' => 'فاتورة نقد',
            'date' => '2026-03-01T07:00:00.000000Z',
            'sale_id' => $sale->id,
            'invoice_number' => $sale->invoice_number,
            'sale_type' => Sales::CASH,
            'payment_status' => 'paid',
            'in_balance' => true,
            'debit' => 80000,
            'credit' => 80000,
            'balance' => 0,
            'amount' => 80000,
            'refund' => 0,
            'notes' => 'مدفوعة نقداً عند البيع',
        ]],
        'totals' => ['debit' => 80000, 'credit' => 80000, 'amount' => 80000, 'refund' => 0],
        'opening_balance' => null,
        'closing_balance' => 0,
        'balance_available' => true,
        'balance_note' => null,
        'page' => 1,
        'per_page' => 15,
        'total' => 1,
        'last_page' => 1,
    ]);
});

it('lowers the debt of a credit invoice with every payment', function () {
    $sale = ($this->sell)(Sales::CREDIT, 20000);
    expect(($this->statement)()['rows'][0]['payment_status'])->toBe('partially_paid');

    ($this->at)('2026-03-05 10:00:00');
    ($this->pay)($sale, 30000.5);
    $open = ($this->statement)();
    ($this->at)('2026-03-09 10:00:00');
    ($this->pay)($sale, 29999.5);
    $paid = ($this->statement)();

    expect(($this->ledger)($open))->toBe([
        ['فاتورة آجل', 80000, null, 80000],
        ['دفعة', null, 20000, 60000],
        ['دفعة', null, 30000.5, 29999.5],
    ])
        ->and($open['summary'])->toMatchArray(['sales' => 80000, 'receipts' => 50000.5, 'difference' => 0, 'closing' => 29999.5, 'side' => 'owed'])
        ->and($open['customer']['remaining_amount'])->toBe(29999.5)
        ->and($open['closing_balance'])->toBe(29999.5)
        ->and(($this->ledger)($paid)[3])->toBe(['دفعة', null, 29999.5, 0])
        ->and($paid['rows'][0]['payment_status'])->toBe('paid')
        ->and($paid['rows'][3])->toMatchArray(['type' => 'payment', 'date' => '2026-03-09T07:00:00.000000Z', 'sale_id' => $sale->id, 'payment_status' => null, 'notes' => ''])
        ->and($paid['summary'])->toMatchArray(['receipts' => 80000, 'closing' => 0, 'side' => 'settled']);
});

it('has no payment row when nothing was paid', function () {
    ($this->sell)(Sales::CREDIT);
    $statement = ($this->statement)();

    // سجل الدفعة الأولى محفوظ بصفر
    expect(CustomerPaymentHistories::count())->toBe(1)
        ->and(($this->ledger)($statement))->toBe([['فاتورة آجل', 80000, null, 80000]])
        ->and($statement['rows'][0]['payment_status'])->toBe('unpaid');
});

it('keeps an invoice out of the balance until it is delivered', function () {
    $sale = ($this->sell)(Sales::DELIVERY);
    ($this->at)('2026-03-02 10:00:00');
    ($this->giveBack)($sale, 1, 1);
    $onTheWay = ($this->statement)();

    expect($onTheWay['rows'])->toHaveCount(2)
        ->and($onTheWay['rows'][0])->toMatchArray(['label' => 'فاتورة توصيل', 'in_balance' => false, 'debit' => null, 'credit' => null, 'balance' => 0, 'amount' => 80000, 'payment_status' => null])
        ->and($onTheWay['rows'][1])->toMatchArray(['label' => 'مرتجع', 'in_balance' => false, 'debit' => null, 'credit' => null, 'balance' => 0, 'amount' => 10000, 'refund' => 0])
        ->and(array_column($onTheWay['rows'], 'notes'))->toBe(array_fill(0, 2, 'قيد التوصيل — خارج الرصيد حتى التسليم'))
        ->and($onTheWay['totals'])->toBe(['debit' => 0, 'credit' => 0, 'amount' => 0, 'refund' => 0])
        ->and($onTheWay['summary'])->toMatchArray(['sales' => 0, 'receipts' => 0, 'returns' => 0, 'sales_count' => 0, 'in_delivery' => ['count' => 1, 'amount' => 70000]]);

    ($this->deliver)($sale);
    $delivered = ($this->statement)();

    // القميص رجع قبل أن يُدفع ثمنه، فلم يُقبض إلا 70,000
    expect(($this->ledger)($delivered))->toBe([
        ['فاتورة توصيل', 80000, 70000, 10000],
        ['مرتجع', null, 10000, 0],
    ])
        ->and(array_column($delivered['rows'], 'notes'))->toBe(['مدفوعة عند التوصيل', 'أُرجع قبل التسليم ولم يُدفع ثمنه'])
        ->and($delivered['rows'][0]['payment_status'])->toBe('paid')
        ->and($delivered['summary'])->toMatchArray(['sales' => 80000, 'receipts' => 70000, 'returns' => 10000, 'refunds' => 0, 'difference' => 0, 'closing' => 0, 'sales_count' => 1, 'in_delivery' => ['count' => 0, 'amount' => 0]]);
});

it('does not count an invoice that came back before its delivery', function () {
    $sale = ($this->sell)(Sales::DELIVERY, 0, [[25000, 1]]);
    ($this->giveBack)($sale, 0, 1);

    expect(($this->statement)()['summary']['in_delivery'])->toBe(['count' => 0, 'amount' => 0])
        ->and(($this->statement)()['rows'])->toHaveCount(2);

    ($this->deliver)($sale);
    expect(($this->ledger)(($this->statement)()))->toBe([['فاتورة توصيل', 25000, null, 25000], ['مرتجع', null, 25000, 0]])
        ->and(($this->statement)()['rows'][0]['notes'])->toBe('')
        ->and(($this->statement)(['tab' => 'receipts'])['rows'])->toBe([]);
});

it('counts an old return of a delivered invoice as paid and handed back', function () {
    $sale = ($this->sell)(Sales::DELIVERY);
    ($this->giveBack)($sale, 1, 1, recorded: false);
    expect(($this->statement)()['rows'][1])->toMatchArray(['in_balance' => false, 'amount' => 10000, 'refund' => 0]);

    // بلا سجل لا يُعرف هل سبق التسليم أم تلاه
    ($this->deliver)($sale);
    expect(($this->ledger)(($this->statement)()))->toBe([
        ['فاتورة توصيل', 80000, 80000, 0],
        ['مرتجع', 10000, 10000, 0],
    ]);
});

// ---------------------------------------------------------------- المرتجعات

it('hands back the price of what a cash invoice returned', function () {
    $sale = ($this->sell)(Sales::CASH);
    ($this->at)('2026-03-02 10:00:00');
    ($this->giveBack)($sale, 1, 1);
    $partial = ($this->statement)();

    // «إرجاع كامل»: ما بقي من السطرين في الثانية نفسها، ويبقى المجموع القديم على الفاتورة
    ($this->at)('2026-03-03 10:00:00');
    ($this->giveBack)($sale, 0, 2);
    ($this->giveBack)($sale, 1, 2);
    $sale->update(['total' => 70000, 'retrieve' => 1]);
    $full = ($this->statement)();

    expect(($this->ledger)($partial))->toBe([
        ['فاتورة نقد', 80000, 80000, 0],
        ['مرتجع', 10000, 10000, 0],
    ])
        ->and($partial['rows'][0]['payment_status'])->toBe('paid')
        ->and(($this->ledger)($full))->toBe([
            ['فاتورة نقد', 80000, 80000, 0],
            ['مرتجع', 10000, 10000, 0],
            ['مرتجع', 70000, 70000, 0],
        ])
        ->and($full['rows'][0]['payment_status'])->toBeNull()
        ->and($full['rows'][2])->toMatchArray(['type' => 'return', 'date' => '2026-03-03T07:00:00.000000Z', 'amount' => 70000, 'refund' => 70000, 'notes' => 'أُعيد المبلغ نقداً'])
        ->and($full['summary'])->toMatchArray(['sales' => 80000, 'receipts' => 80000, 'returns' => 80000, 'refunds' => 80000, 'closing' => 0, 'sales_count' => 1]);
});

it('finds the returns made before they were recorded', function () {
    $sale = ($this->sell)(Sales::CASH);
    ($this->at)('2026-03-04 10:00:00');
    ($this->giveBack)($sale, 1, 2, recorded: false);

    $statement = ($this->statement)();

    expect(SaleReturn::count())->toBe(0)
        ->and(($this->ledger)($statement))->toBe([
            ['فاتورة نقد', 80000, 80000, 0],
            ['مرتجع', 20000, 20000, 0],
        ])
        ->and($statement['rows'][1]['date'])->toBe('2026-03-04T07:00:00.000000Z')
        ->and($statement['summary'])->toMatchArray(['returns' => 20000, 'refunds' => 20000, 'difference' => 0]);
});

it('tells an old return from a recorded one on the same line', function () {
    $sale = ($this->sell)(Sales::CASH);
    ($this->at)('2026-03-04 10:00:00');
    ($this->giveBack)($sale, 1, 1, recorded: false);
    ($this->at)('2026-03-08 10:00:00');
    ($this->giveBack)($sale, 1, 2);

    $statement = ($this->statement)();

    expect(($this->ledger)($statement))->toBe([
        ['فاتورة نقد', 80000, 80000, 0],
        ['مرتجع', 10000, 10000, 0],
        ['مرتجع', 20000, 20000, 0],
    ])
        ->and(array_column($statement['rows'], 'date'))->toBe(['2026-03-01T07:00:00.000000Z', '2026-03-04T07:00:00.000000Z', '2026-03-08T07:00:00.000000Z'])
        ->and($statement['summary']['returns'])->toBe(30000);
});

it('values what came back the same way in the invoice window', function () {
    $invoice = fn (Sales $sale, array $params = []) => $this->getJson('/api/get_sales_to_debtor_with_payments_items?'.http_build_query($params + ['id' => $sale->id]))->assertOk();
    $sale = ($this->sell)(Sales::CASH, lines: [[10000, 4]]);
    ($this->giveBack)($sale, 0, 1, recorded: false);
    ($this->at)('2026-03-02 10:00:00');
    ($this->giveBack)($sale, 0, 1);
    // عُدِّل السعر بعد الإرجاع: ما سُجّل يبقى بسعر يومه، وما لا سجل له يأخذ سعر السطر
    Sale_items::where('sale_id', $sale->id)->update(['price' => 8000]);
    Sales::whereKey($sale->id)->update(['total' => 16000]);

    expect(($this->statement)()['summary'])->toMatchArray(['sales' => 34000, 'returns' => 18000])
        ->and($invoice($sale, ['returns' => 1])->json('result.0.returned_amount'))->toBe(18000)
        ->and($invoice($sale)->json('result.0'))->not->toHaveKey('returned_amount')
        ->and($invoice(($this->sell)(Sales::CREDIT), ['returns' => 1])->json('result.0.returned_amount'))->toBe(0);
});

it('never counts more recorded returns than the line has', function () {
    // نسخة احتياطية أقدم استُرجعت: السطر عاد إلى قطعة مُرجعة واحدة، وبقي سجل إرجاع ثلاث
    $sale = ($this->sell)(Sales::CASH);
    ($this->giveBack)($sale, 1, 3);
    Sale_items::where('sale_id', $sale->id)->where('size', 1)->update(['returned_quantity' => 1]);
    $sale->update(['total' => 70000]);

    expect(($this->ledger)(($this->statement)()))->toBe([
        ['فاتورة نقد', 80000, 80000, 0],
        ['مرتجع', 10000, 10000, 0],
    ]);
});

it('takes a credit return off the debt first and hands back the rest', function () {
    $sale = ($this->sell)(Sales::CREDIT, 45000);
    ($this->at)('2026-03-02 10:00:00');
    ($this->giveBack)($sale, 1, 2);   // الصافي 60,000 والمدفوع 45,000: لا يُعاد شيء
    ($this->at)('2026-03-03 10:00:00');
    ($this->giveBack)($sale, 0, 1);   // الصافي 35,000: يُعاد 10,000
    ($this->at)('2026-03-04 10:00:00');
    ($this->giveBack)($sale, 0, 1);   // الصافي 10,000: يُعاد كل ثمن القطعة
    $statement = ($this->statement)();

    expect(($this->ledger)($statement))->toBe([
        ['فاتورة آجل', 80000, null, 80000],
        ['دفعة', null, 45000, 35000],
        ['مرتجع', null, 20000, 15000],
        ['مرتجع', 10000, 25000, 0],
        ['مرتجع', 25000, 25000, 0],
    ])
        ->and(array_slice(array_column($statement['rows'], 'notes'), 2))->toBe([
            'خُصم من الرصيد',
            'أُعيد منه نقداً 10,000 د.ع والباقي خُصم من الرصيد',
            'أُعيد المبلغ نقداً',
        ])
        ->and($statement['summary'])->toMatchArray(['sales' => 80000, 'receipts' => 45000, 'returns' => 70000, 'refunds' => 35000, 'difference' => 0, 'closing' => 0])
        ->and($statement['rows'][0]['payment_status'])->toBe('paid');
});

it('hands back everything paid when a whole credit invoice returns', function () {
    $sale = ($this->sell)(Sales::CREDIT, 20000, [[25000, 2]]);
    ($this->giveBack)($sale, 0, 2);
    $statement = ($this->statement)();

    // كلها في ثانية البيع: الفاتورة ثم الدفعة ثم المرتجع
    expect(($this->ledger)($statement))->toBe([
        ['فاتورة آجل', 50000, null, 50000],
        ['دفعة', null, 20000, 30000],
        ['مرتجع', 20000, 50000, 0],
    ])
        ->and($statement['rows'][0]['payment_status'])->toBeNull();
});

it('explains what an old credit return handed back', function () {
    $sale = ($this->sell)(Sales::CREDIT, 70000);
    ($this->at)('2026-03-06 10:00:00');
    expect(($this->giveBack)($sale, 0, 1, recorded: false))->toBe(15000.0)
        ->and(($this->ledger)(($this->statement)())[2])->toBe(['مرتجع', 15000, 25000, 0]);

    ($this->at)('2026-03-09 10:00:00');
    expect(($this->giveBack)($sale, 1, 1, recorded: false))->toBe(10000.0);
    $statement = ($this->statement)();

    // لا يُعرف كم أُعيد في كل منهما، فيُذكر المجموع 25,000 مع آخرهما
    expect(($this->ledger)($statement))->toBe([
        ['فاتورة آجل', 80000, null, 80000],
        ['دفعة', null, 70000, 10000],
        ['مرتجع', null, 25000, -15000],
        ['مرتجع', 25000, 10000, 0],
    ])
        ->and($statement['rows'][3]['notes'])->toBe('أُعيد نقداً 25,000 د.ع')
        ->and($statement['summary'])->toMatchArray(['receipts' => 70000, 'returns' => 35000, 'refunds' => 25000, 'difference' => 0]);
});

it('keeps old and recorded refunds of one credit invoice apart', function () {
    $sale = ($this->sell)(Sales::CREDIT, 70000);
    ($this->at)('2026-03-06 10:00:00');
    ($this->giveBack)($sale, 0, 1, recorded: false);   // 15,000
    ($this->at)('2026-03-09 10:00:00');
    ($this->giveBack)($sale, 1, 1);                     // 10,000

    expect(($this->ledger)(($this->statement)()))->toBe([
        ['فاتورة آجل', 80000, null, 80000],
        ['دفعة', null, 70000, 10000],
        ['مرتجع', 15000, 25000, 0],
        ['مرتجع', 10000, 10000, 0],
    ]);
});

it('shows a refund that has no return at all', function () {
    $sale = ($this->sell)(Sales::CREDIT, 30000);
    ($this->at)('2026-03-07 10:00:00');
    ($this->setAccount)($sale, 20000, 60000);
    $statement = ($this->statement)();

    expect(($this->ledger)($statement))->toBe([
        ['فاتورة آجل', 80000, null, 80000],
        ['دفعة', null, 30000, 50000],
        ['مرتجع', 10000, null, 60000],
    ])
        ->and($statement['rows'][2])->toMatchArray(['date' => '2026-03-07T07:00:00.000000Z', 'amount' => 0, 'refund' => 10000, 'notes' => 'مبلغ أُعيد للعميل بلا تفاصيل'])
        ->and($statement['summary'])->toMatchArray(['receipts' => 30000, 'returns' => 0, 'refunds' => 10000, 'difference' => 0]);
});

it('shows a payment that was never itemised', function () {
    $sale = ($this->sell)(Sales::CREDIT);
    ($this->at)('2026-03-07 10:00:00');
    ($this->pay)($sale, 10000);
    ($this->setAccount)($sale, 35000.25, 44999.75);
    $statement = ($this->statement)();

    expect(($this->ledger)($statement))->toBe([
        ['فاتورة آجل', 80000, null, 80000],
        ['دفعة', null, 25000.25, 54999.75],
        ['دفعة', null, 10000, 44999.75],
    ])
        ->and($statement['rows'][1])->toMatchArray(['type' => 'payment', 'date' => '2026-03-01T07:00:00.000000Z', 'amount' => 25000.25, 'notes' => 'دفعة سابقة بلا تفاصيل'])
        ->and($statement['summary'])->toMatchArray(['receipts' => 35000.25, 'difference' => 0]);
});

// ---------------------------------------------------------------- تحويل الفاتورة

it('treats a cash invoice turned into credit as never paid', function () {
    $sale = ($this->sell)(Sales::CASH);
    ($this->at)('2026-03-02 10:00:00');
    ($this->giveBack)($sale, 0, 1);
    ($this->at)('2026-03-03 10:00:00');
    ($this->giveBack)($sale, 1, 1, recorded: false);
    ($this->at)('2026-03-05 10:00:00');
    ($this->toCredit)($sale, 5000);
    $statement = ($this->statement)();

    expect(($this->ledger)($statement))->toBe([
        ['فاتورة آجل', 80000, null, 80000],
        ['مرتجع', null, 25000, 55000],
        ['مرتجع', null, 10000, 45000],
        ['دفعة', null, 5000, 40000],
    ])
        ->and($statement['summary'])->toMatchArray(['sales' => 80000, 'receipts' => 5000, 'returns' => 35000, 'refunds' => 0, 'difference' => 0, 'closing' => 40000]);
});

it('treats a credit invoice turned into cash as fully paid', function () {
    $sale = ($this->sell)(Sales::CREDIT, 20000);
    ($this->at)('2026-03-02 10:00:00');
    ($this->giveBack)($sale, 0, 1);
    ($this->at)('2026-03-05 10:00:00');
    ($this->toCash)($sale);
    $statement = ($this->statement)();

    expect(($this->ledger)($statement))->toBe([
        ['فاتورة نقد', 80000, 80000, 0],
        ['مرتجع', 25000, 25000, 0],
    ])
        ->and($statement['summary'])->toMatchArray(['sales' => 80000, 'receipts' => 80000, 'returns' => 25000, 'refunds' => 25000, 'difference' => 0, 'closing' => 0]);
});

// ---------------------------------------------------------------- الترتيب والفترة

it('never puts a payment before its invoice', function () {
    $sale = ($this->sell)(Sales::CREDIT, 20000);
    CustomerPaymentHistories::query()->update(['created_at' => '2026-03-01 06:59:59']);
    ($this->at)('2026-02-20 10:00:00');
    ($this->sell)(Sales::CASH, 0, [[1000, 1]]);
    $statement = ($this->statement)();

    expect(array_column($statement['rows'], 'label'))->toBe(['فاتورة نقد', 'فاتورة آجل', 'دفعة'])
        ->and($statement['rows'][2])->toMatchArray(['sale_id' => $sale->id, 'date' => '2026-03-01T07:00:00.000000Z', 'balance' => 60000]);
});

it('cuts a period at midnight in Baghdad and carries the balance into it', function () {
    ($this->at)('2026-02-28 23:59:59');
    $first = ($this->sell)(Sales::CREDIT);
    ($this->at)('2026-03-01 00:00:00');
    ($this->pay)($first, 30000);
    ($this->at)('2026-03-31 23:59:59');
    ($this->sell)(Sales::CREDIT, 0, [[25000, 1]]);
    ($this->at)('2026-04-01 00:00:00');
    ($this->pay)($first, 5000);

    $march = ($this->statement)(['date_from' => '2026-03-01', 'date_to' => '2026-03-31']);
    expect(($this->ledger)($march))->toBe([
        ['دفعة', null, 30000, 50000],
        ['فاتورة آجل', 25000, null, 75000],
    ])
        ->and($march['opening_balance'])->toBe(80000)
        ->and($march['closing_balance'])->toBe(75000)
        ->and($march['totals'])->toBe(['debit' => 25000, 'credit' => 30000, 'amount' => 55000, 'refund' => 0])
        // الملخص للحساب كله مهما كانت الفترة
        ->and($march['summary'])->toMatchArray(['sales' => 105000, 'receipts' => 35000, 'closing' => 70000]);

    $april = ($this->statement)(['date_from' => '2026-04-01']);
    expect(($this->ledger)($april))->toBe([['دفعة', null, 5000, 70000]])
        ->and([$april['opening_balance'], $april['closing_balance']])->toBe([75000, 70000]);

    $february = ($this->statement)(['date_to' => '2026-02-28']);
    expect(($this->ledger)($february))->toBe([['فاتورة آجل', 80000, null, 80000]])
        ->and([$february['opening_balance'], $february['closing_balance']])->toBe([null, 80000]);

    $oneDay = ($this->statement)(['date_from' => '2026-03-01', 'date_to' => '2026-03-01']);
    expect(($this->ledger)($oneDay))->toBe([['دفعة', null, 30000, 50000]]);

    $quiet = ($this->statement)(['date_from' => '2026-03-10', 'date_to' => '2026-03-20']);
    expect($quiet)->toMatchArray(['rows' => [], 'opening_balance' => 50000, 'closing_balance' => 50000, 'total' => 0, 'last_page' => 1]);

    $payments = ($this->statement)(['tab' => 'receipts', 'date_from' => '2026-03-01', 'date_to' => '2026-03-31']);
    expect($payments['totals']['amount'])->toBe(30000)
        ->and([$payments['opening_balance'], $payments['closing_balance']])->toBe([null, null]);
});

// ---------------------------------------------------------------- التبويبات والفلاتر

it('lists every tab with totals that equal the summary', function () {
    ($this->at)('2026-03-01 10:00:00');
    $cash = ($this->sell)(Sales::CASH);
    ($this->at)('2026-03-02 10:00:00');
    $delivered = ($this->sell)(Sales::DELIVERY, 0, [[42500, 1]]);
    ($this->deliver)($delivered);
    ($this->at)('2026-03-03 10:00:00');
    $credit = ($this->sell)(Sales::CREDIT, 70000);
    ($this->at)('2026-03-04 10:00:00');
    ($this->giveBack)($cash, 1, 1);
    ($this->at)('2026-03-05 10:00:00');
    ($this->giveBack)($credit, 0, 1);
    ($this->at)('2026-03-06 10:00:00');
    $onTheWay = ($this->sell)(Sales::DELIVERY, 0, [[9000, 2]]);
    ($this->at)('2026-03-07 10:00:00');
    ($this->giveBack)($onTheWay, 0, 1);

    $summary = ($this->statement)()['summary'];
    $row = fn (array $row) => [$row['type'], $row['label'], $row['invoice_number'], $row['amount'], $row['refund']];

    $sales = ($this->statement)(['tab' => 'sales']);
    expect(array_map($row, $sales['rows']))->toBe([
        ['sale', 'فاتورة نقد', $cash->invoice_number, 80000, 0],
        ['sale', 'فاتورة توصيل', $delivered->invoice_number, 42500, 0],
        ['sale', 'فاتورة آجل', $credit->invoice_number, 80000, 0],
        ['sale', 'فاتورة توصيل', $onTheWay->invoice_number, 18000, 0],
    ])
        ->and($sales['totals']['amount'])->toBe(202500)
        ->and($summary['sales'])->toBe(202500);

    $receipts = ($this->statement)(['tab' => 'receipts']);
    expect(array_map($row, $receipts['rows']))->toBe([
        ['payment', 'قبض فاتورة نقد', $cash->invoice_number, 80000, 0],
        ['payment', 'قبض فاتورة توصيل', $delivered->invoice_number, 42500, 0],
        ['payment', 'دفعة', $credit->invoice_number, 70000, 0],
    ])
        ->and($receipts['totals']['amount'])->toBe(192500)
        ->and($summary['receipts'])->toBe(192500);

    $returns = ($this->statement)(['tab' => 'returns']);
    expect(array_map($row, $returns['rows']))->toBe([
        ['return', 'مرتجع', $cash->invoice_number, 10000, 10000],
        ['return', 'مرتجع', $credit->invoice_number, 25000, 15000],
        ['return', 'مرتجع', $onTheWay->invoice_number, 9000, 0],
    ])
        ->and($returns['totals'])->toBe(['debit' => 25000, 'credit' => 35000, 'amount' => 35000, 'refund' => 25000])
        ->and([$summary['returns'], $summary['refunds']])->toBe([35000, 25000]);

    // 202,500 − 192,500 − 35,000 + 25,000 = 0
    expect($summary)->toMatchArray(['closing' => 0, 'sales_count' => 3, 'in_delivery' => ['count' => 1, 'amount' => 9000]]);

    foreach ([$sales, $receipts, $returns] as $tab) {
        expect($tab)->toMatchArray(['balance_available' => false, 'balance_note' => null, 'closing_balance' => null, 'summary' => $summary])
            ->and(array_filter(array_column($tab['rows'], 'balance')))->toBe([]);
    }
});

it('keeps every move of the invoices that have a payment status', function () {
    $cash = ($this->sell)(Sales::CASH);
    ($this->giveBack)($cash, 1, 1);
    ($this->at)('2026-03-02 10:00:00');
    $partly = ($this->sell)(Sales::CREDIT, 20000);
    ($this->giveBack)($partly, 1, 1);
    ($this->at)('2026-03-03 10:00:00');
    ($this->sell)(Sales::CREDIT, 0, [[33000, 1]]);
    ($this->at)('2026-03-04 10:00:00');
    ($this->sell)(Sales::DELIVERY);
    $returned = ($this->sell)(Sales::CASH, 0, [[5000, 1]]);
    ($this->giveBack)($returned, 0, 1);

    $moves = fn (array $params) => array_map(
        fn ($row) => [$row['label'], $row['amount']],
        ($this->statement)($params)['rows']
    );

    expect($moves(['payment_status' => 'paid']))->toBe([['فاتورة نقد', 80000], ['مرتجع', 10000]])
        ->and($moves(['payment_status' => 'partially_paid']))->toBe([['فاتورة آجل', 80000], ['دفعة', 20000], ['مرتجع', 10000]])
        ->and($moves(['payment_status' => 'unpaid']))->toBe([['فاتورة آجل', 33000]])
        ->and($moves(['payment_status' => 'partially_paid', 'tab' => 'sales']))->toBe([['فاتورة آجل', 80000]])
        // لا معنى له في القبض والمرتجعات فيُهمل
        ->and($moves(['payment_status' => 'unpaid', 'tab' => 'receipts']))->toBe([['قبض فاتورة نقد', 80000], ['دفعة', 20000], ['قبض فاتورة نقد', 5000]])
        ->and($moves(['payment_status' => 'unpaid', 'tab' => 'returns']))->toHaveCount(3);

    $filtered = ($this->statement)(['payment_status' => 'partially_paid', 'date_from' => '2026-03-01']);
    expect($filtered)->toMatchArray([
        'totals' => ['debit' => 80000, 'credit' => 30000, 'amount' => 110000, 'refund' => 0],
        'balance_available' => false,
        'opening_balance' => null,
        'closing_balance' => null,
        'balance_note' => 'عمود الرصيد لا يظهر مع فلتر حالة الدفع لأن الحركات المعروضة جزء من الحساب.',
    ])
        ->and(array_column($filtered['rows'], 'balance'))->toBe([null, null, null])
        ->and($filtered['summary']['closing'])->toBe(83000);
});

it('pages the moves without changing a single balance', function () {
    for ($day = 1; $day <= 12; $day++) {
        ($this->at)("2026-03-{$day} 10:00:00");
        ($this->sell)(Sales::CREDIT, $day % 2 * 1000, [[10000 + $day, 1]]);
    }
    $all = ($this->statement)();   // 12 فاتورة و6 دفعات
    expect($all['rows'])->toHaveCount(18);

    foreach (['oldest' => $all['rows'], 'newest' => array_reverse($all['rows'])] as $sort => $expected) {
        $pages = array_map(fn (int $page) => ($this->statement)(['sort' => $sort, 'page' => $page, 'per_page' => 7]), [1, 2, 3]);

        expect(array_merge(...array_column($pages, 'rows')))->toBe($expected)
            ->and(array_map(fn ($page) => count($page['rows']), $pages))->toBe([7, 7, 4]);
        foreach ($pages as $i => $page) {
            expect($page)->toMatchArray(['page' => $i + 1, 'per_page' => 7, 'total' => 18, 'last_page' => 3, 'totals' => $all['totals'], 'closing_balance' => 114078]);
        }
    }

    // بلا ترتيب ولا صفحة: أحدث 15 حركة
    expect(($this->fetch)()->json('result.rows'))->toBe(array_slice(array_reverse($all['rows']), 0, 15))
        ->and(($this->statement)(['page' => 2])['rows'])->toBe([])
        ->and(($this->statement)(['page' => PHP_INT_MAX]))->toMatchArray(['rows' => [], 'total' => 18]);
});

// ---------------------------------------------------------------- حساب لا يطابق

it('hides the balance and says why when the moves do not add up', function (float $recorded, int|float $difference) {
    ($this->sell)(Sales::CREDIT, 20000);
    $this->customer->update(['remaining_amount' => $recorded]);

    $statement = ($this->statement)(['date_from' => '2026-03-01']);

    expect($statement)->toMatchArray([
        'balance_available' => false,
        'balance_note' => 'مجموع الحركات لا يطابق الرصيد المسجّل للعميل، والفرق 5,000.50 د.ع.',
        'opening_balance' => null,
        'closing_balance' => null,
    ])
        ->and($statement['summary'])->toMatchArray(['difference' => $difference, 'closing' => $recorded])
        ->and(($this->ledger)($statement))->toBe([['فاتورة آجل', 80000, null, null], ['دفعة', null, 20000, null]])
        ->and(($this->statement)(['tab' => 'sales'])['balance_note'])->toBeNull()
        ->and(($this->statement)(['payment_status' => 'unpaid'])['balance_note'])->toStartWith('عمود الرصيد لا يظهر مع فلتر');
})->with([
    'more is recorded' => [65000.5, 5000.5],
    'less is recorded' => [54999.5, -5000.5],
]);

it('adds and compares amounts to the fils', function () {
    // مبالغ يترك ضربها في 100 كسراً: 0.29 تصير 28.999
    $sale = ($this->sell)(Sales::CREDIT, 0.29, [[4.35, 2], [1000, 1]]);
    ($this->at)('2026-03-02 10:00:00');
    ($this->pay)($sale, 1.15);
    ($this->giveBack)($sale, 0, 1);

    expect(($this->ledger)(($this->statement)()))->toBe([
        ['فاتورة آجل', 1008.7, null, 1008.7],
        ['دفعة', null, 0.29, 1008.41],
        ['دفعة', null, 1.15, 1007.26],
        ['مرتجع', null, 4.35, 1002.91],
    ]);
});

// ---------------------------------------------------------------- لمن الحساب

it('shows the invoices of this customer whoever sold them', function () {
    $mine = ($this->sell)(Sales::CREDIT, 1000);
    $other = Shop::customer(['name' => 'زينب محمد']);
    $hers = ($this->sell)(Sales::CREDIT, 2000, customer: $other);
    ($this->giveBack)($hers, 1, 1);
    $nobody = ($this->sell)(Sales::CASH);
    $nobody->update(['debtor_user_id' => null]);

    Shop::signIn(User::factory()->create());
    $statement = ($this->statement)();

    expect(array_column($statement['rows'], 'sale_id'))->toBe([$mine->id, $mine->id])
        ->and($statement['summary'])->toMatchArray(['sales' => 80000, 'receipts' => 1000, 'returns' => 0, 'closing' => 79000])
        ->and(($this->statement)(['id' => $other->id])['summary'])->toMatchArray(['sales' => 80000, 'receipts' => 2000, 'returns' => 10000, 'closing' => 68000]);
});

it('opens an empty statement for a new customer', function () {
    expect(($this->statement)())->toMatchArray([
        'rows' => [],
        'totals' => ['debit' => 0, 'credit' => 0, 'amount' => 0, 'refund' => 0],
        'closing_balance' => 0,
        'balance_available' => true,
        'total' => 0,
        'last_page' => 1,
    ]);
});

it('answers 404 for a customer who does not exist', function () {
    ($this->fetch)(['id' => (string) Str::uuid()])->assertNotFound()->assertJson(['code' => 404, 'message' => 'العميل غير موجود']);
});

it('refuses bad parameters', function (array $params, string $field) {
    $response = ($this->fetch)($params)->assertStatus(400)->assertJsonPath('message', 'حصل خطأ في المدخلات');

    expect(array_keys($response->json('errors')))->toBe([$field])
        // لكل خطأ رسالة عربية
        ->and($response->json("errors.{$field}.0"))->toMatch('/^[\p{Arabic}\s\d]+$/u');
})->with([
    'no customer' => [['id' => ''], 'id'],
    'an id that is not a uuid' => [['id' => "1' or 1=1"], 'id'],
    'an id list' => [['id' => ['a', 'b']], 'id'],
    'an unknown tab' => [['tab' => 'purchases'], 'tab'],
    'a tab list' => [['tab' => ['all']], 'tab'],
    'an impossible date' => [['date_from' => '2026-02-30'], 'date_from'],
    'a date in another format' => [['date_to' => '31/12/2026'], 'date_to'],
    'a date list' => [['date_from' => ['2026-01-01'], 'date_to' => '2026-01-02'], 'date_from'],
    'an end date list' => [['date_from' => '2026-01-01', 'date_to' => ['x' => '2026-01-02']], 'date_to'],
    'an end before the start' => [['date_from' => '2026-03-02', 'date_to' => '2026-03-01'], 'date_to'],
    'an unknown payment status' => [['payment_status' => 'late'], 'payment_status'],
    'a payment status list' => [['payment_status' => ['paid']], 'payment_status'],
    'an unknown order' => [['sort' => 'amount'], 'sort'],
    'an order list' => [['sort' => ['newest']], 'sort'],
    'page zero' => [['page' => 0], 'page'],
    'a page that is not a number' => [['page' => 'two'], 'page'],
    'a page list' => [['page' => [1]], 'page'],
    'a page too large for a number' => [['page' => '99999999999999999999'], 'page'],
    'a page size of zero' => [['per_page' => 0], 'per_page'],
    'a page size over 100' => [['per_page' => 101], 'per_page'],
    'a page size list' => [['per_page' => [10]], 'per_page'],
]);

it('treats empty parameters as not sent', function () {
    ($this->sell)(Sales::CASH);

    ($this->fetch)(['tab' => '', 'date_from' => '', 'date_to' => '', 'payment_status' => '', 'sort' => '', 'page' => '', 'per_page' => ''])
        ->assertOk()
        ->assertJsonPath('result.per_page', 15)
        ->assertJsonPath('result.balance_available', true)
        ->assertJsonCount(1, 'result.rows');
});

it('is for signed in users only', function () {
    $this->app['auth']->forgetGuards();

    ($this->fetch)()->assertUnauthorized();
});

it('reads the account with the same few queries however long it is', function () {
    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->statement)();

        return tap(count(DB::getQueryLog()), fn () => DB::disableQueryLog());
    };

    $fill = function () {
        foreach ([Sales::CASH, Sales::CREDIT, Sales::DELIVERY] as $type) {
            ($this->giveBack)(($this->sell)($type, $type === Sales::CREDIT ? 5000 : 0), 1, 1);
        }
    };
    $fill();
    $few = $count();
    for ($i = 0; $i < 10; $i++) {
        $fill();
    }

    expect($count())->toBe($few)->toBeLessThanOrEqual(6);
});

// ---------------------------------------------------------------- حسابات عشوائية

it('matches a running tally of random accounts', function () {
    $random = new Randomizer(new Mt19937(20261214));
    $chance = fn (int $percent) => $random->getInt(1, 100) <= $percent;
    // مبالغ بالدينار وأجزائه: 250 إلى 100,000
    $amount = fn () => $random->getInt(1, 400) * 250 + $random->getInt(0, 3) * 0.25;

    for ($round = 0; $round < 25; $round++) {
        $customer = Shop::customer(['name' => "عميل {$round}"]);
        // ما يجب أن يقوله الكشف عن كل فاتورة، يُجمع مع كل عملية دون الرجوع إلى القاعدة
        $tally = [];
        $sales = [];
        $now = Carbon::parse('2026-01-01 05:00:00')->toImmutable();

        for ($step = 0; $step < 30; $step++) {
            $now = $now->addMinutes($random->getInt(0, 4000));
            $this->travelTo($now);
            $i = $sales ? $random->getInt(0, count($sales) - 1) : null;

            if ($i === null || $chance(30)) {
                $lines = array_map(fn () => [$amount(), $random->getInt(1, 4)], range(1, $random->getInt(1, 3)));
                $total = array_sum(array_map(fn ($line) => $line[0] * $line[1], $lines));
                $type = $random->getInt(0, 2);
                $paid = $type === Sales::CREDIT ? min($total, $random->getInt(0, 3) * $amount()) : 0;
                $sales[] = ($this->sell)($type, $paid, $lines, $customer);
                $tally[] = [
                    'sales' => $total,
                    'receipts' => $type === Sales::CASH ? $total : $paid,
                    'returns' => 0,
                    'refunds' => 0,
                    'old' => 0,
                ];

                continue;
            }

            $sale = $sales[$i]->refresh();
            $row = &$tally[$i];
            $net = $row['sales'] - $row['returns'];
            $onTheWay = $sale->sale_type === Sales::DELIVERY && $sale->sale_type_delivery === Sales::IN_DELIVERY;

            if ($onTheWay && $chance(50)) {
                ($this->deliver)($sale);
                // مرتجع قديم بلا سجل: لا يُعرف أنه سبق التسليم، فيُعد مقبوضاً ثم مُعاداً
                $row['receipts'] = $net + $row['old'];
                $row['refunds'] = $row['old'];
            } elseif ($sale->sale_type === Sales::CREDIT && $chance(50)) {
                $remaining = (float) ($this->account)($sale)->remaining_amount;
                if ($remaining > 0) {
                    $payment = $chance(30) ? $remaining : min($remaining, $amount());
                    ($this->pay)($sale, $payment);
                    $row['receipts'] += $payment;
                }
            } elseif ($sale->sale_type === Sales::CREDIT && $sale->retrieve === 0 && $chance(15)) {
                ($this->toCash)($sale);
                $row['receipts'] = $row['sales'];
                $row['refunds'] = $row['returns'];
            } elseif ($sale->sale_type === Sales::CASH && $sale->retrieve === 0 && $chance(25)) {
                $paid = min($net, $random->getInt(0, 1) * $amount());
                ($this->toCredit)($sale, $paid);
                $row['receipts'] = $paid;
                $row['refunds'] = 0;
            } elseif ($sale->retrieve === 0) {
                $open = Sale_items::where('sale_id', $sale->id)->whereColumn('returned_quantity', '<', 'quantity')->get();
                $line = $open[$random->getInt(0, $open->count() - 1)];
                $quantity = $random->getInt(1, $line->quantity - $line->returned_quantity);
                $recorded = $chance(60);
                $row['refunds'] += ($this->giveBack)($sale, (int) $line->size, $quantity, $recorded);
                $row['returns'] += $line->price * $quantity;
                $row['old'] += $recorded ? 0 : $line->price * $quantity;
            }
            unset($row);
        }

        $counted = array_filter($tally, fn ($i) => $sales[$i]->refresh()->sale_type !== Sales::DELIVERY || $sales[$i]->sale_type_delivery === Sales::DELIVERED, ARRAY_FILTER_USE_KEY);
        $sum = fn (string $figure) => round(array_sum(array_column($counted, $figure)), 2);

        $service = app(CustomerStatementService::class);
        $read = fn (array $filters = []) => $service->statement($customer->id, $filters + ['tab' => 'all', 'date_from' => null, 'date_to' => null, 'payment_status' => null]);
        $statement = $read();
        $summary = $statement['summary'];
        $remaining = (float) $customer->fresh()->remaining_amount;

        expect($statement['balance_note'])->toBeNull("الحساب {$round}")
            ->and((float) end($statement['rows'])['balance'])->toBe($remaining)
            ->and((float) $statement['closing_balance'])->toBe($remaining)
            ->and((float) $summary['sales'])->toBe($sum('sales'))
            ->and((float) $summary['receipts'])->toBe($sum('receipts'))
            ->and((float) $summary['returns'])->toBe($sum('returns'))
            ->and((float) $summary['refunds'])->toBe($sum('refunds'))
            ->and(round($summary['sales'] - $summary['receipts'] - $summary['returns'] + $summary['refunds'] + $summary['difference'], 2))->toBe((float) $summary['closing'])
            ->and((float) $read(['tab' => 'sales'])['totals']['amount'])->toBe($sum('sales'))
            ->and((float) $read(['tab' => 'receipts'])['totals']['amount'])->toBe($sum('receipts'))
            ->and((float) $read(['tab' => 'returns'])['totals']['amount'])->toBe($sum('returns'))
            ->and((float) $read(['tab' => 'returns'])['totals']['refund'])->toBe($sum('refunds'));

        // أي يوم يقسم الحساب إلى فترتين متصلتين: تنتهي الأولى بما تبدأ به الثانية
        $day = Carbon::parse('2026-01-01')->addDays($random->getInt(0, 60));
        $before = $read(['date_to' => $day->format('Y-m-d')]);
        $after = $read(['date_from' => $day->addDay()->format('Y-m-d')]);
        expect($before['closing_balance'])->toBe($after['opening_balance'])
            ->and((float) $after['closing_balance'])->toBe($remaining)
            ->and([...$before['rows'], ...$after['rows']])->toBe($statement['rows']);
    }
});
