<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\DebtorUsers;
use App\Models\PaymentDate;
use App\Models\Sales;
use App\Support\ArabicText;
use App\Support\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * حساب العميل في مكان واحد: إضافته وتعديله والبحث عنه، واختيار عميل الفاتورة، ومجموع دينه.
 * كل دالة تكتب تُستدعى من داخل DB::transaction.
 */
class CustomerService
{
    /** سقف أعمدة المبالغ في قاعدة البيانات: decimal(10,2). */
    public const MAX_AMOUNT = 99999999.99;

    public const INVALID = 'حصل خطأ في المدخلات';

    public const RULES = [
        'name' => ['bail', 'required', 'string', 'min:2', 'max:100'],
        'phone' => ['bail', 'nullable', 'string', 'regex:'.Phone::PATTERN],
        'city' => ['bail', 'nullable', 'string', 'max:100'],
    ];

    public const MESSAGES = [
        'customer_type.in' => 'نوع العميل غير صالح',
        'debtor_id.required' => 'اختر العميل',
        'debtor_id.uuid' => 'العميل غير موجود',
        'debtor_id.exists' => 'العميل غير موجود',
        'name.required' => 'اكتب اسم العميل',
        'name.string' => 'اسم العميل يجب أن يكون نصاً',
        'name.min' => 'اسم العميل يجب ألا يقل عن حرفين',
        'name.max' => 'اسم العميل يجب ألا يزيد عن 100 حرف',
        'phone.string' => Phone::MESSAGE,
        'phone.regex' => Phone::MESSAGE,
        'city.required' => 'اكتب مدينة التوصيل',
        'city.string' => 'اسم المدينة يجب أن يكون نصاً',
        'city.max' => 'اسم المدينة يجب ألا يزيد عن 100 حرف',
    ];

    /** الحقول كما ستُحفظ، قبل التحقق منها. الحقل غير المُرسل يبقى غائباً. */
    public function clean(array $data): array
    {
        foreach (['name', 'city'] as $field) {
            if (is_string($data[$field] ?? null)) {
                $text = ArabicText::clean($data[$field]);
                $data[$field] = $text === '' ? null : $text;
            }
        }
        if (array_key_exists('phone', $data)) {
            $data['phone'] = Phone::normalize($data['phone']);
        }

        return $data;
    }

    /** هاتف أُعيد إرساله كما هو محفوظ يُترك: رقم قديم مكرر أو بصيغة أخرى لا يمنع تعديل الاسم أو المدينة. */
    public function leaveSamePhone(array $data): array
    {
        $id = $data['id'] ?? null;

        if (isset($data['phone']) && Str::isUuid($id)
            && $data['phone'] === Phone::normalize(DebtorUsers::whereKey($id)->value('phone'))) {
            unset($data['phone']);
        }

        return $data;
    }

    /** قواعد حقول العميل على فاتورة: جديد، موجود، أو بلا حساب. */
    public function saleRules(array $data, int|false $saleType): array
    {
        $kind = $data['customer_type'] ?? null;
        $rules = [
            'customer_type' => ['nullable', 'in:new,existing'],
            'phone' => self::RULES['phone'],
            'city' => self::RULES['city'],
        ];

        if ($kind === 'existing' || ($kind === null && $saleType === Sales::CREDIT)) {
            $rules['debtor_id'] = ['bail', 'required', 'uuid', 'exists:debtor_users,id'];
        }
        if ($kind === 'new' || ($kind === null && $saleType === Sales::DELIVERY)) {
            $rules['name'] = self::RULES['name'];
        }
        if ($saleType === Sales::DELIVERY) {
            $rules['city'] = ['bail', 'required', 'string', 'max:100'];
        }

        return $rules;
    }

    /**
     * عميل الفاتورة، ومعه نسخة بياناته التي تُحفظ على الفاتورة للوصل.
     *
     * @return array{0: ?DebtorUsers, 1: array<string, ?string>}
     */
    public function forSale(array $data, int $saleType): array
    {
        $kind = $data['customer_type'] ?? ($saleType === Sales::CREDIT ? 'existing' : null);

        if ($kind === null) {
            return [null, $saleType === Sales::DELIVERY ? [
                'name' => $data['name'],
                'phone' => $data['phone'] ?? null,
                'city' => $data['city'],
            ] : []];
        }

        $customer = $kind === 'new' ? $this->create($data) : $this->existing($data);

        return [$customer, [
            'name' => $customer->name,
            'phone' => $customer->phone,
            // وجهة التوصيل لهذه الفاتورة قد تختلف عن مدينة العميل المحفوظة.
            'city' => $saleType === Sales::DELIVERY ? $data['city'] : $customer->city,
        ]];
    }

