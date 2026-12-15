<?php

use App\Models\CustomerPaymentHistories;
use App\Models\DebtorUsers;
use App\Models\PaymentDate;
use App\Models\Sale_items;
use App\Models\Sales;
use App\Support\Phone;
use Tests\Support\Shop;

// عميل الفاتورة: جديد، موجود، أو بلا حساب — مع أنواع البيع الثلاثة.

beforeEach(function () {
    $this->user = Shop::signIn();
    $this->item = Shop::item($this->user, 10, 25000);

    // فاتورة بقطعتين، مجموعها 50,000
    $this->sell = fn (array $data) => $this->postJson('/api/add_sales', $data + [
        'sale_type' => Sales::CASH,
        'variants' => [Shop::variant($this->item, 2, 25000)],
    ]);

    $this->expectNothingSaved = function (int $customers = 0) {
        expect($this->item->fresh()->quantity)->toBe(10)
            ->and($this->item->fresh()->status)->toBe('available')
            ->and(Sales::count())->toBe(0)
            ->and(Sale_items::count())->toBe(0)
            ->and(PaymentDate::count())->toBe(0)
            ->and(CustomerPaymentHistories::count())->toBe(0)
            ->and(DebtorUsers::count())->toBe($customers);
    };
});

dataset('sale types', [
    'cash' => [Sales::CASH, 0],
    'credit' => [Sales::CREDIT, 30000],
    'delivery' => [Sales::DELIVERY, 0],
]);

it('creates the customer together with the sale', function (int $type, int $debt) {
    $response = ($this->sell)([
        'sale_type' => $type,
        'customer_type' => 'new',
        'name' => '  زينب   محمد ',
        'phone' => '+964 780 123 4567',
        'city' => 'الديوانية',
        'payment_amount' => $type === Sales::CREDIT ? 20000 : null,
    ])->assertOk();

    $customer = DebtorUsers::sole();
    $sale = Sales::sole();

    expect($customer->only('name', 'phone', 'city'))->toBe(['name' => 'زينب محمد', 'phone' => '07801234567', 'city' => 'الديوانية'])
        ->and($customer->remaining_amount)->toEqual($debt)
        ->and($sale->debtor_user_id)->toBe($customer->id)
        ->and($sale->only('name', 'phone', 'city'))->toBe(['name' => 'زينب محمد', 'phone' => '07801234567', 'city' => 'الديوانية'])
        ->and($sale->total)->toEqual(50000)
        ->and($sale->sale_type)->toBe($type)
        ->and($this->item->fresh()->quantity)->toBe(8)
        ->and($response->json('result.0.id'))->toBe($sale->id)
        ->and($response->json('result.0.sale_items'))->toHaveCount(1)
        ->and($response->json('result.0.debtor_user.id'))->toBe($customer->id)
        ->and($response->json('result.0.debtor_user.remaining_amount'))->toEqual($debt);

    if ($type === Sales::CREDIT) {
        expect($response->json('result.0.payment_dates.amount_paid'))->toEqual(20000)
            ->and($response->json('result.0.payment_dates.remaining_amount'))->toEqual(30000)
            ->and(CustomerPaymentHistories::sole()->amount_paid)->toEqual(20000);
    } else {
        expect($response->json('result.0.payment_dates'))->toBeNull()
            ->and(PaymentDate::count())->toBe(0);
    }
})->with('sale types');

it('links the sale to an existing customer', function (int $type, int $debt) {
    $customer = Shop::customer(['name' => 'علي حسن', 'phone' => '07901112233', 'city' => 'الشامية', 'remaining_amount' => 0]);

    $response = ($this->sell)([
        'sale_type' => $type,
        'customer_type' => 'existing',
        'debtor_id' => $customer->id,
        'city' => 'النجف',
        'payment_amount' => $type === Sales::CREDIT ? 20000 : null,
    ])->assertOk();

    $sale = Sales::sole();

    expect(DebtorUsers::count())->toBe(1)
        ->and($sale->debtor_user_id)->toBe($customer->id)
        ->and($sale->name)->toBe('علي حسن')
        ->and($sale->phone)->toBe('07901112233')
        // وجهة التوصيل للفاتورة وحدها، وبيانات العميل المحفوظة لا تتغير.
        ->and($sale->city)->toBe($type === Sales::DELIVERY ? 'النجف' : 'الشامية')
        ->and($customer->fresh()->city)->toBe('الشامية')
        ->and($customer->fresh()->remaining_amount)->toEqual($debt)
        ->and($response->json('result.0.debtor_user.name'))->toBe('علي حسن');
})->with('sale types');

it('adds a new debt to what the customer already owes', function () {
    $customer = Shop::customer();
    $credit = ['sale_type' => Sales::CREDIT, 'customer_type' => 'existing', 'debtor_id' => $customer->id];

    ($this->sell)($credit + ['payment_amount' => 10000])->assertOk();
    ($this->sell)($credit)->assertOk();
    ($this->sell)(['customer_type' => 'existing', 'debtor_id' => $customer->id])->assertOk();

    expect($customer->fresh()->remaining_amount)->toEqual(90000)
        ->and(Sales::where('debtor_user_id', $customer->id)->count())->toBe(3);
});

