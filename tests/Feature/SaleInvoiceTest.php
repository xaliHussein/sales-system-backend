<?php

use App\Models\CustomerPaymentHistories;
use App\Models\DebtorUsers;
use App\Models\Dozens;
use App\Models\Items;
use App\Models\PaymentDate;
use App\Models\Sale_items;
use App\Models\SaleReturn;
use App\Models\Sales;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Shop;

// إنشاء الفاتورة وتعديلها: التحقق من المدخلات، والتراجع الكامل عند أي رفض.

beforeEach(function () {
    $this->user = Shop::signIn();
    $this->shoes = Shop::item($this->user, 10, 25000);
    $this->shirt = Shop::item($this->user, 3, 18000, 'قميص قطن');
    $this->customer = Shop::customer();

    $this->sell = fn (array $data) => $this->postJson('/api/add_sales', $data + [
        'sale_type' => Sales::CASH,
        'variants' => [Shop::variant($this->shoes, 2, 25000)],
    ]);

    $this->credit = fn (mixed $payment, array $data = []) => ($this->sell)($data + [
        'sale_type' => Sales::CREDIT, 'customer_type' => 'existing', 'debtor_id' => $this->customer->id, 'payment_amount' => $payment,
    ]);

    $this->expectNothingSaved = function () {
        expect($this->shoes->fresh()->quantity)->toBe(10)
            ->and($this->shirt->fresh()->quantity)->toBe(3)
            ->and(Sales::count())->toBe(0)
            ->and(Sale_items::count())->toBe(0)
            ->and(PaymentDate::count())->toBe(0)
            ->and(CustomerPaymentHistories::count())->toBe(0)
            ->and(DebtorUsers::count())->toBe(1)
            ->and($this->customer->fresh()->remaining_amount)->toEqual(0);
    };
});

// ---------------------------------------------------------------- الإنشاء

it('saves the lines with their prices and takes them from the stock', function () {
    $response = ($this->sell)(['variants' => [
        Shop::variant($this->shoes, 2, 24000),
        Shop::variant($this->shirt, 3, 18000),
    ]])->assertOk()->assertJsonPath('message', 'تمت العملية بنجاح');

    $lines = Sale_items::orderBy('price')->get();

    expect(Sales::sole()->total)->toEqual(102000)
        ->and($lines->map->only('item_id', 'product_name', 'quantity', 'size', 'color')->all())->toBe([
            ['item_id' => $this->shirt->id, 'product_name' => 'قميص قطن', 'quantity' => 3, 'size' => '42', 'color' => 'أسود'],
            ['item_id' => $this->shoes->id, 'product_name' => 'حذاء رياضي', 'quantity' => 2, 'size' => '42', 'color' => 'أسود'],
        ])
        ->and($lines->pluck('price')->map(fn ($price) => (float) $price)->all())->toBe([18000.0, 24000.0])
        ->and($this->shoes->fresh()->only('quantity', 'status'))->toBe(['quantity' => 8, 'status' => 'available'])
        ->and($this->shirt->fresh()->only('quantity', 'status'))->toBe(['quantity' => 0, 'status' => 'sold_out'])
        ->and($response->json('result.0.sale_items'))->toHaveCount(2);
});

