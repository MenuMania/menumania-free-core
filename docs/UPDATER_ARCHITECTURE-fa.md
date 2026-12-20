# معماری Updater امضاشده و Migration نسخه‌دار

وضعیت: طراحی مصوب برای پیاده‌سازی مرحله‌ای در Issue #38. این سند مجوز انتشار package، نگهداری کلید خصوصی، اجرای migration روی دادهٔ واقعی یا deployment نیست.

## 1. اصول و مرز اعتماد

- Updater فقط در deployment profile مستقل فعال می‌شود؛ Core عمومی به سرویس update یا زیرساخت Cloud وابستگی اجباری ندارد.
- بسته از مسیر محلی/فایل از پیش در اختیار Updater دریافت می‌شود. دانلودر شبکه‌ای، update server و انتشار package خارج از این مرحله‌اند.
- امضای detached از نوع Ed25519 روی نمایش canonical و بدون ابهام manifest بررسی می‌شود؛ hash هر فایل نیز در manifest امضاشده قرار می‌گیرد.
- اعتبارسنجی با PHP ext-sodium و API استاندارد انجام می‌شود. نبود extension، کلید عمومی trusted/pinned، الگوریتم مورد انتظار یا امضای معتبر، توقف امن ایجاد می‌کند؛ fallback یا الگوریتم سفارشی وجود ندارد.
- کلید خصوصی هرگز در repository، source، package، CI، log یا issue قرار نمی‌گیرد. کلید عمومی trusted و policy میزبان بیرون از release tree و تحت کنترل deployment نگهداری می‌شوند.
- همهٔ کدها و اسناد clean-room و بر اساس نیازمندی مکتوب مالک ساخته می‌شوند؛ هیچ منبع یا منطق محصول پولی بررسی یا اقتباس نمی‌شود.

## 2. Layout نصب

Deployment مستقل از سه ناحیهٔ مجزا استفاده می‌کند:

- **Release tree:** دایرکتوری‌های نسخه‌دار و immutable شامل فقط فایل‌های برنامه که در manifest امضاشده و allowlist ثابت deployment profile آمده‌اند.
- **Persistent host state:** تنظیمات محلی و secrets، دادهٔ Menu/Ticket، فایل‌های Media، backupها، logها و هر محتوای writable میزبان. این ناحیه بیرون release tree است.
- **Updater control area:** کلید عمومی trusted، journal ارتقا، lockها، staging و metadata عملیاتی؛ بیرون release tree و با دسترسی محدود.

Pointer فعال (برای نمونه symlink با نام ثابت) به release جاری اشاره می‌کند. release جدید در staging خصوصی و روی همان filesystem ساخته و اعتبارسنجی می‌شود؛ سپس به نام نسخهٔ نهایی منتقل و pointer با عملیات اتمیک جایگزین می‌شود. اگر symlink، filesystem semantics لازم، atomic rename یا layout امن قابل احراز نباشد، Updater fail-closed می‌کند. هیچ fallback به overwrite درجا وجود ندارد.

Release قبلی در زمان ارتقا حذف نمی‌شود. پاک‌سازی releaseهای قدیمی فقط سیاست retention مستقل، پس از موفقیت و با بررسی referenceها مجاز است.

## 3. Manifest و بستهٔ امضاشده

Manifest باید schema version، شناسه و نسخهٔ بسته، نسخهٔ مبدأ/مقصد برنامه، بازهٔ PHP/runtime و extensionهای لازم، شناسهٔ کلید، فهرست دقیق فایل‌ها، اندازه و SHA-256 هر فایل و نیازمندی‌های migration را تعریف کند.

