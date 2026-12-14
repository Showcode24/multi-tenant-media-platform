# Frontend Source Code Verification Report: XTREME CABLE Master Console

| | |
|---|---|
| **Audit date** | 2026-12-12 |
| **Scope** | `resources/js/`, `resources/views/`, `public/build/`, `build/`, `vite.config.js`, `package*.json`. The backend was read only to document API contracts |
| **Method** | Read-only. Every line of `resources/js/main.jsx` was read. The frontend was rebuilt into a temporary folder **outside** the project (build output and cache redirected); no project file was modified. No server, database or live website was contacted |
| **Secrets** | Not reproduced. Locations only |

**Evidence labels used throughout:**
- **[VERIFIED]**: confirmed directly from files or from a command run during this audit.
- **[INFERRED]**: a reasonable conclusion from the code, not tested at runtime.
- **[UNCONFIRMED]**: cannot be established from the material available.

---

## 1. Executive Summary

The frontend is a **single-page React 19 app contained in one file**, `resources/js/main.jsx` (2,302 lines). It is served by Laravel through `resources/views/welcome.blade.php` and built with Vite 8.

**Key findings:**

1. **[VERIFIED] The source produces the compiled frontend byte for byte.** Rebuilding `main.jsx` with the locked dependencies gave files identical to `public/build/` (same MD5 for JS, CSS, logo and manifest). The source and the build in this folder are therefore the same version.
2. **[VERIFIED] That build was packaged for deployment.** `scratch/deploy_update.zip` (internal timestamp 2026-11-10 23:01) contains the identical bundle. `scratch/deploy_to_hostinger_now.py` uploads that zip to a Hostinger account.
3. **[UNCONFIRMED] Whether the live website runs this build.** No live URL was supplied and the live site was not accessed. **The live comparison (Phase 2) has not been done.** There is also evidence of at least one other build (`main-BKM1az-T.js`, referenced by `scratch/upload_build_now.py`) that is **not in this folder**.
4. **[VERIFIED] Most screens are wired to real API calls.** The exceptions:
   - **Billing** calls Stripe endpoints that do not exist in this backend.
   - **Support** submission calls a missing endpoint.
   - **API & Integrations** crashes the whole app when opened, because the `Mail` icon is used but never imported (`main.jsx:1152`). The crash is present in the shipped bundle too.
   - Several dashboard and monitoring widgets show static text or values the backend never supplies.
5. **[VERIFIED] There is no mock data or localStorage in the frontend.** However, the backend's `/api/bootstrap` **inserts demo packages, categories, content and reseller accounts into the database** when tables are empty, and it silently reassigns subscribers (`DashboardController::bootstrap`).
6. **There are security concerns in the UI.** Subscriber passwords are displayed in plaintext, are searchable, and are included in CSV exports.

**Verdicts:**
- **Verification: C. FRONTEND NOT VERIFIED.** The source is internally proven against the build, but there is no evidence yet that this build is what the live website serves. A single check would settle it (see section 9).
- **Backend-integration readiness: READY WITH FIXES.**

---

## 2. Project Structure and Technology Stack

| Item | Finding | Evidence |
|---|---|---|
| Framework | **React 19.3.0** (`react`, `react-dom`), JavaScript/JSX, **no TypeScript** | `package-lock.json`; `main.jsx:1-2` |
| Build | **Vite 8.3.0**, `@vitejs/plugin-react` 6.x, `laravel-vite-plugin` 3.2.0, `@tailwindcss/vite` / **Tailwind 4.3.3** | `package.json`, `vite.config.js` |
| Icons | `lucide-react` 1.45.0 | `main.jsx:3-62` |
| Entry point | `resources/views/welcome.blade.php` → `@vite('resources/js/main.jsx')` → `createRoot(#root).render(<App/>)` | `welcome.blade.php`; `main.jsx:2302` |
| Served by | Laravel `Route::fallback` and `/login` both return the `welcome` view | `routes/web.php:107-113` |
| Styling | `resources/js/styles.css` (custom CSS, 2 breakpoints) plus **130 inline `style={{}}` objects**. `resources/css/app.css` (Tailwind) is **not imported** by `main.jsx` | `main.jsx:63`; `styles.css:986,1009` |
| Routing | **No router library.** Pages are switched with React state (`activePage`, `main.jsx:211`). URLs never change, so there are no deep links, browser Back/Forward doesn't work, and a refresh always returns to Dashboard | `main.jsx:323-329` |
| State management | **No library.** All state lives in `App` via `useState`. One global `data` object is loaded from `/api/bootstrap` and **fully reloaded after every change** | `main.jsx:204-284, 340-372` |
| HTTP client | Native `fetch`, wrapped in `apiRequest()`: `credentials:'include'`, JSON headers, throws `payload.message` on non-2xx | `main.jsx:68-77` |
| Authentication | Laravel **session cookie**. There is no token storage. `GET /api/session` on load, `POST /api/login`, `POST /api/logout`. Role is read from `currentUser.role === 'Reseller'` | `main.jsx:238-250, 286-304, 331-334` |
| Environment variables | **None used by the frontend.** No `import.meta.env` usage. `VITE_APP_NAME` is defined in `.env` but unused | grep of `main.jsx` |
| Third-party services in the frontend | Stripe (indirectly, via `/api/billing/stripe/*` backend proxy endpoints) | `main.jsx:1332-1343` |
| Tests / lint | **No JS tests, no ESLint or Prettier config, no TypeScript** | project root |
| Dev server | `127.0.0.1:5000` (Replit-era config) | `vite.config.js` |

**Shared and reusable components (all defined in `main.jsx`):**
- **Layout:** `App`, `Sidebar`, `NavItem`, `Topbar`.
- **Generic building blocks:** `OperationalPage` (page switcher), `MetricCard`, `QuickAction`, `HealthRow`, `EmptyState`, `EmptyWorkspace`, `GenericWorkspace`, `ManagedList` (generic list), `ActivityList`.
- **All create/edit forms:** `BackendModal` handles every form type.
- **Helpers:** `downloadCsv`, `formatDate*`, `getCategoryTags`.

---

## 3. Complete Frontend Page Inventory

The navigation is defined in `ALL_NAV_GROUPS` (`main.jsx:117-166`) and `utilityItems` (`168-172`). The component that renders each page is chosen in `OperationalPage` (`main.jsx:813`).