it('answers 400 when a field is missing or wrong, never 500', function (array $data, string $field) {
    $base = ['sale_type' => Sales::CASH, 'variants' => [Shop::variant($this->shoes)]];
    foreach ($data as $path => $value) {
        data_set($base, $path, $value);
        if ($value === 'ABSENT') {
            data_forget($base, $path);
        }
    }

    $errors = $this->postJson('/api/add_sales', $base)->assertStatus(400)->json('errors');

    expect(array_keys($errors))->toContain($field);
    ($this->expectNothingSaved)();
})->with([
    'no sale type' => [['sale_type' => 'ABSENT'], 'sale_type'],
    'unknown sale type' => [['sale_type' => 3], 'sale_type'],
    'sale type as a list' => [['sale_type' => [1]], 'sale_type'],
    'no lines' => [['variants' => 'ABSENT'], 'variants'],
    'empty lines' => [['variants' => []], 'variants'],
    'a line that is not a line' => [['variants' => ['x']], 'variants.0.id'],
    'no price' => [['variants.0.final_price' => 'ABSENT'], 'variants.0.final_price'],
    'negative price' => [['variants.0.final_price' => -1], 'variants.0.final_price'],
    'price as text' => [['variants.0.final_price' => 'مجاناً'], 'variants.0.final_price'],
    'price above the column limit' => [['variants.0.final_price' => 100000000], 'variants.0.final_price'],
    'zero quantity' => [['variants.0.quantity' => 0], 'variants.0.quantity'],
    'fraction of a piece' => [['variants.0.quantity' => 1.5], 'variants.0.quantity'],
    'item id as a list' => [['variants.0.id' => ['a']], 'variants.0.id'],
    'unknown dozen' => [['variants.0.dozen_id' => '3f2b8a3e-1111-4222-8333-444455556666'], 'variants.0.dozen_id'],
    'negative payment' => [['sale_type' => 1, 'payment_amount' => -1], 'payment_amount'],
    'payment as text' => [['sale_type' => 1, 'payment_amount' => 'x'], 'payment_amount'],
]);

it('answers 400 to an empty request', function () {
    $this->postJson('/api/add_sales', [])->assertStatus(400)->assertJsonStructure(['errors' => ['sale_type', 'variants']]);
});

it('answers 400 to a number too big to hold', function (string $url, string $json, string $field) {
    $this->call('POST', "/api/{$url}", server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: $json)
        ->assertStatus(400)
        ->assertJsonValidationErrorFor($field, 'errors');
})->with([
    ['add_sales', '{"sale_type": 0, "variants": [{"final_price": 1e400}]}', 'variants.0.final_price'],
    ['add_sales', '{"sale_type": 1, "payment_amount": 1e400}', 'payment_amount'],
    ['update_sale', '{"items": [{"price": 1e400}]}', 'items.0.price'],
    ['change_sale_type', '{"payment_amount": 1e400}', 'payment_amount'],
    ['add_payment', '{"amount_paid": 1e400}', 'amount_paid'],
    ['add_new_payment', '{"amount_paid": -1e400}', 'amount_paid'],
]);

it('gives back the first line when the second one fails', function () {
    ($this->sell)([
        'sale_type' => Sales::CREDIT, 'customer_type' => 'new', 'name' => 'زينب',
        'variants' => [Shop::variant($this->shoes, 2), Shop::variant($this->shirt, 4, 18000)],
    ])->assertStatus(400)->assertJsonPath('message', 'الكمية المطلوبة أكبر من المتاحة لأحد العناصر');

    ($this->expectNothingSaved)();
});

it('counts one item sold on two lines together', function () {
    ($this->sell)(['variants' => [Shop::variant($this->shirt, 2), Shop::variant($this->shirt, 2)]])->assertStatus(400);
    ($this->expectNothingSaved)();

    ($this->sell)(['variants' => [Shop::variant($this->shirt, 2), Shop::variant($this->shirt, 1)]])->assertOk();
    expect($this->shirt->fresh()->quantity)->toBe(0)->and(Sale_items::sum('quantity'))->toEqual(3);
});

it('refuses an item that is not the cashier\'s or not of that dozen', function () {
    $foreign = Shop::item(User::factory()->create(), 5);

    foreach ([
        Shop::variant($foreign),
        ['dozen_id' => $this->shirt->dozen_id] + Shop::variant($this->shoes),
    ] as $variant) {
        ($this->sell)(['variants' => [Shop::variant($this->shoes), $variant]])
            ->assertStatus(400)
            ->assertJsonPath('message', 'العنصر غير موجود أو لا يتبع هذه الدزينة');
    }

    ($this->expectNothingSaved)();
    expect($foreign->fresh()->quantity)->toBe(5);
});

