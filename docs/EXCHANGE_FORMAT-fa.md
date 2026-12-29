# قالب تبادل منو (نسخهٔ ۱ — پیش‌نویس)

> وضعیت: پیش‌نویس برای تأیید مالک. هنوز کدی برای آن نوشته نشده است.

قالب مستقل از دیتابیس برای انتقال منو و مشخصات کافه بین نصب‌های MenuMania. هر طرف نگاشت خودش را دارد.

## بسته

یک فایل ZIP شامل `menu.json` و پوشهٔ `media/`.

```json
{
  "format": "menumania-menu-exchange",
  "formatVersion": 1,
  "exportedAt": "2026-01-01T00:00:00Z",
  "cafe": {
    "name": "کافهٔ نمونه", "intro": null, "address": null,
    "latitude": null, "longitude": null, "phone": null,
    "logo": null, "facade": null
  },
  "categories": [
    {"ref": "c1", "title": "قهوه", "sort": 0, "active": true}
  ],
  "items": [
    {"ref": "i1", "categoryRef": "c1", "title": "اسپرسو", "description": null,
     "priceToman": 85000, "available": true, "active": true, "sort": 0,
     "image": {"file": "media/i1.webp"}}
  ]
}
```

## قواعد

- `ref` فقط داخل همین بسته معتبر است؛ شناسهٔ دیتابیس منتقل نمی‌شود.
- قیمت عدد صحیح **تومان** است.
- عنوان دسته حداکثر ۱۰۰ و عنوان آیتم حداکثر ۱۲۰ نویسه.
- هر آیتم حداکثر یک عکس: `{"file": "..."}` برای فایل داخل بسته، یا `{"bankId": "..."}` برای عکس بانک تصاویر.
- `image` و فیلدهای `null` اختیاری‌اند. `categoryRef` باید موجود باشد.
- واردکننده باید نسخهٔ ناشناخته، مسیر خارج از `media/` و نوع فایل غیر از JPEG/PNG/WebP را رد کند و حجم بازشدهٔ ZIP را محدود کند.
- فیلد ناشناخته نادیده گرفته می‌شود. تغییر ناسازگار یعنی `formatVersion` تازه.
