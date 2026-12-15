<?php

use App\Models\CustomerPaymentHistories;
use App\Models\PaymentDate;
use App\Models\Sales;
use Illuminate\Support\Carbon;
use Tests\Support\Shop;

// سداد الدين: دفعة على فاتورة بعينها، أو دفعة عامة تُوزَّع من الأقدم إلى الأحدث.

beforeEach(function () {
    $this->user = Shop::signIn();
    $this->item = Shop::item($this->user, 50, 10000);
    $this->customer = Shop::customer();

    // فاتورة آجلة بسعر واحد، بعد عدد من الدقائق: الترتيب بين الفواتير معروف
    $this->debt = function (float $total, float $paid = 0, int $minute = 0): PaymentDate {
        Carbon::setTestNow(Carbon::parse('2026-12-01 09:00:00', 'UTC')->addMinutes($minute));
        $id = $this->postJson('/api/add_sales', [
            'sale_type' => Sales::CREDIT, 'debtor_id' => $this->customer->id, 'payment_amount' => $paid,
            'variants' => [Shop::variant($this->item, 1, $total)],
        ])->assertOk()->json('result.0.id');
        Carbon::setTestNow();

        return PaymentDate::where('sale_id', $id)->sole();
    };

    $this->pay = fn (PaymentDate $on, mixed $amount, array $data = []) => $this->postJson('/api/add_new_payment', $data + [
        'payment_date_id' => $on->id, 'debtor_user_id' => $this->customer->id, 'amount_paid' => $amount,
    ]);

    $this->payGeneral = fn (mixed $amount) => $this->postJson('/api/add_payment', ['id' => $this->customer->id, 'amount_paid' => $amount]);

    // [المدفوع، المتبقي] على فاتورة، وسجل دفعاتها
    $this->state = fn (PaymentDate $payment) => [(float) $payment->fresh()->amount_paid, (float) $payment->fresh()->remaining_amount];
    $this->histories = fn (PaymentDate $payment) => CustomerPaymentHistories::where('payment_date_id', $payment->id)
        ->orderBy('amount_paid')->pluck('amount_paid')->map(fn ($amount) => (float) $amount)->all();
});

it('pays on one invoice', function () {
    $first = ($this->debt)(50000, 10000);
    $second = ($this->debt)(30000, 0, 1);

    $response = ($this->pay)($first, 15000.5)->assertOk()->assertJsonPath('message', 'تم تسجيل الدفعة بنجاح');

    expect(($this->state)($first))->toBe([25000.5, 24999.5])
        ->and(($this->histories)($first))->toBe([10000.0, 15000.5])
        ->and(($this->state)($second))->toBe([0.0, 30000.0])
        ->and($this->customer->fresh()->remaining_amount)->toEqual(54999.5)
        ->and($response->json('result.0.id'))->toBe($first->sale_id)
        ->and($response->json('result.0.payment_status'))->toBe('partially_paid')
        ->and($response->json('result.0.sale_items'))->toHaveCount(1)
        ->and($response->json('result.0.payment_dates.amount_paid'))->toEqual(25000.5)
        ->and($response->json('result.0.payment_dates.customer_payment_histories'))->toHaveCount(2)
        ->and($response->json('result.0.debtor_user.remaining_amount'))->toEqual(54999.5);

    ($this->pay)($first, '24999.5')->assertOk()->assertJsonPath('result.0.payment_status', 'paid');
    expect(($this->state)($first))->toBe([50000.0, 0.0])->and($this->customer->fresh()->remaining_amount)->toEqual(30000);
});

it('never takes more than what is left on that invoice', function () {
    $first = ($this->debt)(50000, 10000);
    ($this->debt)(30000, 0, 1);

    // عليه 70,000 في المجموع، وعلى هذه الفاتورة 40,000 فقط
    foreach ([40000.01, 70000] as $amount) {
        ($this->pay)($first, $amount)->assertStatus(400)->assertJsonPath('message', 'مبلغ الدفع أكبر من المبلغ المتبقي');
    }

    expect(($this->state)($first))->toBe([10000.0, 40000.0])
        ->and(($this->histories)($first))->toBe([10000.0])
        ->and($this->customer->fresh()->remaining_amount)->toEqual(70000);
});

it('spreads a general payment from the oldest invoice to the newest', function () {
    $third = ($this->debt)(30000, 0, 2);
    $first = ($this->debt)(20000, 5000, 0);
    $second = ($this->debt)(10000, 0, 1);

    ($this->payGeneral)(32000)->assertOk()->assertJsonPath('message', 'تم تسجيل الدفعة بنجاح');

    expect(($this->state)($first))->toBe([20000.0, 0.0])
        ->and(($this->state)($second))->toBe([10000.0, 0.0])
        ->and(($this->state)($third))->toBe([7000.0, 23000.0])
        ->and(($this->histories)($first))->toBe([5000.0, 15000.0])
        ->and(($this->histories)($second))->toBe([0.0, 10000.0])
        ->and(($this->histories)($third))->toBe([0.0, 7000.0])
        ->and($this->customer->fresh()->remaining_amount)->toEqual(23000);

    ($this->payGeneral)(23000)->assertOk();
    expect(($this->state)($third))->toBe([30000.0, 0.0])->and($this->customer->fresh()->remaining_amount)->toEqual(0);
});

