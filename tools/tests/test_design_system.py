#!/usr/bin/env python3
"""Checks the design system as shipped, not as intended.

Run:  python3 tools/tests/test_design_system.py [--strict]

What it verifies:
  1. Every token the stylesheets consume is defined somewhere they load.
  2. The brand colours are exactly the approved four.
  3. No component rule hardcodes a colour instead of using a token.
  4. Both light and dark themes define the same semantic set.
  5. Every font file referenced by @font-face exists on disk.
  6. Focus-visible, reduced-motion and touch-target rules survive.
  7. The panel and admin both load the design system before their own sheet.
"""
import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
ASSETS = os.path.join(ROOT, 'public', 'assets')
DS = os.path.join(ASSETS, 'design-system.css')
TYPO = os.path.join(ASSETS, 'typography.css')
PANEL = os.path.join(ASSETS, 'panel.css')
ADMIN = os.path.join(ASSETS, 'admin.css')
VIEWS = os.path.join(ROOT, 'src', 'views.php')

BRAND = {'#6A0DAD': 'purple', '#708090': 'slate', '#B8860B': 'gold', '#F5F5F5': 'page'}

passed = failed = 0


def ok(msg):
    global passed
    passed += 1
    print('  ok  ' + msg)


def bad(msg):
    global failed
    failed += 1
    print('  FAIL ' + msg)


def check(cond, msg):
    ok(msg) if cond else bad(msg)


def read(path):
    with open(path, encoding='utf-8') as handle:
        return handle.read()


def strip_comments(css):
    return re.sub(r'/\*.*?\*/', '', css, flags=re.S)


def token_value(css, name, depth=0):
    """Resolve a custom property, following var() aliases to its literal value."""
    match = re.search(r'--%s\s*:\s*([^;}]+)[;}]' % re.escape(name), css)
    if not match or depth > 10:
        return None
    value = match.group(1).strip()
    alias = re.fullmatch(r'var\(\s*--([a-z0-9-]+)\s*\)', value)
    if alias:
        return token_value(css, alias.group(1), depth + 1)
    return value


