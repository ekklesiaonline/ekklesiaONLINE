# Design System: ekklesiaONLINE

Design system specification extracted from `ekklesiaONLINE`'s CodeIgniter 4 + Bootstrap 5.3 frontend (`app/Views/layouts/main.php`, `app/Views/layouts/public.php`, `app/Views/auth/layout.php`, `app/Views/partials/_top_header.php`, `app/Views/partials/sidebar.php`, `public/assets/css/app-header.css`, `public/assets/css/ui-utilities.css`, and `.agents/rules/views.md`).

## 1. Visual Theme & Atmosphere

Institutional, calm, and high-clarity Episcopal church management platform spanning five governance tiers (`System → Province → Diocese → Parish → Personal`). Crisp white-and-slate surfaces pair with a deep slate-navy navigation sidebar and a translucent frosted top header bar. Full light/dark theme parity is driven by `html[data-bs-theme="light"]` and `html[data-bs-theme="dark"]` with outline-first interactive controls and restrained semantic accents.

## 2. Color Palette & Roles

### Primary Foundation
- **Slate Canvas (`#f1f5f9`)**: Light-mode `--app-body-bg` outer viewport background and public connection card backdrop.
- **Alabaster Main (`#f8f9fa`)**: Light-mode `--app-main-bg` and `--app-surface-muted` for main content regions, modal headers/footers, and empty states.
- **Pure Surface (`#ffffff`)**: Light-mode `--app-surface` for cards, tables, dropdowns, modals, and list groups; paired with `--app-topbar-bg` (`rgba(255, 255, 255, 0.9)`, `10px` backdrop blur).
- **Ecclesial Slate Sidebar (`#2c3e50` → `#34495e`)**: Light-mode vertical gradient (`180deg`) for the persistent navigation sidebar; public `.brand-bar` uses `#2c3e50` → `#3d6482` (`135deg`).
- **Midnight Abyss (`#0b1220` / `#111827`)**: Dark-mode `--app-body-bg` (`#0b1220`) and `--app-main-bg` (`#111827`).
- **Deep Slate Surface (`#182233` / `#1f2937`)**: Dark-mode `--app-surface` (`#182233`), `--app-surface-muted` (`#1f2937`), `--app-topbar-bg` (`rgba(24, 34, 51, 0.92)`), and dark sidebar gradient (`#0f172a` → `#172033`).
- **Hairline Border (`rgba(15, 23, 42, 0.08)` light / `rgba(148, 163, 184, 0.18)` dark)**: `--app-border` for card, table, sidebar, and topbar dividers.

### Accent & Interactive
- **Liturgical Primary Blue (`#0d6efd`)**: Bootstrap primary accent for active pagination buttons, milestone icons, avatar fallback tint (`rgba(var(--bs-primary-rgb), 0.14)`), and primary outline actions.
- **Secondary Slate (`#6c757d`)**: Outline secondary actions, header icon buttons (`themeToggleBtn`), language switcher, and disabled pagination boundaries.

### Typography & Text Hierarchy
- **Ink Slate (`#0f172a` light / `#f1f5f9` dark)**: `--app-card-header-text` and primary headings.
- **Muted Slate (`#64748b` light / `#cbd5e1` dark)**: `--app-card-header-muted`, `--bs-secondary-color`, scope subtitles, and table metadata.
- **Sidebar Nav Ink (`rgba(255, 255, 255, 0.82)` light / `rgba(226, 232, 240, 0.82)` dark)**: Sidebar links, transitioning to `#ffffff` / `#f8fafc` on hover or active (`rgba(255, 255, 255, 0.12)` light / `rgba(148, 163, 184, 0.16)` dark).

### Functional States (Bootstrap 5.3 Semantic Accents)
- **Success (`#198754`)**: Completed onboarding milestones, active member status, and positive KPI `.stat-card.success` left borders.
- **Warning (`#ffc107`)**: Pending profile alerts, follow-up task badge, session-expiry header (`bg-warning-subtle`), and `.stat-card.warning`.
- **Danger (`#dc3545`)**: Sign-out actions, destructive confirmations, error toasts, and `.stat-card.danger`.
- **Info (`#0dcaf0`)**: Informational status badges and `.stat-card.info`.

## 3. Typography Rules

- **Primary Font Stack**: `'Segoe UI', Tahoma, Geneva, Verdana, sans-serif` across `body`.
- **Iconography**: Bootstrap Icons `1.11.0` (`bi-*`), sized `1rem` in header quick links and `0.92rem` in filter toggles.
- **Page Title (`.h4` in Topbar)**: `1.5rem`, weight `600`, line-height `1.2`, truncated when narrow (`app-header-title`); never duplicated inside page content.
- **Brand Header (`.navbar-brand`)**: `1.25rem`, weight `600`.
- **Scope Subtitle & Compact Metadata**: `0.78rem` (`app-header-scope`, quick links, user fallback initials at `700`), `0.75rem` (`.ui-fs-xs`), `0.95rem` (`.ui-fs-095`).

