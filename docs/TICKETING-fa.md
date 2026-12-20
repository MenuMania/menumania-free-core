# دامنه و قرارداد تیکتینگ مشترک در Core

وضعیت: مدل دامنه، workflow کاربردی، قرارداد persistence و adapter فایل‌محور revision-checked در Core موجود است؛ UI، transport، notification و provider عملیاتی به میزبان وابسته‌اند.

## اصول

- Ticket و TicketMessage مستقل از HTTP، framework، DB، filesystem و provider هستند.
- شناسه‌های درخواست‌کننده و نویسنده فقط referenceهای opaque هستند؛ نام، شماره تماس، ایمیل یا اطلاعات حساب در مدل Core تعریف نشده است.
- پیام‌ها append-only هستند. API دامنه برای ویرایش یا حذف پیام وجود ندارد.
- Ticket immutable است؛ تغییر وضعیت یا افزودن پیام یک aggregate جدید می‌سازد.
- پیام جدید وضعیت تیکت را خودکار تغییر نمی‌دهد.
- مجوز تغییر وضعیت و هویت واقعی actor را میزبان اعمال می‌کند؛ Core فقط transitionهای مجاز را اعتبارسنجی می‌کند.

## دسته‌بندی

دسته‌بندی یک کلید lowercase با الگوی `[a-z][a-z0-9_]{1,63}` است. فهرست نهایی دسته‌ها و برچسب‌های نمایشی را host product تعیین می‌کند؛ Core فهرست محصولی فرض نمی‌کند.

## چرخهٔ وضعیت مصوب

| وضعیت فعلی | وضعیت بعدی مجاز |
|---|---|
| `open` | `waiting_for_support` |
| `waiting_for_support` | `waiting_for_cafe`, `resolved` |
| `waiting_for_cafe` | `waiting_for_support`, `resolved` |
| `resolved` | `closed`, `open` (بازگشایی) |
| `closed` | هیچ؛ پایانی |

انتقال وضعیت عملیات صریح است. افزودن پیام به‌تنهایی وضعیت را تغییر نمی‌دهد. نقش actor و authorization در Core حدس زده نمی‌شود.

## پیام‌ها

- شناسهٔ پیام، شناسهٔ تیکت و reference نویسنده الزامی‌اند.
- متن پیام پس از trim باید غیرخالی و حداکثر ۱۰٬۰۰۰ بایت باشد.
- پیام باید متعلق به همان Ticket باشد و شناسهٔ تکراری پذیرفته نمی‌شود.
- ترتیب آرایهٔ پیام‌ها ترتیب append در aggregate است؛ زمان‌سنجی و clock adapter به میزبان تعلق دارد.

## Diagnostic privacy

TicketDiagnosticContext فقط سه فیلد را می‌پذیرد:
- `error_code`: کد ثابت با حروف بزرگ، عدد و underscore.
- `app_version`: نسخهٔ سه‌بخشی عددی با suffix اختیاری.
- `screen`: یکی از `guest_menu`, `merchant_panel`, `ticket`.

کلیدهای ناشناخته از جمله password، token، OTP و free-text حذف می‌شوند. مقدار نامعتبر برای کلید مجاز رد می‌شود. هیچ payload آزاد، URL، IP، متن خطا، دادهٔ هویتی یا اطلاعات مالی در context تشخیصی پشتیبانی نمی‌شود. این محدودیت مربوط به metadata تشخیصی اختیاری است؛ متن پیام تیکت ذاتاً محتوای آزادِ نوشته‌شده توسط کاربر است و Core نمی‌تواند تشخیص دهد کاربر ناخواسته secret یا دادهٔ حساس در آن نوشته است. UI و سیاست میزبان باید صریحاً از کاربر بخواهد رمز، OTP، اطلاعات کارت/مالی یا دادهٔ حساس را در پیام ننویسد و میزبان مسئول کنترل دسترسی، redaction، retention و حذف مطابق سیاست خود است.

## Repository contract

TicketRepository کل aggregate را می‌خواند و ذخیره می‌کند. Adapter میزبان باید:
- خواندن/نوشتن را به context مجاز کاربر محدود کند؛
- ذخیرهٔ aggregate و تاریخچه را اتمیک انجام دهد؛
- پیام‌ها را به‌صورت append-only نگه دارد؛
- از افشای ticket بین tenantها جلوگیری کند.

Core هیچ DB، tenant context، identity provider، queue، notification یا transport ندارد. اگر میزبان سرویس پشتیبانی را فعال نکرده باشد، نباید UI یا دکمهٔ بی‌عمل نمایش دهد.

### قرارداد نسخه‌دار و کنترل هم‌زمانی

قرارداد TicketRepository برای جلوگیری از lost update نسخه‌دار است:

- findById مقدار TicketRepositorySnapshot یا null برمی‌گرداند. Snapshot شامل aggregate و revision مثبت فعلی است.
- ایجاد با save($ticket, null) انجام می‌شود و فقط وقتی شناسه وجود نداشته باشد پذیرفته می‌شود؛ revision اولیه ۱ است.
- به‌روزرسانی با save($updatedTicket, $snapshot->revision()) انجام می‌شود؛ adapter باید revision را به‌صورت اتمیک مقایسه کند.
- ذخیرهٔ موفق revision را یک واحد افزایش می‌دهد و مقدار revision جدید را برمی‌گرداند.
- revision قدیمی، create تکراری یا update روی تیکت مفقود با TicketConcurrencyException رد می‌شود و نباید داده را تغییر دهد.
- هر update باید پیام‌های قبلی را بدون تغییر و به همان ترتیب حفظ کند؛ حذف یا ویرایش پیام با TicketHistoryMutationException رد می‌شود.
- adapter فایل‌محور مقایسه و جایگزینی را زیر lock انحصاری همان تیکت انجام می‌دهد. adapterهای دیگر نیز باید همین semantics را رعایت کنند.

این کنترل optimistic concurrency در قرارداد عمومی Core است و نباید به filesystem وابستگی ایجاد کند. مسئولیت authorization و tenant scoping همچنان با میزبان است. جزئیات پیاده‌سازی فایل‌محور در docs/TICKET_REPOSITORY-fa.md ثبت شده است.
