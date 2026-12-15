<?php

use App\Models\CustomerPaymentHistories;
use App\Models\PaymentDate;
use App\Models\PaymentRequest;
use App\Models\Sales;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\Shop;

// إعادة إرسال الدفعة: الواجهة تختار request_id لكل دفعة، وتعيد به الطلب إن ضاع الرد، فلا تُسجَّل الدفعة مرتين.

const PAYMENT_REPLAYED = 'هذه الدفعة مسجّلة من قبل، ولم تُسجَّل مرة ثانية.';
const PAYMENT_ID_TAKEN = 'معرف الدفعة مستعمل لدفعة أخرى. أعد فتح النافذة ثم أعد المحاولة.';

beforeEach(function () {
    $this->user = Shop::signIn();
    $this->item = Shop::item($this->user, 50, 10000);
    $this->customer = Shop::customer();

    // فاتورة آجلة بسعر واحد، بعد عدد من الدقائق: الترتيب بين الفواتير معروف
    $this->debt = function (float $total, float $paid = 0, int $minute = 0, $customer = null): PaymentDate {
        Carbon::setTestNow(Carbon::parse('2026-12-01 09:00:00', 'UTC')->addMinutes($minute));
        $id = $this->postJson('/api/add_sales', [
            'sale_type' => Sales::CREDIT, 'debtor_id' => ($customer ?? $this->customer)->id, 'payment_amount' => $paid,
            'variants' => [Shop::variant($this->item, 1, $total)],
        ])->assertOk()->json('result.0.id');
        Carbon::setTestNow();

        return PaymentDate::where('sale_id', $id)->sole();
    };

    $this->pay = fn (PaymentDate $on, mixed $amount, ?string $requestId = null) => $this->postJson('/api/add_new_payment', [
        'payment_date_id' => $on->id, 'debtor_user_id' => $on->debtor_user_id, 'amount_paid' => $amount,
    ] + ($requestId === null ? [] : ['request_id' => $requestId]));

    $this->payGeneral = fn (mixed $amount, ?string $requestId = null, $customer = null) => $this->postJson('/api/add_payment', [
        'id' => ($customer ?? $this->customer)->id, 'amount_paid' => $amount,
    ] + ($requestId === null ? [] : ['request_id' => $requestId]));

    // [المدفوع، المتبقي] على فاتورة، وسجل دفعاتها
    $this->state = fn (PaymentDate $payment) => [(float) $payment->fresh()->amount_paid, (float) $payment->fresh()->remaining_amount];
    $this->histories = fn (PaymentDate $payment) => CustomerPaymentHistories::where('payment_date_id', $payment->id)
        ->orderBy('amount_paid')->pluck('amount_paid')->map(fn ($amount) => (float) $amount)->all();
    $this->debtOf = fn ($customer = null) => (float) ($customer ?? $this->customer)->fresh()->remaining_amount;
});

it('records an invoice payment once however often it is sent', function () {
    $debt = ($this->debt)(50000, 10000);
    $id = (string) Str::uuid();

    $first = ($this->pay)($debt, 15000, $id)->assertOk()->assertJsonPath('message', 'تم تسجيل الدفعة بنجاح');
    $again = ($this->pay)($debt, 15000, $id)->assertOk()->assertJsonPath('message', PAYMENT_REPLAYED);
    ($this->pay)($debt, '15000.00', $id)->assertOk()->assertJsonPath('message', PAYMENT_REPLAYED);

    expect(($this->state)($debt))->toBe([25000.0, 25000.0])
        ->and(($this->histories)($debt))->toBe([10000.0, 15000.0])
        ->and(($this->debtOf)())->toEqual(25000)
        ->and(PaymentRequest::count())->toBe(1)
        // الإعادة بشكل جواب الدفعة نفسه، وبالأرقام كما هي الآن
        ->and(array_keys($again->json('result.0')))->toEqualCanonicalizing(array_keys($first->json('result.0')))
        ->and($again->json('result.0.id'))->toBe($debt->sale_id)
        ->and($again->json('result.0.payment_status'))->toBe('partially_paid')
        ->and($again->json('result.0.payment_dates.amount_paid'))->toEqual(25000)
        ->and($again->json('result.0.payment_dates.customer_payment_histories'))->toHaveCount(2)
        ->and($again->json('result.0.debtor_user.remaining_amount'))->toEqual(25000);
});

