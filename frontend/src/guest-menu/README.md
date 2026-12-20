# Guest menu static document

The guest frontend is served from the same static frontend build at `/menu/`. It reads exactly one public static JSON document at `/menu.json`; it does not call an application API, authenticate, submit notes, or access browser storage.

## Schema version 1

```json
{
  "schemaVersion": 1,
  "menu": {
    "id": "opaque-menu-id",
    "title": "نام کافه",
    "active": true,
    "categories": [
      {
        "id": "opaque-category-id",
        "title": "نوشیدنی",
        "active": true,
        "sortOrder": 0,
        "items": [
          {
            "id": "opaque-item-id",
            "title": "چای",
            "description": "توضیحات",
            "priceToman": 25000,
            "available": true,
            "active": true,
            "sortOrder": 0,
            "imageUrl": "https://cdn.example.invalid/menu/item-image.webp"
          }
        ]
      }
    ]
  }
}
```

`description` and `imageUrl` may be `null`. A null or expired media URL renders the standard image placeholder; the guest menu does not hide the image slot. IDs are opaque and are not displayed. Prices are non-negative integer toman values. `sortOrder` is the manually managed order; the guest UI never defaults to price sorting.

The host generates and publishes this file through its authorized management path. Do not expose private merchant fields or inactive content in the static artifact. The frontend additionally filters inactive menu/category/item records defensively.

## Guest privacy boundary

Per-item notes live only in React component memory. There is no localStorage, sessionStorage, cookie, IndexedDB, API submission, background sync, or queue. Reloading or leaving the page discards notes. Unavailable items remain visible with a «ناموجود» label and have no note input.

Images load directly from their fixed CDN URLs. A failed image receives up to five retries (three short delays and two longer delays); after that, a placeholder remains. Reduced-motion disables shimmer.

This is a schema and frontend consumer contract only. It does not create a static-file publisher, CDN bucket, API, backend endpoint, or deployment.
