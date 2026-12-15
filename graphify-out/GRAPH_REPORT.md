# Graph Report - sales-system-backend  (2026-12-15)

## Corpus Check
- 46 files · ~86,888 words
- Verdict: corpus is large enough that graph structure adds value.

## Summary
- 835 nodes · 1916 edges · 63 communities (22 shown, 41 thin omitted)
- Extraction: 97% EXTRACTED · 3% INFERRED · 0% AMBIGUOUS · INFERRED: 66 edges (avg confidence: 0.9)
- Token cost: 0 input · 0 output

## Community Hubs (Navigation)
- النماذج ودفعات العملاء
- المنتجات وأدوات المتحكمات
- حساب تقرير المبيعات وتصديره
- وثائق التركيب والنسخ والدخول
- ملف composer.json
- بحث العملاء وصيغ الهاتف
- حساب الإحصائيات
- النسخ الاحتياطي والاستعادة
- حساب كشف العميل وتصديره
- البيع والمرتجعات والعملاء
- أدوات Vite الافتراضية
- جداول القاعدة ووثائق البيع
- القواعد والاصطلاحات
- مواصفات النظام وخريطة الوحدات
- وثيقة المخزون ومتحكم الدزينات
- المستخدمون والحسابات الأولى
- مبالغ العملاء وإعادة إرسال الدفعة
- وثيقة العملاء ومساراتهم
- جداول البيع والمخزون
- وثائق المبيعات والديون
- ترحيلات المستخدمين والطوابير
- ترحيلات الذاكرة المؤقتة والمقاسات
- الاختبارات وبياناتها
- مزوّد خدمات التطبيق
- إعداد السجلات
- حارس قاعدة الاختبارات

## God Nodes (most connected - your core abstractions)
1. `BackupService` - 36 edges
2. `SalesReportService` - 36 edges
3. `SalesController` - 33 edges
4. `CustomerStatementService` - 32 edges
5. `Sale_items` - 30 edges
6. `DebtorUsersController` - 30 edges
7. `SalesReportExcel` - 30 edges
8. `Statistics` - 27 edges
9. `Uuids` - 24 edges
10. `ArabicText` - 24 edges

## Surprising Connections (you probably didn't know these)
- `الإحصائيات بلا اختبار (DATE_FORMAT)` --references--> `Statistics`  [INFERRED]
  docs/modules/statistics.md → app/Traits/Statistics.php
- `تشغيل الخلفية على جهاز المبرمج (artisan serve)` --references--> `AdminSeeder`  [EXTRACTED]
  README.md → database/seeders/AdminSeeder.php
- `نسخة احتياطية كل يوم على فلاش خارج المحل` --conceptually_related_to--> `BackupService::run() (DROP/CREATE/INSERT dump)`  [EXTRACTED]
  README.md → docs/modules/backup.md
- `نظام سداد للمبيعات — الخلفية (README)` --references--> `هيكل قاعدة البيانات (Database Schema)`  [EXTRACTED]
  README.md → docs/database/schema.md
- `نظام سداد للمبيعات — الخلفية (README)` --references--> `التركيب والتحديث (Deployment)`  [EXTRACTED]
  README.md → docs/DEPLOYMENT.md

## Import Cycles
- None detected.

## Hyperedges (group relationships)
- **Account statement computed from five tables by CustomerStatementService** — docs_modules_customers_customerstatementservice, docs_database_schema_sales, docs_database_schema_sale_items, docs_database_schema_sale_returns, docs_database_schema_payment_dates, docs_database_schema_customer_payment_histories [EXTRACTED 1.00]
- **Lost-response safe resend (client-chosen ids so a retry never duplicates a sale or payment)** — docs_modules_sales_sale_resend, docs_modules_debts_payment_replay, docs_database_schema_payment_requests, docs_modules_debts_frontend_pending_payments, docs_modules_sales_add_sales [INFERRED 0.85]
- **Backup restore pipeline (check, safety copy, execute, clear stale logs, migrate)** — docs_modules_backup_restore, docs_modules_backup_file_check, docs_modules_backup_safety_copy, docs_modules_backup_returns_log_after_restore, docs_modules_backup_migrate_after_restore, docs_deployment_restore_steps [EXTRACTED 1.00]

## Communities (63 total, 41 thin omitted)

### Community 0 - "النماذج ودفعات العملاء"
Cohesion: 0.05
Nodes (34): CustomerPaymentHistoriesController, CustomerPaymentHistories, Dozens, Items, PaymentDate, PaymentRequest, Product, SaleReturn (+26 more)

### Community 1 - "المنتجات وأدوات المتحكمات"
Cohesion: 0.05
Nodes (30): Controller, DebtorUsersController, CustomerService, Sales, DozensController, ItemsController, ProductController, SaleItemsController (+22 more)