it('answers a repeat even when what is left is now smaller than the payment', function () {
    $debt = ($this->debt)(50000);
    $whole = (string) Str::uuid();

    // دُفعت الفاتورة كلها وضاع الرد، فالإعادة أكبر من المتبقي (صفر) وليست دفعة جديدة
    ($this->pay)($debt, 50000, $whole)->assertOk()->assertJsonPath('result.0.payment_status', 'paid');
    ($this->pay)($debt, 50000, $whole)->assertOk()->assertJsonPath('message', PAYMENT_REPLAYED)
        ->assertJsonPath('result.0.payment_status', 'paid');

    // وكذلك إن دُفع غيرها على الفاتورة بعدها
    $other = ($this->debt)(30000, 0, 1);
    $part = (string) Str::uuid();
    ($this->pay)($other, 20000, $part)->assertOk();
    ($this->pay)($other, 6000)->assertOk();
    ($this->pay)($other, 20000, $part)->assertOk()->assertJsonPath('message', PAYMENT_REPLAYED);

    expect(($this->state)($debt))->toBe([50000.0, 0.0])
        ->and(($this->histories)($debt))->toBe([0.0, 50000.0])
        ->and(($this->state)($other))->toBe([26000.0, 4000.0])
        ->and(($this->histories)($other))->toBe([0.0, 6000.0, 20000.0])
        ->and(($this->debtOf)())->toEqual(4000);
});

it('spreads a general payment once however often it is sent', function () {
    $first = ($this->debt)(20000, 5000, 0);
    $second = ($this->debt)(10000, 0, 1);
    $third = ($this->debt)(30000, 0, 2);
    $id = (string) Str::uuid();

    ($this->payGeneral)(32000, $id)->assertOk()->assertJsonPath('message', 'تم تسجيل الدفعة بنجاح')->assertJsonPath('result', []);
    // ما بقي عليه 23,000 فقط، والإعادة لا تُرفض بأنها أكبر منه
    ($this->payGeneral)(32000, $id)->assertOk()->assertJsonPath('message', PAYMENT_REPLAYED)->assertJsonPath('result', []);

    expect(($this->state)($first))->toBe([20000.0, 0.0])
        ->and(($this->state)($second))->toBe([10000.0, 0.0])
        ->and(($this->state)($third))->toBe([7000.0, 23000.0])
        ->and(CustomerPaymentHistories::count())->toBe(6)
        ->and(($this->debtOf)())->toEqual(23000)
        ->and(PaymentRequest::count())->toBe(1);
});

it('remembers who paid what under each request id', function () {
    $debt = ($this->debt)(50000);
    $invoiceId = Str::upper((string) Str::uuid());
    $generalId = (string) Str::uuid();

    ($this->pay)($debt, '1000.5', $invoiceId)->assertOk();
    ($this->payGeneral)(2000, $generalId)->assertOk();

    // المعرف يُحفظ بحروف صغيرة، فإعادته بأي حالة للحروف هي الطلب نفسه
    ($this->pay)($debt, 1000.5, Str::lower($invoiceId))->assertOk()->assertJsonPath('message', PAYMENT_REPLAYED);

    expect(PaymentRequest::find(Str::lower($invoiceId))->only(['user_id', 'debtor_user_id', 'payment_date_id', 'kind', 'amount']))->toBe([
        'user_id' => $this->user->id, 'debtor_user_id' => $this->customer->id, 'payment_date_id' => $debt->id,
        'kind' => PaymentRequest::INVOICE, 'amount' => '1000.50',
    ])->and(PaymentRequest::find($generalId)->only(['debtor_user_id', 'payment_date_id', 'kind', 'amount']))->toBe([
        'debtor_user_id' => $this->customer->id, 'payment_date_id' => null, 'kind' => PaymentRequest::GENERAL, 'amount' => '2000.00',
    ])->and(($this->state)($debt))->toBe([3000.5, 46999.5]);
});

