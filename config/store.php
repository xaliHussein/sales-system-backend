<?php

/*
| هوية المحل كما تظهر في ترويسة المستندات المطبوعة (كشف حساب العميل).
| تُغيَّر من ملف ‎.env ثم: php artisan config:clear
*/

return [
    'name' => env('STORE_NAME', 'علاء حداد فرع الديوانية'),
    'phone' => env('STORE_PHONE'),
    'address' => env('STORE_ADDRESS'),

    // الأيام في المحل بتوقيت بغداد، وقاعدة البيانات تحفظ الوقت بالتوقيت العالمي.
    'timezone' => 'Asia/Baghdad',
    'currency' => 'د.ع',
];
