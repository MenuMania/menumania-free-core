# ذخیره‌سازی محلی رسانه

## هدف و مرز

`MediaStorage` قرارداد مشترک Core برای ذخیره و بازیابی بایت‌های رسانه با یک reference مبهم و غیرقابل‌تفسیر است. `FileMediaStorage` پیاده‌سازی فایل‌محور برای نصب مستقل/خودمیزبان است. این adapter به DB، HTTP framework، CDN یا ارائه‌دهندهٔ ابری وابسته نیست.

## راه‌اندازی

میزبان باید پوشهٔ رسانه را پیش از ساخت adapter ایجاد کند. پوشه باید writable برای فرایند برنامه، خصوصی و خارج از web root باشد. adapter پوشه را ایجاد نمی‌کند و مسیر فیزیکی را به caller برنمی‌گرداند.

برای فعال‌کردن کامل سیاست نگه‌داری، همان repository منو را به `FileMediaStorage` بدهید تا حتی uploadهایی که هنوز به هیچ Menu متصل نشده‌اند نیز از زمان ذخیره وارد چرخهٔ هفت‌روزه شوند:

```php
$menus = new FileMenuRepository('/var/lib/menumania/private-menus', $clock);
$media = new FileMediaStorage(
    '/var/lib/menumania/private-media',
    $idGenerator,
    5 * 1024 * 1024,
    ['image/jpeg', 'image/png', 'image/webp'],
    $menus,
    $clock
);
$cleanup = new MediaRetentionCleanup($menus, $media, $clock);
```

اگر retention repository به سازنده داده نشود، ذخیره و بازیابی فایل همچنان کار می‌کند، اما uploadهای هرگز متصل‌نشده به Menu در فهرست پاک‌سازی ثبت نمی‌شوند. برای رعایت کامل سیاست محصول، اتصال بالا لازم است.

## سیاست و امنیت

- سقف بایت و allowlist نوع MIME در زمان ساخت adapter اجباری‌اند.
- adapter نوع واقعی محتوا را با `fileinfo` تشخیص می‌دهد و آن را با نوع اعلام‌شده مقایسه می‌کند؛ مقدار اعلامی به‌تنهایی معتبر نیست.
- محتوای خالی، بیش‌ازحد بزرگ، ناشناخته یا خارج از allowlist رد می‌شود.
- نام فیزیکی از SHA-256 reference ساخته می‌شود؛ reference هرگز به‌عنوان مسیر یا نام فایل استفاده نمی‌شود.
- نوشتن در فایل موقت همان پوشه، با مجوز `0600`، write کامل، flush و rename انجام می‌شود. شناسهٔ تکراری فایل قبلی را overwrite نمی‌کند.
- lockهای مبتنی بر reference برای هماهنگی خواندن/نوشتن/حذف استفاده می‌شوند؛ فایل lock پیش از chmod از نظر regular-file identity، inode/device و `nlink=1` بررسی و پس از chmod با mode دقیق `0600` و `nlink=1` دوباره verify می‌شود.
- فایل و lock symlink رد می‌شوند؛ فایل رسانه هنگام خواندن و حذف باید regular، دارای مجوز دقیق `0600` و link count برابر ۱ باشد و تطبیق inode/device فایل بازشده با مسیر بررسی می‌شود. فایل با مجوز بازتر یا hardlink اضافی رد می‌شود.
- پوشه باید در اختیار کاربر سیستم‌عامل مورد اعتماد باشد و برای کاربران غیرمجاز قابل نوشتن نباشد. بررسی symlink جایگزین جداسازی دسترسی سیستم‌عامل نیست.

## قرارداد

- `store(bytes, mediaType)` بایت‌ها را اعتبارسنجی و ذخیره می‌کند و reference opaque برمی‌گرداند. در صورت تزریق `MediaRetentionRepository`، reference بلافاصله ثبت می‌شود.
- `retrieve(reference)` بایت‌ها را برمی‌گرداند یا برای reference ناموجود `null`.
- `delete(reference)` رسانه را حذف می‌کند؛ حذف reference ناموجود بی‌اثر است.

## نگه‌داری و مسئولیت میزبان

میزبان باید `MediaRetentionCleanup::run()` را به‌صورت دوره‌ای اجرا کند. Core زمان‌بند یا daemon راه‌اندازی نمی‌کند. رسانه تا وقتی در هر Menu جاری ارجاع دارد نگه‌داری می‌شود؛ پس از قطع آخرین ارجاع، هفت روز کامل فرصت نگه‌داری دارد. uploadی که هرگز به Menu متصل نشود از زمان ذخیره وارد همین مهلت می‌شود. ارجاع مجدد، زمان بازنشستگی قبلی را لغو می‌کند. backupهای قدیمی مهلت را تمدید نمی‌کنند.

`FileMenuRepository` و `FileMediaStorage` باید به همان نمونهٔ `FileMenuRepository` برای ثبت reference متصل باشند. همهٔ فرایندهای میزبان باید از همان directory خصوصی و همین adapter مشترک استفاده کنند؛ نوشتن مستقیم فایل‌های Menu خارج از repository پشتیبانی نمی‌شود. adapterهای دیگر باید قرارداد `MediaRetentionRepository` را با تضمین هماهنگی معادل پیاده‌سازی کنند.

این adapter احراز هویت، authorization، CSRF، tenant isolation، endpoint آپلود/دریافت، انتشار URL عمومی یا کنترل دسترسی به فایل را فراهم نمی‌کند. میزبان باید پیش از ارائهٔ بایت‌ها دسترسی را بررسی کند و فایل‌ها را از مسیر خصوصی سرو کند. تبدیل تصویر، thumbnail، اسکن بدافزار، encryption/key management، backup بایت رسانه، CDN و Cloudflare R2 خارج از این محدوده‌اند.

backup منو فقط opaque `mediaReference` را نگه می‌دارد و بایت رسانه را backup نمی‌کند. پس از restore یک backup قدیمی ممکن است reference وجود داشته باشد ولی فایل رسانه دیگر موجود نباشد؛ `retrieve()` مقدار `null` می‌دهد و UI باید placeholder تصویر ناموجود را نمایش دهد.

تست‌ها خودکارند؛ هیچ تست دستی یا استقرار سرور در این مرحله ادعا نشده است.