it('refuses a request id already used for another payment and writes nothing', function (Closure $first, Closure $second) {
    $debt = ($this->debt)(50000);
    $other = ($this->debt)(40000, 0, 1);
    $stranger = Shop::customer(['name' => 'زينب']);
    $strangerDebt = ($this->debt)(30000, 0, 2, $stranger);
    $id = (string) Str::uuid();
    $context = compact('debt', 'other', 'stranger', 'strangerDebt', 'id');

    $first->call($this, $context)->assertOk();
    $before = [
        PaymentDate::orderBy('id')->get(['amount_paid', 'remaining_amount'])->toArray(),
        CustomerPaymentHistories::count(), PaymentRequest::count(), ($this->debtOf)(), ($this->debtOf)($stranger),
    ];

    $second->call($this, $context)->assertStatus(400)
        ->assertJsonPath('message', PAYMENT_ID_TAKEN)
        ->assertJsonPath('errors.request_id.0', PAYMENT_ID_TAKEN);

    expect([
        PaymentDate::orderBy('id')->get(['amount_paid', 'remaining_amount'])->toArray(),
        CustomerPaymentHistories::count(), PaymentRequest::count(), ($this->debtOf)(), ($this->debtOf)($stranger),
    ])->toBe($before);
})->with([
    'another amount' => [
        fn ($c) => ($this->pay)($c['debt'], 1000, $c['id']),
        fn ($c) => ($this->pay)($c['debt'], 1000.01, $c['id']),
    ],
    'another invoice' => [
        fn ($c) => ($this->pay)($c['debt'], 1000, $c['id']),
        fn ($c) => ($this->pay)($c['other'], 1000, $c['id']),
    ],
    'another customer' => [
        fn ($c) => ($this->pay)($c['debt'], 1000, $c['id']),
        fn ($c) => ($this->pay)($c['strangerDebt'], 1000, $c['id']),
    ],
    'another customer, general payment' => [
        fn ($c) => ($this->payGeneral)(1000, $c['id']),
        fn ($c) => ($this->payGeneral)(1000, $c['id'], $c['stranger']),
    ],
    'an invoice payment sent again as a general one' => [
        fn ($c) => ($this->pay)($c['debt'], 1000, $c['id']),
        fn ($c) => ($this->payGeneral)(1000, $c['id']),
    ],
    'a general payment sent again on an invoice' => [
        fn ($c) => ($this->payGeneral)(1000, $c['id']),
        fn ($c) => ($this->pay)($c['debt'], 1000, $c['id']),
    ],
]);

it('keeps no request id for a payment it refused', function () {
    $debt = ($this->debt)(50000);
    $stranger = Shop::customer(['name' => 'زينب']);
    $id = (string) Str::uuid();

    ($this->pay)($debt, 50000.01, $id)->assertStatus(400)->assertJsonPath('message', 'مبلغ الدفع أكبر من المبلغ المتبقي');
    ($this->payGeneral)(50000.01, $id)->assertStatus(400)->assertJsonPath('message', 'مبلغ الدفع أكبر من المبلغ المتبقي');
    $this->postJson('/api/add_new_payment', ['payment_date_id' => $debt->id, 'debtor_user_id' => $stranger->id, 'amount_paid' => 1000, 'request_id' => $id])
        ->assertStatus(400)->assertJsonPath('message', 'هذه الدفعة لا تعود إلى فاتورة آجلة لهذا العميل');

    expect(PaymentRequest::count())->toBe(0)->and(($this->histories)($debt))->toBe([0.0]);

    // المعرف لم يُستهلك: الدفعة الصحيحة به دفعة جديدة
    ($this->pay)($debt, 50000, $id)->assertOk()->assertJsonPath('message', 'تم تسجيل الدفعة بنجاح');
    expect(($this->state)($debt))->toBe([50000.0, 0.0])->and(PaymentRequest::count())->toBe(1);
});

