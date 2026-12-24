# ArenaOS customer interface

The design direction comes from UI/UX Pro Max 2.15.0 (sports court booking service, validation summaries, accessible authentication, visible focus and live status). Use a static photographic hero, one main action and a simple sequence of decisions. Retain the existing forest #101C17 and lime #C6F65B over the generic sports palette. No remote fonts or runtime design tools.

- Body uses the device system sans at 16px with 1.55 line height. Headings use heavier, tighter type. Reserve oversized display type for Home.
- White surfaces on #F4F6F3, dark text, #506158 secondary text. Lime carries dark labels. Use explicit text alongside every state. Controls have 44px minimum height, a high-contrast two-tone focus ring and 8px gaps. Space sections by 32–48px. Collapse grids to one column on phones.
- Public pages use a wide discovery layout. Booking steps and sign-in use a narrower reading width. Show date, court, count and MYT times again before payment. Separate full rental from a player's own amount. Preserve selections through URLs and session-bound quotes. Use explicit Back links.
- Transaction details put the payer's actual totals before the payment ledger. Confirmation and cancellation are separate decisions. Never show an unprocessed refund as paid.
- Keep the existing Phase 04 admin stylesheet and navigation. Use native form controls, Bootstrap, local Lucide icons and progressively enhanced JavaScript. Avoid animation for reduced motion.
- Sports photography is illustrative. Pexels photos under https://www.pexels.com/license/ — Sebastian Angarita (16639183), Yuen Tou Zan (34116479), SHVETS production (8007419), Markus Spiske (1752757), Mohamed Ayman Marso (37097046), Kadir Avşar (36513707). Source links use https://www.pexels.com/photo/ followed by the photo ID.
