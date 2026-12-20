import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import App from "./App";
import type { MerchantPanelAdapter } from "./merchant-panel/adapter";
import type { MenuSnapshot } from "./merchant-panel/types";

afterEach(cleanup);

const baseMenu: MenuSnapshot = {
  id:"menu-1", title:"منوی کافه", active:true,
  categories:[{id:"cat-1",title:"نوشیدنی",sortOrder:0,active:true,items:[{
    id:"item-1",title:"چای",description:"گرم",priceToman:25000,
    available:true,active:true,sortOrder:0,mediaReference:null
  }]}]
};

function makeAdapter(overrides: Partial<MerchantPanelAdapter> = {}): MerchantPanelAdapter {
  return {
    getMenu:vi.fn().mockResolvedValue(baseMenu),
    createCategory:vi.fn().mockResolvedValue({id:"cat-2",title:"دسر",sortOrder:1,active:true,items:[]}),
    renameCategory:vi.fn().mockResolvedValue({id:"cat-1",title:"نوشیدنی گرم",sortOrder:0,active:true,items:[]}),
    activateCategory:vi.fn().mockResolvedValue({id:"cat-1",title:"نوشیدنی",sortOrder:0,active:true,items:[]}),
    deactivateCategory:vi.fn().mockResolvedValue({id:"cat-1",title:"نوشیدنی",sortOrder:0,active:false,items:[]}),
    createMenuItem:vi.fn().mockResolvedValue({id:"item-2",title:"قهوه",description:null,priceToman:45000,available:true,active:true,sortOrder:1,mediaReference:null}),
    updateMenuItem:vi.fn().mockResolvedValue({...baseMenu.categories[0].items[0],title:"چای سبز"}),
    moveMenuItem:vi.fn().mockResolvedValue({...baseMenu.categories[0].items[0]}),
    reorderCategories:vi.fn().mockResolvedValue(undefined),
    reorderMenuItemsInCategory:vi.fn().mockResolvedValue(undefined),
    activateMenuItem:vi.fn().mockResolvedValue({...baseMenu.categories[0].items[0],active:true}),
    deactivateMenuItem:vi.fn().mockResolvedValue({...baseMenu.categories[0].items[0],active:false}),
    ...overrides
  };
}