it('refuses a total the invoice cannot hold', function () {
    ($this->sell)(['variants' => [Shop::variant($this->shoes, 2, 60000000)]])
        ->assertStatus(400)
        ->assertJsonPath('message', 'مجموع الفاتورة أكبر من الحد المسموح');

    ($this->expectNothingSaved)();
});

// ---------------------------------------------------------------- الدفعة الأولى

it('refuses a first payment above the total and leaves nothing behind', function () {
    ($this->sell)([
        'sale_type' => Sales::CREDIT, 'customer_type' => 'new', 'name' => 'زينب', 'payment_amount' => 50000.01,
    ])->assertStatus(400)->assertJsonPath('errors.payment_amount', ['الدفعة الأولى أكبر من مجموع الفاتورة']);

    ($this->expectNothingSaved)();
});

it('splits the total between paid and remaining', function (mixed $payment, float $paid, float $remaining) {
    ($this->credit)($payment)->assertOk();

    expect(PaymentDate::sole()->amount_paid)->toEqual($paid)
        ->and(PaymentDate::sole()->remaining_amount)->toEqual($remaining)
        ->and(CustomerPaymentHistories::sole()->amount_paid)->toEqual($paid)
        ->and($this->customer->fresh()->remaining_amount)->toEqual($remaining);
})->with([
    'nothing paid' => [null, 0, 50000],
    'empty box' => ['', 0, 50000],
    'zero' => [0, 0, 50000],
    'a part' => ['12500.5', 12500.5, 37499.5],
    'all of it' => [50000, 50000, 0],
]);

it('ignores a payment sent with a cash sale', function () {
    ($this->sell)(['payment_amount' => 99999999])->assertOk();

    expect(PaymentDate::count())->toBe(0);
});

it('never dates a payment before its invoice', function () {
    // كل قراءة للساعة تتقدم ثانية، فيظهر ترتيب الحفظ في التواريخ.
    $clock = Carbon::parse('2026-12-14 10:00:00', 'UTC');
    Carbon::setTestNow(function () use (&$clock) {
        return $clock = $clock->copy()->addSecond();
    });

    ($this->credit)(10000)->assertOk();
    Carbon::setTestNow();

    $sale = Sales::sole()->created_at;
    expect(PaymentDate::sole()->created_at->gt($sale))->toBeTrue()
        ->and(CustomerPaymentHistories::sole()->created_at->gt($sale))->toBeTrue()
        ->and(PaymentDate::sole()->sale_id)->toBe(Sales::sole()->id);
});

// ---------------------------------------------------------------- إعادة الإرسال بعد انقطاع الاتصال

describe('sending the same sale twice', function () {
    beforeEach(function () {
        $this->id = (string) Str::uuid();
        $this->newDebt = [
            'id' => $this->id, 'sale_type' => Sales::CREDIT, 'payment_amount' => 10000,
            'customer_type' => 'new', 'name' => 'زينب', 'phone' => '07801234567',
        ];
    });

    it('answers with the saved invoice and saves nothing more', function () {
        $first = ($this->sell)($this->newDebt)->assertOk()->json('result');
        $second = ($this->sell)($this->newDebt)->assertOk()->assertJsonPath('message', 'تمت العملية بنجاح')->json('result');

        expect($second)->toBe($first)
            ->and($first[0]['sale_items'])->toHaveCount(1)
            ->and(Sales::sole()->id)->toBe($this->id)
            ->and(Sale_items::count())->toBe(1)
            ->and(CustomerPaymentHistories::count())->toBe(1)
            ->and($this->shoes->fresh()->quantity)->toBe(8)
            ->and(DebtorUsers::where('name', 'زينب')->sole()->remaining_amount)->toEqual(40000);
    });

    it('does the same when the two arrive together', function (Closure $data, int $shoes, int $shirts) {
        $data = $data->call($this);

        // الأول يكتمل بعد أن بحث الثاني عن الفاتورة ولم يجدها
        $first = null;
        DB::listen(function ($query) use (&$first, $data) {
            if ($first === null && str_contains($query->sql, 'from "sales"')) {
                $first = '';
                $first = ($this->sell)($data)->assertOk()->json('result.0.id');
            }
        });
        $second = ($this->sell)($data)->assertOk()->json('result.0.id');

        expect([$first, $second])->toBe([$this->id, $this->id])
            ->and(Sales::sole()->id)->toBe($this->id)
            ->and(Sale_items::count())->toBe(1)
            ->and($this->shoes->fresh()->quantity)->toBe($shoes)
            ->and($this->shirt->fresh()->quantity)->toBe($shirts);
    })->with([
        'nothing refuses the second but the invoice itself' => [fn () => ['id' => $this->id], 8, 3],
        'the phone is now taken by the same customer' => [fn () => $this->newDebt, 8, 3],
        'the first took the last pieces' => [fn () => ['id' => $this->id, 'variants' => [Shop::variant($this->shirt, 3, 18000)]], 10, 0],
    ]);

    it('refuses an id that is not an id, or that another cashier used', function () {
        foreach (['x', 5, ['x']] as $id) {
            ($this->sell)(['id' => $id])->assertStatus(400)->assertJsonPath('errors.id', ['معرف الفاتورة غير صالح']);
        }
        ($this->expectNothingSaved)();

        ($this->sell)(['id' => $this->id])->assertOk();
        $item = Shop::item(Shop::signIn(), 5);
        ($this->sell)(['id' => $this->id, 'variants' => [Shop::variant($item)]])->assertStatus(400)->assertJsonPath('errors.id', ['معرف الفاتورة غير صالح']);
        expect(Sales::sole()->user_id)->toBe($this->user->id)->and($item->fresh()->quantity)->toBe(5);
    });
});