| # | Page id → Title | Component | Purpose | Data source | Reseller sees it? |
|---|---|---|---|---|---|
| 1 | Login | `LoginScreen` (568) | Operator/reseller sign-in | `POST /api/login` | n/a |
| 2 | `dashboard` → Dashboard | `Dashboard` (675) | KPIs, quick actions, health, recent activity | bootstrap `summary`, `activity` | Yes (reduced) |
| 3 | `users` → All Users | `UsersView` (1353) | Subscriber table: search, status filter, renew +30d, pause/resume, Xtream/M3U info, copy credentials, edit, delete, CSV | bootstrap `users` | Yes |
| 4 | `user-groups` → User Groups | `ManagedList` | Groups and channel-category access | bootstrap `groups` | Yes (read-only) |
| 5 | `packages` → Packages | `ManagedList` | Subscriber plans (price, days) | bootstrap `packages` | Yes (read-only) |
| 6 | `user-activity` → User Activity | `ActivityPage` (1682) scope=user | Paginated audit log | `GET /api/activity` | Yes |
| 7 | `expiring` → Expiring Users | `ExpiringUsersView` (1121) | Subscribers expiring within 30 days (client-side filter) | bootstrap `users` | No |
| 8 | `resellers` → Reseller Accounts | `ResellerTable` (842) / `EmptyWorkspace` | Reseller CRUD, search, filter, CSV | bootstrap `resellers` | No |
| 9 | `credits` → Credits | `CreditsView` (1107) | Balance, issue/transfer credits, ledger | bootstrap `summary.availableCredits`, `transactions` | Hidden from nav, but reachable through the credit pill and the dashboard card |
| 10 | `transactions` → Transactions | `TransactionList` (1111) | Credit ledger | bootstrap `transactions` | No |
| 11 | `commissions` → Commissions | `CommissionView` (1115) | **Only re-lists "transferred" credit transactions.** No commission logic exists | bootstrap `transactions` | No |
| 12 | `reseller-activity` → Reseller Activity | `ActivityPage` scope=reseller | Audit log | `GET /api/activity` | No |
| 13 | `live-tv` → Live TV | `ContentTable` (850) | Local content items (live): search, category/status filters, status toggle, CRUD, CSV | bootstrap `content` | Yes, but changes return 403 (see 5.3) |
| 14 | `movies` → Movies / VOD | `ContentTable` | Same, filtered `movie` | bootstrap `content` | Yes, same issue |
| 15 | `series` → TV Series | `ContentTable` | Same, filtered `series` | bootstrap `content` | Yes, same issue |
| 16 | `categories` → Categories | `CategoriesView` (980) | Custom categories (CRUD) plus provider catalog categories (read-only, first 100 shown) | bootstrap `categories`, `liveCatalogCategories` | Yes, changes return 403 |
| 17 | `epg` → EPG | `EpgList` (1632) | Manual EPG schedule CRUD | bootstrap `epg` | Yes, changes return 403 |
| 18 | `servers` → Servers | `ServersView` (1140) | Server cards: name, host, "capacity %" | bootstrap `servers` | No |
| 19 | `streams` → Streams | `StreamsView` (1127) | "Active streams" (backend never sends a value), server capacity bars | bootstrap `summary`, `servers`, `sources` | No |
| 20 | `stream-sources` → Stream Sources | `ManagedList` | Upstream source CRUD | bootstrap `sources` | No |
| 21 | `monitoring` → Stream Monitoring | `MonitoringView` (1131) | Event counts plus a trend chart (backend sends an empty trend) | bootstrap `activity`, `activityTrend` | No |
| 22 | `stream-logs` → Stream Logs | `ActivityPage` scope=stream | Audit log of server/source events (not real stream logs) | `GET /api/activity` | No |
| 23 | `analytics` → Analytics | `AnalyticsView` (1144) | Activity bar chart and insight card | bootstrap `activityTrend` (empty) | No |
| 24 | `integrations` → API & Integrations | `IntegrationsView` (1151) | Integration cards | bootstrap `integrations` | No. **Crashes the app** (see 5.1) |
| 25 | `support` → Support | `SupportView` (1322) | Submit request, request history | `POST /api/support` (missing), bootstrap `supportRequests` | Yes |
| 26 | `billing` → Billing | `BillingView` (1327) | Stripe plans, checkout, invoices | `/api/billing/stripe/*` (missing) | Yes |
| 27 | `settings` → Settings | `SettingsView` (1169) | General / Security (timeout, change password) / Notifications | bootstrap `settings`, `PATCH /api/settings`, `POST /api/change-password` | Yes (see 11) |
| 28 | `content` (no nav item) | `ContentTable` | Alias of Live TV | — | — |

**Modals (`BackendModal`, 1768):**
- `credentials_created` / `xtream_info` (line-info card with M3U and EPG links)
- `reseller`, `content`, `user`, `group` (with a channel-category picker), `package`, `server`, `source`, `category`, `epg`
- `change-password`, `issue-credits`, `credits` (transfer)
- `integration`: **has no form defined** (see 5.1)

**Popovers:** notifications (static), profile menu. **Global:** ⌘/Ctrl-K page search (`main.jsx:227-236, 318-321`) and a toast.

---

## 4. Live Website Comparison

**NOT PERFORMED.**

- No live website URL was supplied with this request. The brief says it would be "provided separately", but it was not received.
- The live site was **not** accessed. A production domain appears in the code (`main.jsx:1362,1364` and deploy scripts), but contacting it was not authorised for this task.
- Almost every screen is behind the operator login. A meaningful comparison also needs **a test operator account and a test reseller account** on the live site. No credentials were used.

Accordingly, **no claim is made** that the live site has the same pages, layout, forms or behaviour as this source.

**What the comparison needs** (in order of strength of evidence):
1. **Bundle fingerprint (proof).** Request `https://<live-domain>/build/manifest.json`. Note that on the old shared-hosting layout it may be served from `/build/` at the site root. Also request the JS file it names. A match is proven if the manifest names `assets/main-mDZQhCJ-.js` **and** that file's MD5 is `46c3e8dadc4c58f86bdf9f12db2c35c9`. Any other name, such as `main-BKM1az-T.js`, means the live frontend differs from this source.
2. **Screen-by-screen walkthrough** with test master and reseller logins, using the inventory in section 3: navigation, forms, buttons, tables, mobile view.
3. **Network capture (browser DevTools)** of the live API calls, compared with section 6.

