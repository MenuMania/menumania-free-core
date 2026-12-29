import { useEffect, useState } from "react";
import type { GuestMenuDocument, GuestMenuItem } from "./types";
import { parseGuestMenuDocument, visibleCategories } from "./types";
import "./guest-menu.css";

interface Props { source?: string; }
const retryDelays = [250, 500, 750, 1500, 3000];

function GuestImage({ item }: { item: GuestMenuItem }) {
  const [attempt, setAttempt] = useState(0);
  const [loading, setLoading] = useState(true);
  const [retrying, setRetrying] = useState(false);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    if (!retrying) return;
    const timer = window.setTimeout(() => {
      setRetrying(false);
      setLoading(true);
      setAttempt(current => current + 1);
    }, retryDelays[attempt]);
    return () => window.clearTimeout(timer);
  }, [attempt, retrying]);

  if (!item.imageUrl || failed) {
    return <div className="guest-image-placeholder" role="img" aria-label="تصویر در دسترس نیست"><svg viewBox="0 0 48 48" aria-hidden="true" focusable="false"><rect x="5" y="7" width="38" height="34" rx="6" fill="none" stroke="currentColor" strokeWidth="2"/><circle cx="17" cy="18" r="3" fill="currentColor"/><path d="M8 35 19 24l7 7 5-5 9 9" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round"/></svg></div>;
  }

  const handleError = async () => {
    setLoading(false);
    try {
      const response = await fetch(item.imageUrl!, { method: "HEAD", mode: "cors" });
      // Retry method/rate-limit/server failures; other client errors are permanent.
      const transientStatus = response.status === 405
        || response.status === 408
        || response.status === 425
        || response.status === 429
        || response.status >= 500;
      if (!transientStatus) {
        setRetrying(false);
        setFailed(true);
        return;
      }
    } catch {
      // Network and CORS failures are treated as temporary.
    }
    if (attempt < retryDelays.length) setRetrying(true);
    else { setRetrying(false); setFailed(true); }
  };

  return (
    <div className="guest-image-frame">
      <img
        key={attempt}
        src={item.imageUrl}
        alt=""
        loading="lazy"
        onLoad={() => { setLoading(false); setRetrying(false); }}
        onError={() => { void handleError(); }}
      />
      {(loading || retrying) && <span className="guest-image-shimmer" aria-hidden="true" />}
    </div>
  );
}

export default function GuestMenu({ source = "/menu.json" }: Props) {
  const [doc, setDoc] = useState<GuestMenuDocument | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [notes, setNotes] = useState<Record<string, string>>({});

  useEffect(() => {
    let cancelled = false;
    setLoading(true);
    setError(null);
    fetch(source, { credentials: "omit", cache: "no-cache" })
      .then(response => {
        if (!response.ok) throw new Error("فایل منوی عمومی دریافت نشد.");
        return response.json() as Promise<unknown>;
      })
      .then(value => {
        const parsed = parseGuestMenuDocument(value);
        if (!cancelled) setDoc(parsed);
      })
      .catch(reason => {
        if (!cancelled) setError(reason instanceof Error ? reason.message : "خواندن فایل منو ناموفق بود.");
      })
      .finally(() => { if (!cancelled) setLoading(false); });
    return () => { cancelled = true; };
  }, [source]);

  if (loading) return <main className="guest-shell"><p className="guest-feedback" role="status">در حال بارگذاری منو…</p></main>;
  if (error || !doc) return <main className="guest-shell"><section className="guest-feedback guest-error" role="alert">{error ?? "منو در دسترس نیست."}</section></main>;
  if (!doc.menu.active) return <main className="guest-shell"><section className="guest-feedback">این منو در حال حاضر در دسترس نیست.</section></main>;

  const categories = visibleCategories(doc);
  const hasImages = categories.some(category => category.items.some(item => item.imageUrl));
  return (
    <main className={"guest-shell" + (hasImages ? "" : " is-text-only")} data-theme="light">
      <header className="guest-header"><p className="guest-eyebrow">MenuMania</p><h1>{doc.menu.title}</h1>{doc.menu.title.trim() !== "منوی کافه" && <p>منوی کافه</p>}</header>
      {categories.length === 0
        ? <section className="guest-empty">در حال حاضر آیتمی برای نمایش وجود ندارد.</section>
        : categories.map(category => (
          <section className="guest-category" key={category.id} aria-labelledby={"guest-category-" + category.id}>
            <h2 id={"guest-category-" + category.id}>{category.title}</h2>
            <div className="guest-items">
              {category.items.map(item => (
                <article className={"guest-item" + (!item.available ? " is-unavailable" : "")} key={item.id}>
                  <GuestImage item={item} />
                  <div className="guest-item-content">
                    <div className="guest-item-heading"><h3>{item.title}</h3>{!item.available && <span className="guest-unavailable">ناموجود</span>}</div>
                    {item.description && <p className="guest-description">{item.description}</p>}
                    <p className="guest-price">{item.priceToman.toLocaleString("fa-IR")} تومان</p>
                    {item.available && (
                      <details className="guest-note">
                        <summary>{notes[item.id] ? "یادداشت شما ✓" : "+ یادداشت"}</summary>
                        <label className="guest-note-label">یادداشت این آیتم <span>(فقط روی همین دستگاه)</span>
                          <textarea rows={2} maxLength={500} value={notes[item.id] ?? ""} onChange={event => setNotes(current => ({ ...current, [item.id]: event.target.value }))} placeholder="یادداشت دلخواه…" />
                        </label>
                      </details>
                    )}
                  </div>
                </article>
              ))}
            </div>
          </section>
        ))}
      <footer className="guest-footer">یادداشت‌ها فقط در همین صفحه نگهداری می‌شوند و ارسال نمی‌شوند.</footer>
    </main>
  );
}
