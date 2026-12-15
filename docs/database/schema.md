# Database Schema — هيكل قاعدة البيانات

> Database: **MariaDB** | Charset: `utf8mb4` | Collation: `utf8mb4_unicode_ci`
> المعرّفات: **UUID** نصية يولّدها التطبيق عند الحفظ (`app/Traits/Uuids.php`)، إلا `sales.id` فقد تختاره نقطة البيع، و`payment_requests.id` تختاره الواجهة | الأوقات محفوظة بالتوقيت العالمي **UTC**
> المصدر: ملفات `database/migrations/`. كل ترحيل جديد يُحدَّث معه هذا الملف.

ثلاث حقائق تحكم كل ما يلي:

1. **لا مفاتيح أجنبية (Foreign Keys).** العلاقات أسماء أعمدة فقط، والكود وحده يحرسها. حذف صف لا يحذف ما يتبعه ولا يمنعه شيء.
2. **لا حذف ناعم (SoftDeletes).** ما يُحذف يذهب نهائياً، وهو ثلاثة أشياء: منتج مع دزينته وقياساته، وسطر فاتورة عند تعديلها، وحساب فاتورة آجلة (`payment_dates` ودفعاتها) عند تحويلها إلى نقد.
3. **المبالغ `decimal(10,2)`** بالدينار العراقي، وسقفها `99,999,999.99` (`CustomerService::MAX_AMOUNT`).

كل جدول أعمال فيه `created_at` و`updated_at` (timestamp NULL)، ولا يُكرَّران في الجداول أدناه.

---

## خريطة العلاقات

```
users ──< products ──< dozens ──< items          بضاعة كل مستخدم له وحده

users ──< sales >── debtor_users                 الفاتورة، وعميلها إن وُجد
            ├──< sale_items >── items            سطر الفاتورة، ومعه نسخة من بيانات الصنف
            │       └──< sale_returns            كل إرجاع على السطر بتاريخه
            └─── payment_dates                   للآجل فقط: صف واحد لكل فاتورة
                    └──< customer_payment_histories   كل دفعة على حدة
```

الأسماء التي لا تدل على محتواها:

| الجدول | ما يحفظه فعلاً |
|--------|----------------|
| `debtor_users` | **كل** العملاء، من عليه دين ومن لا دين عليه |
| `payment_dates` | حساب الفاتورة الآجلة: المدفوع منها والمتبقي |
| `dozens` | دفعة بضاعة: لون واحد من منتج، بباركود واحد وسعر واحد |

---

## القيم المرمّزة

| العمود | القيمة | المعنى | في الكود |
|--------|--------|--------|----------|
| `sales.sale_type` | `0` | نقد | `Sales::CASH` |
| | `1` | آجل (دين) | `Sales::CREDIT` |
| | `2` | توصيل | `Sales::DELIVERY` |
| `sales.sale_type_delivery` | `NULL` | ليست فاتورة توصيل | |
| | `0` | قيد التوصيل، ولم يُقبض ثمنها | `Sales::IN_DELIVERY` |
| | `1` | تم التوصيل وقُبض الثمن | `Sales::DELIVERED` |
| `sales.retrieve` | `0` | الفاتورة قائمة، وقد يكون بعضها راجعاً | |
| | `1` | رجعت بالكامل، وصافيها صفر مهما كان في `total` | |
| `products.type` | `0` | ملابس | |
| | `1` | أحذية | |
| `items.status` | `available` | في المخزون منه شيء | |
| | `sold_out` | الكمية صفر | |
| `users.account_status` | `1` | فعّال | |
| | `0` | محظور، يُرفض عند تسجيل الدخول | |

حالة الدفع (`paid` / `partially_paid` / `unpaid`) **لا تُحفظ**. تُحسب من `payment_dates` في `Sales::getPaymentStatusAttribute()`، ومثلها `partial_return` (هل في الفاتورة سطر رجع منه شيء).

---

## المستخدمون

### users

| Column | Type | Notes |
|--------|------|-------|
| `id` | uuid PK | |
| `name` | varchar | اسم المستخدم |
| `email` | varchar UNIQUE | يُكتب عند تسجيل الدخول |
| `type` | int | نوع الحساب. يكتبه `AdminSeeder` ولا يقرؤه أي كود، فلا أثر له |
| `account_status` | int | `1` فعّال، `0` محظور |
| `email_verified_at` | timestamp NULL | غير مستعمل |
| `password` | varchar | مشفّرة باتجاه واحد (hash) |
| `remember_token` | varchar NULL | غير مستعمل |

---

## المخزون

### products

| Column | Type | Notes |
|--------|------|-------|
| `id` | uuid PK | |
| `user_id` | uuid | صاحب البضاعة |
| `name` | varchar | اسم المنتج |
| `type` | int | `0` ملابس، `1` أحذية |

