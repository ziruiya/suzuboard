# Suzu Shell 0.1.0

Standalone hash-routed user portal and local routing reference. Node.js 24, standard library only. Run from `shell/`.

```sh
node build.mjs
node tests/contract.test.mjs
cp runtime-config.example.js dist/runtime-config.js
node server.mjs
```

The equivalent npm scripts are `build`, `test` and `serve`. Preview at http://127.0.0.1:8080/. The copy is for local preview only. The example contains placeholder links. Supply the registry-generated runtime script separately for each release. Without it the UI warns and uses defaults. Use a dedicated origin because startup clears all origin caches and unregisters service workers.

The preview proxies /s/, /api/ and /browser-api/ to one HTTP upstream. Defaults are SHELL_UPSTREAM=http://127.0.0.1:7001, SHELL_PROXY_TIMEOUT_MS=10000, SHELL_DIST=./dist and PORT=8080. Tests start a loopback stub and child server on ephemeral ports. If binding fails with EPERM, tests report the fallback and run both HTTP servers over Node duplex streams. This covers HTTP parsing, upgrade bytes and timeout handling but cannot verify TCP listening or child startup.

Keep VERSION and package.json in sync. Build replaces dist and hashes assets. The build manifest (Git revision, UTC timestamp and file digests) is written to BUILD-MANIFEST.json next to dist, never inside it, so a served or shared dist carries no source fingerprints; keep it with the release record before runtime configuration is added. Keep previous releases intact. Roll back by switching the static root to the previous dist with its matching runtime config. The registry version controls the refresh prompt independently of the shell version.

The nginx example is an unapproved draft. Verify the payment allowlist, subscription maps and host aliases separately before use.

same-host hosting — process/host-level isolation NOT claimed (M17).
