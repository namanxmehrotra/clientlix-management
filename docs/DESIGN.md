# Clientlix design system

One look for the admin panel (`admin_default`) and the client area (`palisade`): a light grey side menu and dark
navy for actions. Added in Phase 9 (#60, #61, #62).

## Files

| File | What it holds |
|---|---|
| `frontend/styles/design-system/_tokens.scss` | The palette, light and dark, plus radius and fonts. Change colours here. |
| `frontend/styles/design-system/clientlix-ds.scss` | The tokens as CSS variables (`--clx-*`), the bridges to Bootstrap, Tabler and each theme's own variables, and the shared components. |
| `src/app/themes/palisade/assets-src/scss/palisade.scss` | Imports the tokens at the top (Bootstrap's variables) and the design system at the end. |
| `src/app/themes/admin_default/esbuild.mts` | Builds the design system to `build/css/clientlix-ds.css`, loaded after `clientlix-admin.css`. |
| `tests/Unit/Clientlix/DesignSystemTest.php` | Checks the contrast of every colour pair, that both themes load the system, and right-to-left rules. |

Build both themes after a change: `npm run build-admin_default` and `npm run build-palisade`.

## Palette

| Token | Light | Dark | Used for |
|---|---|---|---|
| `brand` | `#1b2f5e` | `#3456a0` | Primary buttons, active menu item, selected tabs and pills |
| `brand-ink` | `#ffffff` | `#ffffff` | Text on the brand colour |
| `link` | `#1e3a7b` | `#8fb0f0` | Links and the text of outline buttons in dark mode |
| `bg` | `#f4f5f7` | `#0b1222` | The page |
| `surface` | `#ffffff` | `#111a2e` | Cards, menus, dialogs, fields |
| `surface-2` / `surface-3` | `#f7f8fa` / `#eef0f3` | `#16213a` / `#1c2944` | Table headers, hovers, footers |
| `line` / `line-strong` | `#e2e5ea` / `#8a93a1` | `#24304a` / `#66708a` | Hairlines / field and button edges (3:1) |
| `ink` / `muted` | `#111827` / `#5b6472` | `#e6e9ef` / `#a3acbb` | Text / secondary text |
| `side-bg` | `#eceff3` | `#1c1f24` | The side menu (grey) |
| `side-active-bg` | `#1b2f5e` | `#2f4f93` | The active menu item |
| `ok`, `warn`, `bad`, `info`, `violet` | | | Status text, each with a `-soft` background for chips and alerts |

Every text pair meets WCAG 2.1 AA (4.5:1) and control edges 3:1, in both modes; the test fails if a change breaks that.

## Components

Buttons, cards, tables, form fields, checkboxes and switches, badges, tabs and pills, alerts, dropdown menus,
dialogs, pagination, list groups, breadcrumbs and progress bars take the same look in both areas. The rules target
Bootstrap's and Tabler's class names, so FOSSBilling's own pages and the modules' templates need no changes.

- **Buttons:** filled navy primary; white secondary with a grey edge; no lift or gradient.
- **Cards:** white on the grey page, one hairline edge, a faint shadow (none in dark mode).
- **Tables:** a grey header row with small capital labels, hairline rows, a light row hover.
- **Badges:** soft chips in the status colour.
- **Tabs:** a navy underline on the active tab.

## Colour mode

New visitors and staff see the mode of their device. The light/dark button saves a choice in the browser, which
then wins. In the client area the theme setting **Colour Mode** can also force light or dark for everyone.

## Brand colour

A brand colour chosen in the admin (**System → Settings → Quick setup → Branding**) writes a stylesheet that sets `--clx-brand` and its
shades for both areas and both modes (`app/modules/Clientlix/Branding.php`). With the default navy no stylesheet is
written.

## Right to left

Arabic, Persian and Hebrew pages read right to left. The shared rules use logical properties only
(`margin-inline-start` and so on), so they need no mirrored copy; a test checks this.
