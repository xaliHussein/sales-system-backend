<?php

use App\Models\CustomerPaymentHistories;
use App\Models\DebtorUsers;
use App\Models\PaymentDate;
use App\Models\Sale_items;
use App\Models\SaleReturn;
use App\Models\Sales;
use Tests\Support\Shop;

// تحويل الفاتورة بين النقد والآجل، وتسليم التوصيل، وإضافة بيانات العميل على فاتورة محفوظة.

beforeEach(function () {
    $this->user = Shop::signIn();
    $this->item = Shop::item($this->user, 20, 20000);
    $this->customer = Shop::customer(['name' => 'علي حسن', 'phone' => '07901112233', 'city' => 'الشامية']);

    // أربع قطع بسعر 20,000: المجموع 80,000
    $this->sell = function (array $data = []): Sales {
        $id = $this->postJson('/api/add_sales', $data + [
            'sale_type' => Sales::CASH, 'variants' => [Shop::variant($this->item, 4, 20000)],
        ])->assertOk()->json('result.0.id');

        return Sales::find($id);
    };

    $this->sellCredit = fn (int $paid = 0) => ($this->sell)([
        'sale_type' => Sales::CREDIT, 'debtor_id' => $this->customer->id, 'payment_amount' => $paid,
    ]);

    $this->returnOne = fn (Sales $sale) => $this->postJson('/api/retrieve_item', [
        'sale_item_id' => Sale_items::where('sale_id', $sale->id)->sole()->id, 'quantity' => 1,
    ])->assertOk();

    $this->toCredit = fn (Sales $sale, array $data = []) => $this->postJson('/api/change_sale_type', $data + [
        'sale_id' => $sale->id, 'sale_type' => 1, 'debtor_id' => $this->customer->id,
    ]);

    $this->toCash = fn (Sales $sale, array $data = []) => $this->postJson('/api/change_debit_type', $data + [
        'sale_id' => $sale->id,
        'debtor_user_id' => $sale->debtor_user_id,
        'payment_date_id' => PaymentDate::where('sale_id', $sale->id)->value('id'),
    ]);
});

// ---------------------------------------------------------------- نقد ← آجل

it('turns a cash invoice into a debt of its net', function () {
    $sale = ($this->sell)();
    ($this->returnOne)($sale);

    $response = ($this->toCredit)($sale, ['payment_amount' => 15000])
        ->assertOk()
        ->assertJsonPath('message', 'تم تغير حالة البيع بنجاح.')
        ->assertJsonPath('result.0.sale_type', 1)
        ->assertJsonCount(1, 'result.0.sale_items');

    $payment = PaymentDate::sole();
    expect($response->json('result.0.id'))->toBe($sale->id)
        ->and($sale->fresh()->only('debtor_user_id', 'name', 'phone', 'city'))->toBe([
            'debtor_user_id' => $this->customer->id, 'name' => 'علي حسن', 'phone' => '07901112233', 'city' => 'الشامية',
        ])
        ->and($sale->fresh()->total)->toEqual(60000)
        ->and($payment->only('sale_id', 'debtor_user_id'))->toBe(['sale_id' => $sale->id, 'debtor_user_id' => $this->customer->id])
        ->and($payment->amount_paid)->toEqual(15000)
        ->and($payment->remaining_amount)->toEqual(45000)
        ->and(CustomerPaymentHistories::sole()->amount_paid)->toEqual(15000)
        ->and($this->customer->fresh()->remaining_amount)->toEqual(45000)
        // صارت كأنها لم تُدفع: ما رجع قبل التحويل لم يُعَد ثمنه.
        ->and(SaleReturn::sole()->amount)->toEqual(20000)
        ->and(SaleReturn::sole()->refund_amount)->toEqual(0)
        ->and($this->item->fresh()->quantity)->toBe(17);
});

it('accepts the old conversion payload with an empty payment', function (mixed $payment) {
    $sale = ($this->sell)();

    ($this->toCredit)($sale, ['payment_amount' => $payment])->assertOk();

    expect(PaymentDate::sole()->amount_paid)->toEqual(0)
        ->and($this->customer->fresh()->remaining_amount)->toEqual(80000);
})->with([null, '', 0]);