### Community 2 - "حساب تقرير المبيعات وتصديره"
Cohesion: 0.06
Nodes (15): SalesReportController, SalesReportExcel, SalesReportPdf, SalesReportService, Carbon\CarbonImmutable, Closure, DateTimeImmutable, DateTimeZone (+7 more)

### Community 3 - "وثائق التركيب والنسخ والدخول"
Cohesion: 0.06
Nodes (56): Framework tables (Passport oauth_*, sessions, cache_locks, jobs, migrations), التركيب والتحديث (Deployment), Windows scheduled task running schedule:run every minute, Database setup (utf8mb4_unicode_ci, migrate), Dedicated least-privilege database user and secure_file_priv, .env settings (APP_ENV, APP_DEBUG, DB_*, STORE_*), storage/logs/laravel.log, Final check after install or update (+48 more)

### Community 4 - "ملف composer.json"
Cohesion: 0.04
Nodes (48): pestphp/pest-plugin, php-http/discovery, autoload, autoload-dev, psr-4, psr-4, config, allow-plugins (+40 more)

### Community 5 - "بحث العملاء وصيغ الهاتف"
Cohesion: 0.08
Nodes (9): BusinessException, CustomersController, DebtorUsers, CustomerService, ArabicText, Phone, DateTimeInterface, Illuminate\Database\Eloquent\Builder (+1 more)

### Community 6 - "حساب الإحصائيات"
Cohesion: 0.12
Nodes (17): StatisticsController, Sale_items, Statistics, Carbon, Carbon\Carbon, Carbon\CarbonPeriod, الإحصائيات (Statistics Module), يوم الإحصائيات من 03:00 إلى 03:00 (+9 more)

### Community 7 - "النسخ الاحتياطي والاستعادة"
Cohesion: 0.11
Nodes (7): BackupController, BackupService, Illuminate\Foundation\Inspiring, Illuminate\Support\Facades\Artisan, Illuminate\Support\Facades\Schedule, backupStatements(), backupValue()

### Community 8 - "حساب كشف العميل وتصديره"
Cohesion: 0.13
Nodes (4): CustomerStatementController, CustomerStatementPdf, CustomerStatementService, Illuminate\Support\Collection

### Community 9 - "البيع والمرتجعات والعملاء"
Cohesion: 0.21
Nodes (3): CustomerService, Sales, SalesController

### Community 10 - "أدوات Vite الافتراضية"
Cohesion: 0.09
Nodes (19): devDependencies, axios, concurrently, laravel-vite-plugin, tailwindcss, @tailwindcss/vite, vite, private (+11 more)

### Community 11 - "جداول القاعدة ووثائق البيع"
Cohesion: 0.19
Nodes (21): Accounting invariants (AccountingInvariantsTest), customer_payment_histories table (each payment), debtor_users table (all customers and current debt), payment_dates table (credit invoice account), payment_requests table (payment idempotency ids), Payment status and partial_return computed, not stored, sale_returns table (returns log, refund_amount), sales table (+13 more)

### Community 12 - "القواعد والاصطلاحات"
Cohesion: 0.17
Nodes (18): POST /api/retrieve_item_debtor (credit invoice return), List day filter shifted three hours (known limitation), GET /api/get_sales and get_sales_delivery, SaleReturnService, القواعد والاصطلاحات (Rules & Conventions), BusinessException (reject an operation), Code style (logic in app/Services, Arabic comments explain why, no project-wide formatter), Never-do list (+10 more)

### Community 13 - "مواصفات النظام وخريطة الوحدات"
Cohesion: 0.15
Nodes (17): sale_items_report_index (sale_id, returned_quantity, quantity), Admin account (AdminSeeder, change credentials immediately), تسجيل الدخول والمستخدمون (Auth Module), Account management from the command line (AdminSeeder, tinker), CheckPassword.vue lock screen (not a security barrier), No roles or permissions, تقرير المبيعات (Reports Module), Limits and performance (five fixed queries, report index, buffer pool) (+9 more)

### Community 14 - "وثيقة المخزون ومتحكم الدزينات"
Cohesion: 0.19
Nodes (14): Frontend pending payments (debits.js, pending-payments:<user id>), المنتجات والباركود والملصقات (Inventory Module), POST /api/add_product_dozen, Barcode and labels (designed in browser, printed via QZ Tray, check_barcode), get_products route without a function (500), DozensController, POST /api/edit_product (loaded_ids, changed_during_edit, added_during_edit), GET /api/get_goods and lookups (get_dozen, get_products_by_barcode, check_barcode) (+6 more)

### Community 15 - "المستخدمون والحسابات الأولى"
Cohesion: 0.20
Nodes (7): application, argvinput, AdminSeeder, DatabaseSeeder, Illuminate\Database\Console\Seeds\WithoutModelEvents, Illuminate\Database\Seeder, تشغيل الخلفية على جهاز المبرمج (artisan serve)

