import { useCallback, useEffect, useState } from "react";
import { Button } from "glisse";
import type { MerchantPanelAdapter } from "./merchant-panel/adapter";
import type { MenuSnapshot } from "./merchant-panel/types";

interface AppProps {
  adapter?: MerchantPanelAdapter;
}

export default function App({ adapter }: AppProps) {
  const [menu, setMenu] = useState<MenuSnapshot | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  const reload = useCallback(async () => {
    if (!adapter) return;
    setLoading(true);
    setError(null);
    try {
      setMenu(await adapter.getMenu());
    } catch {
      setError("دریافت اطلاعات منو انجام نشد. اتصال میزبان را بررسی کنید و دوباره تلاش کنید.");
    } finally {
      setLoading(false);
    }
  }, [adapter]);

  useEffect(() => {
    void reload();
  }, [reload]);

  const itemCount = menu?.categories.reduce((total, category) => total + category.items.length, 0) ?? 0;

  return (
    <main className="app-shell">
      <header className="topbar glass-surface">
        <a className="brand" href="#" aria-label="MenuMania">
          <span className="brand-mark" aria-hidden="true">M</span>
          <span>MenuMania</span>
        </a>
        <div className="topbar-caption">پنل مدیریت کافه</div>
        <span className="connection-indicator">
          <span className="status-dot" aria-hidden="true" />
          {adapter ? "اتصال میزبان" : "در انتظار اتصال میزبان"}
        </span>
      </header>

      <div className="page-content">
        <section className="welcome-row">
          <div>
            <p className="eyebrow">مدیریت محتوا</p>
            <h1>منوی کافه</h1>
            <p className="muted">دسته‌بندی‌ها و آیتم‌های منو را از یکجا مدیریت کنید.</p>
          </div>
          {menu && <span className={menu.active ? "state-pill is-active" : "state-pill"}>{menu.active ? "منو فعال" : "منو غیرفعال"}</span>}
        </section>

        <section className="summary-grid" aria-label="خلاصه منو">
          <article className="summary-card glass-surface">
            <span className="summary-label">دسته‌بندی‌ها</span>
            <strong>{menu ? menu.categories.length : "—"}</strong>
          </article>
          <article className="summary-card glass-surface">
            <span className="summary-label">آیتم‌ها</span>
            <strong>{menu ? itemCount : "—"}</strong>
          </article>
          <article className="summary-card glass-surface">
            <span className="summary-label">وضعیت اتصال</span>
            <strong className="summary-value">{adapter ? "متصل" : "آماده‌سازی"}</strong>
          </article>
        </section>

        <section className="content-card glass-surface" aria-live="polite">
          <div className="section-heading">
            <div>
              <h2>ساختار منو</h2>
              <p className="muted">وضعیت فعال‌بودن و موجودی هر آیتم مستقل نمایش داده می‌شود.</p>
            </div>
            {adapter && <Button variant="filled" onClick={() => void reload()} disabled={loading}>بروزرسانی</Button>}
          </div>

          {!adapter && (
            <div className="notice-state">
              <span className="notice-icon" aria-hidden="true">⌁</span>
              <h3>اتصال میزبان هنوز پیکربندی نشده است</h3>
              <p>این رابط آمادهٔ دریافت یک پیاده‌سازی از قرارداد MerchantPanelAdapter است. احراز هویت، مجوز دسترسی و محدودهٔ کافه باید در میزبان بررسی شوند.</p>
            </div>
          )}

          {adapter && loading && <p className="feedback-state" role="status">در حال دریافت اطلاعات منو…</p>}
          {adapter && error && (
            <div className="feedback-state error-state" role="alert">
              <p>{error}</p>
              <Button variant="filled" onClick={() => void reload()}>تلاش دوباره</Button>
            </div>
          )}
          {adapter && !loading && !error && menu && menu.categories.length === 0 && (
            <div className="notice-state">
              <h3>هنوز دسته‌بندی‌ای ثبت نشده است</h3>
              <p>پس از اتصال گردش‌کارهای مدیریت، می‌توانید اولین دسته‌بندی را اضافه کنید.</p>
            </div>
          )}
          {adapter && !loading && !error && menu && menu.categories.length > 0 && (
            <div className="category-list">
              {menu.categories.map((category) => (
                <article className="category-row" key={category.id}>
                  <div className="category-heading">
                    <div>
                      <h3>{category.title}</h3>
                      <span className="muted">{category.items.length} آیتم</span>
                    </div>
                    <span className={category.active ? "state-pill is-active" : "state-pill"}>{category.active ? "فعال" : "غیرفعال"}</span>
                  </div>
                  {category.items.length > 0 && (
                    <ul className="item-list">
                      {category.items.map((item) => (
                        <li className="item-row" key={item.id}>
                          <div className="item-copy">
                            <strong>{item.title}</strong>
                            {item.description && <span className="muted">{item.description}</span>}
                          </div>
                          <span className="item-price">{item.priceToman.toLocaleString("fa-IR")} تومان</span>
                          <div className="item-states">
                            <span className={item.active ? "state-pill is-active" : "state-pill"}>{item.active ? "فعال" : "غیرفعال"}</span>
                            <span className={item.available ? "state-pill is-available" : "state-pill"}>{item.available ? "موجود" : "ناموجود"}</span>
                          </div>
                        </li>
                      ))}
                    </ul>
                  )}
                </article>
              ))}
            </div>
          )}
        </section>
        <footer className="page-footer">هستهٔ مشترک MenuMania · مستقل از محیط میزبانی</footer>
      </div>
    </main>
  );
}