it('creates the customer while converting', function () {
    $sale = ($this->sell)();

    ($this->toCredit)($sale, ['customer_type' => 'new', 'name' => 'زينب محمد', 'phone' => '٠٧٨٠١٢٣٤٥٦٧', 'payment_amount' => 80000])->assertOk();

    $new = DebtorUsers::where('phone', '07801234567')->sole();
    expect($sale->fresh()->only('debtor_user_id', 'name'))->toBe(['debtor_user_id' => $new->id, 'name' => 'زينب محمد'])
        ->and($new->remaining_amount)->toEqual(0)
        ->and(PaymentDate::sole()->remaining_amount)->toEqual(0)
        ->and($this->customer->fresh()->remaining_amount)->toEqual(0);
});

it('moves the invoice to whoever the debt is on', function () {
    $sale = ($this->sell)(['customer_type' => 'new', 'name' => 'زينب محمد', 'phone' => '07801234567']);

    ($this->toCredit)($sale, ['customer_type' => 'existing'])->assertOk();

    expect($sale->fresh()->only('debtor_user_id', 'name', 'phone'))->toBe([
        'debtor_user_id' => $this->customer->id, 'name' => 'علي حسن', 'phone' => '07901112233',
    ])
        ->and($this->customer->fresh()->remaining_amount)->toEqual(80000)
        ->and(DebtorUsers::where('phone', '07801234567')->sole()->remaining_amount)->toEqual(0);
});

it('refuses a bad conversion and changes nothing', function (array $data, string $field, string $message) {
    $sale = ($this->sell)();
    ($this->returnOne)($sale);

    ($this->toCredit)($sale, $data)
        ->assertStatus(400)
        ->assertJsonPath('message', 'حصل خطأ في المدخلات')
        ->assertJsonPath("errors.{$field}", [$message]);

    expect($sale->fresh()->only('sale_type', 'debtor_user_id', 'name'))->toBe(['sale_type' => 0, 'debtor_user_id' => null, 'name' => null])
        ->and(PaymentDate::count())->toBe(0)
        ->and(CustomerPaymentHistories::count())->toBe(0)
        ->and(DebtorUsers::count())->toBe(1)
        ->and($this->customer->fresh()->remaining_amount)->toEqual(0)
        ->and(SaleReturn::sole()->refund_amount)->toEqual(20000);
})->with([
    // أقل من المجموع الأصلي وأكبر من الصافي بعد الإرجاع
    'a payment above the net' => [['payment_amount' => 60000.01], 'payment_amount', 'الدفعة الأولى أكبر من مجموع الفاتورة'],
    'the same for a new customer' => [['customer_type' => 'new', 'name' => 'زينب', 'payment_amount' => 70000], 'payment_amount', 'الدفعة الأولى أكبر من مجموع الفاتورة'],
    'a negative payment' => [['payment_amount' => -1], 'payment_amount', 'الدفعة الأولى لا يمكن أن تكون سالبة'],
    'no customer' => [['debtor_id' => null], 'debtor_id', 'اختر العميل'],
    'an unknown customer' => [['debtor_id' => '3f2b8a3e-1111-4222-8333-444455556666'], 'debtor_id', 'العميل غير موجود'],
    'a new customer with a used phone' => [['customer_type' => 'new', 'name' => 'زينب', 'phone' => '07901112233'], 'phone', 'رقم الهاتف مسجّل للعميل «علي حسن»'],
    'a type other than credit' => [['sale_type' => 2], 'sale_type', 'نوع البيع غير صالح'],
    'an unknown invoice' => [['sale_id' => '3f2b8a3e-1111-4222-8333-444455556666'], 'sale_id', 'هذه الفاتورة غير موجود'],
]);

