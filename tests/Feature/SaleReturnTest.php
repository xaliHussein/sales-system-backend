<?php

use App\Models\Items;
use App\Models\PaymentDate;
use App\Models\Sale_items;
use App\Models\SaleReturn;
use App\Models\Sales;
use Tests\Support\Shop;

// الإرجاع: يعود المخزون، وينقص صافي الفاتورة، ويُسجَّل ما أُعيد للعميل نقداً.

beforeEach(function () {
    $this->user = Shop::signIn();
    $this->shoes = Shop::item($this->user, 10, 25000);
    $this->shirt = Shop::item($this->user, 10, 10000, 'قميص قطن');
    $this->customer = Shop::customer();

    // حذاءان بسعر 25,000 وثلاثة قمصان بسعر 10,000: المجموع 80,000
    $this->sell = function (int $type, array $data = []): Sales {
        $id = $this->postJson('/api/add_sales', $data + [
            'sale_type' => $type,
            'customer_type' => 'existing',
            'debtor_id' => $this->customer->id,
            'city' => 'الديوانية',
            'variants' => [Shop::variant($this->shoes, 2, 25000), Shop::variant($this->shirt, 3, 10000)],
        ])->assertOk()->json('result.0.id');

        return Sales::find($id);
    };

    $this->line = fn (Sales $sale, Items $item) => Sale_items::where('sale_id', $sale->id)->where('item_id', $item->id)->sole();

    $this->return = fn (Sales $sale, Items $item, int $quantity) => $this->postJson('/api/retrieve_item', [
        'sale_item_id' => ($this->line)($sale, $item)->id, 'quantity' => $quantity,
    ]);

    $this->returnCredit = fn (Sales $sale, Items $item, int $quantity, array $data = []) => $this->postJson('/api/retrieve_item_debtor', $data + [
        'sale_item_id' => ($this->line)($sale, $item)->id,
        'payment_date_id' => PaymentDate::where('sale_id', $sale->id)->sole()->id,
        'debtor_user_id' => $sale->debtor_user_id,
        'sale_id' => $sale->id,
        'quantity' => $quantity,
    ]);

    // [الكمية، السعر، القيمة، المُعاد نقداً] لكل إرجاع على الفاتورة، من الأصغر قيمة
    $this->returns = fn (Sales $sale) => SaleReturn::where('sale_id', $sale->id)->orderBy('amount')->orderBy('refund_amount')->get()
        ->map(fn ($row) => [$row->quantity, (float) $row->price, (float) $row->amount, (float) $row->refund_amount])->all();

    $this->deliver = fn (Sales $sale) => $this->postJson('/api/change_type_delivery', ['sale_id' => $sale->id])->assertOk();
});

// ---------------------------------------------------------------- نقد وتوصيل

it('returns one item of a cash invoice', function () {
    $sale = ($this->sell)(Sales::CASH);

    $response = ($this->return)($sale, $this->shirt, 1)->assertOk()->assertJsonPath('message', 'تم إرجاع المنتج بنجاح.');

    $return = SaleReturn::sole();
    expect($return->only('user_id', 'sale_id', 'sale_item_id', 'quantity'))->toBe([
        'user_id' => $this->user->id, 'sale_id' => $sale->id, 'sale_item_id' => ($this->line)($sale, $this->shirt)->id, 'quantity' => 1,
    ])
        ->and(($this->returns)($sale))->toBe([[1, 10000.0, 10000.0, 10000.0]])
        ->and($sale->fresh()->total)->toEqual(70000)
        ->and($sale->fresh()->retrieve)->toBe(0)
        ->and(($this->line)($sale, $this->shirt)->returned_quantity)->toBe(1)
        ->and($this->shirt->fresh()->quantity)->toBe(8)
        ->and($this->shoes->fresh()->quantity)->toBe(8)
        ->and($this->customer->fresh()->remaining_amount)->toEqual(0)
        ->and($response->json('result.0.id'))->toBe($sale->id)
        ->and($response->json('result.0.sale_items'))->toHaveCount(2)
        ->and($response->json('result.0.partial_return'))->toBeTrue();
});

