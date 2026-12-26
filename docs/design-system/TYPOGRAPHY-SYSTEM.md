# Typography System

The typography system lives in one file: `public/assets/typography.css`. It is loaded
before `style.css` on every page (public, panel and admin), so it owns the font faces,
the approved scale, the component type tokens and the element defaults. No other
stylesheet declares a font or a type size of its own; they read these tokens.

## Font faces

Only the real Estedad files in `public/assets/` are declared.

| File | Weight | Token |
|---|---|---|
| `Estedad-Regular.ttf` | 400 | `--font-weight-regular` |
| `Estedad-Medium.ttf` | 500 | `--font-weight-medium` |
| `Estedad-SemiBold.ttf` | 600 | `--font-weight-semibold` |
| `Estedad-Bold.ttf` | 700 | `--font-weight-bold` |
| `Estedad-Black.ttf` | 900 | `--font-weight-black` |

All five faces are declared in `typography.css`, each pointing at the file whose
OS/2 weight matches its CSS weight. `font-synthesis: none` prevents a synthetic
weight if a face ever fails to load. When adding or replacing a file, verify its
weight metadata first and declare the face only for a file that exists on disk.

`Vazirmatn`, `Inter` and `JetBrains Mono` are declared as fallbacks / Latin / code
families and live in the same file.

## Tokens

```
--font-family-base | --font-family-latin | --font-family-mono
--font-weight-regular | -medium | -semibold | -bold | -black
--letter-spacing-normal | -latin-tight | -overline
--line-height-display | -h1 … -h6 | -body-lg | -body | -body-sm | -caption | -overline
--text-<level>-size | -weight | -lh      (display, h1 … h6, body-lg, body, body-sm, caption, overline)
--type-<component>-size | -weight        (button, nav, card, input, input-label, helper, badge, table-head, table-cell, tooltip)
--type-mobile-display … --type-mobile-h6
```

Use `--text-<level>-size` for a size, `--text-<level>-weight` for a weight,
`--line-height-<level>` for a line height. Never write a literal `font-size` or
numeric `font-weight` in a page sheet; if a new value is really needed, it is a
token change here and a review of every consumer.

### Levels and their use

| Level | Desktop | Weight | Line height | Mobile | Use |
|---|---|---|---|---|---|
| Display | 36px | 700 | 1.3 | 32px | نمایشی، عنوان کمپین |
| H1 | 32px | 700 | 1.4 | 28px | عنوان اصلی صفحه |
| H2 | 26px | 700 | 1.45 | 24px | عنوان بخش اصلی |
| H3 | 22px | 600 | 1.5 | 21px | عنوان زیربخش |
| H4 | 20px | 600 | 1.5 | 19px | عنوان کارت یا پنل |
| H5 | 18px | 600 | 1.55 | 17px | عنوان کارت‌های کوچک‌تر |
| H6 | 16px | 600 | 1.6 | 15px | عنوان‌های فرعی |
| Body Large | 16px | 400 | 1.8 | 16px | متن‌های مهم |
| Body | 14px | 400 | 1.8 | 14px | متن عادی |
| Body Small | 13px | 400 | 1.7 | 13px | توضیحات کوچک |
| Caption | 12px | 400 | 1.6 | 12px | اطلاعات جانبی |
| Overline | 11px | 600 | 1.5 | 11px | برچسب‌های کوچک و دسته‌بندی |

Mobile changes sizes only (`@media (max-width:767.98px)` on `:root`); weights and
line heights stay as desktop. `[data-type-scale="mobile"]` applies the same mobile
values to a container (used by the showcase preview).

### Weights

400 Regular, 500 Medium, 600 SemiBold, 700 Bold, 900 Black. 900 is controlled: it is
for display titles and deliberate emphasis only, never a blanket replacement for
600/700. Helper classes `.nv-weight-regular|medium|semibold|bold|black` exist for
single specimens; components should take their weight from a token instead.

### Component tokens

| Component | Token | Size | Weight |
|---|---|---|---|
| Button | `--type-button-*` | 14px | 600 |
| Navigation | `--type-nav-*` | 14px | 500 |
| Card Title | `--type-card-title-*` | 18px (H5, range 16–20) | 600 |
| Input Text | `--type-input-*` | 14px | 400 |
| Input Label | `--type-input-label-*` | 13px | 500 |
| Helper Text | `--type-helper-*` | 12px | 400 |
| Badge | `--type-badge-*` | 12px | 600 |
| Table Header | `--type-table-head-*` | 13px | 600 |
| Table Cell | `--type-table-cell-*` | 14px | 400 |
| Tooltip | `--type-tooltip-*` | 12px | 400 |

## Semantic element use

Use `h1`–`h6` for real document structure. Do not pick an element only for its
visual size; pick the level the content has. Where an element cannot be used (a
card label, a paragraph styled as a title), use `.nv-type-display`, `.nv-type-h1` …
`.nv-type-body`, `.nv-type-caption`, `.nv-type-overline`, `.nv-type-code`, or
`.nv-type-label`. Each class is the one place that bundles a level's size, weight
and line height.

## Connecting a new component

1. Pick the semantic level from the table above; if it exists, use the
   `--text-*-size/-weight/-lh` tokens or the `.nv-type-*` class directly.
2. If the component has an approved role in the component table, use its
   `--type-*` token so every instance stays identical.
3. If neither fits, add one token pair in `typography.css` (component category),
   document it here, then use it. Do not add a literal size or weight to the
   component's stylesheet.
4. Do not add `@font-face`, `!important` or inline `font-size` to reach a value.

Persian rules: default `letter-spacing` is 0 (letters join). Tracking
(`--letter-spacing-overline`, `--letter-spacing-latin-tight`) is only for elements
that are explicitly `dir="ltr"` or Latin-only. Never put negative tracking on
Persian text. For LTR fragments inside RTL copy, wrap them in an element with
`dir="ltr"` or `<bdi>` instead of changing the page direction. Use
`.nv-type-code` for code and identifiers (`direction:ltr; unicode-bidi:isolate`).

## Extending the scale

Add a level as a triple of tokens (`--text-<name>-size/-weight/-lh`), a
`.nv-type-<name>` class, a row in the level table here and, if the size changes on
small screens, a `--type-mobile-<name>` value plus the `:root` media-query and
`[data-type-scale="mobile"]` lines. Never edit only one of those places. If the new
level is a variant of an existing one (a second display size, say), check whether
the existing token can serve first; a duplicate value under a new name breaks the
single-source rule.

## Legacy aliases

`--nv-font-fa`, `--nv-font-en`, `--nv-font-code`, `--nv-display` … `--nv-code`,
`--nv-lh-*` and the panel's `--pn-text-*` remain as aliases to the tokens above so
existing rules keep working. New code should use the `--text-*` / `--type-*`
names.

## Showcase

Administrators can review every face, level, component specimen, language sample
and the mobile/desktop frames at **پنل مدیریت → سیستم طراحی** (route
`dashboard/design-system`). The sheet uses the real tokens and components; if a
value changes here, the showcase changes with it.

## Known boundaries

- The workspace SPA (`src/workspace-app`) keeps its own `TYPE_RAMP` in
  `src/workspace-app/src/design/tokens.ts`, compiled into its bundled CSS. It is
  not part of the shared token sheet yet and needs its own change plus a server
  build to adopt the approved scale.
- Contrast was evaluated against WCAG 2.2 AA but not changed: colours are outside
  this system's scope.