// ---------------------------------------------------------------- التعديل

describe('editing an invoice', function () {
    beforeEach(function () {
        ($this->sell)(['variants' => [Shop::variant($this->shoes, 4, 25000), Shop::variant($this->shirt, 2, 18000)]])->assertOk();
        $this->sale = Sales::sole();
        $this->shoesLine = Sale_items::where('item_id', $this->shoes->id)->sole();
        $this->shirtLine = Sale_items::where('item_id', $this->shirt->id)->sole();

        $this->edit = fn (array ...$rows) => $this->postJson('/api/update_sale', [
            'sale_id' => $this->sale->id,
            'items' => array_map(fn ($row) => ['id' => $row[0]->id, 'quantity' => $row[1], 'price' => $row[2]], $rows),
        ]);
    });

    it('moves the stock by the difference and recalculates the total', function () {
        ($this->edit)([$this->shoesLine, 1, 24000], [$this->shirtLine, 3, 18000])
            ->assertOk()
            ->assertJsonPath('message', 'تم تعديل الفاتورة بنجاح');

        expect($this->sale->fresh()->total)->toEqual(78000)
            ->and($this->shoes->fresh()->quantity)->toBe(9)
            ->and($this->shirt->fresh()->only('quantity', 'status'))->toBe(['quantity' => 0, 'status' => 'sold_out'])
            ->and(SaleReturn::count())->toBe(0);
    });

    it('removes a line with quantity zero', function () {
        ($this->edit)([$this->shirtLine, 0, 18000])->assertOk();

        expect($this->sale->fresh()->total)->toEqual(100000)
            ->and($this->sale->fresh()->retrieve)->toBe(0)
            ->and(Sale_items::sole()->id)->toBe($this->shoesLine->id)
            ->and($this->shirt->fresh()->quantity)->toBe(3);
    });

    it('undoes the first row when a later one is refused', function (Closure $bad, string $message) {
        ($this->edit)([$this->shoesLine, 1, 1000], $bad->call($this))->assertStatus(400)->assertJsonPath('message', $message);

        expect($this->shoes->fresh()->quantity)->toBe(6)
            ->and($this->shirt->fresh()->quantity)->toBe(1)
            ->and($this->shoesLine->fresh()->quantity)->toBe(4)
            ->and($this->shoesLine->fresh()->price)->toEqual(25000)
            ->and($this->sale->fresh()->total)->toEqual(136000);
    })->with([
        'more than the stock' => [fn () => [$this->shirtLine, 4, 18000], 'الكمية المطلوبة أكبر من المتاحة لأحد العناصر'],
        'the same line twice' => [fn () => [$this->shoesLine, 2, 1000], 'تكرار في عناصر الفاتورة'],
        'a total the invoice cannot hold' => [fn () => [$this->shirtLine, 2, 99999999], 'مجموع الفاتورة أكبر من الحد المسموح'],
    ]);

    it('refuses a line of another invoice', function () {
        ($this->sell)(['variants' => [Shop::variant($this->shirt, 1, 18000)]])->assertOk();
        $foreign = Sale_items::where('sale_id', '!=', $this->sale->id)->sole();

        ($this->edit)([$this->shoesLine, 1, 1000], [$foreign, 1, 1000])
            ->assertStatus(400)
            ->assertJsonPath('message', 'أحد عناصر الفاتورة غير تابع لهذه الفاتورة');

        expect($this->shoes->fresh()->quantity)->toBe(6)->and($foreign->fresh()->price)->toEqual(18000);
    });

    it('never goes below what was already returned', function () {
        $this->postJson('/api/retrieve_item', ['sale_item_id' => $this->shoesLine->id, 'quantity' => 2])->assertOk();

        ($this->edit)([$this->shoesLine, 1, 25000])->assertStatus(400)->assertJsonPath('message', 'الكمية لا يمكن أن تكون أقل من الكمية المسترجعة');
        ($this->edit)([$this->shoesLine, 0, 25000])->assertStatus(400)->assertJsonPath('message', 'لا يمكن حذف عنصر عليه استرجاع');
        ($this->edit)([$this->shoesLine, 3, 20000])->assertOk();

        // بقيت قطعة واحدة بسعر 20,000 وقميصان بسعر 18,000
        expect($this->sale->fresh()->total)->toEqual(56000)
            ->and($this->shoes->fresh()->quantity)->toBe(9)
            ->and(SaleReturn::sole()->amount)->toEqual(50000);
    });

    it('edits a price after the product was deleted from the goods, but not a quantity', function () {
        Items::whereKey($this->shirt->id)->delete();
        Dozens::whereKey($this->shirt->dozen_id)->delete();

        ($this->edit)([$this->shoesLine, 4, 25000], [$this->shirtLine, 2, 17000])->assertOk();
        expect($this->sale->fresh()->total)->toEqual(134000);

        ($this->edit)([$this->shirtLine, 1, 17000])->assertStatus(400)->assertJsonPath('message', 'عنصر المخزون غير موجود');
    });

    it('refuses a credit invoice and a fully returned one', function () {
        $this->postJson('/api/change_sale_type', ['sale_id' => $this->sale->id, 'sale_type' => 1, 'debtor_id' => $this->customer->id])->assertOk();
        ($this->edit)([$this->shoesLine, 1, 25000])->assertStatus(400)->assertJsonPath('message', 'لا يمكن تعديل فاتورة آجلة من هنا');

        $this->sale->update(['sale_type' => Sales::CASH, 'retrieve' => 1]);
        ($this->edit)([$this->shoesLine, 1, 25000])->assertStatus(400)->assertJsonPath('message', 'لا يمكن تعديل فاتورة راجعة بالكامل');

        expect($this->shoesLine->fresh()->quantity)->toBe(4)->and($this->shoes->fresh()->quantity)->toBe(6);
    });

    it('answers 400 to a wrong row', function (array $row, string $field) {
        $this->postJson('/api/update_sale', [
            'sale_id' => $this->sale->id,
            'items' => [$row + ['id' => $this->shoesLine->id, 'quantity' => 1, 'price' => 1000]],
        ])->assertStatus(400)->assertJsonValidationErrorFor($field, 'errors');

        expect($this->shoesLine->fresh()->quantity)->toBe(4);
    })->with([
        [['price' => -1], 'items.0.price'],
        [['price' => 100000000], 'items.0.price'],
        [['quantity' => -1], 'items.0.quantity'],
        [['id' => ['a']], 'items.0.id'],
    ]);
});
