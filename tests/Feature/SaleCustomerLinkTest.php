<?php

use App\Models\DebtorUsers;
use App\Models\PaymentDate;
use App\Models\Sale_items;
use App\Models\Sales;
use App\Support\Phone;
use Illuminate\Support\Facades\DB;
use Tests\Support\Shop;

// إضافة العميل إلى فاتورة نقد محفوظة، أو تبديله، أو إزالته (set_sale_customer).

beforeEach(function () {
    $this->user = Shop::signIn();
    $this->item = Shop::item($this->user, 20, 20000);
    $this->ali = Shop::customer(['name' => 'علي حسن', 'phone' => '07901112233', 'city' => 'الشامية']);

    // أربع قطع بسعر 20,000: المجموع 80,000
    $this->sell = function (array $data = []): Sales {
        $id = $this->postJson('/api/add_sales', $data + [
            'sale_type' => Sales::CASH, 'variants' => [Shop::variant($this->item, 4, 20000)],
        ])->assertOk()->json('result.0.id');

        return Sales::find($id);
    };

    $this->link = fn (Sales $sale, array $customer) => $this->postJson('/api/set_sale_customer', $customer + ['sale_id' => $sale->id]);

    $this->returnOne = fn (Sales $sale) => $this->postJson('/api/retrieve_item', [
        'sale_item_id' => Sale_items::where('sale_id', $sale->id)->sole()->id, 'quantity' => 1,
    ])->assertOk();

    $this->statement = fn (DebtorUsers $customer) => $this->getJson('/api/get_customer_statement?'.http_build_query([
        'id' => $customer->id, 'sort' => 'oldest', 'per_page' => 100,
    ]))->assertOk()->json('result');

    $this->everything = fn () => array_map(
        fn ($table) => DB::table($table)->orderBy('id')->get()->toArray(),
        ['sales', 'sale_items', 'items', 'payment_dates', 'customer_payment_histories', 'debtor_users', 'sale_returns']
    );
});

// ---------------------------------------------------------------- عميل جديد

it('adds a new customer to a cash invoice sold without one', function () {
    $sale = ($this->sell)();

    $response = ($this->link)($sale, ['customer_type' => 'new', 'name' => '  زينب   محمد ', 'phone' => '+964 780 123 4567'])
        ->assertOk()
        ->assertJsonPath('message', 'تم حفظ عميل الفاتورة.')
        ->assertJsonPath('result.0.id', $sale->id)
        ->assertJsonCount(1, 'result.0.sale_items');

    $zainab = DebtorUsers::where('name', 'زينب محمد')->sole();
    expect($zainab->only('phone', 'city'))->toBe(['phone' => '07801234567', 'city' => null])
        ->and($zainab->remaining_amount)->toEqual(0)
        ->and($sale->fresh()->only('debtor_user_id', 'name', 'phone', 'city', 'sale_type'))->toBe([
            'debtor_user_id' => $zainab->id, 'name' => 'زينب محمد', 'phone' => '07801234567', 'city' => null, 'sale_type' => Sales::CASH,
        ])
        ->and($sale->fresh()->total)->toEqual(80000)
        ->and($response->json('result.0.debtor_user.id'))->toBe($zainab->id)
        ->and($response->json('result.0.name'))->toBe('زينب محمد')
        ->and(PaymentDate::count())->toBe(0);
});

it('replaces the customer of a cash invoice with a new one', function () {
    $sale = ($this->sell)(['customer_type' => 'existing', 'debtor_id' => $this->ali->id]);

    ($this->link)($sale, ['customer_type' => 'new', 'name' => 'زينب محمد'])->assertOk();

    $zainab = DebtorUsers::where('name', 'زينب محمد')->sole();
    expect($sale->fresh()->only('debtor_user_id', 'name', 'phone', 'city'))->toBe([
        'debtor_user_id' => $zainab->id, 'name' => 'زينب محمد', 'phone' => null, 'city' => null,
    ])
        ->and($this->ali->fresh()->only('name', 'phone', 'city'))->toBe(['name' => 'علي حسن', 'phone' => '07901112233', 'city' => 'الشامية']);
});

// ---------------------------------------------------------------- عميل موجود