## 4. Component Stylings

- **Buttons (Outline-First Rule)**: Standard `.btn-*` variants override `--bs-btn-bg: transparent` and `--bs-btn-color: var(--bs-btn-border-color)` so buttons render as crisp outlines by default and fill only on hover/active. Header icon buttons are `2rem × 2rem`; user avatar toggle is `2.25rem × 2.25rem` circular (`50%` radius).
- **Badges (Outline-Only)**: `badge border border-{color} text-{color} fw-normal` — never solid `bg-*` fills.
- **Cards & KPI `.stat-card`**: `1px solid var(--app-border)`, `var(--app-shadow)` (`0 0.125rem 0.25rem rgba(0,0,0,0.075)` light / `0 0.5rem 1.25rem rgba(0,0,0,0.28)` dark), `1.5rem` bottom margin. KPI cards add `border-left: 4px solid` in the semantic state color. Public `.card-public` uses `1rem` radius and `0 0.5rem 1.5rem rgba(0,0,0,0.10)`.
- **Data Tables & Pagination**: Single `.card.mb-4` container with `.card-header`, `.card-body.p-0`, and `.table-responsive > .table.table-hover.mb-0`. `<thead>` is unstyled (never `.table-light` or `.table-dark`) so `data-bs-theme` applies cleanly. Row actions with 3+ items collapse into a single `⋮` (`bi-three-dots-vertical`, `btn-outline-secondary btn-sm`) dropdown. Integrated footer (`.d-flex.justify-content-between.align-items-center.flex-wrap.gap-2.p-3.border-top`) pairs `[10, 25, 50, 100]` `btn-group-sm` page-size buttons on the left with `Previous | Page X / Y | Next` on the right.
- **Collapsible Filter Panels**: Compact `form-control-sm` / `form-select-sm` fields inside a collapsible card (`Apply` `btn-sm btn-primary` + `Clear` `btn-sm btn-outline-secondary`).
- **Personal Hub & Empty States**: `.onboarding-milestone` and `.profile-checklist-item` use `0.65rem` radius, `0.8rem` padding, `1px solid var(--app-border)`, and a `2rem` circular tinted icon. `.personal-empty-state` uses `1px dashed var(--app-border)` on `--app-surface-muted`.

## 5. Layout Principles

- **Workspace Shell (`main.php`)**: `container-fluid` 12-column grid — persistent dark-slate sidebar (`col-md-3 col-lg-2`, `min-height: 100vh`, `p-3`) beside `main` (`col-md-9 col-lg-10 px-md-4`) with a sticky frosted topbar (`px-3 py-2 mb-3 border-bottom`) and fluid content area.
- **Auth Shell (`auth/layout.php`)**: `bg-body-secondary` centered `.container` with a compact top-right utility header (theme toggle + EN/ES/FR language selector).
- **Public Connection Card Shell (`public.php`)**: Centered single-column form (`max-width: 520px`, `py-5 px-3`) topped by the `.brand-bar` gradient header.
- **Responsive Breakpoints**: Bootstrap 5 (`576px` `sm`, `768px` `md`, `992px` `lg`). Below `576px`, `.app-header-bar` wraps actions onto a second row (`0.75rem` horizontal padding) and hides `.app-header-scope` and language flags.

## 6. Design System Notes for Stitch Generation

- **Atmosphere keywords**: Episcopal institutional SaaS, Slate Canvas (`#f1f5f9`), Pure Surface (`#ffffff`), Ecclesial Slate Sidebar (`#2c3e50` → `#34495e`), frosted sticky topbar, Bootstrap 5.3 light/dark parity, outline-first controls.
- **Component prompts**:
  1. **Workspace Shell**: Persistent `col-lg-2` dark-slate vertical sidebar (`#2c3e50` → `#34495e`) paired with a frosted topbar displaying a single `.h4` title, parish scope subtitle/switcher, theme toggle, locale menu, and circular user avatar menu.
  2. **Directory / Finance Table Card**: Single `.card` with collapsible `form-control-sm` filter bar, unstyled `<thead>`, `border border-{color} text-{color}` outline status badges, `⋮` row action dropdowns, and integrated `[10, 25, 50, 100]` + `Previous / Page X / Y / Next` footer.
  3. **Personal Hub / Onboarding Card**: `.onboarding-milestone` cards (`0.65rem` radius, `2rem` circular icon) and dashed `.personal-empty-state` panels on `#f8f9fa` (light) / `#1f2937` (dark).
