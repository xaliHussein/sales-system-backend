<?php

namespace App\Exceptions;

use App\Traits\SendResponse;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * رفض عملية لسبب يفهمه المستخدم (كمية غير كافية، فاتورة غير موجودة...).
 *
 * تُرمى من داخل DB::transaction فيتراجع كل ما كُتب قبلها، ثم تُعاد للواجهة بنفس مغلّف الاستجابة.
 * إعادة استجابة خطأ بـ return من داخل المعاملة تحفظ التغييرات الناقصة.
 */
class BusinessException extends RuntimeException
{
    use SendResponse;

    public function __construct(string $message, private readonly array $errors = [], private readonly int $status = 400)
    {
        parent::__construct($message);
    }

    /** رفض متوقع وليس عطلاً، فلا يُكتب في سجل الأخطاء. */
    public function report(): void
    {
    }

    public function render(): JsonResponse
    {
        return $this->send_response($this->status, $this->getMessage(), $this->errors, []);
    }
}
