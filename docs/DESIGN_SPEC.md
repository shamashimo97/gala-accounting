# Design spec: match SwiftStay

Standing design spec for every screen (received 2026-12-11 as "Follow-up Prompt 1").
**The colour palette and fonts below are overridden by `docs/specs/03-branding-and-invoice-layout.md`** (Gala Guests navy + orange, Plus Jakarta Sans). Layout, components and interaction patterns here still apply.
**Full restyle is applied once Phases 1–4 exist.** Until then, new screens should already
use the token colours so the later restyle is a refinement, not a rewrite.
Never change business logic, numbering or accounting rules as part of design work.

Goal: a user moving between SwiftStay (galaguests.swiftstay.io, our PMS) and this app
should feel they are in the same product family.

## 1. Design tokens (from SwiftStay's live CSS)

All tokens live in a single `resources/css/tokens.css` as CSS variables (`--gg-*`).
Every component uses them. No hard-coded colours anywhere.

### Typography
- Font: **Mona Sans**, self-hosted. Fallback: `ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif`.
- Base 14px. Page title (H1) 34px, weight 720, tight letter-spacing. Section titles 16–18px, weight 650.
- Numbers: `font-variant-numeric: tabular-nums`, right-aligned in tables, 2 decimals, "AED" prefix on totals only.

### Light theme (default)
| Token | Value | Use |
|---|---|---|
| ground | `#F5F4F1` | app background |
| card | `#FFFFFF` | cards, tables, panels |
| sunk | `#EFEDE8` | inset areas, input backgrounds |
| line / line-2 | `#E6E3DC` / `#D6D2C9` | hairlines / stronger borders |
| ink / ink-2 | `#111C2B` / `#3A4658` | primary / secondary text |
| mute / faint | `#5F6B7A` / `#98A1AE` | labels / placeholders |
| navy-900 (sidebar) | `#16212F` (hover `#1D2A3C`, press `#0D1520`) | left navigation |
| primary | `#03709E` (hover `#025D87`, press `#024E75`) | primary buttons, active states |
| cyan / cyan-tint | `#8FDCEB` / `#E1F4F8` | active nav item, highlighted rows |

### Semantic colours (base / deep for text / tint for backgrounds)
| Meaning in our app | SwiftStay token | base / deep / tint |
|---|---|---|
| Pro forma / upcoming | arrive | `#2F7FF0` / `#0F4AA8` / `#E2EDFF` |
| Due to convert / warning | leave | `#F2793D` / `#9C3F0E` / `#FFEBDD` |
| Money, invoices, fees | money | `#7A5AF8` / `#4326B8` / `#ECE7FF` |
| Converted / paid / balanced | stay | `#249B55` / `#12663A` / `#DCF3E4` |
| Expenses / maintenance | fix | `#D99A00` / `#775000` / `#FFF0C7` |
| Discrepancy / overdue / error | late | `#E5372B` / `#A3160D` / `#FFE2DF` |
| Reconciliation / sync | clean | `#0FA6C6` / `#07607A` / `#D8F2F9` |
| Messages / notes | chat | `#E0489B` / `#97195F` / `#FFE3F1` |

### Shape, spacing, motion
- Radius: card 20px, floating panels 14px, controls/buttons 12px, small 8px, pills/tags 999px.
- Spacing scale: 4, 8, 12, 16, 20, 24, 32, 40, 48px.
- Motion: enter 240ms, list stagger 20ms, ease-out. Respect `prefers-reduced-motion`.

### Dark theme
Toggle that follows the system setting by default. Navy surfaces (card `#2D3E52`),
ink `#FFFFFF`, ink-2 `#C5CDE0`, mute `#8E9AB2`, primary `#51CCE1`, lines `rgba(255,255,255,.10)`,
lighter semantic bases (arrive `#6FA8FE`, leave `#FE9465`, money `#A980E2`, stay `#5AC576`).

## 2. App shell

- **Left sidebar** in navy-900, collapsible. Top to bottom:
  - Gala Guests logo and entity name
  - Search ("Search or go to", ⌘K / Ctrl K command palette)
  - Nav groups with chevrons and badge counts (red pill for discrepancies, for example)
  - Pinned "Recently opened" list
  - "Ask Gala Accounting" button (opens a Claude/MCP chat drawer, optional)
  - Help, Settings, and the user chip (name + role) at the bottom