it('converts only an open cash invoice', function (Closure $prepare, string $message) {
    $sale = $prepare->call($this);
    $before = [$sale->fresh()->toArray(), PaymentDate::count(), $this->customer->fresh()->remaining_amount];

    ($this->toCredit)($sale, ['payment_amount' => 1000])->assertStatus(400)->assertJsonPath('message', $message);

    expect([$sale->fresh()->toArray(), PaymentDate::count(), $this->customer->fresh()->remaining_amount])->toBe($before);
})->with([
    'credit already' => [fn () => ($this->sellCredit)(), 'هذه الفاتورة آجلة من قبل'],
    'delivery' => [fn () => ($this->sell)(['sale_type' => 2, 'name' => 'زينب', 'city' => 'عفك']), 'لا يمكن تحويل فاتورة توصيل إلى آجل'],
    'fully returned' => [function () {
        $sale = ($this->sell)();
        $this->postJson('/api/retrieve_all_items', ['sale_id' => $sale->id])->assertOk();

        return $sale;
    }, 'لا يمكن تحويل فاتورة راجعة بالكامل إلى آجل'],
]);

// ---------------------------------------------------------------- آجل ← نقد

it('settles a credit invoice as cash and keeps it on the customer', function () {
    $sale = ($this->sellCredit)(10000);
    $other = ($this->sellCredit)(30000);
    $payment = PaymentDate::where('sale_id', $sale->id)->sole();
    $this->postJson('/api/retrieve_item_debtor', [
        'sale_item_id' => Sale_items::where('sale_id', $sale->id)->sole()->id, 'quantity' => 1,
        'sale_id' => $sale->id, 'debtor_user_id' => $this->customer->id, 'payment_date_id' => $payment->id,
    ])->assertOk();
    expect($this->customer->fresh()->remaining_amount)->toEqual(100000);

    ($this->toCash)($sale)->assertOk()->assertJsonPath('message', 'تم تحويل الفاتورة من آجل إلى نقدي بنجاح.');

    expect($sale->fresh()->only('sale_type', 'debtor_user_id', 'name', 'phone', 'city', 'retrieve'))->toBe([
        'sale_type' => Sales::CASH, 'debtor_user_id' => $this->customer->id,
        'name' => 'علي حسن', 'phone' => '07901112233', 'city' => 'الشامية', 'retrieve' => 0,
    ])
        ->and($sale->fresh()->total)->toEqual(60000)
        ->and(SaleReturn::sole()->refund_amount)->toEqual(20000)
        // لم يبقَ إلا دين الفاتورة الأخرى
        ->and(PaymentDate::sole()->sale_id)->toBe($other->id)
        ->and(CustomerPaymentHistories::sole()->amount_paid)->toEqual(30000)
        ->and($this->customer->fresh()->remaining_amount)->toEqual(50000);
});

it('writes the customer on an old invoice that has no copy of his name', function () {
    $sale = ($this->sellCredit)();
    $sale->update(['name' => null, 'phone' => null, 'city' => null]);

    ($this->toCash)($sale)->assertOk();

    expect($sale->fresh()->only('name', 'phone', 'city'))->toBe(['name' => 'علي حسن', 'phone' => '07901112233', 'city' => 'الشامية']);
});

it('keeps the name the invoice was issued with', function () {
    $sale = ($this->sellCredit)();
    $this->customer->update(['name' => 'علي حسن الجديد']);

    ($this->toCash)($sale)->assertOk();

    expect($sale->fresh()->name)->toBe('علي حسن');
});

it('comes back to the same account after a round trip', function () {
    $sale = ($this->sell)(['customer_type' => 'existing', 'debtor_id' => $this->customer->id]);
    ($this->returnOne)($sale);
    $state = fn () => [
        $sale->fresh()->only('sale_type', 'debtor_user_id', 'name', 'phone', 'city', 'retrieve', 'total'),
        SaleReturn::sole()->only('quantity', 'amount', 'refund_amount'),
        (float) $this->customer->fresh()->remaining_amount, PaymentDate::count(), CustomerPaymentHistories::count(),
    ];
    $before = $state();

    ($this->toCredit)($sale, ['payment_amount' => 25000])->assertOk();
    expect($state())->not->toEqual($before);

    ($this->toCash)($sale->fresh())->assertOk();
    expect($state())->toEqual($before);
});

