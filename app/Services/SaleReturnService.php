<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Items;
use App\Models\Sale_items;
use App\Models\SaleReturn;
use App\Models\Sales;
use Illuminate\Database\Eloquent\Collection;

/**
 * إرجاع أصناف فاتورة: المخزون، والكمية المُرجعة، وصافي الفاتورة، وسجل الإرجاع بتاريخه.
 * تُستدعى من داخل DB::transaction والفاتورة مقفلة. ترتيب القفل: الفاتورة ثم أسطرها ثم المخزون.
 */
class SaleReturnService
{
    /** إرجاع كمية من صنف واحد. */
    public function returnItem(Sales $sale, string $lineId, int $quantity): SaleReturn
    {
        $lines = $this->lockLines($sale);
        $line = $lines->find($lineId);

        if (! $line) {
            throw new BusinessException('عنصر الفاتورة غير موجود.');
        }
        if ($quantity > $this->left($line)) {
            throw new BusinessException('الكمية المرجعة تتجاوز الكمية المباعة.');
        }

        // صنف حُذف من البضاعة بعد بيعه: يُسجَّل إرجاعه كما في returnAll، ولا مخزون يعود إليه.
        $item = Items::lockForUpdate()->find($line->item_id);

        $return = $this->giveBack($sale, $line, $item, $quantity);

        $allReturned = $lines->every(fn ($line) => $this->left($line) <= 0);
        $sale->update([
            'total' => $allReturned ? 0 : max(0, round($sale->total - $return->amount, 2)),
            'retrieve' => $allReturned ? 1 : 0,
        ]);

        return $return;
    }

    /** إرجاع كل ما بقي في الفاتورة. يبقى مجموعها القديم على الصف، وصافيها صفر لأن retrieve = 1. */
    public function returnAll(Sales $sale): void
    {
        $lines = $this->lockLines($sale);
        $items = Items::whereIn('id', $lines->pluck('item_id'))->orderBy('id')->lockForUpdate()->get();

        foreach ($lines as $line) {
            if ($this->left($line) > 0) {
                // صنف حُذف من البضاعة بعد بيعه: يُسجَّل إرجاعه وإن لم يبقَ له مخزون يعود إليه.
                $this->giveBack($sale, $line, $items->find($line->item_id), $this->left($line));
            }
        }

        $sale->update(['retrieve' => 1]);
    }

    private function giveBack(Sales $sale, Sale_items $line, ?Items $item, int $quantity): SaleReturn
    {
        $item?->update(['quantity' => $item->quantity + $quantity, 'status' => 'available']);
        // تاريخ تعديل السطر هو التاريخ الوحيد لمرتجع سبق هذا السجل، فلا ينقله مرتجع جديد إلى اليوم.
        Sale_items::withoutTimestamps(fn () => $line->update(['returned_quantity' => $line->returned_quantity + $quantity]));

        $amount = round($line->price * $quantity, 2);

        return SaleReturn::create([
            'user_id' => auth()->id(),
            'sale_id' => $sale->id,
            'sale_item_id' => $line->id,
            'quantity' => $quantity,
            'price' => $line->price,
            'amount' => $amount,
            'refund_amount' => $this->wasPaid($sale) ? $amount : 0,
        ]);
    }

    /** النقد والتوصيل المُسلَّم قُبض ثمنهما كاملاً. الآجل يحسب المُعاد منه مَن يعدّل دفعاته. */
    private function wasPaid(Sales $sale): bool
    {
        return match ((int) $sale->sale_type) {
            Sales::CASH => true,
            Sales::DELIVERY => (int) $sale->sale_type_delivery === Sales::DELIVERED,
            default => false,
        };
    }

    private function lockLines(Sales $sale): Collection
    {
        return Sale_items::where('sale_id', $sale->id)->orderBy('id')->lockForUpdate()->get();
    }

    private function left(Sale_items $line): int
    {
        return $line->quantity - $line->returned_quantity;
    }
}
