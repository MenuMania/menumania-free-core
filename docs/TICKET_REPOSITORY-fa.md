# آداپتور فایل‌محور TicketRepository

## هدف و مرز

FileTicketRepository یک پیاده‌سازی محلی و اختیاری از قرارداد مشترک TicketRepository است. این adapter کل aggregate تیکت و تاریخچهٔ پیام‌های آن را در یک سند JSON نسخه‌دار نگه می‌دارد و به DB، HTTP framework، provider یا سرویس ابری وابسته نیست.

این adapter به‌تنهایی سرویس پشتیبانی را فعال نمی‌کند و هیچ UI یا transport فراهم نمی‌کند. میزبان فقط در صورت فعال‌سازی واقعی قابلیت پشتیبانی آن را به برنامه متصل می‌کند.

## راه‌اندازی

میزبان باید پوشه را پیش از ساخت adapter ایجاد کند. پوشه باید writable برای فرایند برنامه، خصوصی و خارج از web root باشد:

~~~php
$ticketRepository = new FileTicketRepository(
    '/var/lib/menumania/private-tickets'
);
~~~

adapter پوشه را ایجاد نمی‌کند. میزبان مسئول مالکیت سیستم‌عامل، مجوزهای پوشه، احراز هویت، authorization و محدودسازی دسترسی به context مجاز است.

## قرارداد نسخه‌دار و کنترل هم‌زمانی

findById یک TicketRepositorySnapshot برمی‌گرداند که شامل Ticket و revision مثبت فعلی است.

- برای ایجاد: save($ticket, null)؛ فقط وقتی شناسه هنوز وجود ندارد پذیرفته می‌شود و revision برابر ۱ خواهد بود.
- برای به‌روزرسانی: save($updatedTicket, $snapshot->revision())؛ فقط اگر revision ذخیره‌شده با مقدار مورد انتظار برابر باشد پذیرفته می‌شود.
- ذخیرهٔ موفق revision را یک واحد افزایش می‌دهد و مقدار جدید را برمی‌گرداند.
- ایجاد تکراری، Ticket مفقود در update، یا revision قدیمی با TicketConcurrencyException رد می‌شود.
- مقایسه و جایگزینی فایل زیر یک قفل انحصاری per-ticket انجام می‌شود؛ در نتیجه دو درخواست که یک revision را خوانده‌اند نمی‌توانند هر دو update موفق داشته باشند.
- خطای تعارض هیچ داده‌ای را تغییر نمی‌دهد. میزبان می‌تواند snapshot تازه را دوباره بخواند و تصمیم تعارض را به کاربر/جریان کاری بسپارد؛ adapter به‌صورت خودکار merge نمی‌کند.

این سازوکار از lost update در عملیات read-modify-save جلوگیری می‌کند؛ جایگزین authorization یا tenant isolation نیست.

## قالب و ایمنی فایل

- هر Ticket یک سند JSON با schema_version برابر ۱ و revision مثبت دارد.
- نام فیزیکی فایل و lock از SHA-256 شناسهٔ opaque ساخته می‌شود؛ شناسهٔ خام هرگز مسیر فایل نیست.
- تمام فیلدهای Ticket، وضعیت، زمان‌ها، ترتیب پیام‌ها و diagnostic metadata مجاز ذخیره می‌شوند.
- زمان‌ها با microsecond و offset صریح ذخیره می‌شوند.
- decode دقیق است: schema ناشناخته، کلید/نوع نامعتبر، JSON خراب، شناسهٔ ناهماهنگ، تاریخ نامعتبر و invariant نقض‌شده رد می‌شوند.
- پیام‌ها به همان ترتیب append در aggregate باقی می‌مانند؛ adapter در update بررسی می‌کند پیام‌های قبلی بدون تغییر و به همان ترتیب در ابتدای تاریخچه حفظ شده باشند. حذف یا ویرایش پیام با TicketHistoryMutationException رد می‌شود.
- نوشتن در فایل موقت همان پوشه، با مجوز 0600، write کامل، flush و rename انجام می‌شود.
- lock انحصاری در کل مقایسهٔ revision و جایگزینی نگه داشته می‌شود. rename اتمیک بودن visibility را فراهم می‌کند، نه تضمین durability در قطع برق.
- symlink برای فایل داده و lock رد می‌شود. فایل داده هنگام خواندن و فایل lock پیش از chmod از نظر regular-file identity، تطبیق inode/device و `nlink=1` بررسی می‌شوند؛ lock پس از chmod نیز باید mode دقیق `0600` و `nlink=1` داشته باشد.

## حریم خصوصی

متن پیام تیکت محتوای آزادِ نوشته‌شده توسط کاربر است؛ Core نمی‌تواند مانع درج ناخواستهٔ secret در متن شود. میزبان باید به کاربر هشدار دهد که رمز، OTP، token، اطلاعات مالی یا دادهٔ حساس را در پیام ننویسد. کنترل دسترسی، redaction، retention، حذف و backup امن بر عهدهٔ میزبان است. diagnostic metadata همچنان فقط allowlist دامنه را می‌پذیرد.

فایل‌های تیکت شامل متن پیام‌اند و باید مانند دادهٔ خصوصی حساس نگهداری شوند. پوشه باید خارج از web root و فقط در دسترس فرایند مورد اعتماد باشد.

## خارج از محدوده

- UI تیکت، پنل اپراتور، transport، queue، notification و provider.
- authentication، authorization، tenant isolation و تعیین هویت actor.
- encryption/key management، retention، پاک‌سازی خودکار، remote backup و deployment.
- تضمین durability در برابر قطع برق یا سخت‌افزار؛ این adapter fflush و rename را انجام می‌دهد و ادعای fsync ندارد.
- تست دستی یا استقرار واقعی.

تست‌ها صرفاً خودکار هستند.