قواعد:
- canonicalization باید deterministic و دقیقاً تعریف‌شده باشد؛ signature روی همان bytes canonical و نه JSON با ترتیب کلید دلخواه بررسی می‌شود.
- signature با کلید عمومی pinned و الگوریتم Ed25519 بررسی می‌شود.
- فایل archive باید دقیقاً با manifest تطبیق داشته باشد؛ entry اضافی یا مفقود، duplicate، collision پس از normalization، مسیر absolute، traversal، backslash/encoding مبهم، symlink، special file و hardlink رد می‌شوند.
- تعداد فایل، اندازهٔ هر فایل، مجموع uncompressed bytes، طول path و عمق دایرکتوری سقف ثابت و محدود دارند تا archive bomb و مصرف نامحدود منابع رد شود.
- extraction فقط در staging خصوصی انجام می‌شود؛ هیچ archive entry مستقیماً روی release فعال یا persistent state استخراج نمی‌شود.
- allowlist مسیرها در deployment profile ثابت است؛ manifest یا package نمی‌تواند آن را گسترش دهد.
- package حق نوشتن config، secrets، data، media، backups، logs یا updater control area را ندارد.



### Signed data-schema declaration (manifest schema v2)

- Schema v1 فاقد migration declaration است و فقط برای packageهایی معتبر است که ساختار داده را تغییر نمی‌دهند.
- Schema v2 فیلد اجباری `data_schema` دارد با سه بخش `source_versions`، `target_versions` و `steps`.
- هر map نسخه، resource name را به عدد schema version غیرمنفی نگاشت می‌کند؛ حداکثر 64 resource مجاز است.
- هر step دقیقاً شامل `id`، `resource`، `from_version`، `to_version` و `required_free_bytes` است؛ حداکثر 256 step و ترتیب list امضاشده است.
- `MigrationPlan` زنجیرهٔ هر resource را از source تا target بدون gap، downgrade، تکرار ID یا resource undeclared بررسی می‌کند. اگر داده تغییر نمی‌کند، source و target هر resource برابر و steps خالی هستند.
- کل `data_schema` بخشی از canonical manifest و امضای Ed25519 است؛ package نمی‌تواند migration خارج از این declaration اجرا کند. کد اجرایی migration در package manifest قرار نمی‌گیرد و host باید implementationهای مجاز را با step ID و metadata تطبیق دهد.

## 4. نسخه‌بندی مستقل برنامه و داده

Updater دو version را مستقل ثبت می‌کند:
- application_version: نسخهٔ release فعال.
- data_schema_version (یا نسخهٔ هر resource مستقل): نسخهٔ ساختار دادهٔ پایدار.

بسته باید بازهٔ سازگاری دقیق نسخهٔ برنامه و داده را اعلام کند. نبود مسیر ارتقای صریح از وضعیت فعلی به هدف، downgrade ضمنی، gap نسخه یا compatibility نامشخص باعث توقف می‌شود. هیچ migration ناشناخته یا migration خارج از فهرست امضاشده اجرا نمی‌شود.

## 5. قرارداد Migration

هر migration باید metadata و رفتار قابل‌آزمون داشته باشد:
- شناسهٔ یکتا و ترتیب قطعی؛
- resourceهای دقیق و مجاز تحت تأثیر؛
- نسخهٔ مبدأ و مقصد؛
- preconditions و فضای/منابع موردنیاز؛
- روش backup و معیار اعتبارسنجی backup؛
- apply؛
- postconditions/verification؛
- روش recovery صریح (restore backup یا compensation اثبات‌پذیر);
- محدودیت سازگاری برنامه در حین و پس از migration.

Migration باید deterministic و idempotent تا حد امکان باشد؛ با این حال idempotency جایگزین journal، lock، backup یا recovery نیست. هر migration پیش از mutation باید plan کامل و resource scope را اعلام کند. مهاجرتی که به resource خارج از scope نیاز دارد رد می‌شود.

Migration معکوس خودکار فرض نمی‌شود. اگر تغییر واقعاً reversible نیست، باید restore کامل از backup معتبر برای تمام resourceهای تحت تأثیر وجود داشته باشد. در غیر این صورت اجرای آن ممنوع است.


### وضعیت قرارداد داده (برش فعلی)

پیاده‌سازی فعلی فقط metadata و اعتبارسنجی مسیر نسخه‌ها را پوشش می‌دهد:

- هر `MigrationStep` دارای شناسهٔ یکتا، نام resource، نسخهٔ مبدأ/مقصد و برآورد فضای آزاد موردنیاز است.
- `MigrationPlan` نسخهٔ مبدأ و مقصد هر resource را می‌گیرد و فقط وقتی ساخته می‌شود که زنجیرهٔ هر resource از نسخهٔ فعلی شروع شود، بدون gap و تکرار شناسه پیش برود و دقیقاً به نسخهٔ مقصد برسد.
- resource خارج از inventory اعلام‌شده، step خارج از ترتیب، target ناقص، version عقب‌گرد و metadata نامعتبر رد می‌شود.
- ترتیب stepها بخشی از ورودی صریح plan است؛ ترتیب کلیدهای map نسخه‌ها نادیده گرفته و برای خروجی پایدار مرتب می‌شود.
- خود value objectها migration را اجرا، backup ایجاد یا وضعیت واقعی resource را کشف نمی‌کنند؛ `UpdaterCoordinator` orchestration را انجام می‌دهد، اما اجرای واقعی همچنان به host adapterهای آزموده‌شده برای schema، migration و backup/restore وابسته است.
- جمع فضای اعلام‌شده صرفاً مجموع برآوردهای stepهاست و به‌تنهایی معیار کافی برای اثبات فضای peak موردنیاز نیست؛ preflight میزبان باید فضای واقعی staging، backup و اجرای migration را جداگانه بررسی کند.


### قرارداد اجرایی و Backup در برش فعلی

- `Contract\\Migration` چرخهٔ host-implemented را به چهار مرحلهٔ صریح تقسیم می‌کند: `step()`، `preflight()` بدون mutation، `apply()` فقط در محدودهٔ step، و `verify()` که در صورت عدم تحقق target باید exception بدهد.
- `Contract\\MigrationBackupProvider` مرز host برای `create`، `verify` و `restore` یک resource را تعریف می‌کند. پیاده‌سازی میزبان باید backup کامل را قبل از بازگرداندن reference بنویسد؛ verification روی backup مفقود/خراب/ناسازگار باید fail-closed باشد. `restore` باید retry-safe/idempotent یا atomic/resumable باشد، چون crash ممکن است پس از restore بعضی resourceها و پیش از تکمیل همه رخ دهد و recovery دوباره اجرا شود؛ `verifyRestored` باید schema و محتوای دقیق را تأیید کند.
- `MigrationBackupReference` فقط شناسهٔ opaque، resource، schema version و SHA-256 را نگه می‌دارد؛ مسیر فایل، URL یا محل ذخیره‌سازی در Core افشا نمی‌شود.
- این‌ها قراردادند، نه adapter اجرایی. تا زمانی که یک adapter واقعی و تست‌های شکست/بازیابی آن افزوده نشود، وجود interface به معنی قابلیت backup یا recovery عملیاتی نیست.


### اعتبارسنجی metadata آرشیو (برش فعلی)

- `PackageArchiveEntry` مدل metadata یک entry را با path محدود، نوع entry، اندازه و SHA-256 تعریف می‌کند.
- `PackageArchiveValidator` فهرست entryهای بررسی‌شده را با فایل‌های manifest امضاشده مقایسه می‌کند؛ فایل اضافه/مفقود، اندازه یا hash متفاوت، مسیر خارج از allowlist میزبان، collision بدون حساسیت به بزرگی حروف، directory غیرمنتظره، symlink، hardlink و special entry رد می‌شوند.
- allowlist فقط از تنظیمات میزبان به validator داده می‌شود و manifest قادر به گسترش آن نیست.

- قراردادهای `PackageArchiveReader` و `PackageArchiveSnapshot` مرز بازکردن package محلی و snapshot immutable را تعریف می‌کنند. همان snapshot باید برای enumerate و extract استفاده شود؛ extraction باید hash/size را حین نوشتن دوباره بررسی کند و فقط داخل staging خصوصی بنویسد.
- پیاده‌سازی فعلی این قراردادها در `ZipPackageArchiveReader` و `ZipPackageArchiveSnapshot` است؛ محدودیت‌ها و رفتار ZIP در بخش ۱۰ آمده است.

- Reader واقعی ZIP metadata را از snapshot خصوصی immutable استخراج می‌کند و همان snapshot را برای extraction به‌کار می‌برد. این adapter به‌تنهایی release activation یا migration را اجرا نمی‌کند؛ اتصال آن به flow در `UpdaterCoordinator` انجام می‌شود.

## 6. پروتکل تراکنشی ارتقا

