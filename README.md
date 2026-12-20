# MenuMania Core

هسته و کدبیس اصلی و مشترک MenuMania؛ برای ساخت تجربهٔ کامل محصول روی محیط‌های میزبانی مختلف، با adapterهای قابل‌تعویض.

## جهت معماری

- قابلیت‌های مشترک محصول، شامل Domain، Application/use cases، پنل کاربر کافه و منوی عمومی مهمان، در همین مخزن توسعه می‌یابند.
- تیکتینگ به‌صورت مدل، workflow و قرارداد مشترک در Core است؛ persistence فایل‌محور اختیاری موجود است، اما transport/provider و فعال‌سازی سرویس پشتیبانی به میزبان وابسته‌اند.
- Core به دیتابیس، HTTP framework، session provider یا ارائه‌دهندهٔ ابری خاص وابستگی اجباری ندارد؛ پیاده‌سازی‌های filesystem در لایهٔ Infrastructure و قابل انتخاب‌اند.
- نصب مستقل یک deployment profile از Core است؛ `menumania-free` دیگر مسیر توسعهٔ محصول مستقل نیست.
- محصول Cloud باید از نسخهٔ ثابت و نسخه‌گذاری‌شدهٔ Core استفاده کند و قابلیت‌های اختصاصی میزبانی را بیرون از Core نگه دارد.

## مرز قابلیت‌ها

### مشترک در Core
- مدل و قواعد منو، دسته‌بندی، محصول، قیمت تومان، وضعیت‌ها و ترتیب دستی.
- عملیات کاربردی مدیریت محتوا و read/query model پنل کافه.
- UI مشترک پنل کافه و منوی عمومی مهمان.
- یادداشت سفارش مهمان فقط در state محلی صفحه؛ بدون ارسال یا ذخیره‌سازی Backend.
- دامنه، workflow و قرارداد تیکتینگ مشترک، با اتصال اختیاری به سرویس پشتیبانی.
- سیاست هفت‌روزهٔ retention رسانه و workflow پاک‌سازی رسانه‌های بدون ارجاع؛ میزبان اجرای دوره‌ای آن را زمان‌بندی می‌کند.

### پیاده‌سازی‌های موجود در Infrastructure
- `FileMenuRepository` برای ذخیرهٔ اتمیک aggregate منو با revision، جلوگیری از lost update و هماهنگی lifecycle رسانه.
- `FileMenuBackupManager` برای backup/restore مستقل هر Menu؛ backup رسانه و تیکت را پوشش نمی‌دهد.
- `FileMediaStorage` برای بایت‌های رسانه با reference opaque و اتصال اختیاری به retention repository.
- `FileTicketRepository` با revision و کنترل optimistic concurrency.
- Signed ZIP Updater، release staging/activation، journal، maintenance marker و orchestration مهاجرت/بازیابی؛ استفادهٔ عملیاتی به adapterهای واقعی میزبان نیاز دارد.

### مختص محیط استقرار / میزبان
- احراز هویت، session، authorization، CSRF و scope کافه/tenant.
- endpointهای HTTP و اتصال UI به Application services.
- ارائهٔ امن فایل رسانه و URL/CDN، اسکن/پردازش تصویر، upload ingress و پاک‌سازی فایل‌های ناقص آپلود.
- زمان‌بندی و اجرای دوره‌ای `MediaRetentionCleanup::run()`؛ Core workflow و سیاست retention را ارائه می‌کند، اما scheduler/daemon ندارد.
- اتصال تمام writerها به همان repository و directory رسانه/منو؛ نوشتن مستقیم فایل‌های Menu خارج از repository پشتیبانی نمی‌شود.
- ticket transport/provider، اعلان‌ها و فعال‌سازی قابلیت پشتیبانی.
- middleware واقعی برای enforce کردن maintenance و quiescence روی تمام writeها.
- adapterهای واقعی schema/data migration، backup/restore و health check هر deployment.

### مختص Cloud
- tenant provisioning و isolation اجرایی.
- OTP و provider پیامکی.
- onboarding، پروفایل کافه، دریافت و بررسی جواز و فعال‌سازی.
- super-admin و پنل ادمین کلان سرویس.
- Cloudflare Pages/R2، DB و زیرساخت اختصاصی میزبانی.

## وضعیت فنی فعلی

قابلیت‌های مشترک اصلی و چند adapter فایل‌محور در Core پیاده‌سازی شده‌اند. CI خودکار روی main باید برای آخرین commit بررسی شود؛ نتیجهٔ سبز CI به‌تنهایی به معنی انتشار نسخهٔ پایدار، آمادگی deployment یا تکمیل adapterهای واقعی میزبان/Cloud نیست. اتصال HTTP و authorization، scheduler و wiring رسانه، ticket transport، enforcement واقعی maintenance و تست دستی/عملیاتی مسئولیت‌های باقی‌ماندهٔ میزبان یا مراحل بعدی هستند.

## قانون Clean-room

هیچ کد، فایل، سند فنی داخلی، تست، تاریخچه، commit، patch، dependency/config یا منطق اجرایی از محصول پولی MenuMania نباید وارد این مخزن یا مخازن مرتبط شود. کد محصول پولی برای مقایسه یا مهندسی معکوس بررسی نمی‌شود. همه‌چیز از صفر و فقط بر اساس نیازمندی‌های مکتوب مالک و هویت بصری مجاز نوشته می‌شود.

## اسناد

- [قوانین عامل‌ها و توسعه](AGENTS.md)
- [معماری و مرزبندی محصول](docs/ARCHITECTURE-fa.md)
- [ذخیره‌سازی فایل‌محور منو](docs/FILE_STORAGE-fa.md)
- [backup و بازیابی منو](docs/MENU_BACKUP_RECOVERY-fa.md)
- [ذخیره‌سازی رسانه](docs/MEDIA_STORAGE-fa.md)
- [سیاست و workflow نگه‌داری رسانه](docs/MEDIA_RETENTION-fa.md)
- [تیکتینگ](docs/TICKETING-fa.md)
- [آداپتور فایل‌محور تیکت](docs/TICKET_REPOSITORY-fa.md)
- [معماری Updater](docs/UPDATER_ARCHITECTURE-fa.md)
- [پروتکل اجرایی و منبع حقیقت](https://github.com/MenuMania/menumania-free-core/issues/6)
- [نقشهٔ معماری محصول](https://github.com/MenuMania/menumania-free-core/issues/16)
- [بازبینی یکپارچهٔ Core](https://github.com/MenuMania/menumania-free-core/issues/40)

## نسخه‌گذاری و تغییرات

- [سیاست نسخه‌گذاری و سازگاری Core](docs/VERSIONING-fa.md)
- [تاریخچهٔ تغییرات](CHANGELOG.md)

## روند توسعه

هر تغییر از طریق Issue، feature branch و PR انجام می‌شود. محصولات مصرف‌کننده باید نسخهٔ ثابت و نسخه‌گذاری‌شدهٔ Core را استفاده کنند. انتشار، استقرار، هزینه و تغییر visibility نیازمند تأیید جداگانهٔ مالک است.