- Active item: cyan-tint fill with dark text. Group children are indented.
- **Page header:** H1 plus a one-line live subtitle (e.g. "62 statements for November 2026 · 0 issued"),
  actions top-right (secondary outline buttons, then one primary button). The Today page greets the
  user ("Good afternoon, Mazen") with the date and Dubai time. Subtle Dubai-skyline header image that
  fades into the ground colour, like SwiftStay.
- **KPI tile row** under the header: 4–6 white cards, each with a coloured left accent border, a tinted
  icon chip at top-right, a big number, a label and a small hint line. Clicking a tile filters the page.

## 3. Navigation map

```
Today
Landlords
  All landlords · Properties · Fee agreements · Listing mapping · Offboarded
Reservations
  All reservations · By channel · Hostaway sync log
Invoicing
  Conversion calendar · Pro formas · Tax invoices · Credit notes · Serial registers
Expenses
  All expenses · Disbursements · Suppliers
Statements & payouts
  Statements · Payouts
Reconciliation
  Discrepancies · Channel payouts · Bank · Serial audit · VAT summary
Ledgers
  Gala Guests · Landlord sub-ledgers · Journals · Trial balance · Period locks
Reports & audit pack
Settings
```

## 4. Screen patterns

1. **Today:** KPI tiles (Converting today, Pro formas open, Discrepancies, Unmapped listings, Payouts due,
   Output VAT this quarter) → an "Action required" card with one row per item type (icon in a tinted
   square, bold title, grey sub-line, urgency label, and an action button such as Assign / Review /
   Resolve) → a "This week" strip.
2. **Statements & payouts** (mirror SwiftStay's page exactly): Month and Owner filters; status tiles
   (All / Draft / Issued / Paid) that filter the list; a table with owner + unit, revenue, management fee,
   expenses & deductions, net payout and status pill. A **right-hand detail panel** shows the selected
   statement (guest payments → OTA → taxes/fees → cleaning → rent → management fee + VAT → expenses →
   net payout, payout date), with the buttons **Issue to owner**, **Recalculate**, **PDF** and
   **Open statement**.
3. **Reservations:** KPI tiles, a "Next 14 days" bar chart (Chart/Table toggle) of conversions and
   pro formas per day, then tables grouped by day. Each row: date, guest initials avatar with the channel
   dot, property thumbnail + name, channel, totals, document status pills (PF / INV / CN), "Manage" action.
4. **Conversion calendar:** reuse SwiftStay's Gantt calendar. Properties down the left (thumbnail, name,
   status chip), days across with today highlighted, toggles for Week / 2 weeks / Month / Quarter. Each
   reservation is a bar coloured by channel (Airbnb pink, Booking.com blue, Vrbo purple, Expedia yellow,
   Direct beige, WhatsApp green, Other grey) with a marker on its conversion day: hollow = pro forma
   pending, filled green = converted with its serial in a tooltip, red = blocked. Legend at the bottom;
   filters for building, landlord and channel.
5. **Properties:** Grid/Table toggle. Each card: photo, status chip overlaid (Active / Inactive /
   Onboarding), official name, building + unit, landlord avatar, fee agreement pill
   ("Management fee 20% + VAT") and a **data-completeness bar** ("Profile complete" / "2 missing"),
   mapped to the master-data completeness report.
6. **Tables everywhere:** light-blue/cyan-tint header row with uppercase 11px labels, hairline row
   dividers, hover highlight, sticky header, row click opens a right-side panel (no full page reloads),
   "Export CSV" button top-right.
7. **Status pills:** small rounded pills, tint background and deep text: Draft (fix), Pro forma (arrive),
   Converted / Paid (stay), Voided (faint grey), Blocked / Discrepancy (late), Issued (money).
8. **Invoice detail:** A4 preview on the left, metadata panel on the right (series, serial, hash, source
   reservation, ledger postings, audit trail). Actions: Download PDF, Email to landlord, View journal.

## 5. Interaction & quality bar

- Skeleton loaders, no spinners on blank pages. Optimistic UI for filters. Every table keyboard-navigable.
- Empty states: a one-line explanation and a primary action.
- Toasts for success; inline error banners with the exact reason (e.g. "Blocked: landlord TRN missing").
- Responsive: sidebar collapses to icons under 1200px; tables become cards under 768px.
- Accessibility: WCAG AA contrast with the tokens above; visible focus rings in primary.
- `/styleguide` route (super_admin only) showing every token, component and pill, so drift is easy to catch.

**Acceptance:** a side-by-side screenshot of SwiftStay's Statements & payouts and ours reads as the same
design language. Every screen uses only tokens. Lighthouse accessibility ≥ 95.