---

## 5. Frontend Functionality Assessment

The handler, validation, loading and error columns are **[VERIFIED]** from code. Whether each feature *works* at runtime is **[INFERRED]** unless stated otherwise, because nothing was run against a backend.

### 5.1 Broken or non-functional features (code-level evidence)

| Feature | Problem | Evidence | Severity |
|---|---|---|---|
| **API & Integrations page** | `icons` object uses `Mail` (`smtp: Mail`), which is **never imported**. Rendering throws `ReferenceError: Mail is not defined`. There is **no error boundary**, so the whole app unmounts (blank screen) until reload | `main.jsx:1152`; import list `3-62`. **[VERIFIED] present in the shipped bundle** (`public/build/assets/main-mDZQhCJ-.js` contains `smtp:Mail` as an unresolved global) | **Critical** |
| Integration "Configure" | Opens `BackendModal` with type `integration`, which has no form fields (falls back to a default form). Submitting falls through to **`POST /api/credits/transfer`** with an empty payload | `main.jsx:422, 1904, 1998, 551` | High |
| Integration "Test" | The `integration-test` handler exists but **no UI element triggers it**. The backend route points at an empty controller | `main.jsx:423-427`; `app/Http/Controllers/IntegrationController.php` | Medium |
| **Billing (Stripe)** | Calls `GET /api/billing/stripe/{status,catalog,invoices}` and `POST …/checkout`. **No such routes exist.** **[INFERRED]** The GETs hit Laravel's GET fallback, which returns HTML with status 200. `apiRequest` swallows the JSON parse error and returns `{}`, so the page silently shows "Stripe billing is not connected" | `main.jsx:1332-1343`; `routes/api.php` (absent); `routes/web.php:111` | High (feature absent) |
| **Support submit** | `POST /api/support`: no route. **[INFERRED]** returns 405 and an error toast. History reads `supportRequests` from bootstrap, which is always empty for resellers | `main.jsx:421`; `routes/api.php` | Medium |
| Settings display | The backend returns the `ConsoleSetting` model in **snake_case** (`console_name`, `operational_alerts`, …). The frontend reads **camelCase** (`settings.consoleName`, …), so fields load blank or unchecked after the first render. Saving still works because the backend accepts camelCase | `main.jsx:1171,1178`; `app/Models/ConsoleSetting.php` (no accessors); `DashboardController::updateSettings` | Medium |
| EPG edit | The edit form reads `item.startsAt` / `item.endsAt`, but the backend returns `starts_at` / `ends_at`. Date fields open blank and validation forces re-entry | `main.jsx:1952-1953, 2031` | Low |
| Reseller edit | The form posts the whole reseller object back, including `userCount` (from `withCount`). `ResellerController::update` passes `$request->all()` to `update()`. **[INFERRED]** This produces an "unknown column" SQL error | `main.jsx:540, 1905`; `ResellerController.php:60,70` | High (needs runtime test) |
| Content / Category / EPG actions for resellers | The "Add channel / movie / series / category / schedule" buttons and the edit/delete/toggle controls are shown to resellers. The backend restricts them to the master operator, so they return **403** | `main.jsx:749, 813`; `routes/api.php` (`EnsureMasterAdmin` group) | Medium |
| "Remember this device" | Checkbox not bound to state and not sent to the backend | `main.jsx:597` | Low |
| "Need help signing in?" | Only shows a toast; no reset flow | `main.jsx:449` | Low |
| Streams / Monitoring / Analytics charts | Depend on `summary.activeStreams` and `activityTrend`. The backend **never sends `activeStreams`** and sends `activityTrend = []`. These widgets always show 0 or "no data" | `main.jsx:687,1128,1137,1148`; `DashboardController.php` (`$activityTrend = [];`, `summary` keys) | Medium (visual only) |
| Commissions | No commission model. It just re-lists transferred credits | `main.jsx:1115-1118` | Low (business gap) |
| "Issued this month" | Sums **all** issued credits, not only this month's | `main.jsx:1108` | Low |

### 5.2 Features with working handlers wired to existing backend routes ([VERIFIED] wiring; runtime [INFERRED])

- **Login, session restore, logout.** Login has an error message display; session restore has a loading screen (`AuthLoadingScreen`) and an error screen with Retry (`DataErrorScreen`).
- **Subscribers:**
  - create (optional auto-generated password, shown once in the `credentials_created` modal), edit, delete (with confirm)
  - pause/resume toggle, +30-day renew (confirm, credit deduction message)
  - Xtream/M3U info modal, copy credentials, CSV export
  - client-side search and a cycling status filter
- **Resellers:** create and delete. Edit is at risk (see 5.1). Search, status filter and CSV work.
- **Packages and groups:** create, edit and delete for the master operator. The group form has a channel-category picker with presets and tabs.
- **Content, categories, servers, sources and EPG:** create, edit, delete and status toggle for the master operator.
- **Credits:** issue to the master balance; transfer to a reseller.
- **Activity pages:** server-side pagination, search, event-type filter, date range, refresh, plus loading, error and empty states.
- **Settings:** save, and change password (client-side validation: required fields, minimum 6 characters, confirmation must match).

### 5.3 Cross-cutting behaviour ([VERIFIED])

| Aspect | Finding |
|---|---|
| Form validation | Client-side presence checks only (`main.jsx:2010-2033`). No length or format rules except for passwords (min 6) and `type="email"`/`type="number"` attributes. Server errors are shown through toasts |
| Loading states | Global (`AuthLoadingScreen`), Activity page, Billing. **Mutations have no busy state**, so double-submitting is possible |
| Error states | Global data-error screen, Activity error with retry, toasts. **No React error boundary** |
| Search / filter | All client-side over the full bootstrap payload, except Activity, which is server-side |
| Pagination | **Only Activity.** Users, content, resellers and transactions render every row. Categories are truncated to 100 client-side |
| Modals / dropdowns | Implemented with state. Backdrop click closes. **No Escape-key handling and no focus trap.** The "status filter" buttons cycle on click rather than opening a dropdown |
| Navigation | All nav items resolve to a component. Unknown ids fall to `GenericWorkspace` |
| Responsiveness | Mobile sidebar overlay and hamburger (`main.jsx:620,652`), breakpoints at 900px and 600px (`styles.css:986,1009`), tables in scroll wrappers. **[UNCONFIRMED] visually, because nothing was rendered in a browser** |

---

