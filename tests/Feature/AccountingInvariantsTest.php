<?php

use App\Models\DebtorUsers;
use App\Models\Items;
use App\Models\PaymentDate;
use App\Models\Sale_items;
use App\Models\SaleReturn;
use App\Models\Sales;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\Shop;

// تسلسل طويل ثابت البذرة من بيع وسداد وإرجاع وتحويل وتعديل، بمدخلات صالحة وخاطئة.
// بعد كل خطوة يُعاد حساب الدفاتر من الصفوف نفسها، وكل رفض يجب ألا يغيّر شيئاً.

// معرّفات متسلسلة: الاختيار أدناه يرتّب بالمعرّف، فبدونها يختلف التسلسل من تشغيل إلى آخر.
beforeEach(function () {
    $last = 0;
    Str::createUuidsUsing(function () use (&$last) {
        return Uuid::fromString(sprintf('%08d-0000-4000-8000-000000000000', ++$last));
    });
});

afterEach(fn () => Str::createUuidsNormally());

it('keeps the books balanced whatever the cashiers do', function (int $seed) {
    $random = new Randomizer(new Mt19937($seed));
    $pick = fn ($from) => count($from) ? $from[$random->getInt(0, count($from) - 1)] : null;
    // بين صفر و115% من الحد، فيتجاوزه أحياناً
    $upTo = fn ($most) => round($most * $random->getInt(0, 115) / 100, 2);
    $cents = fn ($amount) => (int) round($amount * 100);

    $user = Shop::signIn();
    $items = array_map(fn () => Shop::item($user, 60), range(1, 4));
    $stock = array_fill_keys(array_column($items, 'id'), 60);
    $customers = fn () => DebtorUsers::orderBy('id')->get();
    $sales = fn () => Sales::orderBy('id')->get();
    $prices = [25000, 10000, 3333.33, 999.99, 1250.5, 0.1];
    foreach (['أحمد علي', 'زينب محمد', 'حيدر عباس'] as $name) {
        Shop::customer(['name' => $name]);
    }

    $customerFields = function () use ($random, $pick, $customers) {
        $number = $random->getInt(1, 400);

        return [
            'customer_type' => $pick(['new', 'existing', null]),
            'debtor_id' => $pick($customers())->id,
            'name' => "عميل {$number}",
            'phone' => $pick([null, sprintf('0780%07d', $number)]),
            'city' => $pick(['عفك', 'الشامية', null]),
        ];
    };

    $actions = [
        'add_sales' => function () use ($random, $pick, $upTo, $items, $prices, $customerFields) {
            $variants = array_map(
                fn () => Shop::variant($pick($items), $random->getInt(1, 4), $pick($prices)),
                range(1, $random->getInt(1, 3))
            );
            $total = array_sum(array_map(fn ($line) => $line['quantity'] * $line['final_price'], $variants));

            return ['sale_type' => $random->getInt(0, 2), 'variants' => $variants, 'payment_amount' => $pick([null, $upTo($total)])] + $customerFields();
        },
        'add_new_payment' => function () use ($pick, $upTo) {
            $payment = $pick(PaymentDate::orderBy('id')->get());

            return $payment ? ['payment_date_id' => $payment->id, 'debtor_user_id' => $payment->debtor_user_id, 'amount_paid' => $upTo($payment->remaining_amount)] : null;
        },
        'add_payment' => function () use ($pick, $upTo, $customers) {
            $customer = $pick($customers());

            return ['id' => $customer->id, 'amount_paid' => $upTo($customer->remaining_amount)];
        },
        'retrieve_item' => function () use ($random, $pick, $sales) {
            $line = $pick(Sale_items::whereIn('sale_id', $sales()->pluck('id'))->orderBy('id')->get());

            return $line ? ['sale_item_id' => $line->id, 'quantity' => $random->getInt(1, 3)] : null;
        },
        'retrieve_item_debtor' => function () use ($random, $pick) {
            $payment = $pick(PaymentDate::orderBy('id')->get());
            $line = $payment ? $pick(Sale_items::where('sale_id', $payment->sale_id)->orderBy('id')->get()) : null;

            return $line ? [
                'sale_item_id' => $line->id, 'quantity' => $random->getInt(1, 3), 'sale_id' => $payment->sale_id,
                'payment_date_id' => $payment->id, 'debtor_user_id' => $payment->debtor_user_id,
            ] : null;
        },
        'retrieve_all_items' => fn () => ['sale_id' => $pick($sales())?->id],
        'change_type_delivery' => fn () => ['sale_id' => $pick($sales())?->id],
        'change_sale_type' => function () use ($pick, $upTo, $sales, $customerFields) {
            $sale = $pick($sales());

            return ['sale_id' => $sale?->id, 'sale_type' => 1, 'payment_amount' => $pick([null, $upTo($sale->total ?? 0)])] + $customerFields();
        },
        'change_debit_type' => function () use ($pick) {
            $payment = $pick(PaymentDate::orderBy('id')->get());

            return $payment ? ['sale_id' => $payment->sale_id, 'debtor_user_id' => $payment->debtor_user_id, 'payment_date_id' => $payment->id] : null;
        },
        'update_sale' => function () use ($random, $pick, $prices, $sales) {
            $sale = $pick($sales());

            return ['sale_id' => $sale?->id, 'items' => $sale?->sale_items->map(
                fn ($line) => ['id' => $line->id, 'quantity' => $random->getInt(0, 5), 'price' => $pick($prices)]
            )->all()];
        },
    ];
    $turns = [
        ...array_keys($actions), 'add_sales', 'add_sales', 'add_sales', 'add_new_payment', 'retrieve_item',
        'retrieve_item_debtor', 'retrieve_item_debtor', 'change_sale_type', 'change_type_delivery', 'update_sale',
    ];

    $everything = fn () => array_map(
        fn ($table) => DB::table($table)->orderBy('id')->get()->toArray(),
        ['sales', 'sale_items', 'items', 'payment_dates', 'customer_payment_histories', 'debtor_users', 'sale_returns']
    );

    $check = function (string $at) use ($cents, $stock) {
        $payments = PaymentDate::with('customer_payment_histories')->get();

        foreach (Sales::with(['sale_items', 'saleReturns'])->get() as $sale) {
            $lines = $sale->sale_items;
            $net = $sale->retrieve ? 0 : $cents($sale->total);
            $refunded = $sale->saleReturns->sum(fn ($return) => $cents($return->refund_amount));
            $payment = $payments->where('sale_id', $sale->id);

            expect($net)->toBe((int) $lines->sum(fn ($line) => $cents($line->price) * ($line->quantity - $line->returned_quantity)), "{$at}: net")
                ->and($sale->retrieve === 1)->toBe($lines->every(fn ($line) => $line->returned_quantity === $line->quantity), "{$at}: fully returned")
                ->and($lines->every(fn ($line) => $line->returned_quantity === (int) $sale->saleReturns->where('sale_item_id', $line->id)->sum('quantity')))
                ->toBeTrue("{$at}: every return has its row")
                ->and($payment)->toHaveCount($sale->sale_type === Sales::CREDIT ? 1 : 0, "{$at}: one payment row for credit only");

            if ($sale->sale_type === Sales::CREDIT) {
                $payment = $payment->first();
                $paid = $cents($payment->amount_paid);
                expect($paid + $cents($payment->remaining_amount))->toBe($net, "{$at}: paid + left = net")
                    ->and(min($paid, $payment->remaining_amount))->toBeGreaterThanOrEqual(0, "{$at}: nothing below zero")
                    ->and($payment->customer_payment_histories->sum(fn ($row) => $cents($row->amount_paid)) - $refunded)->toBe($paid, "{$at}: receipts - refunds = paid")
                    ->and($payment->debtor_user_id)->toBe($sale->debtor_user_id, "{$at}: same customer");
            } elseif ($sale->sale_type === Sales::CASH) {
                expect($refunded)->toBe($sale->saleReturns->sum(fn ($return) => $cents($return->amount)), "{$at}: cash returns are paid back");
            }
        }

        foreach (DebtorUsers::all() as $customer) {
            $owed = $payments->where('debtor_user_id', $customer->id)->sum(fn ($payment) => $cents($payment->remaining_amount));
            expect($cents($customer->remaining_amount))->toBe($owed, "{$at}: the debt is the sum of his invoices")->toBeGreaterThanOrEqual(0);
        }

        foreach (Items::all() as $item) {
            $out = (int) Sale_items::where('item_id', $item->id)->sum(DB::raw('quantity - returned_quantity'));
            expect($item->quantity + $out)->toBe($stock[$item->id], "{$at}: stock + sold - returned")
                ->and($item->quantity)->toBeGreaterThanOrEqual(0)
                ->and($item->status)->toBe($item->quantity > 0 ? 'available' : 'sold_out', "{$at}: status");
        }
    };

    $seen = [];
    for ($step = 1; $step <= 200; $step++) {
        $name = $pick($turns);
        $body = $actions[$name]();
        if ($body === null) {
            continue;
        }

        // ما يجب أن يُعاد نقداً لإرجاع من فاتورة آجلة: ما زاد به المدفوع عن الصافي الجديد
        $paidBefore = $name === 'retrieve_item_debtor' ? $cents(PaymentDate::find($body['payment_date_id'])->amount_paid) : 0;
        $returnsBefore = SaleReturn::pluck('id');
        $before = $everything();

        $status = $this->postJson("/api/{$name}", $body)->status();
        $seen[$name][$status] = ($seen[$name][$status] ?? 0) + 1;
        $at = "seed {$seed}, step {$step}, {$name} ({$status})";

        expect($status)->toBeIn([200, 400], $at);
        if ($status === 400) {
            expect($everything())->toEqual($before, "{$at}: a refusal changes nothing");

            continue;
        }

        $check($at);
        if ($name === 'retrieve_item_debtor') {
            expect($cents(SaleReturn::whereNotIn('id', $returnsBefore)->sole()->refund_amount))
                ->toBe(max(0, $paidBefore - $cents(Sales::find($body['sale_id'])->total)), "{$at}: refund");
        }
    }

    // كل عملية نجحت مرة على الأقل، وإلا كان الفحص أعلاه بلا معنى.
    foreach (array_keys($actions) as $name) {
        expect($seen[$name][200] ?? 0)->toBeGreaterThan(0, "{$name} never succeeded");
    }
})->with([1, 2, 3]);
