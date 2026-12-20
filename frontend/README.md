# Merchant panel frontend

This directory contains the shared cafe merchant-panel UI for MenuMania Core.

## Stack
- React 18 + TypeScript
- Vite for a provider-independent frontend build
- Glisse (MIT) as an installed dependency for Liquid Glass components
- RTL-first layout with responsive and reduced-motion fallbacks

## Implemented workflows
- Read the current menu and show category/item active state separately from item availability.
- Create and rename categories; activate/deactivate categories.
- Create and edit menu items (title, non-negative integer price in toman, description, availability, opaque media reference).
- Move active menu items between active categories.
- Reorder all categories and the items inside each category using explicit up/down actions; the saved order is the cafe's order and is never replaced by guest-side sorting.
- Activate/deactivate menu items. Core refuses to activate an item while its parent category is inactive.
- Show loading, empty, validation, operation success and error states.

There is no hard-delete action. Media upload/storage is not implemented here; a host may resolve an opaque media reference through its own media adapter.

## Host integration
The UI accepts a `MerchantPanelAdapter` implementation. A host must provide it when integrating the panel. The adapter maps calls to Core Application services and host-owned transport.

The host is responsible for authentication, authorization, cafe scoping, CSRF/session protections, and persistence. None of those controls may rely on browser state. The default development entry intentionally supplies no adapter and displays a clear unconfigured state; it does not fabricate a session, tenant, menu, or backend.

The initial contract exposes the current cafe menu as one `MenuSnapshot`. The current PHP `MenuQueries` API reads one menu by ID; menu discovery and authenticated host context therefore remain responsibilities of the host adapter.

## Commands
```sh
npm install
npm run typecheck
npm test
npm run build
```

No deployment or manual test is implied by these commands.