## 6. API Dependency Audit

### 6.1 Global findings ([VERIFIED])

- **No hardcoded API host.** All calls use relative `/api/...` paths, so the frontend works on any domain that serves the backend at the same origin.
- **Authentication:**
  - The frontend sends the session cookie (`credentials:'include'`) and no other auth headers. That is correct for Laravel session auth.
  - No CSRF token is sent. The backend **exempts `api/*` from CSRF** (`bootstrap/app.php:17`) and relies on the default `SameSite=lax` session cookie (`config/session.php:202`). A rebuilt backend must keep same-origin cookie auth with CSRF exemption, or the frontend must add an `X-XSRF-TOKEN` header.
- **Response handling:**
  - `apiRequest` treats a non-JSON response as `{}`. A missing GET route therefore looks like an **empty success** (because of the HTML fallback route).
  - Error text is read from `payload.message`.
- **`apiRequest` header bug:** `...options` is spread *after* `headers`, so any caller passing `headers` replaces the merged defaults (`main.jsx:69-73`). It is harmless today because the only caller re-adds them (`1195-1197`).
- **Older backend:** `.agents/memory/console-persistence.md` and `stripe-connector-runtime.md` describe an earlier **Express/PostgreSQL backend on Replit with a Stripe connector**. The Stripe billing UI belongs to that backend and was never ported to Laravel.
- **Hardcoded non-API URLs:**
  - `https://xtremetelevisiontv.com` in the "copy credentials" text (`main.jsx:1362,1364`).
  - In contrast, the Xtream info modal uses `window.location.origin` (`1772-1775`). The two are inconsistent after a domain change.

### 6.2 API requirements table (blueprint for the backend)

"Auth" key: **S** = any signed-in session (master or reseller); **M** = master operator only (current Laravel enforcement). "Exists?" refers to the Laravel backend in this folder.

| # | Method & path | Used by (`main.jsx` line) | Request | Expected response (as the frontend reads it) | Auth | Exists? |
|---|---|---|---|---|---|---|
| 1 | GET `/api/session` | App mount (239) | — | `{authenticated:bool, user:{id?,name,email,role:'Reseller'|other, credits?,capacity?}}` | none | ✅ `AuthController::session` |
| 2 | POST `/api/login` | LoginScreen (288) | `{username,password}` | 2xx `{user}`; error `{message}` (401/403/422) | none | ✅ |
| 3 | POST `/api/logout` | Topbar/Sidebar (332) | — | any | S | ✅ |
| 4 | GET `/api/bootstrap?t=` | refreshData (256), after every change | — | `{settings, users[], groups[], packages[], resellers[], content[], servers[], sources[], categories[], liveCatalogCategories[], epg[], transactions[], activity[], activityTrend[], integrations[], invoices[], supportRequests[], summary:{activeSubscribers, liveChannels, activeStreams, resellerAccounts, operationalServers, totalServers, activeSources, healthPercent, availableCredits}}`. Field shapes: see 6.3 | S (reseller-scoped) | ✅ with gaps: no `activeStreams`, empty `activityTrend`, snake_case `settings`. **Also writes demo data** (section 7) |
| 5 | GET `/api/activity` | ActivityPage (1704) | `scope=user|reseller|stream|all, page, pageSize, q?, eventType?, from?, to?` | `{items[], total, page, pageSize, hasMore}`; items `{id, event_type|eventType, entity_type|entityType, entity_id, message, created_at}` | S | ✅ (**not reseller-scoped**: resellers see all events) |
| 6 | PATCH `/api/settings` | SettingsView (420) | `{consoleName, timezone, operationalAlerts, sessionTimeoutMinutes, emailNotifications, incidentAlerts}` | any 2xx | S (**should be M**) | ✅ |
| 7 | POST `/api/change-password` | Settings (1195), modal (537) | `{current_password,new_password,confirm_password}` | `{message}` | S | ✅ |
| 8 | POST `/api/users` | modal (543) | `{name, username, phone, status, expiresAt/expires_at, maxConnections(1-6), packageId/package_id, groupId/group_id, resellerId/reseller_id, password?}` | `{item, generated_password?}` | S | ✅ |
| 9 | PATCH `/api/users/{id}` | edit (540), pause toggle (405) | same fields as #8, plus `renew30?`; or `{status}` | `{item}` | S (own subs only for resellers) | ✅ |
| 10 | DELETE `/api/users/{id}` | (429) | — | 204 | S | ✅ |
| 11 | POST `/api/users/{id}/renew` | (396) | `{days:30}` | `{item, availableCredits?}`; 422 `{message}` if credits are insufficient | S | ✅ |
| 12 | POST / PATCH / DELETE `/api/resellers[/{id}]` | (541, 540, 428) | `{name, email, password?, capacity, credits}` | `{item, generated_password?}` | M | ✅ (PATCH at risk, see 5.1) |
| 13 | POST / PATCH / DELETE `/api/content[/{id}]` | (542, 540, 414, 430) | `{name, contentType, category, country, source, streamUrl, logoUrl, status}` | `{item}` | M | ✅ |
| 14 | POST / PATCH / DELETE `/api/groups[/{id}]` | (544, 434) | `{name, description, categories:string[]}` | `{item}` | M | ✅ |
| 15 | POST / PATCH / DELETE `/api/packages[/{id}]` | (545, 435) | `{name, description, durationDays, price}` | `{item}` | M | ✅ |
| 16 | POST / PATCH / DELETE `/api/servers[/{id}]` | (546, 431) | `{name, host, capacity}` | `{item}` | M | ✅ |
| 17 | POST / PATCH / DELETE `/api/sources[/{id}]` | (547, 432) | `{name, url}` | `{item}` | M | ✅ (see the note on `stream_sources.username` in the migration audit) |
| 18 | POST / PATCH / DELETE `/api/categories[/{id}]` | (548, 433) | `{name, description}` | `{item}` | M | ✅ |
| 19 | POST / PATCH / DELETE `/api/epg[/{id}]` | (549, 436) | `{channelName, programName, startsAt, endsAt}` | `{item}` | M | ✅ |
| 20 | POST `/api/credits/issue` | (550) | `{amount}` | any 2xx | M | ✅ |
| 21 | POST `/api/credits/transfer` | (551) | `{resellerId, amount}` | any 2xx | M | ✅ (**no check against the master balance**, `CreditController::transfer`) |
| 22 | POST `/api/support` | (421) | `{subject,message}` | any 2xx | S | ❌ **Missing** |
| 23 | POST `/api/integrations/{id}/test` | (424), not reachable from the UI | `{config}` | `{message}` | M | ⚠️ Route exists, controller method missing |
| 24 | GET `/api/billing/stripe/status` | Billing (1332) | — | `{connected:bool}` | S | ❌ **Missing** |
| 25 | GET `/api/billing/stripe/catalog` | (1332) | — | `{products:[{name, description, prices:[{id, amount(cents), currency, recurring?:{interval}}]}]}` | S | ❌ **Missing** |
| 26 | GET `/api/billing/stripe/invoices` | (1332) | — | `{items:[{id, number, customerEmail, createdAt(unix s), amount(cents), currency, status, hostedUrl}]}` | S | ❌ **Missing** |
| 27 | POST `/api/billing/stripe/checkout` | (1343) | `{priceId,email}` | `{url}` (redirect) | S | ❌ **Missing** |
| 28 | GET `/get.php?username&password&type=m3u_plus&output=ts` | Xtream modal link (1773) | query | M3U file | subscriber credentials | ✅ `XtreamCodeController::getM3u` |
| 29 | GET `/xmltv.php?username&password` | Xtream modal (1774) | query | XMLTV | subscriber credentials | ✅ |