it('closes the invoice when the last piece comes back', function () {
    $sale = ($this->sell)(Sales::CASH);

    ($this->return)($sale, $this->shirt, 3)->assertOk();
    ($this->return)($sale, $this->shoes, 1)->assertOk();
    expect($sale->fresh()->retrieve)->toBe(0)->and($sale->fresh()->total)->toEqual(25000);

    ($this->return)($sale, $this->shoes, 1)->assertOk();
    expect($sale->fresh()->retrieve)->toBe(1)
        ->and($sale->fresh()->total)->toEqual(0)
        ->and(($this->returns)($sale))->toBe([[1, 25000.0, 25000.0, 25000.0], [1, 25000.0, 25000.0, 25000.0], [3, 10000.0, 30000.0, 30000.0]])
        ->and($this->shoes->fresh()->quantity)->toBe(10)
        ->and($this->shirt->fresh()->quantity)->toBe(10);
});

it('puts a sold out item back on sale', function () {
    $sale = ($this->sell)(Sales::CASH, ['variants' => [Shop::variant($this->shoes, 10)]]);
    expect($this->shoes->fresh()->status)->toBe('sold_out');

    ($this->return)($sale, $this->shoes, 1)->assertOk();
    expect($this->shoes->fresh()->only('quantity', 'status'))->toBe(['quantity' => 1, 'status' => 'available']);
});

it('refuses to return more than what is left', function () {
    $sale = ($this->sell)(Sales::CASH);
    ($this->return)($sale, $this->shirt, 2)->assertOk();

    ($this->return)($sale, $this->shirt, 2)->assertStatus(400)->assertJsonPath('message', 'الكمية المرجعة تتجاوز الكمية المباعة.');

    expect(SaleReturn::count())->toBe(1)
        ->and(($this->line)($sale, $this->shirt)->returned_quantity)->toBe(2)
        ->and($this->shirt->fresh()->quantity)->toBe(9)
        ->and($sale->fresh()->total)->toEqual(60000);
});

it('hands nothing back for a return made before the delivery arrived', function () {
    $sale = ($this->sell)(Sales::DELIVERY);

    ($this->return)($sale, $this->shirt, 1)->assertOk();
    ($this->deliver)($sale);
    ($this->return)($sale, $this->shoes, 1)->assertOk();

    // التسليم بعد الإرجاع لا يغيّر ما سُجّل: القميص لم يُقبض ثمنه أصلاً.
    expect(($this->returns)($sale))->toBe([[1, 10000.0, 10000.0, 0.0], [1, 25000.0, 25000.0, 25000.0]])
        ->and($sale->fresh()->total)->toEqual(45000);
});

it('returns what is left of a whole invoice', function (int $type, bool $delivered, float $refunded) {
    $sale = ($this->sell)($type);
    ($this->return)($sale, $this->shirt, 1)->assertOk();
    if ($delivered) {
        ($this->deliver)($sale);
    }
    SaleReturn::query()->delete();

    $this->postJson('/api/retrieve_all_items', ['sale_id' => $sale->id])
        ->assertOk()
        ->assertJsonPath('message', 'تم إرجاع كامل الفاتورة بنجاح.')
        ->assertJsonPath('result.0.retrieve', 1)
        ->assertJsonCount(2, 'result.0.sale_items');

    expect(($this->returns)($sale))->toBe([
        [2, 10000.0, 20000.0, 20000 * $refunded],
        [2, 25000.0, 50000.0, 50000 * $refunded],
    ])
        // يبقى المجموع القديم على الصف كما كان دائماً، والصافي صفر لأن retrieve = 1.
        ->and($sale->fresh()->total)->toEqual(70000)
        ->and(Sale_items::where('sale_id', $sale->id)->get()->every(fn ($line) => $line->returned_quantity === $line->quantity))->toBeTrue()
        ->and($this->shoes->fresh()->quantity)->toBe(10)
        ->and($this->shirt->fresh()->quantity)->toBe(10);
})->with([
    'cash' => [Sales::CASH, false, 1],
    'in delivery' => [Sales::DELIVERY, false, 0],
    'delivered' => [Sales::DELIVERY, true, 1],
]);

