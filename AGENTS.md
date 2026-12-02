# Working rules for this repo

The shop app here is an imported, finished codebase. Change it the way its own code is written.

## Ponytail — the smallest complete change

Adopted from `ponytail` (MIT, Dietrich Gebert); full text in `.agents/skills/ponytail/SKILL.md`.

Before writing, read the code the change touches and list what it must reach: callers, tests,
templates, CSS, fixtures. Then take the first rung that fully works:

1. Does it need to exist? Drop features and options nobody asked for, and say so in one line.
2. Already in this codebase (helper, service, template partial, token)? Use it their way.
3. Standard library or platform feature? Use it, unless the project has its own.
4. An installed dependency? Use it. Never add a dependency for a few lines.
5. Can it be one clear line? One line.
6. Otherwise, the minimum code that works.

Finish everything the change needs, including callers and tests. Never cut validation at trust
boundaries, error handling that prevents data loss, security, or accessibility. A shortcut with a
known limit gets `shortcut: <limit>, <when to upgrade>`.

## UI Humanizer — interfaces that do not feel machine-made

Adopted from `ui-humanizer` (MIT, Cleisson Barbosa); full text in
`.agents/skills/ui-humanizer/SKILL.md`. The storefront already has a token system
(`public_html/assets/site/themes.css`, `site.css` `:root` variables), so extend it, never restyle
from scratch.

Checklist for any storefront change:

- Semantic tokens (`--c-ink`, `--c-line`, `--radius`) instead of raw values; reuse the type scale.
- Real interaction feedback: hover lift, `:focus-visible` ring, busy/empty states, not `opacity: .8`.
- Copy a person would write on empty, error and loading states; keep it in
  `private/app/storefront/strings.php` where the templates already read copy from.
- Contrast at least 4.5:1 for text; keyboard reachable; `prefers-reduced-motion` respected.
- Leave class names, ids and `data-*` hooks alone: other CSS and `site.js` select them.

## Verifying a change

`tools/php -l` on touched PHP, `node --check` on touched JS, then `./tools/start-web.sh` and a
request for each affected page (expect 200). Say plainly what was not checked — a CSS or template
change is unverified until someone looks at the page.