    public function create(array $data): DebtorUsers
    {
        $phone = $data['phone'] ?? null;

        if ($phone !== null) {
            $this->refuseUsedPhone($phone);
        } else {
            $this->refuseNamesakeWithoutPhone($data['name']);
        }

        return DebtorUsers::create([
            'name' => $data['name'],
            'phone' => $phone,
            'city' => $data['city'] ?? null,
            'remaining_amount' => 0,
        ]);
    }

    /** يحفظ الحقول المُرسلة فقط: الغائب لا يُمس، والفارغ يُمسح. */
    public function update(DebtorUsers $customer, array $data): DebtorUsers
    {
        if (($data['phone'] ?? null) !== null) {
            $this->refuseUsedPhone($data['phone'], $customer->id);
        }
        $customer->update(Arr::only($data, ['name', 'phone', 'city']));

        return $customer;
    }

    /** كل كلمة مكتوبة موجودة في الاسم، أو النص كله أرقام موجودة في الهاتف. */
    public function search(Builder $customers, ?string $text): Builder
    {
        $words = preg_split('/ /', ArabicText::fold((string) $text), -1, PREG_SPLIT_NO_EMPTY);
        if (! $words) {
            return $customers;
        }

        return $customers->where(function (Builder $match) use ($words, $text) {
            $match->where(function (Builder $name) use ($words) {
                foreach ($words as $word) {
                    $name->whereRaw(
                        ArabicText::foldSql('debtor_users.name')." LIKE ? ESCAPE '!'",
                        [ArabicText::likeContains($word)]
                    );
                }
            });
            foreach (Phone::searchTerms($text) as $digits) {
                $match->orWhere('debtor_users.phone', 'like', "%{$digits}%");
            }
        });
    }

    /**
     * دين العميل = مجموع المتبقي على فواتيره الآجلة.
     * صف العميل مقفل قبل الاستدعاء، والقراءة بقفل كي ترى ما حفظه كاشير آخر قبل لحظة.
     */
    public function refreshDebt(DebtorUsers $customer): void
    {
        $debt = round((float) PaymentDate::where('debtor_user_id', $customer->id)->lockForUpdate()->sum('remaining_amount'), 2);

        if ($debt > self::MAX_AMOUNT) {
            throw new BusinessException('مجموع دين العميل أكبر من الحد المسموح');
        }

        $customer->update(['remaining_amount' => max(0, $debt)]);
    }

    /** ما أُرسل مع عميل موجود يكمّل حقلاً فارغاً عنده، ولا يغيّر محفوظاً. */
    private function existing(array $data): DebtorUsers
    {
        $customer = DebtorUsers::lockForUpdate()->find($data['debtor_id']);
        if (! $customer) {
            throw new BusinessException(self::INVALID, ['debtor_id' => [self::MESSAGES['debtor_id.exists']]]);
        }

        $missing = array_filter(
            Arr::only($data, ['phone', 'city']),
            fn ($value, $field) => $value !== null && blank($customer->{$field}),
            ARRAY_FILTER_USE_BOTH
        );

        return $missing ? $this->update($customer, $missing) : $customer;
    }

    // الفحصان يقفلان ما يقرآنه كي لا يُضاف العميل نفسه مرتين من جهازين في اللحظة نفسها.

    private function refuseUsedPhone(string $phone, ?string $exceptId = null): void
    {
        $owner = DebtorUsers::where('phone', $phone)
            ->when($exceptId, fn ($query) => $query->whereKeyNot($exceptId))
            ->lockForUpdate()
            ->first();

        if ($owner) {
            throw new BusinessException(self::INVALID, [
                'phone' => ["رقم الهاتف مسجّل للعميل «{$owner->name}»"],
            ]);
        }
    }

    private function refuseNamesakeWithoutPhone(string $name): void
    {
        $namesake = DebtorUsers::whereRaw(ArabicText::foldSql('name').' = ?', [ArabicText::fold($name)])
            ->where(fn ($query) => $query->whereNull('phone')->orWhere('phone', ''))
            ->lockForUpdate()
            ->first();

        if ($namesake) {
            throw new BusinessException(self::INVALID, [
                'name' => ['يوجد عميل بنفس الاسم بلا رقم هاتف. اختره من العملاء الموجودين أو أضف رقم الهاتف.'],
            ]);
        }
    }
}