it('links an existing customer and copies his data onto the invoice', function () {
    $sale = ($this->sell)();

    ($this->link)($sale, ['customer_type' => 'existing', 'debtor_id' => $this->ali->id])
        ->assertOk()
        ->assertJsonPath('result.0.debtor_user.name', 'علي حسن');

    expect($sale->fresh()->only('debtor_user_id', 'name', 'phone', 'city'))->toBe([
        'debtor_user_id' => $this->ali->id, 'name' => 'علي حسن', 'phone' => '07901112233', 'city' => 'الشامية',
    ])
        ->and(DebtorUsers::count())->toBe(1);
});

it('moves the invoice from one existing customer to another', function () {
    $zainab = Shop::customer(['name' => 'زينب محمد', 'phone' => '07801234567']);
    $sale = ($this->sell)(['customer_type' => 'existing', 'debtor_id' => $this->ali->id]);

    ($this->link)($sale, ['customer_type' => 'existing', 'debtor_id' => $zainab->id])->assertOk();

    expect($sale->fresh()->only('debtor_user_id', 'name', 'phone', 'city'))->toBe([
        'debtor_user_id' => $zainab->id, 'name' => 'زينب محمد', 'phone' => '07801234567', 'city' => null,
    ]);
});

it('completes the phone of an existing customer who has none, and prints it', function (?string $empty) {
    $zainab = Shop::customer(['name' => 'زينب محمد', 'phone' => $empty]);
    $sale = ($this->sell)();

    ($this->link)($sale, ['customer_type' => 'existing', 'debtor_id' => $zainab->id, 'phone' => '٠٧٨٠١٢٣٤٥٦٧'])->assertOk();

    expect($zainab->fresh()->phone)->toBe('07801234567')
        ->and($sale->fresh()->phone)->toBe('07801234567');
})->with([null, '']);

it('never overwrites the saved phone of an existing customer', function () {
    $sale = ($this->sell)();

    ($this->link)($sale, ['customer_type' => 'existing', 'debtor_id' => $this->ali->id, 'phone' => '07801234567', 'name' => 'اسم آخر'])->assertOk();

    expect($this->ali->fresh()->only('name', 'phone'))->toBe(['name' => 'علي حسن', 'phone' => '07901112233'])
        ->and($sale->fresh()->only('name', 'phone'))->toBe(['name' => 'علي حسن', 'phone' => '07901112233']);
});

it('changes nothing when the same customer is linked again', function () {
    $sale = ($this->sell)(['customer_type' => 'existing', 'debtor_id' => $this->ali->id]);
    // تعديل العميل بعد البيع لا يغيّر وصل الفاتورة، ولا إعادة ربطها به.
    $this->ali->update(['name' => 'علي حسن كاظم', 'city' => 'النجف']);
    $this->travel(5)->minutes();
    $before = ($this->everything)();

    ($this->link)($sale, ['customer_type' => 'existing', 'debtor_id' => $this->ali->id])
        ->assertOk()
        ->assertJsonPath('message', 'تم حفظ عميل الفاتورة.')
        ->assertJsonPath('result.0.name', 'علي حسن');

    expect(($this->everything)())->toEqual($before);
});

it('only adds the completed phone when the same customer is linked again', function () {
    $zainab = Shop::customer(['name' => 'زينب محمد', 'city' => 'عفك']);
    $sale = ($this->sell)(['customer_type' => 'existing', 'debtor_id' => $zainab->id]);
    $zainab->update(['name' => 'زينب محمد علي']);

    ($this->link)($sale, ['customer_type' => 'existing', 'debtor_id' => $zainab->id, 'phone' => '07801234567'])->assertOk();

    expect($zainab->fresh()->phone)->toBe('07801234567')
        ->and($sale->fresh()->only('debtor_user_id', 'name', 'phone', 'city'))->toBe([
            'debtor_user_id' => $zainab->id, 'name' => 'زينب محمد', 'phone' => '07801234567', 'city' => 'عفك',
        ]);
});

// ---------------------------------------------------------------- الإزالة

