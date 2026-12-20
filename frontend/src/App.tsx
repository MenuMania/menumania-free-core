import { useCallback, useEffect, useState, type FormEvent } from "react";
import { Button } from "glisse";
import type { MerchantPanelAdapter } from "./merchant-panel/adapter";
import type { MenuItemSnapshot, MenuSnapshot } from "./merchant-panel/types";

interface AppProps { adapter?: MerchantPanelAdapter; }
interface ItemDraft {
  categoryId: string;
  title: string;
  priceToman: string;
  description: string;
  available: boolean;
  mediaReference: string;
}
const emptyItemDraft = (categoryId = ""): ItemDraft => ({
  categoryId, title: "", priceToman: "", description: "", available: true, mediaReference: ""
});

export default function App({ adapter }: AppProps) {
  const [menu, setMenu] = useState<MenuSnapshot | null>(null);
  const [loading, setLoading] = useState(false);
  const [busy, setBusy] = useState(false);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [actionError, setActionError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [categoryFormOpen, setCategoryFormOpen] = useState(false);
  const [categoryTitle, setCategoryTitle] = useState("");
  const [editingCategoryId, setEditingCategoryId] = useState<string | null>(null);
  const [itemDraft, setItemDraft] = useState<ItemDraft>(emptyItemDraft());
  const [editingItemId, setEditingItemId] = useState<string | null>(null);
  const [moveTargets, setMoveTargets] = useState<Record<string, string>>({});

  const reload = useCallback(async () => {
    if (!adapter) return;
    setLoading(true);
    setLoadError(null);
    try { setMenu(await adapter.getMenu()); }
    catch { setLoadError("دریافت اطلاعات منو انجام نشد. اتصال میزبان را بررسی و دوباره تلاش کنید."); }
    finally { setLoading(false); }
  }, [adapter]);

  useEffect(() => { void reload(); }, [reload]);

  const perform = async (operation: () => Promise<unknown>, successMessage: string) => {
    setBusy(true); setActionError(null); setNotice(null);
    try {
      await operation();
      setNotice(successMessage);
      await reload();
      return true;
    } catch {
      setActionError("عملیات انجام نشد. اطلاعات را بررسی کنید یا دوباره تلاش کنید.");
      return false;
    } finally { setBusy(false); }
  };

  const openCategoryForm = (categoryId?: string, title = "") => {
    setEditingCategoryId(categoryId ?? null);
    setCategoryTitle(title);
    setActionError(null);
    setCategoryFormOpen(true);
  };

  const submitCategory = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    const title = categoryTitle.trim();
    if (!title) { setActionError("نام دسته‌بندی را وارد کنید."); return; }
    if (!adapter) return;
    const succeeded = await perform(
      () => editingCategoryId ? adapter.renameCategory(editingCategoryId, title) : adapter.createCategory(title),
      editingCategoryId ? "دسته‌بندی ویرایش شد." : "دسته‌بندی ایجاد شد."
    );
    if (succeeded) { setCategoryFormOpen(false); setCategoryTitle(""); setEditingCategoryId(null); }
  };

  const openItemForm = (categoryId: string, item?: MenuItemSnapshot) => {
    setEditingItemId(item?.id ?? null);
    setItemDraft(item ? {
      categoryId, title: item.title, priceToman: String(item.priceToman),
      description: item.description ?? "", available: item.available,
      mediaReference: item.mediaReference ?? ""
    } : emptyItemDraft(categoryId));
    setActionError(null);
  };

  const submitItem = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!adapter) return;
    const title = itemDraft.title.trim();
    const price = Number(itemDraft.priceToman);
    if (!title) { setActionError("نام آیتم را وارد کنید."); return; }
    if (!/^\d+$/.test(itemDraft.priceToman.trim()) || !Number.isSafeInteger(price) || price < 0) {
      setActionError("قیمت باید یک عدد صحیح نامنفی به تومان باشد."); return;
    }
    if (!itemDraft.categoryId) { setActionError("یک دسته‌بندی فعال انتخاب کنید."); return; }
    const input = {
      title, priceToman: price, description: itemDraft.description.trim() || null,
      available: itemDraft.available, mediaReference: itemDraft.mediaReference.trim() || null
    };
    const succeeded = await perform(
      () => editingItemId
        ? adapter.updateMenuItem({itemId:editingItemId,...input})
        : adapter.createMenuItem({categoryId:itemDraft.categoryId,...input}),
      editingItemId ? "آیتم ویرایش شد." : "آیتم ایجاد شد."
    );
    if (succeeded) { setEditingItemId(null); setItemDraft(emptyItemDraft()); }
  };

  const itemCount = menu?.categories.reduce((total, category) => total + category.items.length, 0) ?? 0;
  const orderedCategories = menu?.categories.slice().sort((left, right) => left.sortOrder - right.sortOrder) ?? [];
  const activeCategories = orderedCategories.filter(category => category.active);

  const moveCategory = (categoryId: string, offset: -1 | 1) => {
    if (!adapter) return;
    const ids = orderedCategories.map(category => category.id);
    const index = ids.indexOf(categoryId);
    const target = index + offset;
    if (index < 0 || target < 0 || target >= ids.length) return;
    [ids[index], ids[target]] = [ids[target], ids[index]];
    void perform(() => adapter.reorderCategories(ids), "ترتیب دسته‌بندی‌ها ذخیره شد.");
  };

  const moveItem = (categoryId: string, itemId: string, offset: -1 | 1) => {
    if (!adapter) return;
    const category = orderedCategories.find(candidate => candidate.id === categoryId);
    if (!category) return;
    const ids = category.items.slice().sort((left, right) => left.sortOrder - right.sortOrder).map(item => item.id);
    const index = ids.indexOf(itemId);
    const target = index + offset;
    if (index < 0 || target < 0 || target >= ids.length) return;
    [ids[index], ids[target]] = [ids[target], ids[index]];
    void perform(() => adapter.reorderMenuItemsInCategory(categoryId, ids), "ترتیب آیتم‌ها ذخیره شد.");
  };

  return (
    <main className="app-shell">
      <header className="topbar glass-surface">
        <a className="brand" href="#" aria-label="MenuMania"><span className="brand-mark" aria-hidden="true">M</span><span>MenuMania</span></a>
        <div className="topbar-caption">پنل مدیریت کافه</div>
        <span className="connection-indicator"><span className="status-dot" aria-hidden="true" />{adapter ? "اتصال میزبان" : "در انتظار اتصال میزبان"}</span>
      </header>
      <div className="page-content">
        <section className="welcome-row">
          <div><p className="eyebrow">مدیریت محتوا</p><h1>منوی کافه</h1><p className="muted">دسته‌بندی‌ها، محصولات، قیمت و وضعیت موجودی را مدیریت کنید.</p></div>
          {menu && <span className={menu.active ? "state-pill is-active" : "state-pill"}>{menu.active ? "منو فعال" : "منو غیرفعال"}</span>}
        </section>
        <section className="summary-grid" aria-label="خلاصه منو">
          <article className="summary-card glass-surface"><span className="summary-label">دسته‌بندی‌ها</span><strong>{menu ? menu.categories.length : "—"}</strong></article>
          <article className="summary-card glass-surface"><span className="summary-label">آیتم‌ها</span><strong>{menu ? itemCount : "—"}</strong></article>
          <article className="summary-card glass-surface"><span className="summary-label">وضعیت اتصال</span><strong className="summary-value">{adapter ? "متصل" : "آماده‌سازی"}</strong></article>
        </section>
        <section className="content-card glass-surface" aria-live="polite">
          <div className="section-heading">
            <div><h2>ساختار منو</h2><p className="muted">فعال‌بودن آیتم و موجودبودن آن دو وضعیت مستقل هستند.</p></div>
            {adapter && <Button variant="filled" onClick={() => void reload()} disabled={loading || busy}>بروزرسانی</Button>}
          </div>
          {!adapter && <div className="notice-state"><span className="notice-icon" aria-hidden="true">⌁</span><h3>اتصال میزبان هنوز پیکربندی نشده است</h3><p>برای استفاده از پنل، میزبان باید MerchantPanelAdapter را به Application services متصل کند. احراز هویت، مجوز دسترسی و محدودهٔ کافه باید در میزبان بررسی شوند.</p></div>}
          {adapter && loading && <p className="feedback-state" role="status">در حال دریافت اطلاعات منو…</p>}
          {adapter && loadError && <div className="feedback-state error-state" role="alert"><p>{loadError}</p><Button variant="filled" onClick={() => void reload()}>تلاش دوباره</Button></div>}
          {adapter && actionError && <p className="inline-error" role="alert">{actionError}</p>}
          {adapter && notice && <p className="inline-success" role="status">{notice}</p>}
          {adapter && !loading && !loadError && menu && <>
            <div className="toolbar">
              <Button variant="filled" disabled={busy} onClick={() => openCategoryForm()}>افزودن دسته‌بندی</Button>
              {categoryFormOpen && <form className="editor-form" onSubmit={submitCategory}>
                <h3>{editingCategoryId ? "ویرایش دسته‌بندی" : "دسته‌بندی جدید"}</h3>
                <label>نام دسته‌بندی<input autoFocus value={categoryTitle} onChange={event => setCategoryTitle(event.target.value)} maxLength={120} /></label>
                <div className="form-actions"><Button variant="filled" disabled={busy} type="submit">ذخیره</Button><Button disabled={busy} onClick={() => setCategoryFormOpen(false)}>انصراف</Button></div>
              </form>}
            </div>
            {itemDraft.categoryId !== "" && <form className="editor-form item-editor" onSubmit={submitItem}>
              <h3>{editingItemId ? "ویرایش آیتم" : "افزودن آیتم"}</h3>
              <label>دسته‌بندی<select value={itemDraft.categoryId} disabled={Boolean(editingItemId)} onChange={event => setItemDraft({...itemDraft,categoryId:event.target.value})}>{activeCategories.map(category => <option key={category.id} value={category.id}>{category.title}</option>)}</select></label>
              <label>نام آیتم<input autoFocus value={itemDraft.title} onChange={event => setItemDraft({...itemDraft,title:event.target.value})} maxLength={160} /></label>
              <label>قیمت (تومان)<input inputMode="numeric" value={itemDraft.priceToman} onChange={event => setItemDraft({...itemDraft,priceToman:event.target.value})} /></label>
              <label>توضیحات<textarea rows={2} value={itemDraft.description} onChange={event => setItemDraft({...itemDraft,description:event.target.value})} maxLength={2000} /></label>
              <label>شناسهٔ رسانه (اختیاری)<input value={itemDraft.mediaReference} onChange={event => setItemDraft({...itemDraft,mediaReference:event.target.value})} /></label>
              <label className="check-label"><input type="checkbox" checked={itemDraft.available} onChange={event => setItemDraft({...itemDraft,available:event.target.checked})} /> موجود است</label>
              <div className="form-actions"><Button variant="filled" disabled={busy} type="submit">ذخیره آیتم</Button><Button disabled={busy} onClick={() => {setEditingItemId(null);setItemDraft(emptyItemDraft());}}>انصراف</Button></div>
            </form>}
            {menu.categories.length === 0 && <div className="notice-state"><h3>هنوز دسته‌بندی‌ای ثبت نشده است</h3><p>برای شروع، اولین دسته‌بندی منو را اضافه کنید.</p></div>}
            {menu.categories.length > 0 && <div className="category-list">{orderedCategories.map((category, categoryIndex) => <article className="category-row" key={category.id}>
              <div className="category-heading">
                <div><h3>{category.title}</h3><span className="muted">{category.items.length} آیتم</span></div>
                <div className="row-actions">
                  <span className={category.active ? "state-pill is-active" : "state-pill"}>{category.active ? "فعال" : "غیرفعال"}</span>
                  <Button disabled={busy || categoryIndex === 0} aria-label={"انتقال دسته " + category.title + " به بالا"} onClick={() => moveCategory(category.id, -1)}>بالا</Button>
                  <Button disabled={busy || categoryIndex === orderedCategories.length - 1} aria-label={"انتقال دسته " + category.title + " به پایین"} onClick={() => moveCategory(category.id, 1)}>پایین</Button>
                  <Button disabled={busy || !category.active} onClick={() => openCategoryForm(category.id,category.title)}>ویرایش</Button>
                  <Button variant="filled" disabled={busy} onClick={() => void perform(() => category.active ? adapter.deactivateCategory(category.id) : adapter.activateCategory(category.id), category.active ? "دسته‌بندی غیرفعال شد." : "دسته‌بندی فعال شد.")}>{category.active ? "غیرفعال‌کردن" : "فعال‌کردن"}</Button>
                  {category.active && <Button disabled={busy} onClick={() => openItemForm(category.id)}>افزودن آیتم</Button>}
                </div>
              </div>
              {category.items.length > 0 && <ul className="item-list">{category.items.slice().sort((left, right) => left.sortOrder - right.sortOrder).map((item, itemIndex, orderedItems) => <li className="item-row" key={item.id}>
                <div className="item-copy"><strong>{item.title}</strong>{item.description && <span className="muted">{item.description}</span>}</div>
                <span className="item-price">{item.priceToman.toLocaleString("fa-IR")} تومان</span>
                <div className="item-states"><span className={item.active ? "state-pill is-active" : "state-pill"}>{item.active ? "فعال" : "غیرفعال"}</span><span className={item.available ? "state-pill is-available" : "state-pill"}>{item.available ? "موجود" : "ناموجود"}</span></div>
                <div className="row-actions item-actions">
                  <Button disabled={busy || itemIndex === 0} aria-label={"انتقال " + item.title + " به بالا"} onClick={() => moveItem(category.id, item.id, -1)}>بالا</Button>
                  <Button disabled={busy || itemIndex === orderedItems.length - 1} aria-label={"انتقال " + item.title + " به پایین"} onClick={() => moveItem(category.id, item.id, 1)}>پایین</Button>
                  <Button disabled={busy || !category.active || !item.active} onClick={() => openItemForm(category.id,item)}>ویرایش</Button>
                  <Button variant="filled" disabled={busy || !category.active} onClick={() => void perform(() => item.active ? adapter.deactivateMenuItem(item.id) : adapter.activateMenuItem(item.id), item.active ? "آیتم غیرفعال شد." : "آیتم فعال شد.")}>{item.active ? "غیرفعال‌کردن" : "فعال‌کردن"}</Button>
                  {category.active && item.active && activeCategories.length > 1 && <div className="move-control"><label htmlFor={"move-"+item.id}>انتقال به</label><select id={"move-"+item.id} aria-label={"انتقال "+item.title} value={moveTargets[item.id] ?? ""} onChange={event => setMoveTargets({...moveTargets,[item.id]:event.target.value})}><option value="">انتخاب دسته</option>{activeCategories.filter(target => target.id !== category.id).map(target => <option key={target.id} value={target.id}>{target.title}</option>)}</select><Button disabled={busy || !moveTargets[item.id]} onClick={() => void perform(() => adapter.moveMenuItem(item.id,moveTargets[item.id]),"آیتم جابه‌جا شد.")}>انتقال</Button></div>}
                </div>
              </li>)}</ul>}
            </article>)}</div>}
          </>}
        </section>
        <footer className="page-footer">هستهٔ مشترک MenuMania · مستقل از محیط میزبانی</footer>
      </div>
    </main>
  );
}
