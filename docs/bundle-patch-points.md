# Bundle patch points — compiled-bundle surgical patches registry

The admin SPA and the user SPA ship as upstream-compiled bundles. This
repository carries a small set of deliberate surgical patches inside
those compiled files. **Any upstream bundle refresh (re-build / re-release
of either SPA) silently drops every patch in this file.** On such a
refresh, re-apply each point below by its text anchor, then run the
verification column before shipping.

Origin: SPA-contract review filing F-1 (2026-12-28). Patch commits:
`b598d10` + `028cc1f` (DB-02), `0a6e1ea` (F-P-06-33), `7824983`
(F-P-11-41). Maintained-source assets (`theme/suzu/assets/suzu-totp.js`,
blade views) are source, not patch points, and are not listed.

## Admin bundle — `public/assets/admin/assets/index-CEIYH7i8.js`

### BP-1 (b598d10, DB-02) — session getter reads the httpOnly cookie
- Anchor: `function Pf(){` next to `const Af="access_token"`.
- Patch: `Pf()` no longer returns the web-storage token. It purges
  `access_token` from storage and returns `{value:"cookie-session"}` when
  the `suzu_auth_session` cookie is present, `{value:null}` otherwise.
- Re-verify: grep `suzu_auth_session` hits inside `Pf`; admin login state
  survives reload with no token present in local/session storage.

### BP-2 (b598d10, DB-02) — logout calls the server logout endpoint
- Anchor: `function jf(){`.
- Patch: after clearing storage, fire-and-forget
  `POST /api/v2/passport/auth/logout` with header
  `X-Requested-With: XMLHttpRequest`, so the server clears the httpOnly
  cookie.
- Re-verify: grep `passport/auth/logout` hits inside `jf`; logging out
  actually invalidates the server session.

### BP-3 (b598d10, DB-02) — no Bearer header on cookie sessions
- Anchor: `"cookie-session"!==` in the request interceptor.
- Patch: the `Authorization` header is attached only when the session
  value is not `"cookie-session"`.
- Re-verify: grep the anchor; with a cookie session, API calls carry no
  `Authorization` header yet still authenticate.

### BP-4 (b598d10, DB-02) — login no longer persists the token
- Anchor: the success callback of `(e=>RL("/passport/auth/login",e))`.
- Patch: the storage write of the returned token
  (`Mf.set(Af, <token>, 259200)`) is removed.
- Re-verify: after login, no `access_token` key exists in web storage.

### BP-5 (028cc1f, DB-02 rework1) — EN client sends X-Requested-With
- Anchor: the `api/v2` axios client creation (`timeout:3e4,headers:{...}`).
- Patch: default headers gain `"X-Requested-With":"XMLHttpRequest"`.
- Re-verify: grep `X-Requested-With` adjacent to that client creation;
  cookie-bridged endpoints (guest support) stop rejecting requests.

### BP-6 (0a6e1ea, F-P-06-33) — machine credentials via grant→redeem reveal
- Anchors: `IT=async e=>`, `RT=async e=>`, `OT=async e=>` in the
  `/server/machine/` endpoint block.
- Patch: `IT` = POST `revealToken {id, confirm:true}`, then POST
  `redeemReveal {ticket}` when a `reveal_ticket` comes back; `RT` = same
  via `revealInstallCommand`; `OT` = POST `resetToken`, then auto-redeem
  the returned ticket. The old direct GET `getToken` / `installCommand`
  forms must not exist (the backend routes are deleted).
- Re-verify: grep `server/machine/getToken` and
  `server/machine/installCommand` = 0 hits; `redeemReveal` appears in all
  three functions; admin machine reveal works end to end (requires the
  `machine_reveal_admin_ids` setting seeded, see the reveal gate).

### BP-7 (0a6e1ea, F-P-06-33) — create-machine dialog redeems its ticket
- Anchor: the `"add"===` branch of the machine save success handler
  (next to `"messages.createSuccess"`).
- Patch: when the save response carries `reveal_ticket`, redeem it first
  and fill the dialog's token / install_command from the redeem response
  (previously read directly from `data.token` / `data.install_command`).
- Re-verify: grep `data.reveal_ticket` in the handler; creating a machine
  shows token + install command in the dialog.

## User bundle — `theme/suzu/assets/umi.js`

### BP-8 (028cc1f, DB-02 rework1) — TL client sends X-Requested-With
- Anchor: the default header block containing `"Content-Language"`.
- Patch: default headers gain `"X-Requested-With":"XMLHttpRequest"`.
- Re-verify: grep `X-Requested-With` adjacent to that header block.

### BP-9 (7824983, F-P-11-41) — token2Login manifest entry is POST
- Anchor: `{url:"/passport/auth/token2Login",method:"POST"}`.
- Patch: the endpoint manifest method for `token2Login` is `POST`
  (was `GET`); the backend rejects GET redemption with 400.
- Re-verify: grep the anchor exactly; `token2Login",method:"GET"` = 0.

### BP-10 (7824983, F-P-11-41) — mail-link exchange posts the fragment
- Anchor: `EN.post("/passport/auth/token2Login",{verify:`.
- Patch: the `?verify=…&redirect=…` mail-link exchange posts
  `{verify, redirect}` in the body instead of a GET query string (a GET
  would burn the one-time ticket on a 400).
- Re-verify: grep the anchor; `token2Login?verify=` = 0 hits; a mailed
  login link completes sign-in.

## Re-apply checklist (any upstream bundle refresh)

1. `node --check` on both bundle files.
2. Re-apply BP-1…BP-10 by anchor; a missing anchor means upstream moved
   the code — port the semantics, do not force the text.
3. Run every per-point grep above.
4. Run `MachineRevealTest`, `AccountPolicyTest`, `AdminTotpLoginTest`
   and the `suzu-totp` JS tests.
5. Smoke by hand: admin login/logout, machine token + install-command
   reveal, create-machine dialog, mailed login link.
