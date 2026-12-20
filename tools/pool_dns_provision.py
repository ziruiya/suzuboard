#!/usr/bin/env python3
"""Per-label DNS writer for the domain pool (verdict 2.2: one individual
CNAME per label, no wildcard DNS; unregistered labels stay unanswered).

Reads a labels JSON exported by `php artisan pool:labels-export`, creates
one CNAME per label in the Cloudflare zone pointing at the pool Pull
Zone edge name, and writes a refs JSON for `pool:labels-import-refs`.

Credential: POOL_CF_API_TOKEN env if set, otherwise the registered
custom.cloudflare connector surrogate (Muse VM only). The token value
is never printed or written to disk.

Usage:
  pool_dns_provision.py write  --labels labels.json --zone-id <id> --target <edge.b-cdn.net> --out refs.json
  pool_dns_provision.py verify --labels labels.json --zone-id <id> [--expect-absent <fqdn>]
"""
import argparse, json, os, sys, urllib.request, urllib.error

BASE = "https://api.cloudflare.com/client/v4"

def make_opener():
    return urllib.request.build_opener(type("NoRedirect", (urllib.request.HTTPRedirectHandler,), {"redirect_request": lambda *a: (_ for _ in ()).throw(RuntimeError("redirect refused"))})())

def call(method, path, body=None, token=None):
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(BASE + path, data=data, method=method)
    req.add_header("Content-Type", "application/json")
    if token:
        req.add_header("Authorization", "Bearer " + token)
    else:
        sys.path.insert(0, "/opt/muse/skills/custom-connector-setup/bin")
        from dynamic_credentials import add_surrogate_to_request
        add_surrogate_to_request(req, "custom.cloudflare", allowed_hosts=["api.cloudflare.com"])
    try:
        with make_opener().open(req, timeout=30) as resp:
            return json.loads(resp.read().decode())
    except urllib.error.HTTPError as e:
        return json.loads(e.read().decode())

def list_records(zone, token):
    out, page = {}, 1
    while True:
        d = call("GET", f"/zones/{zone}/dns_records?per_page=100&page={page}", token=token)
        if not d.get("success"):
            raise SystemExit("list failed: " + json.dumps(d.get("errors")))
        for r in d.get("result") or []:
            out[r["name"]] = r
        if page >= ((d.get("result_info") or {}).get("total_pages") or 1):
            return out
        page += 1

def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("mode", choices=["write", "verify"])
    ap.add_argument("--labels", required=True)
    ap.add_argument("--zone-id", required=True)
    ap.add_argument("--target", required=True)  # FIX2-F2: Bunny test edge host passed explicitly; no operational default in repo
    ap.add_argument("--out", default="refs.json")
    ap.add_argument("--expect-absent", default=None)
    a = ap.parse_args()
    token = os.environ.get("POOL_CF_API_TOKEN")
    labels = json.load(open(a.labels))
    existing = list_records(a.zone_id, token)
    if a.mode == "write":
        refs, created, skipped = [], 0, 0
        for row in labels:
            fqdn = row["fqdn"]
            if fqdn in existing:
                refs.append({"fqdn": fqdn, "cf_record_id": existing[fqdn]["id"]}); skipped += 1; continue
            d = call("POST", f"/zones/{a.zone_id}/dns_records", {"type": "CNAME", "name": fqdn, "content": a.target, "proxied": False, "ttl": 60}, token=token)
            if not d.get("success"):
                raise SystemExit(f"create failed for {fqdn}: " + json.dumps(d.get("errors")))
            refs.append({"fqdn": fqdn, "cf_record_id": d["result"]["id"]}); created += 1
        json.dump(refs, open(a.out, "w"), indent=1)
        print(f"created={created} already_present={skipped} total={len(refs)} target={a.target}")
    else:
        missing = [r["fqdn"] for r in labels if r["fqdn"] not in existing]
        wrong = [r["fqdn"] for r in labels if r["fqdn"] in existing and existing[r["fqdn"]].get("content") != a.target]
        print(f"in_zone={len(labels) - len(missing)}/{len(labels)} missing={missing} wrong_target={wrong}")
        if a.expect_absent:
            print(f"expect_absent {a.expect_absent}: in_zone={a.expect_absent in existing}")
        # Public resolution via Cloudflare DoH
        import urllib.parse
        def doh(name):
            url = "https://cloudflare-dns.com/dns-query?" + urllib.parse.urlencode({"name": name, "type": "CNAME"})
            req = urllib.request.Request(url, headers={"accept": "application/dns-json"})
            with urllib.request.urlopen(req, timeout=20) as resp:
                return json.loads(resp.read().decode())
        for row in labels[:3] + labels[-1:]:
            d = doh(row["fqdn"])
            ans = [x["data"] for x in d.get("Answer") or []]
            print(f"doh {row['fqdn']}: Status={d.get('Status')} Answer={ans}")
        if a.expect_absent:
            d = doh(a.expect_absent)
            print(f"doh {a.expect_absent}: Status={d.get('Status')} Answer={d.get('Answer')}")

if __name__ == "__main__":
    main()