it('writes a receipt only on the invoices the payment reached', function () {
    $paid = ($this->debt)(20000, 20000, 0);
    $first = ($this->debt)(20000, 0, 1);
    $second = ($this->debt)(10000, 0, 2);

    ($this->payGeneral)(20000)->assertOk();

    expect(($this->histories)($paid))->toBe([20000.0])
        ->and(($this->histories)($first))->toBe([0.0, 20000.0])
        ->and(($this->histories)($second))->toBe([0.0])
        ->and($this->customer->fresh()->remaining_amount)->toEqual(10000);
});

it('refuses a general payment above the whole debt', function () {
    $first = ($this->debt)(20000, 5000);
    $second = ($this->debt)(10000, 0, 1);

    ($this->payGeneral)(25000.01)->assertStatus(400)->assertJsonPath('message', 'مبلغ الدفع أكبر من المبلغ المتبقي');

    expect(($this->state)($first))->toBe([5000.0, 15000.0])
        ->and(($this->state)($second))->toBe([0.0, 10000.0])
        ->and(CustomerPaymentHistories::count())->toBe(2)
        ->and($this->customer->fresh()->remaining_amount)->toEqual(25000);

    ($this->payGeneral)(25000)->assertOk();
    ($this->payGeneral)(1)->assertStatus(400);
    expect($this->customer->fresh()->remaining_amount)->toEqual(0);
});

it('adds up fractions without losing any', function () {
    $first = ($this->debt)(100.1);
    $second = ($this->debt)(0.3, 0, 1);

    foreach ([33.37, 33.37, 33.36] as $amount) {
        ($this->pay)($first, $amount)->assertOk();
    }
    expect(($this->state)($first))->toBe([100.1, 0.0])->and($this->customer->fresh()->remaining_amount)->toEqual(0.3);

    ($this->payGeneral)(0.1)->assertOk();
    ($this->payGeneral)(0.2)->assertOk();
    expect(($this->state)($second))->toBe([0.3, 0.0])->and($this->customer->fresh()->remaining_amount)->toEqual(0);
});

it('refuses a payment that is not a positive number', function (mixed $amount) {
    $debt = ($this->debt)(50000);

    ($this->pay)($debt, $amount)->assertStatus(400)->assertJsonStructure(['errors' => ['amount_paid']]);
    ($this->payGeneral)($amount)->assertStatus(400)->assertJsonStructure(['errors' => ['amount_paid']]);

    expect(($this->state)($debt))->toBe([0.0, 50000.0])
        ->and(CustomerPaymentHistories::count())->toBe(1)
        ->and($this->customer->fresh()->remaining_amount)->toEqual(50000);
})->with([0, -5000, 0.001, null, '', 'x', [[5000]], '1e999']);

it('refuses a payment on the invoice of another customer', function () {
    $debt = ($this->debt)(50000);
    $other = Shop::customer(['name' => 'زينب']);

    ($this->pay)($debt, 1000, ['debtor_user_id' => $other->id])
        ->assertStatus(400)
        ->assertJsonPath('message', 'هذه الدفعة لا تعود إلى فاتورة آجلة لهذا العميل');

    expect(($this->state)($debt))->toBe([0.0, 50000.0])->and($other->fresh()->remaining_amount)->toEqual(0);
});

it('refuses a payment on a row that has no credit invoice', function () {
    $sale = ($this->debt)(50000)->sale_id;
    $orphan = PaymentDate::create(['debtor_user_id' => $this->customer->id, 'amount_paid' => 0, 'remaining_amount' => 5000]);
    $cash = PaymentDate::create(['debtor_user_id' => $this->customer->id, 'amount_paid' => 0, 'remaining_amount' => 5000, 'sale_id' => $sale]);
    Sales::find($sale)->update(['sale_type' => Sales::CASH]);

    foreach ([$orphan, $cash] as $row) {
        ($this->pay)($row, 1000)->assertStatus(400)->assertJsonPath('message', 'هذه الدفعة لا تعود إلى فاتورة آجلة لهذا العميل');
        expect(($this->state)($row))->toBe([0.0, 5000.0]);
    }
});

it('answers 400 to unknown ids', function () {
    foreach ([null, 'x', ['x'], '3f2b8a3e-1111-4222-8333-444455556666'] as $id) {
        $this->postJson('/api/add_new_payment', ['payment_date_id' => $id, 'debtor_user_id' => $id, 'amount_paid' => 1000])
            ->assertStatus(400)->assertJsonStructure(['errors' => ['payment_date_id', 'debtor_user_id']]);
        $this->postJson('/api/add_payment', ['id' => $id, 'amount_paid' => 1000])
            ->assertStatus(400)->assertJsonStructure(['errors' => ['id']]);
    }
});

it('never shows a debt below zero', function () {
    $debt = ($this->debt)(50000);
    // فاتورة قديمة دُفع عليها أكثر من مجموعها
    ($this->debt)(10000)->update(['amount_paid' => 60000, 'remaining_amount' => -50000]);

    ($this->pay)($debt, 20000)->assertOk();

    expect($this->customer->fresh()->remaining_amount)->toEqual(0);
});

it('repairs a debt that had drifted from its invoices', function () {
    $debt = ($this->debt)(50000);
    $this->customer->update(['remaining_amount' => 12345]);

    ($this->pay)($debt, 20000)->assertOk();

    expect($this->customer->fresh()->remaining_amount)->toEqual(30000);
});