it('writes no second row for a line that had already come back', function () {
    $sale = ($this->sell)(Sales::CASH);
    ($this->return)($sale, $this->shirt, 3)->assertOk();

    $this->postJson('/api/retrieve_all_items', ['sale_id' => $sale->id])->assertOk();

    expect(($this->returns)($sale))->toBe([[3, 10000.0, 30000.0, 30000.0], [2, 25000.0, 50000.0, 50000.0]])
        ->and($this->shirt->fresh()->quantity)->toBe(10);
});

it('refuses to return a whole invoice twice', function () {
    $sale = ($this->sell)(Sales::CASH);
    $this->postJson('/api/retrieve_all_items', ['sale_id' => $sale->id])->assertOk();

    $this->postJson('/api/retrieve_all_items', ['sale_id' => $sale->id])
        ->assertStatus(400)
        ->assertJsonPath('message', 'هذه الفاتورة راجعة بالكامل من قبل');
    ($this->return)($sale, $this->shoes, 1)->assertStatus(400);

    expect(SaleReturn::count())->toBe(2)->and($this->shoes->fresh()->quantity)->toBe(10);
});

it('returns at the price it was sold for', function () {
    $sale = ($this->sell)(Sales::CASH, ['variants' => [Shop::variant($this->shoes, 3, 3333.33)]]);

    ($this->return)($sale, $this->shoes, 2)->assertOk();
    expect(($this->returns)($sale))->toBe([[2, 3333.33, 6666.66, 6666.66]])
        ->and($sale->fresh()->total)->toEqual(3333.33);

    ($this->return)($sale, $this->shoes, 1)->assertOk();
    expect($sale->fresh()->total)->toEqual(0)->and($sale->fresh()->retrieve)->toBe(1);
});

it('keeps the date of a return made before the returns were recorded', function () {
    $sale = ($this->sell)(Sales::CASH);
    // رجعت قطعة بالنسخة القديمة: كمية على السطر بلا سجل، وتاريخها تاريخ تعديل السطر
    $this->travel(3)->days();
    ($this->line)($sale, $this->shirt)->update(['returned_quantity' => 1]);
    $sale->update(['total' => 70000]);
    $date = ($this->line)($sale, $this->shirt)->updated_at;

    $this->travel(30)->days();
    ($this->return)($sale, $this->shirt, 1)->assertOk();
    $line = ($this->line)($sale, $this->shirt);
    $this->postJson('/api/update_sale', ['sale_id' => $sale->id, 'items' => [['id' => $line->id, 'quantity' => 3, 'price' => 9000]]])->assertOk();

    $line->refresh();
    expect($line->updated_at->eq($date))->toBeTrue()
        ->and($line->only('returned_quantity', 'quantity'))->toBe(['returned_quantity' => 2, 'quantity' => 3])
        ->and($line->price)->toEqual(9000)
        ->and(SaleReturn::sole()->created_at->gt($date))->toBeTrue();
});

it('returns items of an invoice whose product was deleted from the goods, without making stock', function () {
    $sale = ($this->sell)(Sales::CASH);
    $this->shirt->delete();

    ($this->return)($sale, $this->shirt, 1)->assertOk();
    expect(($this->returns)($sale))->toBe([[1, 10000.0, 10000.0, 10000.0]])
        ->and(($this->line)($sale, $this->shirt)->returned_quantity)->toBe(1)
        ->and($sale->fresh()->total)->toEqual(70000)
        ->and(Items::find($this->shirt->id))->toBeNull();

    $this->postJson('/api/retrieve_all_items', ['sale_id' => $sale->id])->assertOk();
    expect(($this->returns)($sale))->toBe([[1, 10000.0, 10000.0, 10000.0], [2, 10000.0, 20000.0, 20000.0], [2, 25000.0, 50000.0, 50000.0]])
        ->and($this->shoes->fresh()->quantity)->toBe(10)
        ->and($sale->fresh()->retrieve)->toBe(1)
        ->and(Items::find($this->shirt->id))->toBeNull();
});