it('removes the customer and his data from the invoice', function () {
    $sale = ($this->sell)(['customer_type' => 'existing', 'debtor_id' => $this->ali->id]);

    ($this->link)($sale, ['customer_type' => 'none', 'phone' => 'ليس رقماً'])
        ->assertOk()
        ->assertJsonPath('message', 'أُزيل العميل من الفاتورة.')
        ->assertJsonPath('result.0.debtor_user', null)
        ->assertJsonCount(1, 'result.0.sale_items');

    expect($sale->fresh()->only('debtor_user_id', 'name', 'phone', 'city'))->toBe([
        'debtor_user_id' => null, 'name' => null, 'phone' => null, 'city' => null,
    ])
        // العميل نفسه يبقى في السجل
        ->and($this->ali->fresh())->not->toBeNull();
});

it('accepts removing a customer from an invoice that has none', function () {
    $sale = ($this->sell)();
    $before = ($this->everything)();

    ($this->link)($sale, ['customer_type' => 'none'])->assertOk();

    expect(($this->everything)())->toEqual($before);
});

// اسم كُتب على الوصل بـ add_info_customer ولا حساب له: «إزالة الاسم من الفاتورة» و«ربط بحساب» في الواجهة
describe('a name written on the invoice without an account', function () {
    beforeEach(function () {
        $this->written = ($this->sell)();
        $this->postJson('/api/add_info_customer', [
            'sale_id' => $this->written->id, 'name' => 'أبو مصطفى', 'phone' => '07712345678', 'city' => 'الكوفة',
        ])->assertOk();
        expect($this->written->fresh()->only('debtor_user_id', 'name', 'phone', 'city'))->toBe([
            'debtor_user_id' => null, 'name' => 'أبو مصطفى', 'phone' => '07712345678', 'city' => 'الكوفة',
        ]);
    });

    it('is removed by none, which clears the whole copy and creates nothing', function () {
        ($this->link)($this->written, ['customer_type' => 'none'])
            ->assertOk()
            ->assertJsonPath('message', 'أُزيل العميل من الفاتورة.');

        expect($this->written->fresh()->only('debtor_user_id', 'name', 'phone', 'city'))->toBe([
            'debtor_user_id' => null, 'name' => null, 'phone' => null, 'city' => null,
        ])
            ->and(DebtorUsers::count())->toBe(1);
    });

    it('is replaced by the existing account it is linked to', function () {
        ($this->link)($this->written, ['customer_type' => 'existing', 'debtor_id' => $this->ali->id])->assertOk();

        expect($this->written->fresh()->only('debtor_user_id', 'name', 'phone', 'city'))->toBe([
            'debtor_user_id' => $this->ali->id, 'name' => 'علي حسن', 'phone' => '07901112233', 'city' => 'الشامية',
        ])
            ->and($this->ali->fresh()->only('name', 'phone', 'city'))->toBe(['name' => 'علي حسن', 'phone' => '07901112233', 'city' => 'الشامية']);
    });

    it('becomes a new account from the written name and phone', function () {
        ($this->link)($this->written, ['customer_type' => 'new', 'name' => 'أبو مصطفى', 'phone' => '07712345678'])->assertOk();

        $account = DebtorUsers::where('name', 'أبو مصطفى')->sole();
        expect($account->only('phone', 'city'))->toBe(['phone' => '07712345678', 'city' => null])
            ->and($this->written->fresh()->only('debtor_user_id', 'name', 'phone', 'city'))->toBe([
                'debtor_user_id' => $account->id, 'name' => 'أبو مصطفى', 'phone' => '07712345678', 'city' => null,
            ]);
    });
});

// ---------------------------------------------------------------- الرفض

it('refuses a duplicate customer and changes nothing', function (Closure $customer, string $field, string $message) {
    $zainab = Shop::customer(['name' => 'زينب محمد']);
    $sale = ($this->sell)(['customer_type' => 'existing', 'debtor_id' => $this->ali->id]);
    $before = ($this->everything)();

    ($this->link)($sale, $customer($zainab))
        ->assertStatus(400)
        ->assertJsonPath('message', 'حصل خطأ في المدخلات')
        ->assertJsonPath("errors.{$field}", [$message]);

    expect(($this->everything)())->toEqual($before);
})->with([
    'a phone that is saved for another' => [
        fn () => ['customer_type' => 'new', 'name' => 'حيدر', 'phone' => '0790 111 2233'], 'phone', 'رقم الهاتف مسجّل للعميل «علي حسن»',
    ],
    'the same name without a phone' => [
        fn () => ['customer_type' => 'new', 'name' => 'زينب  محمّد'], 'name', 'يوجد عميل بنفس الاسم بلا رقم هاتف. اختره من العملاء الموجودين أو أضف رقم الهاتف.',
    ],
    'an existing customer completed with the phone of another' => [
        fn ($zainab) => ['customer_type' => 'existing', 'debtor_id' => $zainab->id, 'phone' => '07901112233'],
        'phone', 'رقم الهاتف مسجّل للعميل «علي حسن»',
    ],
]);

