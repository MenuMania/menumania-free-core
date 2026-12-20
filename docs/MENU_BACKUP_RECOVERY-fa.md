# پشتیبان‌گیری و بازیابی Menu در نصب فایل‌محور

## محدوده

\`FileMenuBackupManager\` از یک Menu aggregate مشخص (Menu، Categoryها و MenuItemها) نسخهٔ پشتیبان می‌سازد، صحت آن را بررسی می‌کند و همان aggregate را بازیابی می‌کند.

این قابلیت در این مرحله **per-menu** است؛ به معنی snapshot هم‌زمان از تمام منوهای نصب نیست. قرارداد فعلی \`MenuRepository\` امکان فهرست‌کردن همهٔ منوها را ندارد. هر backup مستقل است و restore آن فقط همان Menu را ایجاد یا جایگزین می‌کند؛ منوهای دیگر دست‌نخورده می‌مانند.

Ticketها، بایت‌های رسانه، فایل‌های upload، session، secret و داده‌های Cloud در backup نیستند. مقدار opaque مربوط به \`mediaReference\` در دادهٔ Menu حفظ می‌شود، اما فایل رسانه را پشتیبان نمی‌گیرد. backup قدیمی مهلت نگه‌داری رسانه را تمدید نمی‌کند؛ اگر reference پس از گذشت هفت روز از قطع آخرین ارجاع جاری restore شود، ممکن است فایل تصویر دیگر وجود نداشته باشد و مصرف‌کننده باید placeholder تصویر ناموجود را نمایش دهد.

## راه‌اندازی

میزبان باید پوشه‌ای اختصاصی و جدا از live storage بسازد. پوشه باید از قبل وجود داشته باشد، برای کاربر اجرای برنامه قابل نوشتن باشد، خصوصی و خارج از web root باشد. مسیر backup را به سازنده تزریق کنید:

\`\`\`php
$backupManager = new \MenuMania\FreeCore\Infrastructure\Filesystem\FileMenuBackupManager(
    $menuRepository,
    $idGenerator,
    $privateBackupDirectory
);
\`\`\`

فایل backup و lock با مجوز \`0600\` ایجاد می‌شوند. هنگام خواندن backup، regular-file identity، مجوز دقیق \`0600\` و link count برابر ۱ بررسی می‌شود؛ فایل lock نیز پیش از chmod از نظر inode/device و nlink=1 و پس از chmod از نظر mode دقیق 0600 و nlink=1 بررسی می‌شود. hardlink اضافی fail-closed رد می‌شود. مجوز و حفاظت خود پوشه همچنان مسئولیت میزبان است. این adapter مسیر را در خطاهای عمومی افشا نمی‌کند و پوشه را خودکار ایجاد نمی‌کند.

## ایجاد backup

\`\`\`php
$backupId = $backupManager->createBackup($menuId);
\`\`\`

شناسهٔ بازگشتی opaque است. میزبان باید آن را در فهرست عملیاتی امن خود نگه دارد تا بعداً backup مشخص قابل بررسی و بازیابی باشد. نام فایل از SHA-256 شناسه ساخته می‌شود؛ شناسهٔ خام به‌عنوان مسیر استفاده نمی‌شود. backup موجود با همان شناسه overwrite نمی‌شود.

ساختار سند JSON نسخه‌دار است و شامل موارد زیر می‌شود:

- نسخهٔ قالب backup؛
- backup ID و Menu ID؛
- timestamp به UTC؛
- تمام داده‌های Menu aggregate؛
- SHA-256 از serialization قطعی payload منو.

## بررسی صحت و بازیابی

برای بررسی کامل فایل بدون تغییر دادهٔ زنده:

\`\`\`php
$info = $backupManager->inspect($backupId);
\`\`\`

این عملیات JSON، نسخه، ساختار دقیق، شناسه، انواع داده، invariantهای Domain و checksum را بررسی می‌کند و metadata را برمی‌گرداند.

برای بازیابی:

\`\`\`php
$backupManager->restore($backupId);
\`\`\`

Restore ابتدا کل backup را decode و اعتبارسنجی می‌کند، سپس revision فعلی منو را می‌خواند و بازیابی را با همان expected revision انجام می‌دهد. اگر منو وجود نداشته باشد، عملیات create-only است. اگر بین خواندن snapshot و commit، writer دیگری منو را تغییر دهد، `MenuConcurrencyException` رخ می‌دهد و restore نباید تغییر جدید را overwrite کند. backup خراب یا checksum نامعتبر به repository اعمال نمی‌شود؛ restore نیز retry خودکار ندارد.

## کنترل هم‌زمانی، قفل و اتمیک‌بودن

بازیابی یک منو از قرارداد revision/CAS در `MenuRepository` استفاده می‌کند. عملیات restore صرفاً به atomic rename اکتفا نمی‌کند و فقط روی revision مشاهده‌شده commit می‌شود. اگر نویسندهٔ هم‌زمان جلوتر commit کرده باشد، restore با conflict متوقف می‌شود؛ اپراتور باید تصمیم آگاهانه بگیرد و عملیات را پس از مشاهدهٔ وضعیت تازه تکرار کند.

- هر backup با lock اختصاصی خودش محافظت می‌شود.
- فایل جدید ابتدا در فایل موقت همان پوشه نوشته می‌شود.
- نوشتن کامل، flush و permission محدود بررسی می‌شود؛ سپس rename اتمیک فایل را commit می‌کند.
- backupهای قبلی immutable هستند و ایجاد backup با ID تکراری رد می‌شود.
- این رفتار atomic visibility برای یک فایل را فراهم می‌کند؛ دوام در برابر قطع ناگهانی برق/کرنل یا fsync ادعا نمی‌شود.

## امنیت و نگهداری

Backup شامل دادهٔ محتوایی کافه است؛ پوشهٔ آن باید به همان اندازهٔ live data محافظت شود. آن را در web root یا پوشهٔ قابل‌دسترسی عمومی قرار ندهید. دسترسی، رمزنگاری در حالت سکون، انتقال امن به مقصد دیگر، نگهداری دوره‌ای و حذف نسخه‌های منقضی بر عهدهٔ میزبان/اپراتور است.

SHA-256 در این قالب برای تشخیص خرابی یا تغییر تصادفی payload است؛ امضای دیجیتال یا اثبات اصالت در برابر مهاجمی که امکان بازنویسی backup و checksum را دارد نیست. این مرحله encryption یا key management ارائه نمی‌کند.

## محدودیت‌ها

- backup کل storage یا snapshot چندمنویی وجود ندارد.
- فهرست‌کردن/rotation/retention خودکار backupها وجود ندارد؛ میزبان باید backup IDها را نگهداری کند.
- Ticket، media bytes، session، secret و داده‌های Cloud پوشش داده نمی‌شوند.
- Restore یک Menu را ایجاد/جایگزین می‌کند و منوهای دیگر را حذف نمی‌کند.
- هیچ نصب، تست دستی، انتقال backup به سرور دیگر یا disaster-recovery عملیاتی در این مرحله انجام نشده است.