### Community 16 - "مبالغ العملاء وإعادة إرسال الدفعة"
Cohesion: 0.22
Nodes (10): هيكل قاعدة البيانات (Database Schema), Amounts decimal(10,2), cap 99,999,999.99 (MAX_AMOUNT), No foreign keys, no soft deletes, CustomerService (customer rules, refreshDebt, clean, search, MAX_AMOUNT), POST /api/add_new_payment (payment on one invoice), POST /api/add_payment (general payment, oldest invoices first), Payment resend with request_id (payOnce), POST /api/add_sales (+2 more)

### Community 17 - "وثيقة العملاء ومساراتهم"
Cohesion: 0.27
Nodes (10): العملاء وكشف الحساب (Customers Module), Customer rules (name, phone, city), GET /api/get_customer_statement, GET /api/get_customers (list and shop totals), GET /api/search_customers (suggestions, same_name), Unique phone and same-name-without-phone rule, POST /api/set_sale_customer (cash invoice customer after sale), Arabic name folding for search and sort (+2 more)

### Community 18 - "جداول البيع والمخزون"
Cohesion: 0.31
Nodes (9): dozens table (batch: one color, one barcode, prices), items table (size and stock quantity), products table, sale_items table (line with product snapshot), POST /api/delete_product, Product / Dozen / Item model, Return, delivery and conversion endpoints (retrieve_item, retrieve_all_items, change_type_delivery, change_sale_type, add_info_customer), SalesController (moveStock, addSales, updateSale, openCredit) (+1 more)

### Community 19 - "وثائق المبيعات والديون"
Cohesion: 0.31
Nodes (9): Encoded values (sale_type 0/1/2, sale_type_delivery, retrieve, items.status, account_status), الديون والدفعات (Debts Module), POST /api/change_debit_type (credit -> cash), Debts known limitations (dead debt_repayment route, no seller check), Debt read endpoints (get_debtor_users, get_sales_to_debtor, get_statistics_debtor_user, get_sales_to_debtor_with_payments_items), المبيعات والتوصيل والمرتجعات (Sales Module), Cash <-> credit conversion, Returns log and refund_amount rules (+1 more)

### Community 22 - "الاختبارات وبياناتها"
Cohesion: 0.47
Nodes (3): UserFactory, Illuminate\Database\Eloquent\Factories\Factory, static

### Community 24 - "إعداد السجلات"
Cohesion: 0.40
Nodes (4): Monolog\Handler\NullHandler, Monolog\Handler\StreamHandler, Monolog\Handler\SyslogUdpHandler, Monolog\Processor\PsrLogMessageProcessor

## Knowledge Gaps
- **60 isolated node(s):** `axios`, `concurrently`, `laravel-vite-plugin`, `tailwindcss`, `@tailwindcss/vite` (+55 more)
  These have ≤1 connection - possible missing edges or undocumented components. (Counts symbols only; 236 node(s) total have ≤1 connection when file, concept and rationale nodes are included.)
- **41 thin communities (<3 nodes) omitted from report** — run `graphify query` to explore isolated nodes.

## Suggested Questions
_Questions this graph is uniquely positioned to answer:_

- **Why does `أرقام اليوم والأسبوع والسنة (get_statistics)` connect `حساب الإحصائيات` to `جداول البيع والمخزون`, `جداول القاعدة ووثائق البيع`?**
  _High betweenness centrality (0.132) - this node is a cross-community bridge._
- **Why does `sale_returns table (returns log, refund_amount)` connect `جداول القاعدة ووثائق البيع` to `جداول البيع والمخزون`, `وثائق المبيعات والديون`, `القواعد والاصطلاحات`, `حساب الإحصائيات`?**
  _High betweenness centrality (0.082) - this node is a cross-community bridge._
- **What connects `axios`, `concurrently`, `laravel-vite-plugin` to the rest of the system?**
  _60 weakly-connected nodes found - possible documentation gaps or missing edges._
- **Should `النماذج ودفعات العملاء` be split into smaller, more focused modules?**
  _Cohesion score 0.051842708517016396 - nodes in this community are weakly interconnected._
- **Should `المنتجات وأدوات المتحكمات` be split into smaller, more focused modules?**
  _Cohesion score 0.05307709906199954 - nodes in this community are weakly interconnected._
- **Should `حساب تقرير المبيعات وتصديره` be split into smaller, more focused modules?**
  _Cohesion score 0.05647517039922103 - nodes in this community are weakly interconnected._
- **Should `وثائق التركيب والنسخ والدخول` be split into smaller, more focused modules?**
  _Cohesion score 0.05909090909090909 - nodes in this community are weakly interconnected._