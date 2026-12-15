<?php

use App\Models\CustomerPaymentHistories;
use App\Models\PaymentDate;
use App\Models\PaymentRequest;
use App\Models\Sales;
use App\Services\CustomerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Shop;

// حد مبلغ الدفعة: المبلغ يُحفظ في payment_requests (decimal(10,2)) قبل مقارنته بالمتبقي، فمبلغ أكبر من
// CustomerService::MAX_AMOUNT يُرفض في التحقق قبل أي كتابة. في MariaDB كان يوقف الحفظ بخطأ 500.

beforeEach(function () {
    $this->user = Shop::signIn();
    $this->customer = Shop::customer();
    $item = Shop::item($this->user, 5, 50000);

    $id = $this->postJson('/api/add_sales', [
        'sale_type' => Sales::CREDIT, 'debtor_id' => $this->customer->id, 'payment_amount' => 0,
        'variants' => [Shop::variant($item, 1, 50000)],
    ])->assertOk()->json('result.0.id');
    $this->debt = PaymentDate::where('sale_id', $id)->sole();

    $this->send = fn (string $endpoint, mixed $amount, bool $withId) => $this->postJson("/api/{$endpoint}", [
        'amount_paid' => $amount,
        ...($endpoint === 'add_payment'
            ? ['id' => $this->customer->id]
            : ['payment_date_id' => $this->debt->id, 'debtor_user_id' => $this->customer->id]),
        ...($withId ? ['request_id' => (string) Str::uuid()] : []),
    ]);

    // صورة الدين وكل ما تكتبه الدفعة، للتأكد أن الرفض لم يحفظ شيئاً
    $this->books = fn () => [
        PaymentRequest::count(),
        CustomerPaymentHistories::orderBy('id')->get()->toArray(),
        PaymentDate::orderBy('id')->get()->toArray(),
        (float) $this->customer->fresh()->remaining_amount,
    ];
});

it('refuses a payment above the largest amount with a clean 400, before writing anything', function (string $endpoint, bool $withId, mixed $amount) {
    $before = ($this->books)();
    $writes = [];
    DB::listen(function ($query) use (&$writes) {
        if (preg_match('/^\s*(insert|update|delete|replace)\b/i', $query->sql)) {
            $writes[] = $query->sql;
        }
    });

    ($this->send)($endpoint, $amount, $withId)
        ->assertStatus(400)
        ->assertJsonPath('message', 'حصل خطأ في المدخلات')
        ->assertJsonPath('errors.amount_paid', ['مبلغ الدفع أكبر من الحد المسموح'])
        ->assertJsonPath('result', []);

    expect($writes)->toBe([])
        ->and(($this->books)())->toBe($before);
})->with([
    'on an invoice' => 'add_new_payment',
    'general' => 'add_payment',
])->with([
    'with request_id' => true,
    'without request_id' => false,
])->with([
    'a trillion as text' => '1000000000000',
    'a trillion as a number' => 1000000000000,
    'one dinar above' => '100000000',
    'a fraction above' => '99999999.995',
]);

it('still takes the largest amount to the usual check against what is left', function (string $endpoint) {
    $before = ($this->books)();

    ($this->send)($endpoint, CustomerService::MAX_AMOUNT, true)
        ->assertStatus(400)
        ->assertJsonPath('message', 'مبلغ الدفع أكبر من المبلغ المتبقي');

    expect(($this->books)())->toBe($before);
})->with(['add_new_payment', 'add_payment']);

it('still records an ordinary payment', function (string $endpoint, bool $withId) {
    ($this->send)($endpoint, '12500.50', $withId)
        ->assertOk()
        ->assertJsonPath('message', 'تم تسجيل الدفعة بنجاح');

    expect((float) $this->debt->fresh()->remaining_amount)->toBe(37499.5)
        ->and((float) $this->customer->fresh()->remaining_amount)->toBe(37499.5)
        ->and(PaymentRequest::count())->toBe($withId ? 1 : 0);
})->with(['add_new_payment', 'add_payment'])->with([
    'with request_id' => true,
    'without request_id' => false,
]);