چون تعویض pointer و تغییر چند منبع داده یک تراکنش اتمیک مشترک نیستند، Updater باید این توالی را اجرا کند:

1. گرفتن lock سراسری upgrade و جلوگیری از اجرای هم‌زمان Updater.
2. بررسی وضعیت نصب، permissionها، قابلیت symlink/atomic rename، ext-sodium، کلید trust، نسخه‌ها و compatibility؛ preflight ظرفیت دیسک و فضای peak را host adapterها بررسی می‌کنند. Core estimator عمومی دیسک ندارد و خطای staging/backup باید پیش از هر migration داده باعث توقف امن شود.
3. اعتبارسنجی کامل signature، manifest، archive و تمام hashها.
4. آماده‌سازی release جدید در staging خصوصی و preflight تمام migrationها بدون mutation.
5. **پیش از promote کردن staging**، journal پایدار با phase اولیه و source/target version ثبت می‌شود؛ سپس release به مسیر نسخه‌دار منتقل و محل نهایی آن verify می‌شود. اگر فرایند بین ثبت journal و ثبت phase بعدی قطع شود، recovery باید release هدف را فقط در صورت غیرفعال‌بودن به‌صورت امن حذف کند. این ترتیب پنجرهٔ crash پس از promotion و پیش از journal را می‌بندد.
6. فعال‌کردن maintenance/quiescence gate میزبان برای جلوگیری از writeهای هم‌زمان و processهای ناسازگار. اگر میزبان نتواند توقف/قفل نوشتن و وضعیت quiescent را تضمین کند، ارتقا متوقف می‌شود.
7. پس از drain شدن writeها، نسخهٔ schema مبدأ دوباره بررسی و preflight تمام migrationها در وضعیت quiescent تکرار می‌شود تا نتیجهٔ preflight اولیه با writeهای بین آن و gate کهنه نشده باشد.
8. گرفتن backup از همهٔ resourceهای تحت تأثیر؛ بررسی checksum، metadata و قابلیت restore مطابق adapter. backup باید بیرون release tree و در فضای امن باشد؛ referenceهای تأییدشده در journal ثبت می‌شوند.
9. اجرای migrationهای تأییدشده به ترتیب، با ثبت نتیجهٔ هر مرحله و verification پس از هر migration.
10. تأیید نسخه و سلامت داده، سپس atomic switch pointer به نسخهٔ جدید.
11. اجرای health verification محدود و تعریف‌شده در محیط maintenance.
12. اگر همه‌چیز موفق بود، ثبت نسخهٔ فعال/داده، commit کردن journal و سپس آزادکردن maintenance gate و lock.
13. در شکست پیش از شروع migration، release هدفِ غیرفعال پاک‌سازی و journal بسته می‌شود؛ اگر پاک‌سازی قابل‌اثبات نباشد، maintenance و journal برای recovery بعدی حفظ می‌شوند.
14. در شکست حین یا پس از migration، release فعال تا حد ممکن ثابت می‌ماند و هر mutation داده با restore backup جبران می‌شود؛ پس از switch نیز pointer به release قبلی برمی‌گردد و داده با backup سازگار restore و verify می‌شود. فقط پس از اثبات سازگاری، gate آزاد می‌شود.
15. اگر recovery هم شکست بخورد، نصب در حالت maintenance/locked باقی می‌ماند و پیام خطای عملیاتی بدون افشای secret ثبت می‌کند؛ ادامهٔ سرویس با وضعیت ناسازگار مجاز نیست.

Rollback pointer به‌تنهایی rollback داده محسوب نمی‌شود. Recovery و pointer switch باید به‌عنوان یک پروتکل هماهنگ مدل و آزموده شوند؛ این پروتکل تضمین تراکنش اتمیک بین چند resource مستقل نمی‌دهد، بلکه در شکست، fail-closed و recovery کنترل‌شده را الزام می‌کند.

## 7. Host adapter responsibilities

