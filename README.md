# BIOPHLO E-learning Platform

BIOPHLO contains a React prototype with 136 product pages (37 public, 27 learner, 72 admin), plus a separate Laravel API foundation. The learner prototype embeds **Cobots: Robots as Teammates** and **Digital Citizenship for Schools**. Those SCORM demos still use browser-local progress.

## Run locally

```bash
npm ci
npm run dev
```

Open `http://127.0.0.1:4173` (or the next port printed by Vite).

## Quality checks

```bash
npm run verify:frontend
```

## Architecture

- React 19, TypeScript, Vite, and React Router
- Shared public, learner, and administration shells
- Typed route inventory in `src/data/pageInventory.ts`
- Reusable modal, toast, navigation, table, form, and status patterns
- Local browser persistence for interactive drafts and preferences
- Connected SCORM 2004 runtime for both Rise courses, with separate browser-local resume and progress state
- Responsive layouts and keyboard-accessible interactive controls
- The SPA serves bundled assets; the Laravel service in `backend/` runs separately

The landing page follows the supplied BIOPHLO reference composition and content from hero through footer. Internal product areas use the same teal, amber, and navy visual system while prioritizing dense real-world workflows such as course curriculum, pricing, publishing, learner progress, billing, media, security, support, and reporting.

## Frontend-only behavior

Forms, account authentication, progress, publishing and administrative workflows still use demo data or browser-local persistence. The backend provides health checks, PostgreSQL bootstrap, and a [taxonomy API](docs/BACKEND_TAXONOMY_C01.md). The UI is not connected to that API yet.

See [engineering documentation](docs/README.md) for the design, setup, and implementation status.

## Authors

Developed by the **BIOPHLO Project Development Team**:

- **Mohammad Abo Al Ghozlan**
- **Somaya Al Minawi**
