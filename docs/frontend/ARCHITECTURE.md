# Frontend architecture and developer onboarding

**Snapshot:** main branch, 2 December 2026. Source: root README, package.json, src/main.tsx, src/App.tsx, page inventory, public/student/admin page implementations, CourseEditor, persistence hooks and vercel.json. This is a source review, not a completed runtime or security audit.

## Stack and deployment
- React 19.1.1, React DOM 19.1.1, TypeScript ~5.8.3, Vite ^7.1.5, React Router DOM ^7.9.1 and Lucide React ^0.544.0 (declared dependency ranges).
- CSS stylesheets; shared public, student and admin shells; reusable modal/toast/navigation/form/table patterns.
- Deployed entry points: https://biophlo.vercel.app/, /student and /admin.
- Vercel rewrites all paths to index.html for client-side routing.
- No Laravel API, database or real identity service is present in the reviewed frontend implementation.

## Local workflow
```sh
npm install
npm run dev
npm run verify:routes
npm run typecheck
npm run lint
npm run build
npm run preview
```
Dev server: 127.0.0.1:4173; preview: 127.0.0.1:4174. Install from the lockfile using npm ci when the lockfile is available. The route verification script checks 37 public, 27 student, 72 admin entries and duplicate IDs/paths; it is not an end-to-end UI test.

## Runtime structure

```mermaid
flowchart TD
 A[src/main.tsx] --> B[BrowserRouter + ToastProvider]
 B --> C[src/App.tsx]
 C --> D[pageInventory lookup]
 D --> E[HomePage]
 D --> F[PublicPage]
 D --> G[StudentPage / StudentLayout]
 D --> H[AdminPage / AdminShell]
 G --> I[Browser-local SCORM runtime]
 H --> J[CourseEditor]
```

App normalizes trailing slashes, looks up exact paths case-insensitively, uses the not-found definition as fallback, sets document title, scrolls to top and lazy-loads page modules using Suspense. Dynamic entities currently have concrete example paths; introduce parameterized routing before real arbitrary IDs/slugs are used. The observed route boundary is a loading boundary, not an authorization boundary.

## Key source paths

| File | Responsibility |
|---|---|
| src/main.tsx | React root, router, toast provider, global styles |
| src/App.tsx | Inventory-based routing, lazy page boundaries |
| src/data/pageInventory.ts | Typed route IDs, titles, groups, kinds, descriptions/actions |
| src/pages/public/HomePage.tsx | Public landing page |
| src/pages/public/PublicPage.tsx | Catalog, informational pages, resources, auth and contact workflows |
| src/pages/student/StudentPage.tsx | Learner workflows, course player, progress, badges, communication |
| src/pages/student/StudentLayout.tsx | Student navigation/layout |
| src/pages/admin/AdminPage.tsx | Administration dispatch and management views |
| src/pages/admin/AdminDashboard.tsx | Administration overview |
| src/pages/admin/AdminShell.tsx | Admin navigation/layout |
| src/pages/admin/CourseEditor.tsx | Course draft, modules, lessons and publish controls |
| src/hooks/useLocalStorage.ts | Generic JSON browser persistence |
| src/pages/student/useStudentLocalState.ts | Learner JSON persistence with biophlo: prefix |
| scripts/verify-routes.mjs | Static route integrity |
| vercel.json | SPA fallback |

## Current persistence and limitations
The README and implementations indicate simulated account authentication, payments, email, uploads, publishing and progress. Admin management and course drafts use local state/localStorage. Student state uses localStorage with a biophlo: prefix. Do not migrate sample records, identities, grades or progress as genuine learner data. Keep only approved non-sensitive preferences locally. API-derived information is authoritative; clear learner caches on logout/account switch.

Both Rise SCORM 2004 examples are embedded inside the existing dashboard: Cobots: Robots as Teammates and Digital Citizenship for Schools. StudentPage constructs browser-local SCORM runtime state and exposes native/viewport fullscreen controls. Separate demo resume/progress is not a production LMS record. Preserve the current UX while replacing the runtime integration with authorized launch, versioned package, persisted attempts and provider-validated progress.

## UI design and quality
Preserve teal/amber/navy design language, shared shells, responsive layouts and keyboard-accessible controls. Reuse the existing patterns rather than rebuilding the UI. Validate narrow viewport, keyboard navigation, focus restoration, contrast, reduced motion, loading/empty/error/forbidden states and long text. Confirm actual WCAG 2.2 AA conformance with testing rather than assuming it.

## Production integration checklist
- [ ] Inventory every mock data source and mutation; capture actual request/response contracts.
- [ ] Add typed API client, environment configuration, explicit authentication and centralized error handling.
- [ ] Replace hard-coded detail routes with actual validated IDs/slugs.
- [ ] Implement route guards and server-side permission checks independently.
- [ ] Replace simulated CRUD and success toasts with real API responses.
- [ ] Replace local learner records with API-owned data.
- [ ] Test deep links, refreshes, login/logout, role changes and revoked sessions.
- [ ] Defer commerce UI/actions; do not present simulated payment success.
- [ ] Run existing checks plus API contract, E2E and accessibility testing.
