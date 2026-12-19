# معماری پلتفرم MenuMania Core

وضعیت سند: نقشهٔ معماری مصوب؛ جزئیات اجرایی و پیاده‌سازی مرحله‌ای هستند. این سند هیچ ادعایی دربارهٔ تکمیل UI، adapter یا سرویس Cloud ندارد.

## 1. هدف و اصول
- Core کدبیس اصلی و پلتفرم مشترک MenuMania است، نه صرفاً کتابخانهٔ دامنه.
- قابلیت‌های عمومی محصول، از جمله پنل کاربر کافه، منوی مهمان و دامنه/قرارداد تیکتینگ، در Core توسعه می‌یابند.
- Core باید روی محیط‌های میزبانی مختلف قابل اجرا باشد و به DB، filesystem، HTTP framework، session provider یا cloud provider خاص وابستگی اجباری نداشته باشد.
- جزئیات وابسته به محیط از طریق adapter قابل‌تعویض متصل می‌شوند.
- Clean-room مطلق پابرجاست: هیچ کد، فایل، تاریخچه، dependency، منطق یا artefact از محصول پولی بررسی یا وارد نمی‌شود.

## 2. نقشهٔ محصول

### 2.1 قابلیت‌های مشترک در Core
- Domain: Menu، Category، MenuItem، قیمت تومان، وضعیت‌ها، ترتیب و قواعد مالکیت.
- Application: use caseهای مدیریت منو و گردش‌کارهای کاربر کافه.
- Merchant UI: رابط و صفحات مشترک پنل کاربر کافه و اجزای UI مربوط به مدیریت محتوا.
- Guest UI: منوی عمومی مهمان، نمایش وضعیت/موجودی و یادداشت سفارش محلی در مرورگر.
- Support/Ticketing: مدل Ticket و TicketMessage، چرخهٔ وضعیت مصوب، دسته‌بندی، diagnostic allowlist و قرارداد persistence؛ UI، transport و provider به میزبان وابسته‌اند.
- Shared contracts: قراردادهای موردنیاز برای persistence، identity/access، media، clock، ID و notification؛ فقط وقتی نیاز و مصرف‌کنندهٔ مشخص دارند.

### 2.2 Adapterهای محیطی
- Persistence: adapter فایل‌محور یا دیتابیس‌محور؛ Core نوع ذخیره‌سازی را تحمیل نمی‌کند.
- Identity/session/access: پیاده‌سازی متناسب با محیط استقرار؛ Core نباید session یا provider مشخصی را فرض کند.
- Media: فایل محلی یا object storage؛ Core فقط reference opaque را می‌شناسد.
- Notification/support transport: اتصال اختیاری به SMS، email یا سرویس تیکت.
- عملیات اتمیک، locking، concurrency، backup/recovery، schema migration و tenant scoping در adapter/use-case مناسب اجرا می‌شوند.

### 2.3 قابلیت‌های اختصاصی Cloud
- tenant provisioning و tenant isolation اجرایی.
- OTP و provider پیامکی.
- ثبت پروفایل کافه، دریافت جواز، مهلت بارگذاری، بررسی انسانی و فعال‌سازی.
- super-admin و پنل ادمین کلان سرویس.
- Cloudflare Pages برای UI میزبانی‌شده، R2 برای رسانه و DB/Backend مستقل.
- سیاست‌های عملیاتی و تجاری مختص سرویس میزبانی.

## 3. مرزهای مهم
- UI مشترک کاربر کافه در Core است؛ UI و عملیات super-admin سرویس Cloud بیرون از Core است.
- تیکتینگ مشترک در Core است؛ اپراتور پشتیبانی، transport، ذخیره‌سازی و فعال‌سازی provider به محیط میزبان وابسته‌اند.
- نصب مستقل محصول جداگانه‌ای نیست؛ deployment profile از Core با adapterهای محلی/فایل‌محور است.
- نصب فاقد سرویس پشتیبانی نباید دکمه یا UI بی‌عمل نشان دهد.
- یادداشت سفارش مهمان فقط محلی است و به Backend ارسال نمی‌شود.
- مهمان فقط داده‌های عمومی منو را می‌خواند؛ مسیر مشاهدهٔ منو نباید عملیات تغییردهنده به Backend ارسال کند.
- Core نباید tenant-aware یا provider-aware شود؛ اعمال tenant isolation و authorization در Cloud adapter/use case اجباری است.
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
- sortOrder فقط ترتیب جاری را نگه می‌دارد؛ بازشماری اتمیک و کنترل concurrency باید در use-case/adapter انجام شود.
- تصویر فقط با mediaReference ارجاع می‌شود؛ بایت و مسیر فایل در Core ذخیره نمی‌شود.

