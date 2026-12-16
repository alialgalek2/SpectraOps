# SpectraOps UI Redesign - Project State

## Status: IN PROGRESS (layout restoration pass)

### Completed Tasks
1. Discovery: design reference extracted to `design_ref/extracted/` (Overview, Overview_phone, Friday_chat, Friday_phone, Friday_memory).
2. Design tokens: light + dark palettes already in `public/assets/css/spectraops.css` (`:root` and `[data-theme="dark"]`).
3. Theme persistence: `public/assets/js/spectraops-ui.js` `SO.setTheme` / `SO.toggleTheme` writes `localStorage` key `so_theme`; click delegation via `[data-theme-toggle]`.
4. Friday tool: `search_internet` in `src/Services/CommanderToolRegistry.php` (commit 5dbe5ee).

### Completed (Overview pass)
- Overview hero block (status headline, subline, metric row) added in public/dashboard.php, matching design_ref/Overview, desktop.png.
- Dashboard body gets page-<activePage> class; Overview hides the old status strip and summary bar via body.page-overview.
- New CSS: .ov-hero, .ov-metrics in spectraops.css.
- Theme: current light/dark palette kept (user choice). Navigation: hover-expanding icon rail kept (user choice).

### Completed (Friday pass, commits 58add3c, 0153861, 8cf0abe, c15198e)
- `spectraops-ui.js` syntax restored (commit 065d0ed had removed the sparkline header, `data-auto-submit` branch, `isMobile` line, and a `try {` block). `node --check` passes.
- Theme toggle: click handler moved to the click delegate (was in `change`, so the button did nothing). Persists via `localStorage` key `so_theme`.
- Friday tabs: Chat · Memory · Files · Automations · Tools (`data-friday-tab` / `data-friday-pane`). `showFridayTab()` sets `data-friday-view` on `.cmd-grid`; Chat is a single centred column with the side pane hidden.
- **Chat header**: routing select, **New thread**, and `⋯` menu (`<details class="hud-more">`) holding Manage Models, Run Cloud Tick, Cloud Voice, Speak Reply, voice select, Test Voice, Mobile & QR Pair.
- **Chat thread**: centred, user messages right-aligned bubbles, Friday left-aligned plain text. Composer: rounded bar with +, mic, Send.
- **Chat footer**: "Tools on: …" (auto-execute policies), "Speak replies: On/Off · Voice: Sonia (en-GB)" — live-updated via TTS toggle.
- **Memory tab** ("What Friday knows"): readiness pill, rule count, **Teach Friday** button opens dialog. Rule list: category tag, Core pill, mono name, summary, Active/Paused toggle, delete ×.
- **Teach Friday dialog**: Category + Rule name row, textarea, "Core rule, always applied" checkbox, Cancel / Save rule. POST `ai_cmd_save_memory` unchanged.
- **Phone layouts** (≤720px): Chat sticky composer + horizontal chips; Memory single-column teach grid; Files/Automations/Tools full-width panels.
- Lint: `php -l` clean on `dashboard.php` and `AiWorkforceView.php`; `node --check` clean. Browser render NOT verified (user asked to skip browser checks).

### Open items
- Connected Apps panel sits under the Tools tab (no Connections tab in design).
- Tools tab count uses policy count (screenshot shows 28).
- Footer chip row and header (routing select, New thread, ...) restyling is partial.
- impeccable side-tab findings on `.table tr.row-*` (spectraops.css) not addressed.

### Completed (screenshot pass)
- Overview body restructured to screenshot layout: attention panel, tickets/errors side-by-side (.ov-pair), Friday status footer (.ov-friday).
- Header links (Support desk, All errors) replace hidden panel footers.
- Friday pages (Chat, Memory, Files, Automations, Tools) NOT implemented; separate chunk pending approval.

### In-Progress (this pass)
- Fix broken multi-column layout in `spectraops.css`.
- Fix rail/main offset so the sidebar never overlaps or squeezes content.
- Add visible theme toggle button to the topbar (`public/dashboard.php`, `.topbar-actions`).

### Root Cause Found
- `.app` is `grid-template-columns: var(--rail-w) minmax(0,1fr)`, but `.rail` is `position: fixed`, so it occupies no grid cell.
- `.main` is the only grid child and also carries `padding-left: var(--rail-w)`. The content is pushed right by the rail width and then squeezed inside the single column.
- Result: content area is narrow and `.grid-2` / `.grid-auto` items stack.
- The 1100px and 720px media blocks also change `--rail-w`, which compounds the offset.

### Architectural Constraints & Existing Backend Bindings
- All POST actions in `public/dashboard.php` (`ai_cmd_*`, license/deployment/release/order/ticket handlers) must remain unchanged.
- Telemetry endpoints and heartbeat status logic are not touched.
- Friday/Groq hooks (`ai_cmd_chat`, `ai_cmd_confirm`, etc.) are not touched.
- Zero inline event handlers: use `data-*` delegation only.
- British English voice for Friday.
- Never delete files; move to `.trash/`.

### Key Decisions
- `.app` becomes a single-column flow container. `.rail` stays `position: fixed` (z-index 50, mobile 70). `.main` gets `margin-left: var(--rail-w)` instead of padding, so the rail cannot overlap content.
- `--rail-w` is the single source of truth for offset. Hover expansion of the rail is an overlay (does not change `.main` offset).
- Theme toggle is a `button[data-theme-toggle]` in `.topbar-actions`, using the existing JS handler.

### Deployment
- Push to `origin/main` triggers `.github/workflows/deploy.yml` (FTP to `spectraops.algaletech.com`).
- CSS/JS versioned by `filemtime`.