Updater عمومی به DB یا filesystem خاص وابسته نمی‌شود. هر adapter باید قابلیت‌های لازم را صریحاً اعلام و پیاده‌سازی کند:
- lock و maintenance/quiescence gate؛
- inventory دقیق resourceها و version؛
- backup و verification/restore؛
- اجرای migration و postcondition check؛
- atomic pointer switch و مشاهدهٔ release فعال؛
- پاک‌سازی امن release غیرفعال و اثبات این‌که release مورد حذف، active pointer نیست؛
- health verification و journal durable.

اگر adapter نتواند هر قابلیت ضروری را تضمین کند، profile برای آن نوع upgrade پشتیبانی‌شده محسوب نمی‌شود و Updater باید آن را رد کند. صرف وجود interface یا بازگشت true بدون verification واقعی کافی نیست.

## 8. امنیت، خطا و log

- ورودی package کاملاً untrusted است تا زمان تأیید signature و hashها؛ حتی پس از آن نیز path و archive policy مستقل بررسی می‌شود.
- هیچ path از ورودی package به‌صورت مستقیم به filesystem داده نمی‌شود؛ مقصد از rootهای از پیش provision شده و path segmentهای validated ساخته می‌شود.
- lockها و journal در برابر symlink، race، permission ناامن و concurrent execution محافظت می‌شوند.
- خطاها actionable اما فاقد secret، key material، محتویات config یا دادهٔ کاربر هستند.
- backup شامل دادهٔ حساس است؛ permission، محل، retention و دسترسی آن مسئولیت host است.
- checksum به‌تنهایی authenticity نیست؛ authenticity package فقط با signature معتبر از کلید trusted حاصل می‌شود.

## 9. محدوده و خارج از محدوده

Core اکنون primitiveهای قابل‌آزمون و `UpdaterCoordinator` برای flow امضاشده، migration، backup/restore orchestration و recovery را فراهم می‌کند. موارد زیر همچنان خارج از محدوده‌اند مگر با Issue و تأیید جداگانه:
- انتشار package یا update server و downloader شبکه‌ای؛
- نگهداری/چرخش کلید خصوصی یا عملیات signing در CI؛
- migration روی دادهٔ واقعی یا deployment؛
- Cloud updater و tenant-wide rollout؛
- migrationهای product-specific برای schema واقعی DB یا تبدیل بایت‌های media؛
- تضمین durability در قطع برق فراتر از primitiveهای filesystem/adapter که واقعاً آزموده شده‌اند؛
- اجرای migration غیرقابل‌بازگشت بدون backup/restore معتبر.

هیچ تست دستی یا deployment ادعا نمی‌شود. تمام ادعاهای سازگاری و امنیت باید از تست خودکار و قرارداد adapter پشتیبانی شوند.


## ۱۰. قالب بسته و ZIP Reader (تصمیم مالک: ۲۰۲۶-۱۲-۲۰)

قالب بستهٔ محلی **ZIP** است. پیاده‌سازی reader فقط با PHP ext-zip انجام می‌شود؛ نبود extension یا خطای بازکردن archive باعث توقف امن است و fallback دیگری وجود ندارد.

- فایل ورودی باید regular file باشد؛ symlink، ورودی غیرعادی و فایل خارج از سقف اندازه رد می‌شود.
- Reader ورودی را از file handle بررسی‌شده به یک snapshot تصادفی با مجوز 0600 در دایرکتوری از پیش provision شده و private کپی می‌کند. مسیر snapshot، بیرون release tree و persistent state است.
- همان ZipArchive handle بازشده روی snapshot خصوصی برای enumeration و extraction استفاده می‌شود؛ archive اصلی بعد از snapshot دیگر منبع extraction نیست.
- entry count، نام ASCII، مسیر، نوع entry، روش compression، encryption، اندازهٔ هر فایل و مجموع uncompressed bytes محدود و بررسی می‌شوند.
- فقط Store و Deflate پذیرفته می‌شوند؛ entryهای symlink، special، نام تکراری یا collision پس از lowercase رد می‌شوند.
- پیش از extraction، metadata و hash همهٔ فایل‌ها با manifest امضاشده و allowlist ثابت host تطبیق داده می‌شود. در حین extraction نیز اندازه و SHA-256 دوباره محاسبه می‌شوند.
- staging باید از قبل وجود داشته و private باشد. دایرکتوری‌های لازم با مجوز 0700 و فایل‌ها با 0600 ساخته می‌شوند؛ overwrite فایل موجود مجاز نیست.
- Snapshot با `close()` بسته و فایل موقت خصوصی حذف می‌شود. caller باید در تمام مسیرها، از جمله exception، `close()` را در `finally` فراخوانی کند.
- CI برای PHP 8.0 تا 8.3 و job پوشش، ext-zip را نصب می‌کند تا تست adapter واقعاً اجرا شود.