**Backend routes the frontend never calls:** `GET /api/health`, `GET /api/settings`, `GET /api/credits`, every `GET` index route (`/api/users`, `/api/groups`, `/api/packages`, `/api/resellers`, …), `GET /api/integrations`, `PATCH /api/integrations/{id}`. All data arrives through `/api/bootstrap`.

### 6.3 Object shapes the frontend reads ([VERIFIED] from property access)

The frontend often accepts either form, e.g. `a || b`.

- **User (subscriber):** `id, name, username, phone, email, status ('active'|'paused'|'expired'|'disabled'), raw_password|rawPassword|password, maxConnections|max_connections, packageName, groupName, resellerName|reseller.name, resellerId|reseller_id, packageId|package_id, groupId|group_id, expiresAt|expires_at`.
- **Reseller:** `id, name, email, status ('active'|'suspended'), userCount, capacity, credits, created_at|createdAt`.
- **Content:** `id, name, contentType|content_type ('live_tv'|'movie'|'series'), category, country, source, stream_url|streamUrl, logo_url|logoUrl, status ('active'|'disabled')`.
- **Group:** `id, name, description, member_count|memberCount, categories (string[] or JSON string)`.
- **Package:** `id, name, description, price, duration_days|durationDays`.
- **Server:** `id, name, host, capacity (rendered as %), status ('operational'|…)`.
- **Source:** `id, name, url, status`.
- **Category:** `id, name, description, content_count|contentCount`.
- **Catalog category:** `id|category_id, name|category_name, tags?`.
- **EPG:** `id, channel_name|channelName, program_name|programName, starts_at|startsAt, ends_at|endsAt, status`. The edit form reads camelCase only.
- **Transaction:** `id, resellerName, direction ('issued'|'transferred'|'used'), amount, description, created_at|createdAt`.
- **Activity:** see #5.
- **Integration:** `id, slug, name, description, category ('payment'|'platform'|'notifications'), status ('configured'|'disabled'|…)`.
- **Settings:** `consoleName, timezone, operationalAlerts, sessionTimeoutMinutes, emailNotifications, incidentAlerts`. **These must be camelCase.**
- **Support request:** `id, subject, message, status, createdAt`.
- **Invoice (local):** exported as CSV only.

---

## 7. Mock Data and Hardcoded Dependencies

### 7.1 Frontend ([VERIFIED], `resources/js/main.jsx`)

| Item | Lines | Note |
|---|---|---|
| Fake fallback password `'Pass#1234'` shown when a user has no password field | 1360, 1401, 1770 | Displays a **false credential** to operators |
| Production domain hardcoded in the "copy credentials" text and alert | 1362, 1364 | Breaks on a domain change; inconsistent with the modal (1772) |
| Static notifications ("Stream monitoring is ready", "Welcome to your console") | 668 | Not data-driven |
| Sidebar card always says "Operator / Master access", **even for resellers** | 635-636 | Misleading role display |
| "System operational v1.0.0" | 637 | Static |
| "Good morning, Operator" greeting | 679 | Static: ignores the time of day and the user's name |
| "API gateway: Online" | 694 | Always "Online" |
| Category tagging by keyword lists (US / Sports / Canada / UK / Latino) | 1756-1766; tabs 1037-1045, 2217-2224 | Business heuristics live in the UI |
| Default category list, country list, 3-option timezone list, default timezone `Asia/Karachi` | 2098, 2103, 1230, 1171 | Hardcoded options |
| Credit pricing rule (devices × months, 1–6 devices) | 392-398, 2141-2172 | **Business rule duplicated in UI and backend** |
| Server "capacity" shown as a percentage | 1128, 1141 | Semantics unclear: the DB default is 100 |
| **No** localStorage or sessionStorage, **no** mock auth, **no** dummy record arrays | grep: 0 occurrences | All tables render API data |
| Role check | 304-314 | UI-only nav filtering. The server enforces master-only changes (`EnsureMasterAdmin`) but **not** page visibility |

### 7.2 Backend behaviour that shows up as mock data in the UI ([VERIFIED], `app/Http/Controllers/DashboardController.php::bootstrap`)

- **Demo packages** are inserted if none exist: "TV/Movie & On Demand", "Sports & Entertainment", "Basic Cable" (≈ lines 43-47).
- **7 demo categories** are inserted if none exist (≈ 49-57).
- **Demo content items** are inserted if none exist. These include channels such as "ESPN HD" and "HBO East HD" and films such as "Inception (2010)" and "Dune: Part Two (2024)" (≈ 59-81).
- **Two fictitious reseller accounts**, "Apex Stream Partners" (1,500 credits) and "Nova Media Group" (650 credits), are inserted if none exist (≈ 87-91).
- **Subscribers are silently changed on every bootstrap.** Any subscriber without a reseller, package or expiry is assigned a reseller round-robin, the default package and a new expiry date (≈ 95-120). This **changes real business data whenever anyone opens the console.**
- `activityTrend` is always `[]`, and `summary.activeStreams` is never set.
- Plaintext subscriber passwords are copied into `password` for the UI (`$sub->password = $sub->raw_password`).
- `database/seeders/DatabaseSeeder.php` seeds demo stream sources, including one real provider URL (credentials embedded; value not reproduced).

