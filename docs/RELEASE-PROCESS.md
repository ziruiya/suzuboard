# SuzuBoard release process — version truth

The version displayed in the admin SPA footer, the custom admin pages
(admin layout footer) and the user theme comes from
`UpdateService::getCurrentVersion()`. Production images ship without a
`.git` directory, so the git-derived stamp cannot resolve there; the
service falls back to **`config/app.php` → `version`**, which is the
single version truth for shipped images.

## Rules

1. **Every release commit bumps `config/app.php` `version`** to the
   version being released (e.g. `1.4.25`), in the same commit as the
   release changes. A release that does not bump the constant is
   incomplete — the footers would keep showing the previous version.
2. **Deploy gate (mechanical, blocking):** before a candidate image is
   deployed, read the constant back from the built candidate and
   compare it with the target release version:
   `grep "'version'" config/app.php` inside the candidate tree (or
   `docker run --rm <image> grep "'version'" /www/config/app.php`).
   Mismatch → do not deploy.
3. **Post-deploy readback:** the admin footer (SPA and each custom
   admin page) must show `v<release version>`; the daily health patrol
   compares the footer version against the running image tag and flags
   any drift (patrol item in the Xboard health-check procedure).

## Display surfaces audited (2026-11-29)

- Admin SPA footer — `window.settings.version` (admin blade) →
  `getCurrentVersion()` → falls back to `config('app.version')`.
- Custom admin pages footer — `admin/layout.blade.php`, same service.
- User theme dashboard footer — theme blade, same service.
- No other surface reads `config('app.version')` (the constant has no
  other consumers in app/, config/ or resources/).
