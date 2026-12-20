# معماری پلتفرم MenuMania Core

وضعیت سند: نقشهٔ معماری مصوب و وضعیت واقعی قابلیت‌های پیاده‌سازی‌شده تا 2026-12-20. پیاده‌سازی Core به معنی آماده‌بودن deployment یا تکمیل adapterهای میزبان/Cloud نیست.

## 1. هدف و اصول
- Core کدبیس اصلی و پلتفرم مشترک MenuMania است، نه صرفاً کتابخانهٔ دامنه.
- قابلیت‌های عمومی محصول، از جمله پنل کاربر کافه، منوی مهمان و دامنه/قرارداد تیکتینگ، در Core توسعه می‌یابند.
- Core به DB، HTTP framework، session provider یا cloud provider خاص وابستگی اجباری ندارد؛ adapterهای filesystem در لایهٔ Infrastructure قرار دارند.
- جزئیات وابسته به محیط از طریق adapter قابل‌تعویض متصل می‌شوند.
- Clean-room مطلق پابرجاست: هیچ کد، فایل، تاریخچه، dependency، منطق یا artefact از محصول پولی بررسی یا وارد نمی‌شود.

## 2. نقشهٔ محصول

### 2.1 قابلیت‌های مشترک در Core
- Domain: Menu، Category، MenuItem، قیمت تومان، وضعیت‌ها، ترتیب و قواعد دامنه.
- Application: workflowهای مدیریت منو، read/query model پنل کافه و workflowهای تیکتینگ.
- Merchant UI: رابط مشترک پنل کاربر کافه با قرارداد host adapter.
- Guest UI: منوی عمومی مهمان، نمایش وضعیت/موجودی و یادداشت سفارش محلی در مرورگر.
- Support/Ticketing: مدل Ticket و TicketMessage، چرخهٔ وضعیت مصوب، diagnostic allowlist و قرارداد persistence؛ UI/transport/provider عملیاتی به میزبان وابسته‌اند.

### 2.2 Adapterها و workflowهای موجود در Core
- `FileMenuRepository`: ذخیرهٔ aggregate کامل Menu در JSON نسخه‌دار با lock، atomic rename، optimistic concurrency/revision compare-and-swap و هماهنگی lifecycle رسانه.
- `FileMenuBackupManager`: backup و restore اعتبارسنجی‌شده برای یک Menu در هر بار؛ بایت‌های media و Ticket خارج از backup هستند.
- `FileMediaStorage`: ذخیره/بازیابی/حذف بایت رسانه با MIME allowlist، opaque reference و مسیر خصوصی؛ با تزریق repository، uploadهای هنوز متصل‌نشده نیز در retention ثبت می‌شوند.
- `MediaRetentionRepository` و `MediaRetentionCleanup`: قرارداد و workflow پاک‌سازی رسانه‌های بدون ارجاع؛ `FileMenuRepository` پیاده‌سازی هماهنگ‌شدهٔ آن را با lock سراسری و metadata پایدار ارائه می‌کند.
- `FileTicketRepository`: persistence فایل‌محور تیکت با revision check، lock و حفظ append-only history.
- `UpdaterCoordinator` و adapterهای فایل‌محور updater: signed local ZIP، manifest Ed25519، staging/release activation، journal، migration orchestration و recovery primitives.

### 2.3 Adapterهای محیطی که میزبان باید ارائه کند
- Identity/session/access، authentication، authorization، CSRF و tenant/cafe scoping.
- HTTP endpoints و اتصال امن UI به Application services.
- media upload ingress، دسترسی به بایت/URL عمومی، CDN، اسکن/پردازش و پاک‌سازی فایل‌های ناقص مربوط به درخواست‌های آپلود.
- زمان‌بندی و اجرای دوره‌ای `MediaRetentionCleanup::run()`؛ Core workflow و سیاست retention را ارائه می‌کند اما scheduler/daemon ندارد.
- اتصال تمام writerها به همان repository و directory رسانه/منو؛ نوشتن مستقیم فایل‌های Menu خارج از repository پشتیبانی نمی‌شود.
- ticket transport/provider، notification و فعال‌سازی اختیاری پشتیبانی.
- middleware که maintenance marker را روی تمام writeهای میزبان enforce کند و quiescence واقعی فراهم کند.
- adapterهای واقعی schema/data migration، backup/restore و release health check برای هر deployment.

### 2.4 قابلیت‌های اختصاصی Cloud
- tenant provisioning و tenant isolation اجرایی.
- OTP و provider پیامکی.
- ثبت پروفایل کافه، دریافت جواز، مهلت بارگذاری، بررسی انسانی و فعال‌سازی.
- super-admin و پنل ادمین کلان سرویس.
- Cloudflare Pages برای UI میزبانی‌شده، R2 برای رسانه و DB/Backend مستقل.
- سیاست‌های عملیاتی و تجاری مختص سرویس میزبانی.

