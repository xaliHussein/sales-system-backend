<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * دفعة دين سُجّلت بمعرف اختارته الواجهة (request_id). إذا ضاع الرد وأُعيد إرسال الطلب بالمعرف نفسه
 * يُعرف منه أن الدفعة محفوظة، فلا تُسجَّل مرة ثانية.
 *
 * لا يستعمل Uuids: المعرف يأتي من الواجهة، ولو وُلّد هنا لما عُرف الطلب المكرر.
 */
class PaymentRequest extends Model
{
    /** دفعة على فاتورة واحدة (add_new_payment). */
    public const INVOICE = 'invoice';

    /** دفعة عامة تُوزَّع على فواتير العميل (add_payment). */
    public const GENERAL = 'general';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }
}