ZIP reader به‌تنهایی release installer، pointer switch یا migration را انجام نمی‌دهد؛ این flow در `UpdaterCoordinator` با adapterهای تزریقی هماهنگ می‌شود. وجود این flow مجوز deployment واقعی یا استفاده بدون host adapters را ایجاد نمی‌کند.


## ۱۱. مدیریت release و pointer فایل‌محور (برش فعلی)

- قرارداد `ReleaseManager` مرز ایجاد staging خصوصی، ارتقای دایرکتوری staging به release نسخه‌دار، خواندن release فعال و فعال‌سازی pointer را تعریف می‌کند.
- `FileReleaseManager` فقط روی release/staging rootهای از پیش provision شده کار می‌کند؛ rootها باید directory واقعی و بدون symlink باشند، staging private باشد و هر دو روی یک filesystem قرار داشته باشند. پس از rename اتمیک و پیش از activation، همهٔ فایل‌ها به 0444 و directoryها به 0555 freeze می‌شوند؛ lookup و activation نیز read-only بودن کل tree، نبود symlink/hardlink و regular بودن entryها را دوباره بررسی می‌کنند. `findRelease(releaseId)` برای بازیابی release قبلی lookup مستقیم و fail-closed فراهم می‌کند. این permission hardening جایگزین جداسازی user نیست؛ برای مقاومت در برابر تغییر توسط process برنامه، runtime باید با UID غیرمالک release tree اجرا شود.
- شناسهٔ release فقط alphabet محدود دارد؛ staging با نام تصادفی و mode 0700 ساخته می‌شود. promotion فقط برای direct child معتبر staging انجام می‌شود و مقصد release موجود را overwrite نمی‌کند.
- active pointer باید بیرون release tree و staging tree باشد. اگر pointer موجود regular file، symlink خراب یا اشاره‌گر خارج از release root باشد، عملیات متوقف می‌شود.
- فعال‌سازی با ساخت symlink موقت در همان parent directory و `rename()` آن روی pointer انجام می‌شود؛ سپس target واقعی دوباره بررسی می‌شود. تکرار فعال‌سازی همان release باید برای recovery پس از crash امن و idempotent باشد. نبود symlink/rename semantics لازم یا شکست verification باعث خطا می‌شود.
- release قبلی حذف نمی‌شود؛ بازگرداندن pointer به release قبلی همان primitive `activate()` است، اما این کار به‌تنهایی recovery داده نیست.
- permissionهای read-only مانع تغییر توسط مالک deployment نمی‌شوند؛ profile میزبان باید runtime را با UID غیرمالک اجرا کند. مالکیت/ACL و جداسازی user در سطح deployment خارج از این adapter است.
- caller موظف است تمام mutationها را زیر global updater lock اجرا کند. `FileUpdaterLock`، `MaintenanceGate`، journal و `UpdaterCoordinator` اکنون در Core وجود دارند.
- `FileReleaseManager` primitiveهای release را فراهم می‌کند و coordinator آن‌ها را با ZIP extraction، migration و rollback هماهنگ می‌کند. تست‌های محلی و coordinator با fake host adapters هستند؛ durability در قطع برق یا deployment واقعی ادعا نمی‌شود.


## ۱۲. قفل سراسری فایل‌محور (برش فعلی)

