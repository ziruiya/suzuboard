# allow_insecure - risk contract (verdict A, wave7-t2a2-008)

`allow_insecure` is an administrator opt-in node field (default `false`,
boolean-validated in `App\Http\Requests\Admin\ServerSave`). When enabled
for a node, generated client configurations instruct the client to skip TLS
certificate verification for that node (`skip-cert-verify=true` /
`allowInsecure=1` across Surge, Surfboard, Clash, ClashMeta, SingBox,
Stash, QuantumultX, Loon, General, Shadowrocket, and the node-side
projection in `NodeConfigProjection`).

## Risk and legitimate scope

- Risk: skipping certificate verification exposes the proxied connection
  to man-in-the-middle interception. There is no per-connection warning at
  the client end; the risk is accepted at configuration time.
- Legitimate scope is narrow: nodes terminating TLS with a self-signed
  certificate, and internal/test nodes not reachable with a publicly
  trusted certificate. It must not be enabled for ordinary public nodes.

## Controls in place (verdict A: retain + warn + audit)

1. The admin UI labels for the field carry an explicit warning in all
   shipped locales (en-US / zh-CN / ru-RU).
2. Every subscription/config build that ships at least one enabled node
   writes one row to `v2_admin_audit_log` with action
   `allow_insecure.subscription_build` (see
   `App\Services\AllowInsecureAudit`); enabled-node builds are therefore
   queryable and countable, and the enabled-node inventory can be derived
   from the `nodes` payload of those rows.
3. This document fixes the risk wording for the field.

## End-state direction

Verdict A is not the end state. Once the enabled-node inventory reaches
zero and stays zero, the field is to be abolished in a dedicated batch
(verdict option B: remove the field from validation, provisioners,
projection and every generator, with a migration/announcement plan for any
remaining self-signed nodes). No timetable is preset by the verdict.
