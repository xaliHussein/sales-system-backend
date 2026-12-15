<?php

namespace App\Models;

use App\Traits\Uuids;
use Illuminate\Database\Eloquent\Model;

/**
 * إرجاع واحد لصنف من فاتورة: الكمية والقيمة بتاريخ الإرجاع الحقيقي، وما أُعيد نقداً للعميل.
 * الفاتورة نفسها لا تحفظ إلا الكمية المُرجعة الكلية، فلا يكفي ذلك لكشف الحساب.
 */
class SaleReturn extends Model
{
    use Uuids;

    protected $guarded = [];

    public function sale()
    {
        return $this->belongsTo(Sales::class, 'sale_id', 'id');
    }

    public function saleItem()
    {
        return $this->belongsTo(Sale_items::class, 'sale_item_id', 'id');
    }
}