- قرارداد `UpdaterLock` عملیات `acquire()`، `release()` و `isHeld()` را تعریف می‌کند.
- `FileUpdaterLock` فقط در دایرکتوری control از پیش provision شده با mode خصوصی کار می‌کند؛ lock file یک regular file با mode 0600 و `nlink=1` است و symlink/نوع نامعتبر رد می‌شود.
- قفل با `flock(LOCK_EX | LOCK_NB)` گرفته می‌شود؛ اگر process دیگری lock را نگه داشته باشد، عملیات بدون انتظار fail می‌شود.
- هویت inode فایل بازشده با مسیر روی دیسک تطبیق داده می‌شود؛ فایل lock پس از release حذف نمی‌شود، چون unlink کردن فایل flock می‌تواند processها را روی inodeهای متفاوت تقسیم کند.
- handle تا `release()` یا پایان عمر object باز می‌ماند؛ `release()` در حالت آزاد idempotent است. همهٔ عملیات mutation updater باید همین lock identity را رعایت کنند.
- این قفل advisory است؛ هر process دیگری که release/data را تغییر می‌دهد باید همین پروتکل را رعایت کند. تضمین flock روی filesystemهای شبکه‌ای بدون preflight مستقل فرض نمی‌شود.
- `MaintenanceGate` با `WriteQuiescenceController`، `UpdaterJournal` و `UpdaterCoordinator` در Core پیاده شده‌اند؛ host باید quiescence و backup/data adapters واقعی را فراهم کند.


## ۱۳. MaintenanceGate فایل‌محور (برش فعلی)

- قرارداد `MaintenanceGate` عملیات `enter(operationId)`، `leave(operationId)` و `isActive()` را تعریف می‌کند.
- `FileMaintenanceGate` یک marker محدود JSON در control directory خصوصی می‌نویسد؛ marker شامل schema version، operation ID و زمان UTC/offset-aware شروع maintenance است و secret یا دادهٔ کاربر ندارد. ورود مجدد با همان operation ID idempotent است تا recovery پس از crash بتواند gate موجود را claim کند؛ operation دیگر رد می‌شود.
- ایجاد marker با `fopen(..., 'x+b')` انجام می‌شود تا marker موجود overwrite نشود؛ mode فایل 0600 است. marker خراب، symlink، نوع/permission ناامن یا schema ناشناخته fail-closed است.
- فقط همان operation ID می‌تواند marker را پاک کند؛ marker stale یا خراب خودکار پاک نمی‌شود. پس از crash، میزبان باید ابتدا recovery را انجام دهد و سپس gate را با کنترل عملیاتی باز کند.
- `FileMaintenanceGate` علاوه بر marker به `WriteQuiescenceController` میزبان نیاز دارد: `blockAndDrain()` باید writeهای جدید را متوقف و writeهای در حال اجرا را drain کند؛ `resume()` فقط پس از تکمیل update/recovery فراخوانی می‌شود. Host request/middleware layer نیز باید `isActive()` را برای هر write بررسی کند. marker تا پس از resume باقی می‌ماند تا در فاصلهٔ بازگشت barrier و حذف marker، write جدیدی عبور نکند. هیچ adapter اختصاصی HTTP/framework در Core فرض نشده است.
- `enter` و `leave` باید زیر global `UpdaterLock` اجرا شوند. این marker به‌تنهایی journal یا recovery transaction نیست.


## ۱۴. Journal پایدار updater (برش فعلی)

- قرارداد `UpdaterJournal` عملیات `begin`، `update`، `current` و `clear` را تعریف می‌کند.
- `UpdaterJournalEntry` شناسهٔ عملیات، نسخهٔ مبدأ/مقصد، phase، زمان شروع/آخرین تغییر، step جاری و backup referenceهای کامل را نگه می‌دارد.
- phaseها و transitionهای مجاز محدود و صریح‌اند: `created`، `preflighted`، `backed_up`، `migrating`، `migrated`، `activated`، `verified`، `completed`، `aborted`، `recovering`، `rolled_back` و `recovery_failed`.
- backup referenceها شامل فقط شناسهٔ opaque، resource، schema version و SHA-256 هستند؛ مسیر، URL، secret، config یا دادهٔ کاربر در journal ذخیره نمی‌شود. referenceهای قبلی قابل حذف، جابه‌جایی یا تغییر نیستند.
- `FileUpdaterJournal` JSON محدود را در control directory خصوصی با فایل 0600 می‌نویسد؛ نوشتن از temp file و rename اتمیک در همان directory انجام می‌شود. خواندن، schema، نوع، size، hash/reference metadata و timestamp را fail-closed بررسی می‌کند.
- این پیاده‌سازی `fflush` و rename را به‌کار می‌برد اما `fsync`/directory fsync ندارد؛ بنابراین atomicity در سطح عملیات فایل و بازیابی پس از crash پردازشی هدف است، نه تضمین durability در قطع برق یا خرابی ناگهانی storage.
- journal خراب یا ناشناخته خودکار پاک/بازنویسی نمی‌شود. فقط phaseهای terminal مانند `completed`، `aborted` و `rolled_back` با operation ID مطابق قابل clear هستند؛ `recovery_failed` باقی می‌ماند تا recovery دستی/کنترل‌شده.
- همهٔ mutationها باید زیر `UpdaterLock` اجرا شوند. `UpdaterCoordinator` اکنون journal را به migration، backup/restore، activation و recovery متصل می‌کند؛ adapterهای واقعی میزبان همچنان لازم‌اند.


