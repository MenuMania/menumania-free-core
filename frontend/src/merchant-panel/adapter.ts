import type { CategorySnapshot, MenuItemSnapshot, MenuSnapshot } from "./types";

/**
 * Host boundary for the shared merchant panel.
 *
 * Implementations must authenticate and authorize requests on the server/host,
 * scope every operation to the authenticated cafe, and map calls to Core
 * Application services. Browser-side state is never a security boundary.
 */
export interface MerchantPanelAdapter {
  getMenu(): Promise<MenuSnapshot>;
  createCategory(title: string): Promise<CategorySnapshot>;
  renameCategory(categoryId: string, title: string): Promise<CategorySnapshot>;
  activateCategory(categoryId: string): Promise<CategorySnapshot>;
  deactivateCategory(categoryId: string): Promise<CategorySnapshot>;
  createMenuItem(input: {
    categoryId: string;
    title: string;
    priceToman: number;
    description: string | null;
    available: boolean;
    mediaReference: string | null;
  }): Promise<MenuItemSnapshot>;
  updateMenuItem(input: {
    itemId: string;
    title: string;
    priceToman: number;
    description: string | null;
    available: boolean;
    mediaReference: string | null;
  }): Promise<MenuItemSnapshot>;
  moveMenuItem(itemId: string, destinationCategoryId: string): Promise<MenuItemSnapshot>;
  activateMenuItem(itemId: string): Promise<MenuItemSnapshot>;
  deactivateMenuItem(itemId: string): Promise<MenuItemSnapshot>;
}
