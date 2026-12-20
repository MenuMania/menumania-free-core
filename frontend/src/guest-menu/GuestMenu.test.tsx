import { act, cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import GuestMenu from "./GuestMenu";
import { parseGuestMenuDocument, visibleCategories } from "./types";

afterEach(() => { cleanup(); vi.unstubAllGlobals(); vi.useRealTimers(); });
const fixture = {
  schemaVersion: 1,
  menu: { id: "m1", title: "کافه نمونه", active: true, categories: [
    { id: "hidden", title: "پنهان", active: false, sortOrder: 0, items: [{ id: "hidden-item", title: "نباید باشد", description: null, priceToman: 100, available: true, active: true, sortOrder: 0, imageUrl: null }] },
    { id: "empty", title: "خالی", active: true, sortOrder: 1, items: [{ id: "inactive", title: "غیرفعال", description: null, priceToman: 100, available: true, active: false, sortOrder: 0, imageUrl: null }] },
    { id: "drinks", title: "نوشیدنی", active: true, sortOrder: 2, items: [
      { id: "late", title: "قهوه", description: null, priceToman: 45000, available: false, active: true, sortOrder: 1, imageUrl: null },
      { id: "early", title: "چای", description: "چای تازه", priceToman: 25000, available: true, active: true, sortOrder: 0, imageUrl: null }
    ] }
  ] }
};
const withImage = { ...fixture, menu: { ...fixture.menu, categories: fixture.menu.categories.map(category => ({ ...category, items: category.items.map(item => item.id === "early" ? { ...item, imageUrl: "https://cdn.example.test/tea.webp" } : item) })) } };

describe("guest menu", () => {
  it("validates schema version", () => { expect(parseGuestMenuDocument(fixture).schemaVersion).toBe(1); expect(() => parseGuestMenuDocument({ schemaVersion: 2 })).toThrow(); });
  it("filters inactive content and preserves manual order", () => { const categories = visibleCategories(parseGuestMenuDocument(fixture)); expect(categories.map(item => item.id)).toEqual(["drinks"]); expect(categories[0].items.map(item => item.id)).toEqual(["early", "late"]); });
  it("shows a placeholder when a restored menu references missing media", async () => { vi.stubGlobal("fetch", vi.fn().mockResolvedValue({ ok: true, json: async () => fixture })); render(<GuestMenu />); expect(await screen.findByText("کافه نمونه")).toBeTruthy(); expect(screen.getAllByLabelText("تصویر در دسترس نیست")).toHaveLength(2); });
  it("shows unavailable items without a note field", async () => { vi.stubGlobal("fetch", vi.fn().mockResolvedValue({ ok: true, json: async () => fixture })); render(<GuestMenu />); expect(await screen.findByText("کافه نمونه")).toBeTruthy(); expect(screen.getByText("ناموجود")).toBeTruthy(); expect(screen.getAllByLabelText(/یادداشت این آیتم/)).toHaveLength(1); });
  it("keeps notes in component state and reads only the static file", async () => { const fetchMock = vi.fn().mockResolvedValue({ ok: true, json: async () => fixture }); vi.stubGlobal("fetch", fetchMock); render(<GuestMenu />); const note = await screen.findByLabelText(/یادداشت این آیتم/); fireEvent.change(note, { target: { value: "بدون شکر" } }); expect((note as HTMLTextAreaElement).value).toBe("بدون شکر"); expect(fetchMock).toHaveBeenCalledTimes(1); expect(fetchMock).toHaveBeenCalledWith("/menu.json", { credentials: "omit", cache: "no-cache" }); });
  it("shows static-file errors", async () => { vi.stubGlobal("fetch", vi.fn().mockResolvedValue({ ok: false })); render(<GuestMenu />); expect(await screen.findByRole("alert")).toBeTruthy(); });
  it("hides an inactive menu", async () => { vi.stubGlobal("fetch", vi.fn().mockResolvedValue({ ok: true, json: async () => ({ ...fixture, menu: { ...fixture.menu, active: false } }) })); render(<GuestMenu />); expect(await screen.findByText("این منو در حال حاضر در دسترس نیست.")).toBeTruthy(); expect(screen.queryByText("نوشیدنی")).toBeNull(); });
  it("shows shimmer during initial image loading and removes it after load", async () => { vi.stubGlobal("fetch", vi.fn().mockResolvedValue({ ok: true, json: async () => withImage })); const { container } = render(<GuestMenu />); await screen.findByText("کافه نمونه"); const image = container.querySelector("img")!; expect(container.querySelector(".guest-image-shimmer")).toBeTruthy(); fireEvent.load(image); expect(container.querySelector(".guest-image-shimmer")).toBeNull(); });
  it("uses a placeholder without retrying a permanent 404 image", async () => { const fetchMock = vi.fn().mockImplementation((input: RequestInfo | URL, init?: RequestInit) => init?.method === "HEAD" ? Promise.resolve({ status: 404 }) : Promise.resolve({ ok: true, json: async () => withImage })); vi.stubGlobal("fetch", fetchMock); const { container } = render(<GuestMenu />); await screen.findByText("کافه نمونه"); const image = container.querySelector("img")!; fireEvent.error(image); await waitFor(() => expect(screen.getAllByLabelText("تصویر در دسترس نیست")).toHaveLength(2)); expect(container.querySelector(".guest-image-placeholder svg")).toBeTruthy(); expect(container.querySelector(".guest-image-shimmer")).toBeNull(); expect(fetchMock).toHaveBeenCalledWith("https://cdn.example.test/tea.webp", { method: "HEAD", mode: "cors" }); });
  it.each([405, 429, 503])("retries transient image HTTP status %i and eventually shows the image", async status => { vi.useFakeTimers(); const fetchMock = vi.fn().mockImplementation((input: RequestInfo | URL, init?: RequestInit) => init?.method === "HEAD" ? Promise.resolve({ status }) : Promise.resolve({ ok: true, json: async () => withImage })); vi.stubGlobal("fetch", fetchMock); const { container } = render(<GuestMenu />); await act(async () => { await Promise.resolve(); await Promise.resolve(); }); const image = container.querySelector(".guest-image-frame img"); expect(image).toBeTruthy(); fireEvent.error(image!); await act(async () => { await Promise.resolve(); await Promise.resolve(); }); expect(container.querySelector(".guest-image-shimmer")).toBeTruthy(); await act(async () => { vi.advanceTimersByTime(250); }); expect(container.querySelector(".guest-image-frame img")).toBeTruthy(); });
});