it('refuses a debt larger than the account can hold', function () {
    $credit = ['sale_type' => Sales::CREDIT, 'debtor_id' => Shop::customer()->id];

    ($this->sell)($credit + ['variants' => [Shop::variant($this->item, 1, 60000000)]])->assertOk();
    ($this->sell)($credit + ['variants' => [Shop::variant($this->item, 1, 40000000)]])
        ->assertStatus(400)
        ->assertJsonPath('message', 'مجموع دين العميل أكبر من الحد المسموح');

    expect(DebtorUsers::sole()->remaining_amount)->toEqual(60000000)
        ->and(Sales::count())->toBe(1)
        ->and(PaymentDate::count())->toBe(1)
        ->and($this->item->fresh()->quantity)->toBe(9);
});

it('sells for cash without any customer', function () {
    ($this->sell)([])->assertOk()->assertJsonPath('result.0.debtor_user', null);

    $sale = Sales::sole();
    expect(DebtorUsers::count())->toBe(0)
        ->and($sale->debtor_user_id)->toBeNull()
        ->and($sale->name)->toBeNull();
});

it('keeps the old delivery payload: the name is on the invoice only', function () {
    ($this->sell)(['sale_type' => Sales::DELIVERY, 'name' => 'حيدر عباس', 'city' => 'الحمزة', 'phone' => '07705556677'])->assertOk();

    $sale = Sales::sole();
    expect(DebtorUsers::count())->toBe(0)
        ->and($sale->debtor_user_id)->toBeNull()
        ->and($sale->sale_type_delivery)->toBe(Sales::IN_DELIVERY)
        ->and($sale->only('name', 'phone', 'city'))->toBe(['name' => 'حيدر عباس', 'phone' => '07705556677', 'city' => 'الحمزة']);
});

it('keeps the old credit payload: a customer id alone', function () {
    $customer = Shop::customer(['name' => 'علي حسن', 'phone' => '07901112233']);

    ($this->sell)(['sale_type' => Sales::CREDIT, 'debtor_id' => $customer->id, 'payment_amount' => '5000'])->assertOk();

    expect(Sales::sole()->only('debtor_user_id', 'name', 'phone'))->toBe(['debtor_user_id' => $customer->id, 'name' => 'علي حسن', 'phone' => '07901112233'])
        ->and($customer->fresh()->remaining_amount)->toEqual(45000);
});

it('refuses a credit sale without a customer', function () {
    ($this->sell)(['sale_type' => Sales::CREDIT, 'payment_amount' => 1000])
        ->assertStatus(400)
        ->assertJsonPath('errors.debtor_id', ['اختر العميل']);

    ($this->expectNothingSaved)();
});

it('refuses a customer that does not exist', function (mixed $id) {
    ($this->sell)(['customer_type' => 'existing', 'debtor_id' => $id])
        ->assertStatus(400)
        ->assertJsonStructure(['errors' => ['debtor_id']]);

    ($this->expectNothingSaved)();
})->with([null, 'x', '3f2b8a3e-1111-4222-8333-444455556666', [['a']]]);

it('refuses an unknown customer type', function () {
    ($this->sell)(['customer_type' => 'guest', 'name' => 'علي'])->assertStatus(400)->assertJsonStructure(['errors' => ['customer_type']]);

    ($this->expectNothingSaved)();
});

it('refuses a delivery without a city', function (array $customer) {
    $saved = Shop::customer(['city' => 'عفك', 'phone' => '07901112233']);
    if (($customer['customer_type'] ?? null) === 'existing') {
        $customer['debtor_id'] = $saved->id;
    }

    ($this->sell)($customer + ['sale_type' => Sales::DELIVERY])
        ->assertStatus(400)
        ->assertJsonPath('errors.city', ['اكتب مدينة التوصيل']);

    ($this->expectNothingSaved)(1);
})->with([
    'new' => [['customer_type' => 'new', 'name' => 'زينب محمد']],
    'existing, even with a saved city' => [['customer_type' => 'existing']],
    'no account' => [['name' => 'زينب محمد']],
    'spaces only' => [['name' => 'زينب محمد', 'city' => "  \u{200F} "]],
]);

it('refuses a delivery without a name', function () {
    ($this->sell)(['sale_type' => Sales::DELIVERY, 'city' => 'عفك', 'phone' => '07801234567'])
        ->assertStatus(400)
        ->assertJsonPath('errors.name', ['اكتب اسم العميل']);

    ($this->expectNothingSaved)();
});

it('saves every usual way of writing the phone in one form', function (mixed $typed) {
    ($this->sell)(['customer_type' => 'new', 'name' => 'زينب', 'phone' => $typed])->assertOk();

    expect(DebtorUsers::sole()->phone)->toBe('07801234567')
        ->and(Sales::sole()->phone)->toBe('07801234567');
})->with(['07801234567', '٠٧٨٠١٢٣٤٥٦٧', '009647801234567', '0780-123-4567', 7801234567]);