describe("merchant panel workflows", () => {
  it("shows a clear host configuration state without inventing a session or menu", () => {
    render(<App />);
    expect(screen.getByRole("heading",{name:"منوی کافه"})).toBeTruthy();
    expect(screen.getByText("اتصال میزبان هنوز پیکربندی نشده است")).toBeTruthy();
  });

  it("loads the menu and displays active and availability states independently", async () => {
    render(<App adapter={makeAdapter()} />);
    expect(await screen.findByText("چای")).toBeTruthy();
    expect(screen.getByText("موجود")).toBeTruthy();
    expect(screen.getAllByText("فعال").length).toBeGreaterThan(0);
  });

  it("shows loading while the host query is pending", async () => {
    let resolveMenu: (menu: MenuSnapshot) => void = () => undefined;
    const pending = new Promise<MenuSnapshot>(resolve => { resolveMenu = resolve; });
    render(<App adapter={makeAdapter({getMenu:vi.fn(() => pending)})} />);
    expect(screen.getByRole("status").textContent).toContain("در حال دریافت");
    resolveMenu(baseMenu);
    expect(await screen.findByText("چای")).toBeTruthy();
  });

  it("shows a readable query error", async () => {
    render(<App adapter={makeAdapter({getMenu:vi.fn().mockRejectedValue(new Error("offline"))})} />);
    expect(await screen.findByRole("alert")).toBeTruthy();
    expect(screen.getByText(/دریافت اطلاعات منو انجام نشد/)).toBeTruthy();
  });

  it("shows the empty state when the menu has no categories", async () => {
    render(<App adapter={makeAdapter({getMenu:vi.fn().mockResolvedValue({...baseMenu,categories:[]})})} />);
    expect(await screen.findByText("هنوز دسته‌بندی‌ای ثبت نشده است")).toBeTruthy();
  });

  it("creates a category through the adapter", async () => {
    const adapter=makeAdapter(); render(<App adapter={adapter} />);
    await screen.findByText("چای");
    fireEvent.click(screen.getByRole("button",{name:"افزودن دسته‌بندی"}));
    fireEvent.change(screen.getByLabelText("نام دسته‌بندی"),{target:{value:"دسر"}});
    fireEvent.click(screen.getByRole("button",{name:"ذخیره"}));
    await waitFor(()=>expect(adapter.createCategory).toHaveBeenCalledWith("دسر"));
  });

  it("validates a non-negative integer price before calling the adapter", async () => {
    const adapter=makeAdapter(); render(<App adapter={adapter} />);
    await screen.findByText("چای");
    fireEvent.click(screen.getByRole("button",{name:"افزودن آیتم"}));
    fireEvent.change(screen.getByLabelText("نام آیتم"),{target:{value:"قهوه"}});
    fireEvent.change(screen.getByLabelText("قیمت (تومان)"),{target:{value:"-1"}});
    fireEvent.click(screen.getByRole("button",{name:"ذخیره آیتم"}));
    expect(await screen.findByRole("alert")).toBeTruthy();
    expect(adapter.createMenuItem).not.toHaveBeenCalled();
  });

  it("creates a menu item with its independent availability flag", async () => {
    const adapter=makeAdapter(); render(<App adapter={adapter} />);
    await screen.findByText("چای");
    fireEvent.click(screen.getByRole("button",{name:"افزودن آیتم"}));
    fireEvent.change(screen.getByLabelText("نام آیتم"),{target:{value:"قهوه"}});
    fireEvent.change(screen.getByLabelText("قیمت (تومان)"),{target:{value:"45000"}});
    fireEvent.click(screen.getByLabelText("موجود است"));
    fireEvent.click(screen.getByRole("button",{name:"ذخیره آیتم"}));
    await waitFor(()=>expect(adapter.createMenuItem).toHaveBeenCalledWith({categoryId:"cat-1",title:"قهوه",priceToman:45000,description:null,available:false,mediaReference:null}));
  });

  it("reactivates an inactive category through the adapter", async () => {
    const inactiveMenu = {...baseMenu,categories:[{...baseMenu.categories[0],active:false}]};
    const adapter=makeAdapter({getMenu:vi.fn().mockResolvedValue(inactiveMenu)});
    render(<App adapter={adapter} />);
    await screen.findByText("چای");
    fireEvent.click(screen.getByRole("button",{name:"فعال‌کردن"}));
    await waitFor(()=>expect(adapter.activateCategory).toHaveBeenCalledWith("cat-1"));
  });

  it("supports category deactivation through the adapter", async () => {
    const adapter=makeAdapter(); render(<App adapter={adapter} />);
    await screen.findByText("چای");
    fireEvent.click(screen.getAllByRole("button",{name:"غیرفعال‌کردن"})[0]);
    await waitFor(()=>expect(adapter.deactivateCategory).toHaveBeenCalledWith("cat-1"));
  });

  it("edits an item and preserves its availability choice", async () => {
    const adapter=makeAdapter(); render(<App adapter={adapter} />);
    await screen.findByText("چای");
    fireEvent.click(screen.getAllByRole("button",{name:"ویرایش"})[1]);
    fireEvent.change(screen.getByLabelText("نام آیتم"),{target:{value:"چای سبز"}});
    fireEvent.change(screen.getByLabelText("قیمت (تومان)"),{target:{value:"30000"}});
    fireEvent.click(screen.getByRole("button",{name:"ذخیره آیتم"}));
    await waitFor(()=>expect(adapter.updateMenuItem).toHaveBeenCalledWith({
      itemId:"item-1",title:"چای سبز",priceToman:30000,description:"گرم",available:true,mediaReference:null
    }));
  });

  it("saves the cafe-selected category order through the adapter", async () => {
    const second = {id:"cat-2",title:"خوراکی",sortOrder:1,active:true,items:[]};
    const adapter = makeAdapter({getMenu:vi.fn().mockResolvedValue({...baseMenu,categories:[...baseMenu.categories,second]})});
    render(<App adapter={adapter} />);
    await screen.findByText("چای");
    fireEvent.click(screen.getByRole("button",{name:"انتقال دسته نوشیدنی به پایین"}));
    await waitFor(()=>expect(adapter.reorderCategories).toHaveBeenCalledWith(["cat-2","cat-1"]));
  });

  it("saves the cafe-selected item order within its category", async () => {
    const secondItem = {id:"item-2",title:"قهوه",description:null,priceToman:45000,available:true,active:true,sortOrder:1,mediaReference:null};
    const menu = {...baseMenu,categories:[{...baseMenu.categories[0],items:[...baseMenu.categories[0].items,secondItem]}]};
    const adapter = makeAdapter({getMenu:vi.fn().mockResolvedValue(menu)});
    render(<App adapter={adapter} />);
    await screen.findByText("قهوه");
    fireEvent.click(screen.getByRole("button",{name:"انتقال چای به پایین"}));
    await waitFor(()=>expect(adapter.reorderMenuItemsInCategory).toHaveBeenCalledWith("cat-1",["item-2","item-1"]));
  });

  it("moves an item to another active category through the adapter", async () => {
    const second={id:"cat-2",title:"خوراکی",sortOrder:1,active:true,items:[]};
    const adapter=makeAdapter({getMenu:vi.fn().mockResolvedValue({...baseMenu,categories:[...baseMenu.categories,second]})});
    render(<App adapter={adapter} />); await screen.findByText("چای");
    fireEvent.change(screen.getByLabelText("انتقال چای"),{target:{value:"cat-2"}});
    fireEvent.click(screen.getByRole("button",{name:"انتقال"}));
    await waitFor(()=>expect(adapter.moveMenuItem).toHaveBeenCalledWith("item-1","cat-2"));
  });
});