## 3. مرزهای مهم
- UI مشترک کاربر کافه در Core است؛ UI و عملیات super-admin سرویس Cloud بیرون از Core است.
- تیکتینگ مشترک در Core است؛ اپراتور پشتیبانی، transport، notification و فعال‌سازی provider به محیط میزبان وابسته‌اند.
- نصب مستقل محصول جداگانه‌ای نیست؛ deployment profile از Core با adapterهای مناسب است.
- نصب فاقد سرویس پشتیبانی نباید دکمه یا UI بی‌عمل نشان دهد.
- یادداشت سفارش مهمان فقط محلی است و به Backend ارسال نمی‌شود.
- مهمان فقط داده‌های عمومی منو را می‌خواند؛ مسیر مشاهدهٔ منو نباید عملیات تغییردهنده به Backend ارسال کند.
- Core نباید tenant-aware یا provider-aware شود؛ اعمال tenant isolation و authorization در میزبان/Cloud adapter اجباری است.
- هیچ abstraction صرفاً برای احتمال آینده ساخته نشود؛ هر contract باید نیازمندی و مصرف‌کنندهٔ واقعی داشته باشد.

## 4. قواعد دامنهٔ منو
- Menu ریشهٔ aggregate است و به‌صورت پیش‌فرض فعال است.
- وضعیت فعال/غیرفعال Menu مستقل از Category و MenuItem است؛ کنترل مجوز تغییر وضعیت منو در لایهٔ محصول/ادمین انجام می‌شود.
- Category وضعیت فعال/غیرفعال مستقل دارد.
- MenuItem دو وضعیت مستقل دارد: فعال/غیرفعال و موجود/ناموجود.
- شناسه‌های Category و MenuItem در محدودهٔ Menu یکتا و پس از ایجاد immutable هستند.
- قیمت عدد صحیح غیرمنفی تومان است؛ صفر مجاز و منفی ممنوع.
- حذف دائمی Menu، Category یا MenuItem در قرارداد دامنه وجود ندارد؛ غیرفعال‌سازی داده را حفظ می‌کند.
- انتقال محصول به دستهٔ دیگر در همان منو مجاز است.
- sortOrder فقط ترتیب جاری را نگه می‌دارد؛ `MenuManagement::reorderCategories` و `reorderMenuItemsInCategory` ترتیب کامل انتخاب‌شدهٔ کافه را از طریق Domain اعمال می‌کنند و با expected revision ذخیره می‌کنند. Merchant UI فقط جابه‌جایی صریح بالا/پایین ارائه می‌دهد؛ مرتب‌سازی خودکار یا انتخاب ترتیب جایگزین وجود ندارد.
- تصویر فقط با mediaReference ارجاع می‌شود؛ بایت و مسیر فایل در Domain ذخیره نمی‌شود.

## 5. قراردادهای persistence و رسانه
- `MenuRepository` کل aggregate را می‌خواند/ذخیره می‌کند؛ هر write باید expected revision را اتمیک مقایسه کند و revision را افزایش دهد. `null` فقط create-only است؛ conflict با `MenuConcurrencyException` رد می‌شود.
- Core به DB یا filesystem خاص وابسته نیست؛ File* adapterها اختیاری‌اند.
- adapter میزبان مسئول tenant context و authorization در تمام خواندن/نوشتن‌هاست.
- MediaStorage reference opaque برمی‌گرداند و مسیر فیزیکی را افشا نمی‌کند.
- نوع واقعی محتوا، محدودیت اندازه، مجوز دسترسی، نگهداری خارج از web root و کنترل دسترسی به فایل در adapter/میزبان پیاده می‌شود.
- سیاست هفت‌روزهٔ retention در Core تعریف شده است: `MediaRetentionRepository` تغییر ارجاع‌ها را با save/restore منو هماهنگ می‌کند و `MediaRetentionCleanup` پس از 604800 ثانیه از بازنشستگی، حذف رسانهٔ بدون ارجاع را درخواست می‌کند.
- `FileMenuRepository` این قرارداد را با lock هماهنگی سراسری و metadata پایدار پیاده می‌کند؛ `FileMediaStorage` در صورت تزریق همان repository، uploadهای هنوز متصل‌نشده را از زمان ذخیره ثبت می‌کند. همهٔ writerهای نصب باید از همان repository/directory مشترک استفاده کنند.
- تا وقتی هر Menu جاری به رسانه ارجاع دارد، حتی اگر Menu/Category/Item غیرفعال باشد، رسانه فعال محسوب می‌شود. قطع آخرین ارجاع زمان بازنشستگی را ثبت می‌کند؛ ارجاع مجدد آن را لغو می‌کند. Backupهای قدیمی retention را تمدید نمی‌کنند.
- میزبان باید `MediaRetentionCleanup::run()` را دوره‌ای اجرا کند؛ Core scheduler یا daemon ندارد. adapterهای دیگر باید قرارداد retention و هماهنگی معادل را پیاده کنند.
- backup منو فقط opaque mediaReference را نگه می‌دارد؛ بایت رسانه را backup نمی‌کند. پس از restore یک backup قدیمی ممکن است reference وجود داشته باشد ولی فایل رسانه دیگر موجود نباشد؛ `retrieve()` مقدار `null` می‌دهد و UI باید placeholder تصویر ناموجود را نمایش دهد.