### 7.3 Hardcoded IPTV provider information

- **None in the frontend.**
- In the backend the upstream provider host and account are hardcoded in `XtreamCodeController::getUpstreamConfig()` (lines 123-125) and in the seeder. The values are not reproduced here.

---

## 8. Code Quality and Build Assessment

### 8.1 Commands run ([VERIFIED])

| Command | Result |
|---|---|
| `node node_modules/vite/bin/vite.js build --config <temp config outside project>` (outDir and cacheDir redirected to a temporary folder; no install) | **Success**, 1,862 modules, ~12 s. Output `main-mDZQhCJ-.js` 370.51 kB (104.47 kB gzip), `main-Ce8FhuVB.css` 43.16 kB. **No build errors or warnings** apart from plugin timing info |
| MD5 comparison of rebuilt output with `public/build/` | **Identical** (JS `46c3e8da…`, CSS `10e35f9c…`, manifest `2f849aff…`, logo `e9f10a7b…`) |
| Post-build check that the project is unchanged | `public/build` timestamps unchanged; no `public/hot`; no `node_modules/.vite`; no project files newer than the build |
| JS tests | **None exist** |
| PHP tests (`php artisan test`) | **Not run**: PHP is not installed on this machine, and installing it was out of scope. The last *recorded* run (`.phpunit.result.cache`, date unknown) shows **14 of 37 tests failed or errored**. That includes reseller login, the player API, the M3U playlist, and reseller sandboxing |
| Node version used | v22.13.0 |

A clean build does **not** prove runtime correctness. Vite does not flag undefined globals such as `Mail`.

### 8.2 Static findings ([VERIFIED] by reading and scripted checks)

| Area | Finding | Location |
|---|---|---|
| Runtime error | `Mail` is used but not imported, so the Integrations page crashes the whole app | 1152 |
| Error resilience | No React error boundary anywhere | whole file |
| Hooks rule | `BackendModal` returns early (1769) before calling `useState`/`useMemo` (1955-1983). This breaks the Rules of Hooks. It is currently masked because each modal type remounts through `key` (519) | 1769-1983 |
| Unused code | Unused icon imports: `CircleUserRound`, `ListFilter`, `SlidersHorizontal`, `Upload`. `UsersView` receives `packages`/`groups` but ignores them. `resources/css/app.css` (Tailwind) is not imported, yet the Tailwind plugin runs | 3-62, 1353 |
| Structure | One 2,302-line file. 130 inline style objects. Repeated tab-button styling (755-810) | — |
| Routing | No URL routing, deep links or history | 211, 323 |
| Performance | Full `/api/bootstrap` (all users, content and transactions) reloaded after **every** change. Tables are not paginated; this becomes a problem with thousands of subscribers | 340-372 |
| UX | `alert()` used 5 times, `confirm()` 10 times. No busy state on submits. Clipboard calls have no error handling and need HTTPS | 1364, 1802… |
| Dates | Expiry and EPG dates use `toISOString().slice(...)`, which is UTC and can shift the date by a day in non-UTC timezones | 1881, 1932-1936, 1952 |
| Accessibility | Clickable `<div>`s (`MetricCard` 703, category chips 2261) are not keyboard-reachable. Many icon-only buttons rely on `title` rather than `aria-label` (29 `aria-label`s in total). Modals have no Esc handler, focus trap or `role="dialog"`. The category checkbox has a no-op `onChange` (2277) | as listed |
| Responsive | Breakpoints exist (900 / 600 px) and a mobile nav exists. **[UNCONFIRMED] visually** | `styles.css:986,1009` |

### 8.3 Frontend security issues ([VERIFIED])

1. **Plaintext subscriber passwords are rendered** in two columns, are searchable ("Search users, phones or passwords"), and are copied to the clipboard (1356, 1372, 1401-1419). The backend deliberately sends them (section 7.2).
2. **CSV export dumps every field of every object**, including `raw_password` and `password`. There is also no protection against spreadsheet-formula injection (`downloadCsv`, 106-115; used at 1378, 847, 893).
3. **Subscriber credentials are embedded in M3U and EPG URLs** (1773-1774). This is inherent to the Xtream Codes protocol, so it is acceptable, but those links are effectively passwords.
4. **Resellers can open the master Settings page.** The backend allows them to `PATCH /api/settings`, which changes global console settings, because the route is outside the master-only middleware.
5. No secrets, API keys or provider credentials are present in the frontend source or the bundle. **[VERIFIED]** by grep for the provider host and key patterns.

---

## 9. Source Code and Deployment Version Verification

| Evidence | Finding | Status |
|---|---|---|
| Git history / branches / tags | **No `.git` directory.** `run_vps_deploy.py` and `safe_deploy_vps.py` run `git pull origin main` on a VPS, so a remote repository exists but was not supplied | No history available |
| Source ↔ build | Rebuilding `main.jsx` reproduces `public/build/` **byte for byte** | **[VERIFIED]** |
| Build ↔ deploy package | `scratch/deploy_update.zip` (entries dated 2026-11-10 23:01) contains the identical manifest and bundle (same MD5s). Its `app/`, `routes/` and `database/` files also equal the working tree | **[VERIFIED]** |
| Deploy package ↔ server | `scratch/deploy_to_hostinger_now.py` uploads `deploy_update.zip` to a Hostinger account's `public_html` and unzips it. Whether it ran successfully is unknown | **[INFERRED]** it was deployed to Hostinger; outcome **[UNCONFIRMED]** |
| Older builds in the folder | `build/assets/main-BQUyIPes.js` and `main-s9SYLJsI.js` (root `build/`, which was copied by the `/fix_build_assets` route), and `main-B0bOrZOI.js` inside `scratch/deploy_bundle.zip` (dated 2026-10-03). All differ from the current bundle and lack strings present in it (e.g. `Categories & Bouquets` is absent from `s9SYLJsI`; `Change password` is absent from `B0bOrZOI`). The current build is the most feature-complete of the four | **[VERIFIED]** |
| **A build that is not in this folder** | `scratch/upload_build_now.py` uploads `public/build/assets/main-BKM1az-T.js` and `main-MaL-qt32.css`. **Neither file exists here.** At some point another frontend build was produced and uploaded (to GoDaddy, according to that script). Its source may differ and is not available | **[VERIFIED] it existed; contents [UNCONFIRMED]** |
| Multiple hosting targets | Scripts deploy to Hostinger (two accounts), GoDaddy and a VPS (see the migration audit). Which one serves the live domain is unknown | **[UNCONFIRMED]** |
| Version info | UI hardcodes `v1.0.0` (637); `package.json` has no version | Not useful |
| File timestamps | All files carry the extraction date (2026-12-11), so they are unusable for ordering | — |