it('refuses the invoice of another cashier as if it did not exist', function (Closure $customer) {
    $zainab = Shop::customer(['name' => 'زينب محمد', 'phone' => '07801234567']);
    $sale = ($this->sell)(['customer_type' => 'existing', 'debtor_id' => $this->ali->id]);
    $body = $customer($zainab);
    $before = ($this->everything)();

    Shop::signIn();
    ($this->link)($sale, $body)->assertStatus(400)->assertJsonPath('message', 'الفاتورة غير موجودة');
    expect(($this->everything)())->toEqual($before);

    // الطلب نفسه من صاحب الفاتورة مقبول: سبب الرفض المستخدم لا الطلب.
    Shop::signIn($this->user);
    ($this->link)($sale, $body)->assertOk();
    expect(($this->everything)())->not->toEqual($before);
})->with([
    'new' => [fn () => ['customer_type' => 'new', 'name' => 'حيدر عباس']],
    'existing' => [fn ($zainab) => ['customer_type' => 'existing', 'debtor_id' => $zainab->id]],
    'none' => [fn () => ['customer_type' => 'none']],
]);

it('refuses credit and delivery invoices and creates no customer', function (int $type, string $message) {
    $sale = ($this->sell)([
        'sale_type' => $type, 'customer_type' => 'existing', 'debtor_id' => $this->ali->id, 'city' => 'عفك',
    ]);
    $before = ($this->everything)();

    foreach ([['customer_type' => 'new', 'name' => 'زينب محمد'], ['customer_type' => 'existing', 'debtor_id' => $this->ali->id], ['customer_type' => 'none']] as $customer) {
        ($this->link)($sale, $customer)->assertStatus(400)->assertJsonPath('message', $message);
    }

    expect(($this->everything)())->toEqual($before);
})->with([
    'credit' => [Sales::CREDIT, 'يمكن تغيير العميل لفواتير النقد فقط. هذه فاتورة آجلة ودينها على عميلها.'],
    'delivery' => [Sales::DELIVERY, 'يمكن تغيير العميل لفواتير النقد فقط. بيانات زبون التوصيل تُعدَّل من شاشة «التوصيل».'],
]);

it('accepts a cash invoice that was returned in full', function () {
    $sale = ($this->sell)();
    $this->postJson('/api/retrieve_all_items', ['sale_id' => $sale->id])->assertOk();

    ($this->link)($sale, ['customer_type' => 'existing', 'debtor_id' => $this->ali->id])->assertOk();

    expect($sale->fresh()->only('debtor_user_id', 'retrieve'))->toBe(['debtor_user_id' => $this->ali->id, 'retrieve' => 1]);
});