## 5. قراردادهای persistence و رسانه
- MenuRepository کل aggregate را می‌خواند/ذخیره می‌کند؛ ذخیره باید اتمیک باشد.
- Core به DB یا filesystem خاص وابسته نیست.
- adapter مسئول tenant context و authorization در تمام خواندن/نوشتن‌هاست.
- MediaStorage reference opaque برمی‌گرداند و مسیر فیزیکی را افشا نمی‌کند.
- نوع واقعی محتوا، محدودیت اندازه، مجوز دسترسی، نگهداری خارج از web root و پاک‌سازی فایل یتیم در adapter پیاده می‌شود.
- زمان‌بندی حذف تصویر، CDN، retry و placeholder در Core نیستند.

## 6. امنیت
- Core نباید secret نگهداری یا log کند.
- خروجی HTML در لایهٔ نمایش escape شود؛ CSRF، session security و authorization در لایهٔ مناسب اجرا شوند.
- آپلود رسانه باید با allowlist نوع محتوا، محدودیت اندازه، بررسی محتوای واقعی و نام‌گذاری امن محافظت شود.
- tenant isolation در Cloud در تمام query/file/object اجباری و با تست عدم نشت اثبات شود.
- تیکتینگ در Core فقط diagnosticهای محدود و ساختاریافتهٔ allowlist را می‌پذیرد؛ secrets، token، OTP، password، URL، IP و متن آزاد diagnostic در مدل پشتیبانی نمی‌شوند.
- اگر support transport نصب نشده، قابلیت تیکتینگ باید غیرفعال/پنهان و تجربهٔ کاربر روشن باشد؛ نه اینکه عملیات شکست‌خورده یا بی‌عمل ارائه شود.

## 7. سازگاری و مصرف
- API عمومی Core با SemVer نسخه‌گذاری شود.
- تغییر ناسازگار major version بخواهد؛ deprecation پیش از حذف اعلام شود.
- محصول Cloud از نسخهٔ ثابت/tagشدهٔ Core استفاده کند، نه branch شناور.
- ترتیب ارتقا: تغییر Core، تست واحد و قراردادی، انتشار نسخه با مجوز، سپس ارتقای dependency در محصول مصرف‌کننده.
- انتشار عمومی یا انتشار package هنوز به‌صورت خودکار مجاز نیست و نیازمند تأیید مالک است.

## 8. برنامهٔ اجرایی
1. تثبیت domain invariants و قراردادهای کاربردی.
2. طراحی و پیاده‌سازی application use cases و پنل مشترک کاربر کافه.
3. پیاده‌سازی منوی مهمان و یادداشت سفارش محلی.
4. طراحی دامنه و قرارداد تیکتینگ و رفتار نصب فاقد provider.
5. ساخت adapter فایل‌محور برای deployment مستقل.
6. ساخت adapter DB/media/identity و تست tenant isolation برای Cloud.
7. پیاده‌سازی onboarding، OTP، بررسی جواز و super-admin در محصول Cloud.
8. بازبینی امنیت، تست خودکار، مستندات و آماده‌سازی نسخه.

## 9. وضعیت فعلی و محدودیت ادعا
- مدل پایهٔ Menu/Category/MenuItem و قراردادهای اولیه وجود دارند.
- دامنهٔ پایهٔ Ticket/TicketMessage، lifecycle وضعیت و TicketRepository contract در حال پیاده‌سازی/بازبینی مرحله‌ای هستند؛ هنوز adapter ذخیره‌سازی یا transport وجود ندارد.
- UI کامل، application layer، تیکتینگ، adapter فایل‌محور، adapter Cloud و اتصال واقعی زیرساخت هنوز در این سند به‌عنوان کار تکمیل‌شده ادعا نمی‌شوند.
- تست دستی، نصب روی سرور و استقرار زنده انجام‌شده تلقی نمی‌شوند.
- هیچ هزینه، DNS، سرویس ابری یا انتشار واقعی با این نقشه مجاز نشده است.