**Conclusion:** the folder's source is a faithful match to the build that was packaged for Hostinger on or after 2026-11-10. **Nothing establishes that this build is what the live site serves now.** A newer or different build (`main-BKM1az-T.js`, or later hotfixes) may be live.

**Evidence needed for an exact match:**
1. The live `/build/manifest.json` and the JS file it references, with an MD5 comparison. This is **conclusive on its own**, needs no login, and takes a few minutes.
2. A read-only file listing or download of the live document root's `build/` and `public/build/` directories, with the account holder's authorisation.
3. The git repository behind `origin main` (log, tags, the commit that produced the live build).
4. A screen walkthrough with test master and reseller accounts (section 4).

---

## 10. Backend Rebuild Requirements

These modules are derived only from what the frontend actually calls or reads.

| Module | Backend must provide | Frontend screens depending on it |
|---|---|---|
| **1. Authentication and session** | Cookie session at the same origin. `GET /api/session`, `POST /api/login` (username or email for operators; name or email for resellers), `POST /api/logout`, `POST /api/change-password` (operator and reseller). Error bodies as `{message}` with 401/403/422 | Login, app shell, Settings → Security, Change-password modal |
| **2. Roles and permissions** | Two roles: master operator and reseller (`role:'Reseller'`). Server-side scoping: resellers see and modify only their own subscribers and transactions; master-only changes for resellers, content, groups, packages, servers, sources, categories, EPG and credits. **Also scope activity and settings**, which are unscoped today | All pages. Nav filter `main.jsx:304-314` |
| **3. Bootstrap aggregate** | One `GET /api/bootstrap` with every collection and the `summary` block exactly as in 6.2 #4, camelCase where noted in 6.3. **Without the demo-data inserts and the subscriber reassignment** | Every page (single data source) |
| **4. Dashboard statistics** | `summary.activeSubscribers, liveChannels, resellerAccounts, totalServers, operationalServers, healthPercent, activeSources, availableCredits`. **New:** `activeStreams` (needs connection tracking) and `activityTrend[{date,total,streamEvents}]` (7-day aggregation) | Dashboard, Streams, Monitoring, Analytics |
| **5. Subscriber management** | CRUD with fields per 6.3; unique username; optional generated password returned once; status values `active / paused / expired / disabled`; `maxConnections` 1–6; package-driven expiry; `POST /users/{id}/renew` with credit deduction (devices × months) and the 422 insufficient-credit message | All Users, Expiring Users, Add/Edit Subscriber, Xtream info modal |
| **6. Reseller management** | CRUD with `capacity`, starting `credits`, optional generated password, `status active/suspended`, `userCount` | Reseller Accounts, Dashboard |
| **7. Packages and groups** | Package CRUD (`name, description, durationDays, price`); group CRUD with `categories:string[]` (provider category ids) and `member_count` | Packages, User Groups, Subscriber form |
| **8. Credits / transactions** | Issue (master balance), transfer (master to reseller, **with a balance check**), ledger rows `{resellerName, direction, amount, description, created_at}`, `availableCredits` per role | Credits, Transactions, Commissions, top-bar credit pill |
| **9. Content and catalog** | Content CRUD (`live_tv/movie/series`, `streamUrl`, `logoUrl`, `status`), custom categories CRUD, provider catalog categories (`liveCatalogCategories` with `id,name,tags?`), EPG CRUD | Live TV, Movies, Series, Categories, EPG, Group category picker |
| **10. IPTV provider integration and streaming** | The Xtream-compatible endpoints `get.php` and `xmltv.php` (linked from the UI), plus `player_api.php` and the stream relays used by subscriber apps. Configurable upstream sources (`sources` CRUD must actually drive the upstream) | Xtream info modal, Stream Sources |
| **11. Infrastructure records** | Server CRUD (`name, host, capacity, status`). **[Clarify]** whether servers are real delivery nodes or just labels | Servers, Streams, Dashboard health |
| **12. Activity / audit log** | Write events on every change (`event_type` such as `user.*`, `reseller.*`, `credits.*`, `server.*`, `source.*`). `GET /api/activity` with scope, search, type, date range and pagination | User/Reseller Activity, Stream Logs, Monitoring, Dashboard |
| **13. Settings** | Persist and return `{consoleName, timezone, operationalAlerts, sessionTimeoutMinutes, emailNotifications, incidentAlerts}` in camelCase. **[Clarify]** whether `sessionTimeoutMinutes` should actually expire sessions (currently stored only) | Settings |
| **14. Support** | `POST /api/support {subject,message}`, plus `supportRequests[]` in bootstrap. **[Clarify]** who receives requests (email, ticketing) | Support |
| **15. Integrations** | List `{id, slug, name, description, category, status}`; configure; test. **[Clarify]** which integrations are real (the UI anticipates stripe, paypal, jazzcash, easypaisa, xtream-api, webhooks, data-export, smtp, telegram, per `main.jsx:1152`) | API & Integrations |
| **16. Billing (Stripe)** | `GET status / catalog / invoices`, `POST checkout → {url}`, with amounts in cents and invoice `createdAt` in unix seconds. **[Clarify]** who pays whom (operator subscription vs subscriber payments) | Billing |

**Business questions to clarify before the rebuild:**
1. **Credits:**
   - Is "1 credit per device per 30 days" the official pricing rule?
   - Should the master balance be enforced on transfer?
   - What do "commissions" mean?
2. **Billing:** is Stripe billing wanted at all? If so, for what? JazzCash and EasyPaisa appear in the UI's icon map.
3. **Reseller visibility:**
   - Should resellers see the content, category and EPG pages (currently visible but read-only via 403s), as well as Settings, Billing and Support?
4. **Subscriber passwords:** must they stay retrievable in plaintext? The Xtream protocol needs the subscriber to know the password, but the panel does not need to display it.
5. **Connection limits:** should `maxConnections` be enforced (needs active-stream tracking, which would also power `activeStreams`)?
6. **Data model:** should content items in the panel be a curated local catalog, or a mirror of the provider catalog?