it('explains wrong input in Arabic', function (Closure $body, string $field, string $message) {
    $sale = ($this->sell)();

    $this->postJson('/api/set_sale_customer', $body($sale))
        ->assertStatus(400)
        ->assertJsonPath('message', 'حصل خطأ في المدخلات')
        ->assertJsonPath("errors.{$field}.0", $message);

    expect($sale->fresh()->debtor_user_id)->toBeNull()
        ->and(DebtorUsers::count())->toBe(1);
})->with([
    'no invoice' => [fn ($sale) => ['customer_type' => 'none'], 'sale_id', 'معرف الفاتورة مطلوب'],
    'not an id' => [fn ($sale) => ['sale_id' => 'x', 'customer_type' => 'none'], 'sale_id', 'الفاتورة غير موجودة'],
    'unknown invoice' => [fn ($sale) => ['sale_id' => '3f2b8a3e-1111-4222-8333-444455556666', 'customer_type' => 'none'], 'sale_id', 'الفاتورة غير موجودة'],
    'no customer type' => [fn ($sale) => ['sale_id' => $sale->id], 'customer_type', 'اختر العميل'],
    'unknown customer type' => [fn ($sale) => ['sale_id' => $sale->id, 'customer_type' => 'guest', 'name' => 'زينب'], 'customer_type', 'نوع العميل غير صالح'],
    'new without a name' => [fn ($sale) => ['sale_id' => $sale->id, 'customer_type' => 'new', 'name' => " \u{200F} "], 'name', 'اكتب اسم العميل'],
    'a short name' => [fn ($sale) => ['sale_id' => $sale->id, 'customer_type' => 'new', 'name' => 'ز'], 'name', 'اسم العميل يجب ألا يقل عن حرفين'],
    'a wrong phone' => [fn ($sale) => ['sale_id' => $sale->id, 'customer_type' => 'new', 'name' => 'زينب', 'phone' => '0780123456'], 'phone', Phone::MESSAGE],
    'existing without a customer' => [fn ($sale) => ['sale_id' => $sale->id, 'customer_type' => 'existing'], 'debtor_id', 'اختر العميل'],
    'existing that is not there' => [fn ($sale) => ['sale_id' => $sale->id, 'customer_type' => 'existing', 'debtor_id' => '3f2b8a3e-1111-4222-8333-444455556666'], 'debtor_id', 'العميل غير موجود'],
]);

it('asks for a sign in first', function () {
    $this->app['auth']->forgetGuards();

    $this->postJson('/api/set_sale_customer', ['sale_id' => 'x', 'customer_type' => 'none'])->assertStatus(401);
});

// ---------------------------------------------------------------- كشف الحساب

it('moves the invoice and its return between statements without touching any debt', function () {
    $zainab = Shop::customer(['name' => 'زينب محمد', 'phone' => '07801234567']);
    // لعلي دين قديم على فاتورة آجلة: 80,000 دُفع منها 30,000
    ($this->sell)(['sale_type' => Sales::CREDIT, 'debtor_id' => $this->ali->id, 'payment_amount' => 30000]);
    $cash = ($this->sell)(['customer_type' => 'existing', 'debtor_id' => $this->ali->id]);
    ($this->returnOne)($cash);

    $aliBefore = ($this->statement)($this->ali);
    expect($aliBefore['summary'])->toMatchArray([
        'sales' => 160000, 'receipts' => 110000, 'returns' => 20000, 'refunds' => 20000, 'closing' => 50000, 'difference' => 0,
    ])
        ->and(collect($aliBefore['rows'])->where('sale_id', $cash->id)->pluck('type')->all())->toBe(['sale', 'return']);

    ($this->link)($cash, ['customer_type' => 'existing', 'debtor_id' => $zainab->id])->assertOk();

    $ali = ($this->statement)($this->ali);
    $hers = ($this->statement)($zainab);

    expect($ali['summary'])->toMatchArray([
        'sales' => 80000, 'receipts' => 30000, 'returns' => 0, 'refunds' => 0, 'closing' => 50000, 'difference' => 0,
    ])
        ->and(collect($ali['rows'])->where('sale_id', $cash->id))->toBeEmpty()
        ->and($hers['summary'])->toMatchArray([
            'sales' => 80000, 'receipts' => 80000, 'returns' => 20000, 'refunds' => 20000, 'closing' => 0, 'difference' => 0,
        ])
        ->and(collect($hers['rows'])->pluck('sale_id')->unique()->all())->toBe([$cash->id])
        // فاتورة النقد حركة واحدة مدينها ودائنها ثمنها، ثم مرتجعها بتاريخه
        ->and(collect($hers['rows'])->pluck('type')->all())->toBe(['sale', 'return'])
        ->and(collect($hers['rows'])->pluck('balance')->all())->toBe([0, 0])
        ->and($this->ali->fresh()->remaining_amount)->toEqual(50000)
        ->and($zainab->fresh()->remaining_amount)->toEqual(0);

    // والإزالة تخرجها من كل كشف
    ($this->link)($cash, ['customer_type' => 'none'])->assertOk();

    expect(($this->statement)($zainab)['rows'])->toBeEmpty()
        ->and(($this->statement)($this->ali)['summary']['closing'])->toBe(50000);
});