it('records every payment sent without a request id, as before', function () {
    $debt = ($this->debt)(50000);

    ($this->pay)($debt, 1000)->assertOk()->assertJsonPath('message', 'تم تسجيل الدفعة بنجاح');
    ($this->pay)($debt, 1000)->assertOk();
    ($this->payGeneral)(1000)->assertOk();
    ($this->payGeneral)(1000)->assertOk();
    ($this->pay)($debt, 1000, '')->assertOk();

    expect(($this->state)($debt))->toBe([5000.0, 45000.0])
        ->and(($this->histories)($debt))->toBe([0.0, 1000.0, 1000.0, 1000.0, 1000.0, 1000.0])
        ->and(PaymentRequest::count())->toBe(0);
});

it('refuses a request id that is not a UUID', function (mixed $id) {
    $debt = ($this->debt)(50000);

    ($this->pay)($debt, 1000, $id)->assertStatus(400)
        ->assertJsonPath('message', 'حصل خطأ في المدخلات')
        ->assertJsonPath('errors.request_id.0', 'معرف الدفعة غير صالح');
    $this->postJson('/api/add_payment', ['id' => $this->customer->id, 'amount_paid' => 1000, 'request_id' => $id])->assertStatus(400)
        ->assertJsonPath('message', 'حصل خطأ في المدخلات')
        ->assertJsonPath('errors.request_id.0', 'معرف الدفعة غير صالح');

    expect(($this->state)($debt))->toBe([0.0, 50000.0])->and(PaymentRequest::count())->toBe(0);
})->with(['x', '3f2b8a3e-1111-4222-8333-44445555666', '3f2b8a3e-1111-4222-8333-444455556666; drop', 12345, 1.5, true]);

it('refuses a request id sent as a list', function () {
    $debt = ($this->debt)(50000);

    $this->postJson('/api/add_new_payment', [
        'payment_date_id' => $debt->id, 'debtor_user_id' => $this->customer->id, 'amount_paid' => 1000, 'request_id' => [(string) Str::uuid()],
    ])->assertStatus(400)->assertJsonPath('errors.request_id.0', 'معرف الدفعة غير صالح');

    expect(PaymentRequest::count())->toBe(0);
});

it('answers the repeat when the request id was saved between the check and the insert', function () {
    $debt = ($this->debt)(50000);
    $general = ($this->debt)(20000, 0, 1);
    $invoiceId = (string) Str::uuid();
    $generalId = (string) Str::uuid();

    ($this->pay)($debt, 15000, $invoiceId)->assertOk();
    ($this->payGeneral)(5000, $generalId)->assertOk();

    // طلبان بالمعرف نفسه معاً: يفوت الثاني الفحصَ قبل أن يُحفظ الأول، فيصطدم بالمفتاح الأساسي عند الكتابة.
    // يُحاكى ذلك بإخفاء المعرف المحفوظ عن أول قراءة له.
    $hide = false;
    $hidden = 0;
    PaymentRequest::addGlobalScope('race', function ($query) use (&$hide, &$hidden) {
        if ($hide) {
            $hide = false;
            $hidden++;
            $query->whereRaw('1 = 0');
        }
    });

    $hide = true;
    ($this->pay)($debt, 15000, $invoiceId)->assertOk()->assertJsonPath('message', PAYMENT_REPLAYED);
    $hide = true;
    ($this->payGeneral)(5000, $generalId)->assertOk()->assertJsonPath('message', PAYMENT_REPLAYED);
    $hide = true;
    ($this->pay)($debt, 1, $invoiceId)->assertStatus(400)->assertJsonPath('errors.request_id.0', PAYMENT_ID_TAKEN);

    expect($hidden)->toBe(3)
        ->and(($this->state)($debt))->toBe([20000.0, 30000.0])
        ->and(($this->histories)($debt))->toBe([0.0, 5000.0, 15000.0])
        ->and(($this->state)($general))->toBe([0.0, 20000.0])
        ->and(PaymentRequest::count())->toBe(2)
        ->and(($this->debtOf)())->toEqual(50000);
});