---

## 11. Critical Issues and Risks

| # | Issue | Impact | Evidence |
|---|---|---|---|
| 1 | **Live version unverified**, and a build not in this folder (`main-BKM1az-T.js`) is known to have existed | Possibly reusing the wrong frontend version | Section 9 |
| 2 | **Integrations page crashes the app** (`Mail` undefined) | Blank screen for any operator who clicks it | `main.jsx:1152`; bundle |
| 3 | **Backend writes demo data and reassigns subscribers on every console load** | Fake resellers and content in production; silent changes to customer records | `DashboardController::bootstrap` |
| 4 | **Plaintext subscriber passwords shown, searchable and exported to CSV** | Credential exposure through screens, screenshots and spreadsheets | 1356-1419, 106-115 |
| 5 | **Billing and Support features have no backend**; Integrations backend is empty | Visible features that do nothing | 6.2 #22-27 |
| 6 | Settings/EPG field-name mismatch; reseller edit likely failing; integration "Configure" posts to credits transfer | Data-entry bugs | 5.1 |
| 7 | Resellers can change global settings and see the full activity log | Privilege leak | `routes/api.php`, `DashboardController::activity` |
| 8 | No pagination, and the full payload is reloaded after every change | Slow console at scale | 340-372 |
| 9 | No git history, tests or lint; 14 of 37 recorded backend tests failing | Low change safety | Section 8 |

---

## 12. Recommended Next Steps

1. **Settle the version question (minutes, no login needed).** Fetch the live `/build/manifest.json` and its JS file and compare with MD5 `46c3e8dadc4c58f86bdf9f12db2c35c9`.
   - If they match, this source is the live frontend (upgrades to verdict A, subject to step 2).
   - If they don't match, obtain the source for the live build from the previous developers or the git remote.
2. **Do a live walkthrough** with test master and reseller accounts, using section 3 as the checklist, plus a DevTools capture of API calls against section 6.
3. **Obtain the git repository** referenced by the VPS deploy scripts.
4. **Agree the business questions** in section 10 (credits, billing, reseller visibility, password display, connection limits).
5. **Frontend fixes before integration** (small, low-risk; do them only after step 1):
   - (a) import `Mail`, or remove the icon, and add an error boundary;
   - (b) give the integration modal its own form and submit path;
   - (c) hide master-only actions from resellers;
   - (d) stop displaying and exporting plaintext passwords, and remove the `Pass#1234` fallback;
   - (e) read the server URL from `window.location.origin` everywhere;
   - (f) align field names (settings and EPG), or define the camelCase contract in the new backend;
   - (g) fix the `apiRequest` header merge;
   - (h) move hooks above the early return in `BackendModal`;
   - (i) optionally add URL routing and table pagination.
6. **Build the backend against the API table in 6.2** as the contract. Keep same-origin cookie sessions. Do **not** reproduce the demo-data seeding or the subscriber auto-reassignment.
7. **Add basic frontend tests** (smoke-render every page) and a lint step, so regressions like the `Mail` crash are caught at build time.

---

## Final Verdict

### Verification: **C. FRONTEND NOT VERIFIED**
The source code is **proven** to produce the compiled frontend in this folder, and that build was packaged for a Hostinger deployment. That establishes internal consistency, not a match with the live site. No live comparison was possible: no URL or access was supplied, and the site was not contacted. There is also positive evidence that a **different build** (`main-BKM1az-T.js`) was uploaded at some point. One bundle-fingerprint check (section 12, step 1) would move this to **A** or confirm a mismatch.

### Backend-integration readiness: **READY WITH FIXES**
- **Why it's usable:**
  - the frontend has no hardcoded API host and no mock data;
  - it has a clear, single API surface (one bootstrap plus REST changes);
  - it builds cleanly and reproducibly;
  - most screens are genuinely wired.
- **What must be fixed first:** one crash, a handful of contract mismatches, the reseller permission display, and plaintext-password handling (section 12, step 5). Billing, Support and Integrations need backend work, plus product decisions on whether they should exist.

### Direct answers

1. **Can we confidently reuse this frontend?**
   - **Yes, technically.** It is coherent, self-contained, backend-agnostic in its paths, and buildable.
   - **Not yet with confidence that it is the live version.** Do the fingerprint check first.
2. **Does it appear to contain the same pages and features as the live website?**
   - **Unknown.** The live site was not inspected.
   - The source contains the 27 pages and 14 modal types listed in section 3.
3. **Which frontend features are genuinely functional?**
   - **[VERIFIED] wired to existing backend routes:**
     - login, session and logout
     - subscriber create/edit/delete/pause/renew, Xtream/M3U info
     - reseller create/delete
     - packages, groups, content, categories, servers, sources and EPG CRUD (master)
     - credit issue/transfer
     - activity log with server-side filters and pagination
     - settings save and password change
     - CSV export and client-side search/filters
   - **Runtime correctness is [INFERRED] and needs testing.** Known defects are listed in section 5.1.
4. **Which features depend on backend services?**
   - Every data screen depends on `/api/bootstrap`. Activity pages depend on `/api/activity`.
   - **Unavailable services:** Billing depends on Stripe endpoints that don't exist; Support depends on `/api/support`, which doesn't exist; Integrations depends on an empty controller.
   - **Data the backend never sends:** Streams, Monitoring and Analytics depend on `activeStreams` and `activityTrend`.
5. **What needs fixing before backend integration?** Section 12, step 5 (a–h), plus agreeing the camelCase contract in section 6.3.
6. **What backend endpoints and database functionality will we need?**
   - The **29 entries in section 6.2** (23 exist today in some form; 6 are missing outright) and the **16 modules in section 10**.
   - Data entities: subscribers, resellers, packages, user groups (with category ids), credit transactions, content items, content categories, provider catalog categories, EPG schedules, servers, stream sources, activity logs, console settings, integrations, support requests, invoices (local and Stripe), and, if connection limits are enforced, active stream sessions.
7. **What information or access is still required to complete verification?**
   - the live website URL;
   - read access to its `/build/manifest.json` and bundle (public, no login);
   - test master and reseller accounts on the live site;
   - the git repository (`origin main`) and the source of `main-BKM1az-T.js`;
   - confirmation of which hosting environment serves the live domain;
   - authorisation to install PHP so the backend test suite can be run.
