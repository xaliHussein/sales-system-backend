# نظام سداد للمبيعات — الخلفية

نظام مبيعات لمحل ملابس وأحذية: البيع نقداً وآجلاً وتوصيلاً، والمخزون بالباركود والقياس، وديون العملاء وكشوف حساباتهم، وطباعة الوصولات والملصقات، والنسخ الاحتياطي.

النظام مستودعان يعملان معاً:

| المستودع | ما فيه |
|----------|--------|
| `sales-system-backend` (هذا) | الخلفية (Laravel 12): البيانات والحساب، ووثائق النظام المشتركة |
| `sales-system-frontend` | الواجهة (Vue 3): الشاشات. بعد بنائها تُنسخ إلى `public/ui-sales-system` هنا |

## لصاحب المحل

- التركيب على جهاز جديد، والتحديث، وضبط الطابعات، واسترجاع البيانات: [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md).
- خذ نسخة احتياطية كل يوم من شاشة «النسخ الاحتياطي» على فلاش، واحفظها خارج المحل.
- ملف `.env` وملف النسخة الاحتياطية سريان: فيهما كلمات المرور وبيانات العملاء.

## الوثائق

| الوثيقة | محتواها |
|---------|---------|
| [docs/SYSTEM_SPEC.md](docs/SYSTEM_SPEC.md) | **يبدأ المبرمج من هنا:** النظام وأجزاؤه وموديولاته |
| [docs/rules.md](docs/rules.md) | القواعد الملزمة قبل أي تعديل |
| [docs/database/schema.md](docs/database/schema.md) | الجداول والأعمدة ومعاني قيمها |
| [docs/modules/](docs/modules/) | وثيقة لكل موديول: الطلبات والقواعد والقيود المعروفة |
| [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) | التركيب والتحديث والطابعات والاستعادة |
| `docs/FRONTEND_SPEC.md` في مستودع الواجهة | الشاشات والمخازن والطباعة وواتساب |

## التشغيل على جهاز المبرمج

يلزم PHP من 8.2 إلى 8.4، وMariaDB، وNode.js 18 فما فوق. أنشئ قاعدة بيانات فارغة **للتطوير وحده**، لا قاعدة المحل.

الخلفية، في هذا المجلد:

```powershell
php composer.phar install
copy .env.example .env          # ثم املأ مفاتيح DB_
php artisan key:generate
php artisan migrate
php artisan passport:keys
php artisan passport:client --personal
php artisan db:seed --class=AdminSeeder
php artisan serve               # http://127.0.0.1:8000
```

`AdminSeeder` ينشئ حساب المدير ببيانات مكتوبة في ملفه. غيّر كلمة المرور بعد أول دخول ([الطريقة](docs/modules/auth.md#إدارة-الحسابات)).

الواجهة، في مجلد `sales-system-frontend`:

```powershell
npm ci
npm run serve                   # http://localhost:8080/ui-sales-system/
```

الاختبارات تعمل على قاعدة في الذاكرة، وترفض العمل على قاعدة غيرها ([السبب](docs/rules.md#1-ما-لا-يجوز-أبداً)):

```powershell
php composer.phar test
```

## خريطة الكود

في كل مستودع خريطة تبيّن ملفات الكود وما يستدعي بعضه بعضاً، يولّدها برنامج graphify:

- `graphify-out/graph.html` رسم تفاعلي يُفتح في المتصفح.
- `graphify-out/GRAPH_REPORT.md` ملخص نصي: أهم الأجزاء ومجموعاتها.

بعد تغيير الكود حدّثها من مجلد المستودع:

```powershell
graphify update .
```
