<?php

namespace App\Http\Controllers;

use App\Services\BackupService;
use App\Traits\SendResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class BackupController extends Controller
{
    use SendResponse;

    public function status(BackupService $backup)
    {
        return $this->send_response(200, 'تم احضار حالة النسخ الاحتياطي', [], $backup->status());
    }

    public function saveSettings(Request $request, BackupService $backup)
    {
        $data = $request->json()->all();
        $validator = Validator::make($data, [
            'auto_enabled' => 'required|boolean',
            'time' => 'required|date_format:H:i',
            'drive' => 'nullable|string|max:8',
        ], [
            'auto_enabled.required' => 'حالة النسخ التلقائي مطلوبة',
            'time.required' => 'وقت النسخ مطلوب',
            'time.date_format' => 'صيغة الوقت يجب أن تكون HH:MM',
        ]);

        if ($validator->fails()) {
            return $this->send_response(400, 'حصل خطأ في المدخلات', $validator->errors(), []);
        }

        return $this->send_response(200, 'تم حفظ إعدادات النسخ الاحتياطي', [], $backup->saveSettings($data));
    }

    public function restore(Request $request, BackupService $backup)
    {
        $validator = Validator::make($request->all(), [
            'file' => 'required|file|max:51200',
        ], [
            'file.required' => 'اختر ملف النسخة الاحتياطية',
            'file.file' => 'ملف النسخة غير صالح',
            'file.max' => 'حجم الملف أكبر من المسموح (50 م.ب)',
        ]);

        if ($validator->fails()) {
            return $this->send_response(400, 'حصل خطأ في المدخلات', $validator->errors(), []);
        }

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        if ($ext !== 'sql') {
            return $this->send_response(400, 'يجب أن يكون الملف بصيغة SQL', [], []);
        }

        try {
            $backup->restoreFromSql(
                file_get_contents($file->getRealPath()),
                $file->getClientOriginalName()
            );
            return $this->send_response(200, 'تم اعتماد النسخة الاحتياطية بنجاح. أعد تسجيل الدخول إن طُلب منك.', [], $backup->status());
        } catch (\Throwable $e) {
            return $this->send_response(400, 'فشل استعادة النسخة: '.$e->getMessage(), [], []);
        }
    }

    public function run(BackupService $backup)
    {
        try {
            $result = $backup->run('manual');
            $message = $result['fallback']
                ? 'تم النسخ على القرص المحلي لأن الفلاش غير متصل'
                : 'تم إنشاء نسخة احتياطية بنجاح';
            return $this->send_response(200, $message, [], $backup->status());
        } catch (\Throwable $e) {
            return $this->send_response(400, 'فشل النسخ الاحتياطي: '.$e->getMessage(), [], []);
        }
    }
}
