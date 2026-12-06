# Frontend ownership

Source review: December 5, 2026. This records repository boundaries, not verified production traffic or hosting. Human maintainers for each workspace are not assigned in source.

| Surface | Owner in source | Boundary |
| --- | --- | --- |
| Main application, account/settings/admin pages and all sports | `resources/js/app.ts`, `resources/js/pages/`, root `vite.config.ts` | Laravel/Inertia route rendering; root build emits Laravel assets. |
| Standalone NFL board and NFL game page | `frontend/src/router.ts`, `frontend/src/pages/` | Vue Router shell; `/` redirects to `/nfl/predictions`; numeric `/nfl/games/:gameId` reuses the main NFL game component. Other paths use its not-found page. |
| Shared NFL presentation and data | `resources/js/components/nfl/NflMatchupBoard.vue`, `resources/js/pages/NFL/Game.vue`, shared composables, libraries and types | `@` in the standalone workspace resolves to `resources/js`. Extend these shared components instead of copying sport logic into the standalone shell. |
| Navigation, page metadata and layout adapters | `resources/js/platform/`, `frontend/src/platform/`, `frontend/src/AppLayout.vue` | Exact platform aliases replace Inertia dependencies in the standalone build. Keep router and shell behavior in its own adapter. |
| JSON transport and endpoint paths | `resources/js/composables/useApiClient.ts`, `useApiV2Client.ts`, `resources/js/lib/apiV2Routes.ts` | Both workspaces use the same credential, CSRF, protocol/error handling and typed endpoint client. Account context uses `auth.context` and the shared `FrontendContext` contract. |
| Authentication shell | `frontend/src/context.ts`, `frontend/src/pages/Login.vue` | Account context is read through the shared API client. Login, 2FA and logout use existing web session endpoints; do not substitute token-login endpoints. |

## Build and deployment boundaries

Root scripts build the Inertia application with `npm run build` (and `build:ssr` when needed). The separate workspace uses `npm run frontend:typecheck` and `npm run frontend:build`, emitting `frontend/dist`. Both are checked in [CI](../../.github/workflows/tests.yml); a successful build does not establish deployment or active use.

For standalone local development, Vite runs on port 5174. `FRONTEND_DEV_BACKEND` is its development proxy target, not a production build setting. `VITE_API_ORIGIN` configures the shared client; an empty value uses same-origin requests. `VITE_LEGACY_ORIGIN` directs links for pages outside the standalone router to the main application. Configure cross-origin cookies/CORS and static-host history fallback separately before any production rollout. See [local setup](../local-development.md) and [production access](../operations/production-access.md).

The standalone Vite build rejects bundled Inertia and generated Wayfinder routes/actions. Shared code must depend on `@/platform` or portable API paths when consumed there. Do not remove the main NFL page wrapper: it owns the main application's page shell, SEO and banner behavior, while both wrappers already share the matchup board.

## Remaining consolidation gates

1. Identify human owners and actual hosting/traffic before deciding whether either shell should retire. No unused-screen claim follows from route inventory alone.
2. Keep shared sports behavior in the existing libraries/components; extract additional duplication only when both callers and their contracts are known.
3. A screen migration must preserve authentication, tier-limited fields, deep links, loading/error/empty states, accessibility and source metadata. Verify both workspace builds and the affected interaction fixtures.
4. Retire an old route or dependency only after checking queued URLs, bookmarks, other callers, deployment configuration and a reversible rollout. No route or workspace is retired by this cleanup.