## 6. امنیت
- Core نباید secret نگهداری یا log کند.
- خروجی HTML در لایهٔ نمایش escape شود؛ CSRF، session security و authorization در لایهٔ مناسب اجرا شوند.
- آپلود رسانه باید با allowlist نوع محتوا، محدودیت اندازه، بررسی محتوای واقعی و نام‌گذاری امن محافظت شود.
- tenant isolation در Cloud در تمام query/file/object اجباری و با تست عدم نشت اثبات شود.
- تیکتینگ در Core فقط diagnosticهای محدود و ساختاریافتهٔ allowlist را می‌پذیرد؛ secrets، token، OTP، password، URL، IP و متن آزاد diagnostic در مدل پشتیبانی نمی‌شوند.
- متن پیام تیکت محتوای آزاد کاربر است؛ میزبان باید هشدار عدم درج secret/اطلاعات مالی، کنترل دسترسی، redaction و retention مناسب را اعمال کند.
- اگر support transport نصب نشده، قابلیت تیکتینگ باید غیرفعال/پنهان و تجربهٔ کاربر روشن باشد؛ نه اینکه عملیات شکست‌خورده یا بی‌عمل ارائه شود.
- updater Core بدون middleware/quiescence واقعی میزبان، backup/restore واقعی و health checker نباید برای deployment عملیاتی فعال شود و باید fail-closed بماند.

## 7. سازگاری و مصرف
- API عمومی Core با SemVer نسخه‌گذاری شود. قرارداد revisionدار `MenuRepository::save` یک تغییر ناسازگار نسبت به API قبلی است و در صورت انتشار نسخهٔ قبلی، major version لازم دارد؛ در حال حاضر Core هنوز release پایدار منتشر نکرده است.
- تغییر ناسازگار major version بخواهد؛ deprecation پیش از حذف اعلام شود.
- محصول Cloud از نسخهٔ ثابت/tagشدهٔ Core استفاده کند، نه branch شناور.
- ترتیب ارتقا: تغییر Core، تست واحد و قراردادی، انتشار نسخه با مجوز، سپس ارتقای dependency در محصول مصرف‌کننده.
- انتشار عمومی یا انتشار package هنوز به‌صورت خودکار مجاز نیست و نیازمند تأیید مالک است.

## 8. نسخه‌گذاری و سازگاری
- API عمومی Core مطابق [سیاست نسخه‌گذاری](VERSIONING-fa.md) نسخه‌گذاری می‌شود؛ تا پیش از 1.0 تغییرات ناسازگار با افزایش MINOR و یادداشت ارتقا اعلام می‌شوند.
- نسخهٔ package، schema داده و قالب manifest/updater مستقل‌اند.
- tag/release و انتشار package فقط با تأیید صریح مالک انجام می‌شود.

## 9. نقشهٔ مراحل و وضعیت
- [x] Domain invariants، ترتیب دستی، workflowهای مدیریت منو و read/query model پنل.
- [x] UI مشترک پنل کافه و منوی مهمان استاتیک با یادداشت محلی.
- [x] دامنه و workflow تیکتینگ، قرارداد repository و adapter فایل‌محور revision-checked.
- [x] adapter فایل‌محور Menu، backup/restore per-menu و media storage.
- [x] قرارداد و workflow retention هفت‌روزه در Core، هماهنگی FileMenuRepository/FileMediaStorage و تست‌های lifecycle رسانه.
- [x] signed ZIP updater، release/journal/maintenance primitives، migration orchestration و recovery در سطح Core.
- [ ] اتصال HTTP request/middleware میزبان به MaintenanceGate و تضمین quiescence واقعی.
- [ ] پیاده‌سازی adapterهای واقعی deployment برای schema/data migration، backup/restore، health check، ACL/UID و provision کردن کلید عمومی/allowlist.
- [ ] زمان‌بندی cleanup رسانه و اتصال تمام writerهای میزبان به repository مشترک؛ پیاده‌سازی upload ingress و پاک‌سازی فایل‌های ناقص در میزبان.
- [ ] پیاده‌سازی Cloud adapters و tenant isolation اجرایی، OTP، onboarding، مدارک و super-admin در مخزن Cloud.
- [ ] ممیزی نهایی امنیتی و چک‌لیست دستی مالک؛ هیچ deployment یا انتشار بدون مجوز جداگانه.

## 10. وضعیت فعلی و محدودیت ادعا
وضعیت لحظه‌ای branch، commit و CI در گزارش‌های تاریخ‌دار Issueهای اجرایی ثبت می‌شود؛ این سند عمداً SHA یا شمارهٔ CI ثابت نگه نمی‌دارد تا پس از هر merge به‌سرعت منقضی نشود. PRهای #49، #50 و #51 در main ادغام شده‌اند و ممیزی یکپارچهٔ Core در Issue #40 پس از ثبت گزارش نهایی بسته شده است.

این وضعیت به معنی نسخهٔ منتشرشده، deployment آماده، ممیزی شخص ثالث یا تست دستی نیست. موارد باز این سند به host/deployment profile یا محصول Cloud تعلق دارند و نباید با کد عمومی Core مخلوط شوند.