### dozens

| Column | Type | Notes |
|--------|------|-------|
| `id` | uuid PK | |
| `user_id` | uuid | |
| `product_id` | uuid | كل إضافة تنشئ منتجاً واحداً ودزينة واحدة له |
| `barcode` | varchar UNIQUE | فريد بين كل المستخدمين |
| `color` | varchar | رمز اللون كما ترسله الواجهة، مثل `#000000` |
| `model` | varchar NULL | الموديل |
| `total_pieces` | int | default `10`. عدد القطع المكتوب في النموذج، ويفتح فيه سطر قياس لكل قطعة. لا ينقص بالبيع |
| `purchase_price` | **varchar** NULL | سعر شراء الدزينة. نص لا رقم: حوّله قبل أي حساب |
| `selling_price` | decimal(10,2) | سعر بيع القطعة |

### items

| Column | Type | Notes |
|--------|------|-------|
| `id` | uuid PK | |
| `user_id` | uuid | |
| `product_id` | uuid | |
| `dozen_id` | uuid | |
| `size` | varchar | القياس |
| `quantity` | int | المتوفر الآن. ينقص بالبيع ويزيد بالإرجاع |
| `status` | enum(`available`, `sold_out`) | default `available` |
| `index_count` | int NULL | ترتيب القياس داخل الدزينة عند العرض |

---

## المبيعات

### sales

| Column | Type | Notes |
|--------|------|-------|
| `id` | uuid PK | |
| `user_id` | uuid | من باع |
| `debtor_user_id` | uuid NULL, INDEX | عميل الفاتورة. `NULL` للبيع بلا عميل |
| `invoice_number` | varchar UNIQUE | 10 رموز عشوائية من أرقام وحروف لاتينية |
| `total` | decimal(10,2) | صافي الفاتورة الآن، أي بعد المرتجعات. الاستثناء: «إرجاع كامل» يُبقي المجموع القديم على الصف |
| `retrieve` | int | default `0`. `1` = رجعت بالكامل |
| `sale_type` | int | `0` نقد، `1` آجل، `2` توصيل |
| `sale_type_delivery` | int NULL | `0` قيد التوصيل، `1` تم التوصيل |
| `name` | varchar NULL | اسم العميل كما كان وقت البيع، للوصل المطبوع |
| `city` | varchar NULL | مدينته. وفي التوصيل: وجهة هذه الفاتورة |
| `phone` | varchar NULL | هاتفه وقت البيع |

صافي الفاتورة هو `retrieve == 1 ? 0 : total`. لا تجمع `total` وحده في أي تقرير.

### sale_items

| Column | Type | Notes |
|--------|------|-------|
| `id` | uuid PK | |
| `user_id` | uuid | |
| `sale_id` | uuid, INDEX | |
| `item_id` | uuid | الصنف في المخزون. قد يكون حُذف بعد البيع |
| `price` | decimal(10,2) | سعر القطعة بعد الخصم أو الزيادة |
| `quantity` | int | الكمية المباعة، ولا تنقص بالإرجاع |
| `returned_quantity` | int | default `0`. مجموع ما رجع من هذا السطر |
| `product_name` | varchar | نسخة وقت البيع، ومثلها الأعمدة الثلاثة التالية |
| `color` | varchar | |
| `size` | varchar | |
| `barcode` | varchar | |

فهرس إضافي `sale_items_report_index` على `(sale_id, returned_quantity, quantity)`: تقرير المبيعات يقرأ منه أسطر الفواتير وما رجع منها دون قراءة الصف كاملاً، وكشف الحساب يجد منه الأسطر الراجعة (التفاصيل في [reports.md](../modules/reports.md)).

### sale_returns

سجل المرتجعات: صف لكل إرجاع. `sale_items.returned_quantity` يقول كم رجع، وهذا الجدول يقول متى وبكم وكم أُعيد نقداً.

| Column | Type | Notes |
|--------|------|-------|
| `id` | uuid PK | |
| `user_id` | uuid | من سجّل الإرجاع |
| `sale_id` | uuid, INDEX | |
| `sale_item_id` | uuid, INDEX | |
| `quantity` | int | |
| `price` | decimal(10,2) | سعر القطعة وقت الإرجاع |
| `amount` | decimal(10,2) | السعر × الكمية |
| `refund_amount` | decimal(10,2) | default `0`. ما أُعيد نقداً للعميل من `amount` (القواعد في [sales.md](../modules/sales.md)) |

---

## العملاء والديون

### debtor_users