## ۱۵. UpdaterCoordinator و جریان یکپارچه (برش فعلی)

`UpdaterCoordinator` جریان میزبان‌محور را به این ترتیب هماهنگ می‌کند:

1. گرفتن global updater lock؛ اگر journal یا maintenance marker orphan وجود داشته باشد، update جدید متوقف می‌شود.
2. اعتبارسنجی detached Ed25519 signature و manifest، حداقل PHP version، نسخهٔ release فعال و عدم وجود release مقصد.
3. تطبیق دقیق data schema فعلی با source versionهای manifest v2؛ resolve کردن migration implementationها بر اساس step ID و تطبیق تمام metadata امضاشده؛ اجرای preflight بدون mutation.
4. بازکردن package محلی به‌صورت immutable snapshot، تطبیق همهٔ entryها با manifest و host allowlist و استخراج مجدد با hash verification در staging خصوصی.
5. ثبت journal با phase اولیه و source/target version **پیش از promotion**؛ سپس انتقال staging به release نسخه‌دار و verify کردن محل نهایی.
6. ورود به maintenance/quiescence؛ ساخت و verify کردن backup کامل برای هر resource در حال تغییر.
7. اجرای stepها به ترتیب امضاشده، ثبت step جاری در journal، verify هر step و verify نسخهٔ نهایی همهٔ resourceها.
8. atomic pointer activation، بررسی pointer و اجرای health check میزبان؛ سپس ثبت completed، خروج از maintenance و پاک‌کردن journal.

در failure پس از شروع migration، coordinator همهٔ backupها را verify/restore و دوباره verify می‌کند، data schema source را بررسی می‌کند، pointer را به release قبلی برمی‌گرداند و health check release قبلی را اجرا می‌کند. در recovery پس از crash، journal تعیین می‌کند عملیات بدون mutation abort شود یا rollback کامل اجرا شود. اگر recovery شکست بخورد، phase به `recovery_failed` می‌رود و maintenance marker باقی می‌ماند؛ update جدید تا recovery موفق متوقف است.

### مرزهای مهم orchestration

- `MigrationBackupProvider` باید `verifyRestored()` را واقعاً اجرا کند؛ صرفاً موفقیت `restore()` کافی نیست.
- `DataSchemaVersionProvider` و `ReleaseHealthChecker` host implementations هستند؛ Core هیچ DB یا health endpoint خاصی را فرض نمی‌کند.
- `MaintenanceGate` با `WriteQuiescenceController` باید writeهای جدید را block و in-flight writeها را drain کند؛ host HTTP/application request layer باید marker را برای تمام writeها enforce کند.
- تمام writerهای داده و release باید از همان advisory `UpdaterLock` استفاده کنند.
- اگر migration/recovery شکست بخورد، coordinator به‌جای بازکردن maintenance، journal را حفظ و fail-closed می‌کند.
- این coordinator orchestration contractها را به هم متصل می‌کند؛ adapter واقعی DB، data schema، backup، health check و host request enforcement هنوز باید در deployment profile پیاده و آزموده شوند.
- تست‌های coordinator با fake host adapters هستند و فقط ترتیب orchestration، rollback و recovery state machine را پوشش می‌دهند؛ deployment واقعی، تست دستی، دوام در قطع برق و تضمین atomicity روی filesystem شبکه‌ای ادعا نمی‌شود.