it('refuses to settle with mixed up ids', function (Closure $ids, string $message) {
    $sale = ($this->sellCredit)(10000);
    $other = ($this->sellCredit)(0);

    ($this->toCash)($sale, $ids->call($this, $other))->assertStatus(400)->assertJsonPath('message', $message);

    expect(Sales::where('sale_type', Sales::CREDIT)->count())->toBe(2)
        ->and(PaymentDate::count())->toBe(2)
        ->and(CustomerPaymentHistories::count())->toBe(2)
        ->and($this->customer->fresh()->remaining_amount)->toEqual(150000);
})->with([
    'the payment of another invoice' => [fn ($other) => ['payment_date_id' => PaymentDate::where('sale_id', $other->id)->sole()->id], 'سجل الدفعات لا يعود لهذه الفاتورة'],
    'another customer' => [fn () => ['debtor_user_id' => Shop::customer(['name' => 'زينب'])->id], 'هذه الفاتورة ليست لهذا العميل'],
    'a cash invoice' => [fn () => ['sale_id' => ($this->sell)()->id], 'هذه الفاتورة ليست آجلة'],
]);

it('answers 400 to a settlement without ids', function () {
    foreach ([[], ['sale_id' => 'x', 'debtor_user_id' => ['x'], 'payment_date_id' => 5]] as $body) {
        $this->postJson('/api/change_debit_type', $body)
            ->assertStatus(400)
            ->assertJsonStructure(['errors' => ['sale_id', 'debtor_user_id', 'payment_date_id']]);
    }
});

// ---------------------------------------------------------------- التوصيل وبيانات العميل

it('marks a delivery as delivered', function () {
    $sale = ($this->sell)(['sale_type' => 2, 'name' => 'زينب', 'city' => 'عفك']);

    foreach ([1, 2] as $click) {
        $this->postJson('/api/change_type_delivery', ['sale_id' => $sale->id])
            ->assertOk()
            ->assertJsonPath('message', 'تم تغير حالة التوصيل بنجاح.')
            ->assertJsonPath('result.0.sale_type_delivery', 1)
            ->assertJsonCount(1, 'result.0.sale_items');
    }
    expect($sale->fresh()->total)->toEqual(80000);
});

it('does not deliver an invoice that is not a delivery', function () {
    foreach ([($this->sell)(), ($this->sellCredit)()] as $sale) {
        $this->postJson('/api/change_type_delivery', ['sale_id' => $sale->id])
            ->assertStatus(400)
            ->assertJsonPath('message', 'هذه الفاتورة ليست فاتورة توصيل');
        expect($sale->fresh()->sale_type_delivery)->toBeNull();
    }
});

it('writes the customer on a saved invoice', function () {
    $sale = ($this->sell)();
    $add = fn (array $data) => $this->postJson('/api/add_info_customer', $data + ['sale_id' => $sale->id]);

    $add(['name' => ' زينب  محمد '])->assertOk()
        ->assertJsonPath('message', 'تم اضافة معلومات الزبون بنجاح.')
        ->assertJsonPath('result.0.name', 'زينب محمد')
        ->assertJsonCount(1, 'result.0.sale_items');
    expect($sale->fresh()->only('name', 'phone', 'city'))->toBe(['name' => 'زينب محمد', 'phone' => null, 'city' => null]);

    $add(['name' => 'زينب', 'phone' => '+964 780 123 4567', 'city' => 'عفك'])->assertOk();
    $add(['name' => 'زينب علي', 'phone' => '', 'city' => ''])->assertOk();
    expect($sale->fresh()->only('name', 'phone', 'city'))->toBe(['name' => 'زينب علي', 'phone' => '07801234567', 'city' => 'عفك'])
        ->and(DebtorUsers::count())->toBe(1);

    $add(['name' => null])->assertStatus(400)->assertJsonPath('errors.name', ['اكتب اسم العميل']);
    $add(['name' => 'زينب', 'phone' => '123'])->assertStatus(400)->assertJsonStructure(['errors' => ['phone']]);
    $add(['sale_id' => null, 'name' => 'زينب'])->assertStatus(400)->assertJsonStructure(['errors' => ['sale_id']]);
    expect($sale->fresh()->name)->toBe('زينب علي');
});
