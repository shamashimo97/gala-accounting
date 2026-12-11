# Follow-up 3: Gala Guests branding + disclosed-agent invoice layout

Received 2026-12-11. Queued after Follow-up 1 (`docs/DESIGN_SPEC.md`). It **overrides the colour palette
and fonts** in Follow-up 1. Every layout, component and interaction pattern copied from SwiftStay stays
the same; only the brand layer changes. It also sets the final invoice layout (Phase 4).

## 1. Keep SwiftStay's UI/UX, re-skin it as Gala Guests

Unchanged from Follow-up 1: layout, sidebar structure, KPI tiles, tables, right-side detail panels, Gantt
calendar, pills, radii, spacing, motion and accessibility rules. Replace only the tokens below in
`tokens.css`. Palette and font come from the live galaguests.com site.

### Typography
- Font: **Plus Jakarta Sans** (self-host), replacing Mona Sans. Headings weight 700, body 400/500,
  tabular numbers for all amounts.

### Brand palette (light theme)
| Token | Value | Use |
|---|---|---|
| brand-navy (sidebar, headers, ink) | `#052338` | sidebar, H1, primary text |
| navy-hover / navy-press | `#0B3350` / `#021827` | sidebar states |
| navy-tint | `#E8EEF2` (or `rgba(5,35,56,.05)` on white) | active nav item, table header row |
| brand-orange (primary) | `#FF4B14` | primary buttons, active tab underline, key highlights |
| orange-hover / orange-press | `#E63F0C` / `#C2360B` | button states |
| orange-deep (text on white) | `#C2360B` | links and orange text (`#FF4B14` on white fails AA for small text) |
| orange-tint | `#FFE6DC` (≈ `rgba(255,75,20,.15)`) | selected rows, focus halos, hero accents |
| ground | `#F6F5F3` | app background |
| card | `#FFFFFF` | cards and panels |
| line / line-2 | `#E6E4E0` / `#D5D2CC` | hairlines and borders |
| ink / ink-2 | `#052338` / `#2E4457` | text |
| mute / faint | `#6A7581` / `#9AA3AD` | labels and placeholders |

### Semantic status colours
Keep SwiftStay's meanings, but avoid any clash with the brand orange:
- Pro forma / upcoming: blue `#2F7FF0` (tint `#E2EDFF`)
- Due to convert / warning: amber `#D99A00` (tint `#FFF0C7`). Amber instead of orange, so orange stays the brand colour.
- Money / invoices: navy `#052338` on tint `#E8EEF2`
- Converted / paid / balanced: green `#249B55` (tint `#DCF3E4`)
- Discrepancy / blocked / error: red `#D92D20` (tint `#FEE4E2`)
- Voided: grey `#9AA3AD` (tint `#F1F2F4`)

### Brand rules
- Buttons are pill-shaped (`border-radius: 999px`), matching galaguests.com. Primary: solid orange, white
  text, weight 600. Secondary: navy outline.
- At most one orange primary action per view; orange is an accent, not a fill colour for large areas.
- Sidebar is navy `#052338` with the Gala Guests logo (white version) at the top. Page header image: a
  Dubai skyline with a navy gradient overlay, like the galaguests.com hero.
- Dark theme: navy surfaces (`#021827` / `#0B3350`), white ink, orange kept as the primary colour.
- Logo assets: source `https://galaguests.com/assets/logo-galaguests-BKsVdbry.png`. Store a full-colour
  and a white version in `public/brand/`, plus an SVG if one is supplied later.

## 2. Disclosed-agent invoice layout (all guest-facing invoices, pro formas and credit notes)

Gala Guests issues every guest invoice **as disclosed agent, in the name and on behalf of the landlord**.
The document looks like a Gala Guests document, but the supplier of record is the landlord.

### Header
- **Gala Guests logo** top-left. Top-right: the document title (**"Tax Invoice"**, **"Invoice"** for a
  non-VAT-registered landlord, **"Pro Forma Invoice — Not a Tax Invoice"**, or **"Tax Credit Note"**),
  the serial no., the issue date and the date of supply.
- A thin orange rule under the header.

### Agent block
> Issued by **Gala Guests Vacation Homes** (TRN xxx), Dubai, as disclosed agent, in the name and on behalf of the Supplier below.

### Supplier: the landlord
- Landlord **full legal name** (individual or company, exactly as on the title deed / trade licence)
- **Address = the property address** (e.g. "Urban Oasis 1007B, Business Bay, Dubai, UAE")
- Landlord **TRN** (only if VAT registered)
- **No phone number, no email, no Emirates ID / passport number, no personal address.**

### Recipient: the guest
- **Guest name only.**
- **No phone number, no email, no address, no passport/ID details.**

### Stay details
Property name, check-in, check-out, nights, number of guests, booking channel, channel confirmation code
and Hostaway reservation ID.

### Line items
Accommodation (nights × rate), cleaning fee, extras, discounts, Tourism Dirham and other pass-through
fees, then VAT per line. Show subtotal, VAT and **total in AED**, plus "Amount paid / via [channel]" and
balance due.

### Footer
- Gala Guests contact details as agent (Gala's office address, email and phone). These are the only
  contact details on the document.
- The verification QR / hash.
- Page numbers.

### [RULE] Privacy (enforced in code, not just templates)
- The PDF renderer receives a **whitelisted DTO** containing only the fields above. Landlord
  phone/email/ID and guest phone/email are never passed to the template, so they cannot leak through a
  template change.
- This applies equally to the guest invoice PDF, its email body, CSV exports of the register, and any MCP
  `get_document` output.
- Add a test that renders a sample invoice and fails if any landlord or guest phone number, email address
  or ID number appears in the PDF text.

### Management-fee invoice (Gala → landlord)
Same branded template, but Gala Guests is the supplier (name, address, TRN, logo) and the landlord is the
recipient: legal name, property address as the address, and TRN if registered. Landlord phone and email
are not printed here either. Show the reservation reference, the fee basis, the fee %, net, VAT 5%
(inclusive or exclusive per the agreement) and the total.

## Acceptance
- Side-by-side with galaguests.com, the app clearly reads as Gala Guests, while every screen keeps
  SwiftStay's structure.
- Sample PDFs (tax invoice, pro forma, credit note, fee invoice) are generated for review in
  `/styleguide/invoices`.
- The privacy test passes.
- Every tax invoice still carries all mandatory UAE fields from the main prompt (§4.2).