it('refuses a credit invoice on the cash returns', function () {
    $sale = ($this->sell)(Sales::CREDIT, ['payment_amount' => 30000]);
    $message = 'هذه فاتورة آجلة. أرجع أصنافها من شاشة «مبيعات الآجل» حتى يُعدَّل دين العميل.';

    ($this->return)($sale, $this->shoes, 1)->assertStatus(400)->assertJsonPath('message', $message);
    $this->postJson('/api/retrieve_all_items', ['sale_id' => $sale->id])->assertStatus(400)->assertJsonPath('message', $message);

    expect(SaleReturn::count())->toBe(0)
        ->and($this->shoes->fresh()->quantity)->toBe(8)
        ->and($sale->fresh()->total)->toEqual(80000)
        ->and($this->customer->fresh()->remaining_amount)->toEqual(50000);
});

// ---------------------------------------------------------------- آجل

it('hands back only what was paid above the new net', function () {
    // حذاءان = 50,000، دُفع منها 30,000
    $sale = ($this->sell)(Sales::CREDIT, ['payment_amount' => 30000, 'variants' => [Shop::variant($this->shoes, 2, 25000)]]);

    $first = ($this->returnCredit)($sale, $this->shoes, 1)->assertOk()->assertJsonPath('message', 'تم استرجاع العناصر بنجاح');
    expect(($this->returns)($sale))->toBe([[1, 25000.0, 25000.0, 5000.0]])
        ->and(PaymentDate::sole()->amount_paid)->toEqual(25000)
        ->and(PaymentDate::sole()->remaining_amount)->toEqual(0)
        ->and($sale->fresh()->total)->toEqual(25000)
        ->and($first->json('result.sale.id'))->toBe($sale->id)
        ->and($first->json('result.sale.payment_status'))->toBe('paid')
        ->and($first->json('result.sale.sale_items'))->toHaveCount(1)
        ->and($first->json('result.sale.payment_dates.amount_paid'))->toEqual(25000)
        ->and($first->json('result.sale.payment_dates.customer_payment_histories'))->toHaveCount(1)
        ->and($first->json('result.debtor_user_remaining'))->toEqual(0);

    ($this->returnCredit)($sale, $this->shoes, 1)->assertOk();
    expect(($this->returns)($sale))->toBe([[1, 25000.0, 25000.0, 5000.0], [1, 25000.0, 25000.0, 25000.0]])
        ->and(PaymentDate::sole()->amount_paid)->toEqual(0)
        ->and(PaymentDate::sole()->remaining_amount)->toEqual(0)
        ->and($sale->fresh()->total)->toEqual(0)
        ->and($sale->fresh()->retrieve)->toBe(1)
        ->and($this->shoes->fresh()->quantity)->toBe(10)
        ->and($this->customer->fresh()->remaining_amount)->toEqual(0);
});

it('takes a credit return off the debt first', function (int $paid, int $quantity, array $expected) {
    $sale = ($this->sell)(Sales::CREDIT, ['payment_amount' => $paid]);
    // فاتورة أخرى لا يمسها الإرجاع
    ($this->sell)(Sales::CREDIT, ['variants' => [Shop::variant($this->shirt, 1, 7000)]]);

    $response = ($this->returnCredit)($sale, $this->shirt, $quantity)->assertOk();

    [$refund, $paidAfter, $remaining] = $expected;
    $payment = PaymentDate::where('sale_id', $sale->id)->sole();
    expect((float) SaleReturn::sole()->refund_amount)->toBe((float) $refund)
        ->and($payment->amount_paid)->toEqual($paidAfter)
        ->and($payment->remaining_amount)->toEqual($remaining)
        ->and($this->customer->fresh()->remaining_amount)->toEqual($remaining + 7000)
        ->and($response->json('result.debtor_user_remaining'))->toEqual($remaining + 7000);
})->with([
    // الفاتورة 80,000 والقميص 10,000
    'nothing paid' => [0, 1, [0, 0, 70000]],
    'paid less than the net' => [60000, 1, [0, 60000, 10000]],
    'paid exactly the net' => [70000, 1, [0, 70000, 0]],
    'paid a little more than the net' => [75000, 1, [5000, 70000, 0]],
    'paid in full' => [80000, 3, [30000, 50000, 0]],
]);

