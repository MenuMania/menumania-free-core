# Merchant panel frontend

This directory contains the shared cafe merchant-panel UI for MenuMania Core.

## Stack
- React 18 + TypeScript
- Vite for a provider-independent frontend build
- Glisse (MIT) as an installed dependency for Liquid Glass components
- RTL-first layout with responsive and reduced-motion fallbacks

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