def main():
    ds = read(DS)
    clean_ds = strip_comments(ds)
    typo = read(TYPO)
    clean_typo = strip_comments(typo)
    panel = strip_comments(read(PANEL))
    admin = strip_comments(read(ADMIN)) if os.path.exists(ADMIN) else ''
    views = read(VIEWS)

    print('design system file')
    check(os.path.exists(DS), 'design-system.css exists')
    defined = set(re.findall(r'(--nv-[a-z0-9-]+)\s*:', clean_ds))
    check(len(defined) > 80, 'defines a substantial token set (%d tokens)' % len(defined))
    type_tokens = set(re.findall(r'(--(?:font-family|font-weight|letter-spacing)-[a-z0-9-]+|--(?:text|type|line-height)-[a-z0-9-]+)\s*:', clean_typo))
    check(len(type_tokens) >= 60, 'typography.css defines the approved type tokens (%d)' % len(type_tokens))
    # typography.css is loaded on every page, so the legacy --nv-* aliases it
    # declares are as defined as the ones in design-system.css.
    typo_tokens = set(re.findall(r'(--nv-[a-z0-9-]+)\s*:', clean_typo))

    print('\nbrand colours')
    for hexv, name in BRAND.items():
        found = re.search(r'--nv-%s:\s*%s' % ('purple' if name == 'purple' else
                                             'slate' if name == 'slate' else
                                             'gold' if name == 'gold' else 'bg', hexv), ds, re.I)
        check(bool(found), 'brand %s is %s' % (name, hexv))

    print('\nevery consumed token is defined')
    missing = set()
    for source, label in ((panel, 'panel.css'), (clean_ds, 'design-system.css'), (clean_typo, 'typography.css')):
        for token in set(re.findall(r'var\(\s*(--nv-[a-z0-9-]+)', source)):
            if token not in defined and token not in type_tokens and token not in typo_tokens:
                missing.add((label, token))
    for label, token in sorted(missing):
        bad('%s uses undefined %s' % (label, token))
    if not missing:
        ok('no stylesheet references an undefined --nv-* token (%d checked)' % len(defined))

    print('\ndark theme parity')
    dark_block = re.search(r'\[data-theme="dark"\]\s*\{(.*?)\}', clean_ds, re.S)
    check(bool(dark_block), 'a dark theme block exists')
    if dark_block:
        dark = set(re.findall(r'(--nv-[a-z0-9-]+)\s*:', dark_block.group(1)))
        root_blocks = re.findall(r':root\s*\{(.*?)\}', clean_ds, re.S)
        light = set()
        for block in root_blocks:
            light |= set(re.findall(r'(--nv-[a-z0-9-]+)\s*:', block))
        # Colour roles only: --nv-text-measure is a sizing token that shares
        # the prefix and must not be demanded of the dark theme.
        semantic = {t for t in light if (t.startswith('--nv-surface') or t.startswith('--nv-border')
                    or t == '--nv-bg' or (t.startswith('--nv-text') and t != '--nv-text-measure'))}
        uncovered = semantic - dark
        check(not uncovered, 'dark theme overrides every surface/text role%s' %
              ('' if not uncovered else ': ' + ', '.join(sorted(uncovered))))

    print('\nno hardcoded colours in primitive components')
    culprits = []
    # Only the design-system file is held to the strict rule; page sheets are
    # checked for brand-colour drift instead, below.
    for block in re.finditer(r'\.nv-[a-z0-9_-]+[^{]*\{([^}]*)\}', clean_ds):
        body = block.group(1)
        for hexv in re.findall(r'#(?:[0-9a-fA-F]{3,8})\b', body):
            if hexv.upper() in ('#FFF', '#FFFFFF'):
                continue  # text on a filled primary button
            culprits.append((block.group(0).split('{')[0].strip()[:40], hexv))
    for selector, hexv in culprits[:10]:
        bad('component %s hardcodes %s' % (selector, hexv))
    if not culprits:
        ok('components use tokens rather than literal colours')

    print('\npage sheets defer to tokens')
    page_brand = set(re.findall(r'#(?:6A0DAD|708090|B8860B|F5F5F5)\b', panel + admin, re.I))
    check(not page_brand, 'panel/admin do not restate a brand colour%s' %
          ('' if not page_brand else ': ' + ', '.join(sorted(page_brand))))

    print('\nfonts')
    fonts = re.findall(r'@font-face\{[^}]*url\(([^)]+)\)', clean_typo)
    check(bool(fonts), 'font faces are declared (%d)' % len(fonts))
    for path in fonts:
        full = os.path.join(ASSETS, path.strip('\'"'))
        check(os.path.exists(full), 'font file present: %s' % path)

    print('\ncustom typeface')
    check(re.search(r"@font-face\{font-family:'Estedad'", clean_typo) is not None,
          'Estedad font faces are declared in the typography system')
    check(re.search(r"--font-family-base:\s*'Estedad'", clean_typo) is not None,
          'Estedad is first in the base font stack')
    check(re.search(r"--font-family-latin:\s*'Estedad'", clean_typo) is not None,
          'Estedad carries Latin text and numerals too')
    estedad_faces = re.findall(r"@font-face\{font-family:'Estedad';src:url\(Estedad-[A-Za-z]+\.ttf\)[^}]*font-weight:(\d{3});", clean_typo)
    check(sorted(estedad_faces) == ['400', '500', '600', '700', '900'],
          'all five real Estedad weights have a face (%s)' % ', '.join(estedad_faces))
    check(re.search(r'font-family:\s*var\(--nv-font-fa\)', panel) is not None,
          'the panel paints its body with the custom typeface token')

    print('\naccessibility guarantees')
    check(':focus-visible' in clean_ds, 'focus-visible styling exists')
    check('prefers-reduced-motion' in clean_ds, 'reduced-motion is respected')
    check('forced-colors' in clean_ds or 'forced-color-adjust' in clean_ds, 'high-contrast mode handled')
    check('pointer:coarse' in clean_ds, 'touch targets are enlarged on coarse pointers')
    check('nv-sr-only' in clean_ds, 'a screen-reader-only utility exists')

    print('\nwiring')
    check('typography.css' in views, 'views.php loads the typography system')
    typo_pos = views.find('typography.css')
    style_pos = views.find('style.css?v=')
    if typo_pos >= 0 and style_pos >= 0:
        check(typo_pos < style_pos, 'typography.css loads before style.css')
    check('design-system.css' in views, 'views.php loads the design system')
    ds_pos = views.find('design-system.css')
    panel_pos = views.find('panel.css?v=')
    admin_pos = views.find('admin.css?v=')
    if ds_pos >= 0 and panel_pos >= 0:
        check(ds_pos < panel_pos, 'the design system loads before panel.css')
    if ds_pos >= 0 and admin_pos >= 0:
        check(ds_pos < admin_pos, 'the design system loads before admin.css')

    print('\ncomponent coverage')
    required = ['nv-btn', 'nv-card', 'nv-input', 'nv-select', 'nv-textarea', 'nv-choice',
                'nv-switch', 'nv-badge', 'nv-alert', 'nv-empty', 'nv-skeleton',
                'nv-tabs', 'nv-tab', 'nv-crumbs', 'nv-pagination', 'nv-table',
                'nv-modal', 'nv-tooltip', 'nv-progress', 'nv-ring', 'nv-metric']
    have = set(re.findall(r'\.(nv-[a-z0-9_-]+)', clean_ds))
    lacking = [name for name in required if name not in have]
    check(not lacking, 'all required components are defined%s' %
          ('' if not lacking else ': missing ' + ', '.join(lacking)))

    states = ['hover', 'focus-visible', 'disabled', 'aria-busy', 'aria-invalid']
    spanning = [state for state in states if state in clean_ds]
    check(len(spanning) >= 4, 'interaction states defined: %s' % ', '.join(spanning))

    print('\nlayout and radius roles')
    compact_ds = re.sub(r'\s+', '', clean_ds)
    # Approved radius table, read through the role names the components use.
    radius_roles = {'nv-radius-button': '8px', 'nv-radius-input': '8px', 'nv-radius-card': '12px',
                    'nv-radius-card-lg': '16px', 'nv-radius-dropdown': '12px', 'nv-radius-code': '12px',
                    'nv-radius-modal': '16px', 'nv-radius-tooltip': '6px', 'nv-radius-badge': '6px',
                    'nv-radius-avatar': '50%'}
    for name, expected in radius_roles.items():
        check(token_value(clean_ds, name) == expected, '%s resolves to %s' % (name, expected))
    # Approved spacing column.
    spacing_roles = {'nv-space-page': '32px', 'nv-space-card': '20px', 'nv-space-panel': '24px',
                     'nv-space-section': '40px', 'nv-space-component': '16px'}
    for name, expected in spacing_roles.items():
        check(token_value(clean_ds, name) == expected, '%s is %s' % (name, expected))
    # Approved containers and grid.
    for name, expected in {'nv-container-sm': '768px', 'nv-container-md': '1200px', 'nv-container-lg': '1440px'}.items():
        check(token_value(clean_ds, name) == expected, '%s is %s' % (name, expected))
    check(token_value(clean_ds, 'nv-content-max') == '1200px',
          'the page content uses the approved 1200px container')
    check(token_value(clean_ds, 'nv-grid-cols') == '12' and token_value(clean_ds, 'nv-grid-gap') == '24px'
          and token_value(clean_ds, 'nv-grid-row-gap') == '24px', 'desktop grid is 12 columns on 24px gaps')
    check('--nv-grid-cols:8;--nv-grid-gap:16px;--nv-grid-row-gap:16px' in compact_ds,
          'tablet grid is 8 columns on 16px gaps')
    check('--nv-grid-cols:4;--nv-grid-gap:12px;--nv-grid-row-gap:16px' in compact_ds,
          'mobile grid is 4 columns on 12px column / 16px row gaps')
    check('--nv-space-page:16px;--nv-space-card:16px;--nv-space-panel:16px' in compact_ds
          and '--nv-space-section:32px;--nv-space-component:12px' in compact_ds,
          'mobile spacing column matches the approved compact values')
    # Primitives read the roles instead of repeating literals.
    primitives = {'.nv-btn{': 'nv-radius-button', '.nv-card{': 'nv-radius-card',
                  '.nv-input,.nv-select,.nv-textarea{': 'nv-radius-input',
                  '.nv-tooltip>[role="tooltip"]{': 'nv-radius-tooltip',
                  '.nv-badge{': 'nv-radius-badge', '.nv-modal{': 'nv-radius-modal'}
    for selector, role in primitives.items():
        check(re.search(re.escape(selector) + r'[^}]*border-radius:var\(--' + re.escape(role) + r'\)', compact_ds) is not None,
              '%s reads var(--%s)' % (selector[:-1], role))
    check(re.search(r'\.nv-card\{[^}]*padding:var\(--nv-space-card\)', compact_ds) is not None,
          '.nv-card padding reads the card spacing role')
    # Panel cards resolve both legacy names to the approved card role.
    compact_panel = re.sub(r'\s+', '', panel)
    check('--pn-radius:var(--nv-radius-card);' in compact_panel
          and '--pn-radius-sm:var(--nv-radius-card);' in compact_panel,
          'panel card radius aliases resolve to the approved card role')
    # The panel page frame uses the container, page padding and section gap roles.
    check(re.search(r'\.panel-content\{[^}]*max-width:var\(--nv-content-max\)', compact_panel) is not None,
          '.panel-content caps its width on the content container role')
    check(re.search(r'\.panel-content\{[^}]*padding:var\(--nv-space-page\)', compact_panel) is not None,
          '.panel-content page padding reads the page role')
    check(re.search(r'\.panel-content\{[^}]*gap:var\(--nv-space-section\)', compact_panel) is not None,
          '.panel-content section gap reads the section role')
    # The KPI rows share one auto-fit grid and keep the odd-card span on phones only.
    check(re.search(r'\.stat-grid[^{]*\{[^}]*grid-template-columns:repeat\(auto-fit,minmax\(min\(100%,240px\),1fr\)\)',
                    compact_panel) is not None,
          'the KPI grid picks its columns from the available width (240px track minimum)')
    odd_at = compact_panel.find('.stat-card:last-child:nth-child(odd)')
    check(odd_at > 0 and compact_panel.rfind('@media', 0, odd_at) > 0
          and 'max-width:767.98px' in compact_panel[compact_panel.rfind('@media', 0, odd_at):odd_at],
          'the odd last card spans the row inside the phone breakpoint only')

    print('\napproved typography scale')
    scale = {'display': ('2.25rem', '1.3'), 'h1': ('2rem', '1.4'), 'h2': ('1.625rem', '1.45'),
             'h3': ('1.375rem', '1.5'), 'h4': ('1.25rem', '1.5'), 'h5': ('1.125rem', '1.55'),
             'h6': ('1rem', '1.6'), 'body-lg': ('1rem', '1.8'), 'body': ('0.875rem', '1.8'),
             'body-sm': ('0.8125rem', '1.7'), 'caption': ('0.75rem', '1.6'),
             'overline': ('0.6875rem', '1.5')}
    for level, (size, lh) in scale.items():
        check(re.search(r'--text-%s-size:\s*%s\s*;' % (level, re.escape(size)), clean_typo) is not None,
              '%s size is %s' % (level, size))
        check(token_value(clean_typo, 'line-height-%s' % level) == lh,
              '%s line height is %s' % (level, lh))
    mobile = {'display': '2rem', 'h1': '1.75rem', 'h2': '1.5rem', 'h3': '1.3125rem',
              'h4': '1.1875rem', 'h5': '1.0625rem', 'h6': '0.9375rem'}
    for level, size in mobile.items():
        check(re.search(r'--type-mobile-%s:\s*%s\s*;' % (level, re.escape(size)), clean_typo) is not None,
              'mobile %s size is %s' % (level, size))
    weights = {'regular': '400', 'medium': '500', 'semibold': '600', 'bold': '700', 'black': '900'}
    for name, val in weights.items():
        check(re.search(r'--font-weight-%s:\s*%s\s*;' % (name, val), clean_typo) is not None,
              'weight %s is %s' % (name, val))
    check('font-synthesis:none' in clean_typo, 'no synthetic weights or slopes')
    # Every font-weight used by a product sheet comes from a token.
    literal_weights = []
    for path in sorted(os.listdir(ASSETS)):
        if not path.endswith('.css') or path in ('typography.css',):
            continue
        src = strip_comments(read(os.path.join(ASSETS, path)))
        for num in re.findall(r'font-weight\s*:\s*(\d{3})', src):
            if num not in weights.values():
                literal_weights.append((path, num))
    check(not literal_weights, 'no sheet uses a weight outside 400/500/600/700/900%s' %
          ('' if not literal_weights else ': ' + str(literal_weights[:5])))
    # Persian text carries no tracking by default.
    check('--letter-spacing-normal:0' in clean_typo, 'default letter spacing is zero for Persian joins')
    # The showcase renders the real tokens.
    showcase = read(os.path.join(ROOT, 'src', 'design_system_views.php'))
    for name in ('ds-type-fonts', 'ds-type-scale', 'ds-type-components', 'ds-type-language'):
        check(name in showcase, 'typography showcase section %s exists' % name)

    print('\n----------------------------------------')
    print('%d passed, %d failed' % (passed, failed))
    if failed:
        print('DESIGN SYSTEM CHECKS FAILED')
        return 1
    print('ALL DESIGN SYSTEM CHECKS PASSED')
    return 0


if __name__ == '__main__':
    sys.exit(main())
