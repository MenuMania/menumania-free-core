export interface GuestMenuItem { id:string; title:string; description:string|null; priceToman:number; available:boolean; active:boolean; sortOrder:number; imageUrl:string|null; }
export interface GuestMenuCategory { id:string; title:string; active:boolean; sortOrder:number; items:GuestMenuItem[]; }
export interface GuestMenuDocument { schemaVersion:1; menu:{id:string;title:string;active:boolean;categories:GuestMenuCategory[]}; }
const record=(v:unknown):v is Record<string,unknown>=>typeof v==="object"&&v!==null&&!Array.isArray(v);
const text=(v:unknown):v is string=>typeof v==="string"&&v.trim().length>0;
const optionalText=(v:unknown):v is string|null=>v===null||typeof v==="string";
function item(v:unknown):v is GuestMenuItem { if(!record(v))return false; return text(v.id)&&text(v.title)&&optionalText(v.description)&&Number.isSafeInteger(v.priceToman)&&(v.priceToman as number)>=0&&typeof v.available==="boolean"&&typeof v.active==="boolean"&&Number.isSafeInteger(v.sortOrder)&&(v.sortOrder as number)>=0&&optionalText(v.imageUrl); }
function category(v:unknown):v is GuestMenuCategory { if(!record(v))return false; return text(v.id)&&text(v.title)&&typeof v.active==="boolean"&&Number.isSafeInteger(v.sortOrder)&&(v.sortOrder as number)>=0&&Array.isArray(v.items)&&v.items.every(item); }
export function parseGuestMenuDocument(v:unknown):GuestMenuDocument { if(!record(v)||v.schemaVersion!==1||!record(v.menu))throw new Error("ساختار فایل منو معتبر نیست."); const m=v.menu; if(!text(m.id)||!text(m.title)||typeof m.active!=="boolean"||!Array.isArray(m.categories)||!m.categories.every(category))throw new Error("اطلاعات منوی عمومی ناقص یا نامعتبر است."); return v as unknown as GuestMenuDocument; }
export function visibleCategories(doc:GuestMenuDocument):GuestMenuCategory[]{return doc.menu.categories.filter(c=>c.active).map(c=>({...c,items:c.items.filter(i=>i.active).slice().sort((a,b)=>a.sortOrder-b.sortOrder)})).filter(c=>c.items.length>0).sort((a,b)=>a.sortOrder-b.sortOrder);}