| Column | Type | Notes |
|--------|------|-------|
| `id` | uuid PK | |
| `name` | varchar | |
| `city` | varchar NULL | |
| `phone` | varchar NULL, INDEX | بصيغة `07XXXXXXXXX`. عدم التكرار يحرسه الكود لا قاعدة البيانات |
| `remaining_amount` | decimal(10,2) | دين العميل الآن. لا يكتبه إلا `CustomerService::refreshDebt()` |

### payment_dates

صف واحد لكل فاتورة آجلة، ولا صف للنقد ولا للتوصيل. يُحذف إذا حُوّلت الفاتورة إلى نقد.

| Column | Type | Notes |
|--------|------|-------|
| `id` | uuid PK | |
| `debtor_user_id` | uuid, INDEX | |
| `sale_id` | uuid NULL, INDEX | |
| `amount_paid` | decimal(10,2) | المدفوع من الفاتورة، بعد طرح ما أُعيد منه نقداً |
| `remaining_amount` | decimal(10,2) | المتبقي عليها |

### customer_payment_histories

| Column | Type | Notes |
|--------|------|-------|
| `id` | uuid PK | |
| `debtor_user_id` | uuid, INDEX | |
| `payment_date_id` | uuid, INDEX | |
| `amount_paid` | decimal(10,2) | مبلغ هذه الدفعة |

أول صف لكل فاتورة آجلة يُكتب مع البيع، ولو كانت الدفعة الأولى صفراً.

### payment_requests

معرّف كل دفعة دين أرسلته الواجهة، فإن أعادت الطلب نفسه بعد ضياع الرد لا تُسجَّل الدفعة مرتين ([debts.md](../modules/debts.md#إعادة-إرسال-الدفعة)). يُكتب مع الدفعة في المعاملة نفسها، ولا يُحذف.

| Column | Type | Notes |
|--------|------|-------|
| `id` | uuid PK | `request_id` كما اختارته الواجهة، بحروف صغيرة. لا يولّده الخادم |
| `user_id` | uuid | من سجّل الدفعة |
| `debtor_user_id` | uuid, INDEX | |
| `payment_date_id` | uuid NULL | فاتورة الدفعة في `invoice`، و`NULL` في `general` |
| `kind` | varchar(10) | `invoice` دفعة على فاتورة (`PaymentRequest::INVOICE`)، `general` دفعة عامة (`PaymentRequest::GENERAL`) |
| `amount` | decimal(10,2) | مبلغ الدفعة كما طُلب. الدفعة العامة موزّعة في `customer_payment_histories` |

---

## جداول الإطار

ينشئها Laravel وPassport، ولا تكتب فيها شاشات النظام مباشرة.

| المجموعة | الجداول |
|----------|---------|
| تسجيل الدخول (Passport) | `oauth_clients`, `oauth_access_tokens`, `oauth_refresh_tokens`, `oauth_auth_codes`, `oauth_device_codes` |
| الجلسات والذاكرة المؤقتة | `sessions`, `cache`, `cache_locks`, `password_reset_tokens` |
| المهام | `jobs`, `job_batches`, `failed_jobs` |
| سجل الترحيلات | `migrations` |

---

## ثوابت لا يجوز كسرها

يفحصها `tests/Feature/AccountingInvariantsTest.php` بعد كل خطوة من 200 عملية عشوائية، على ثلاثة تسلسلات ثابتة. شغّله بعد أي تغيير يمس البيع أو الدفع أو الإرجاع.

| الثابت | المعادلة |
|--------|----------|
| صافي الفاتورة | `retrieve == 1 ? 0 : total` = مجموع `price × (quantity − returned_quantity)` لأسطرها |
| الراجعة بالكامل | `retrieve = 1` إذا رجعت كل أسطرها، وفي هذه الحالة فقط |
| سجل المرتجعات | `returned_quantity` لكل سطر = مجموع `quantity` في `sale_returns` لذلك السطر |
| حساب الفاتورة الآجلة | صف واحد في `payment_dates`، وفيه `amount_paid + remaining_amount` = صافي الفاتورة، وكلاهما لا يقل عن صفر |
| دفعات الفاتورة | مجموع `customer_payment_histories.amount_paid` − مجموع `sale_returns.refund_amount` = `payment_dates.amount_paid` |
| مرتجع النقد | `refund_amount = amount` في كل إرجاع من فاتورة نقد |
| دين العميل | `debtor_users.remaining_amount` = مجموع `payment_dates.remaining_amount` له |
| المخزون | `items.quantity` + المباع − المُرجع = الكمية الأولى، ولا يقل عن صفر، و`status` يوافقه |

ثابت «سجل المرتجعات» لا يصدق على كمية رجعت ولا سطر لها في `sale_returns`، كما بعد استعادة نسخة احتياطية لا تحوي هذا الجدول. كشف الحساب يتعرّف على هذه الحالة ويعالجها ([customers.md](../modules/customers.md)).