it('accepts a customer without a phone', function (array $phone) {
    ($this->sell)(['customer_type' => 'new', 'name' => 'زينب'] + $phone)->assertOk();

    expect(DebtorUsers::sole()->phone)->toBeNull();
})->with(['absent' => [[]], 'null' => [['phone' => null]], 'empty' => [['phone' => '  ']]]);

it('refuses a wrong phone', function (mixed $typed) {
    ($this->sell)(['customer_type' => 'new', 'name' => 'زينب', 'phone' => $typed])
        ->assertStatus(400)
        ->assertJsonPath('errors.phone', [Phone::MESSAGE]);

    ($this->expectNothingSaved)();
})->with(['0780123456', '078012345678', '06801234567', 'abc', [['07801234567']], 1.5]);

it('refuses a name that is missing, too short or too long', function (mixed $name) {
    ($this->sell)(['customer_type' => 'new', 'name' => $name])->assertStatus(400)->assertJsonStructure(['errors' => ['name']]);

    ($this->expectNothingSaved)();
})->with([null, 'ز', " ز \u{200F}", str_repeat('ا', 101), [['زينب']]]);

it('refuses a phone that belongs to another customer and says whose it is', function () {
    Shop::customer(['name' => 'علي حسن', 'phone' => '07901112233']);

    ($this->sell)(['sale_type' => Sales::CREDIT, 'customer_type' => 'new', 'name' => 'زينب', 'phone' => '٠٧٩٠١١١٢٢٣٣'])
        ->assertStatus(400)
        ->assertJsonPath('message', 'حصل خطأ في المدخلات')
        ->assertJsonPath('errors.phone', ['رقم الهاتف مسجّل للعميل «علي حسن»']);

    ($this->expectNothingSaved)(1);
});

it('refuses a second customer with the same name when neither has a phone', function (?string $empty) {
    Shop::customer(['name' => 'أحمد علي', 'phone' => $empty]);

    ($this->sell)(['customer_type' => 'new', 'name' => 'احمد  على'])
        ->assertStatus(400)
        ->assertJsonPath('errors.name', ['يوجد عميل بنفس الاسم بلا رقم هاتف. اختره من العملاء الموجودين أو أضف رقم الهاتف.']);

    ($this->expectNothingSaved)(1);

    ($this->sell)(['customer_type' => 'new', 'name' => 'احمد على', 'phone' => '07801234567'])->assertOk();
    expect(DebtorUsers::count())->toBe(2);
})->with([null, '']);

it('accepts a namesake without a phone when the first one has a phone', function () {
    Shop::customer(['name' => 'أحمد علي', 'phone' => '07801234567']);

    ($this->sell)(['customer_type' => 'new', 'name' => 'أحمد علي'])->assertOk();

    expect(DebtorUsers::count())->toBe(2);
});

it('completes what the existing customer is missing', function (?string $empty) {
    $customer = Shop::customer(['name' => 'علي حسن', 'phone' => $empty, 'city' => $empty]);

    ($this->sell)(['customer_type' => 'existing', 'debtor_id' => $customer->id, 'phone' => '7901112233', 'city' => ' عفك '])->assertOk();

    expect($customer->fresh()->only('phone', 'city'))->toBe(['phone' => '07901112233', 'city' => 'عفك'])
        ->and(Sales::sole()->only('phone', 'city'))->toBe(['phone' => '07901112233', 'city' => 'عفك']);
})->with([null, '']);

it('never overwrites what the existing customer has saved', function () {
    $customer = Shop::customer(['name' => 'علي حسن', 'phone' => '07901112233', 'city' => 'الشامية']);

    ($this->sell)([
        'customer_type' => 'existing', 'debtor_id' => $customer->id,
        'name' => 'اسم آخر', 'phone' => '07801234567', 'city' => 'النجف',
    ])->assertOk();

    expect($customer->fresh()->only('name', 'phone', 'city'))->toBe(['name' => 'علي حسن', 'phone' => '07901112233', 'city' => 'الشامية'])
        ->and(Sales::sole()->only('name', 'phone', 'city'))->toBe(['name' => 'علي حسن', 'phone' => '07901112233', 'city' => 'الشامية']);
});

it('does not complete a customer with a phone that belongs to another', function () {
    Shop::customer(['name' => 'علي حسن', 'phone' => '07901112233']);
    $customer = Shop::customer(['name' => 'زينب']);

    ($this->sell)(['sale_type' => Sales::CREDIT, 'customer_type' => 'existing', 'debtor_id' => $customer->id, 'phone' => '07901112233'])
        ->assertStatus(400)
        ->assertJsonPath('errors.phone', ['رقم الهاتف مسجّل للعميل «علي حسن»']);

    ($this->expectNothingSaved)(2);
    expect($customer->fresh()->phone)->toBeNull();
});