it('gives back an overpaid old invoice as it always did', function () {
    // قبل هذا التحديث كان يمكن أن يُدفع على الفاتورة أكثر من مجموعها
    $sale = ($this->sell)(Sales::CREDIT, ['payment_amount' => 80000]);
    $payment = PaymentDate::sole();
    $payment->update(['amount_paid' => 95000, 'remaining_amount' => -15000]);
    $steps = [];

    foreach ([[$this->shirt, 1], [$this->shirt, 2], [$this->shoes, 2]] as [$item, $quantity]) {
        $known = SaleReturn::pluck('id');
        ($this->returnCredit)($sale, $item, $quantity)->assertOk();
        $steps[] = [
            (float) SaleReturn::whereNotIn('id', $known)->sole()->refund_amount,
            (float) $payment->fresh()->amount_paid, (float) $payment->fresh()->remaining_amount,
        ];
    }

    // لا يزيد المُعاد على قيمة ما رجع، ومع آخر قطعة يُعاد كل ما بقي مدفوعاً.
    expect($steps)->toBe([[10000.0, 85000.0, 0.0], [20000.0, 65000.0, 0.0], [65000.0, 0.0, 0.0]])
        ->and($this->customer->fresh()->remaining_amount)->toEqual(0);
});

it('refuses a credit return with mixed up ids', function (Closure $ids, string $message) {
    $sale = ($this->sell)(Sales::CREDIT, ['payment_amount' => 30000]);
    $other = ($this->sell)(Sales::CREDIT);
    $before = [$this->shoes->fresh()->quantity, $this->customer->fresh()->remaining_amount];

    ($this->returnCredit)($sale, $this->shoes, 1, $ids->call($this, $other))->assertStatus(400)->assertJsonPath('message', $message);

    expect([$this->shoes->fresh()->quantity, $this->customer->fresh()->remaining_amount])->toBe($before)
        ->and(SaleReturn::count())->toBe(0)
        ->and($sale->fresh()->total)->toEqual(80000);
})->with([
    'the payment of another invoice' => [fn ($other) => ['payment_date_id' => PaymentDate::where('sale_id', $other->id)->sole()->id], 'سجل الدفعات لا يعود لهذه الفاتورة'],
    'another customer' => [fn () => ['debtor_user_id' => Shop::customer(['name' => 'زينب'])->id], 'هذه الفاتورة ليست لهذا العميل'],
    'a line of another invoice' => [fn ($other) => ['sale_item_id' => ($this->line)($other, $this->shoes)->id], 'عنصر الفاتورة غير موجود.'],
    'a cash invoice' => [fn () => ['sale_id' => ($this->sell)(Sales::CASH, ['variants' => [Shop::variant($this->shirt)]])->id], 'هذه الفاتورة ليست آجلة'],
    'too many pieces' => [fn () => ['quantity' => 3], 'الكمية المرجعة تتجاوز الكمية المباعة.'],
]);

it('answers 400 to a return that says nothing useful', function (string $url, array $fields) {
    foreach ([[], array_fill_keys($fields, null), array_fill_keys($fields, 'x'), array_fill_keys($fields, ['x']),
        array_fill_keys($fields, '3f2b8a3e-1111-4222-8333-444455556666')] as $body) {
        $response = $this->postJson($url, $body)->assertStatus(400)->assertJsonPath('message', 'حصل خطأ في المدخلات');
        expect(array_keys($response->json('errors')))->toEqualCanonicalizing($fields);
    }
})->with([
    ['/api/retrieve_item', ['sale_item_id', 'quantity']],
    ['/api/retrieve_all_items', ['sale_id']],
    ['/api/retrieve_item_debtor', ['sale_item_id', 'payment_date_id', 'debtor_user_id', 'sale_id', 'quantity']],
]);

it('refuses a quantity that is not a whole number of pieces', function (mixed $quantity) {
    $sale = ($this->sell)(Sales::CASH);

    $this->postJson('/api/retrieve_item', ['sale_item_id' => ($this->line)($sale, $this->shoes)->id, 'quantity' => $quantity])
        ->assertStatus(400)
        ->assertJsonStructure(['errors' => ['quantity']]);

    expect(SaleReturn::count())->toBe(0);
})->with([0, -1, 1.5]);
