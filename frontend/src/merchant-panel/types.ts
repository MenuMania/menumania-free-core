/**
 * Transport-neutral projections matching the merchant-facing Core read model.
 * The host adapter is responsible for serializing PHP read models into this shape.
 */
export interface MenuItemSnapshot {
  id: string;
  title: string;
  description: string | null;
  priceToman: number;
  available: boolean;
  active: boolean;
  sortOrder: number;
  mediaReference: string | null;
}

export interface CategorySnapshot {
  id: string;
  title: string;
  sortOrder: number;
  active: boolean;
  items: MenuItemSnapshot[];
}

export interface MenuSnapshot {
  id: string;
  title: string;
  active: boolean;
  categories: CategorySnapshot[];
}
