<?php

namespace App\Services\Autoheal;

/**
 * Authoritative DNS readback (M-06-R1): resolves a domain's A records by
 * asking one of its authoritative nameservers DIRECTLY over UDP, so the
 * "expected" side of the DNS expectation pair comes from a real
 * authoritative answer - never from hand-seeded metadata. Returns null
 * when no authoritative answer could be obtained (expectation then
 * stays unconfirmed and no divergence event may fire).
 */
class DnsAuthoritative
{
    /** @return array{ips: array<int,string>, ns: string}|null */
    public static function lookupA(string $domain): ?array
    {
        $nsRecords = @dns_get_record($domain, DNS_NS);
        if (!is_array($nsRecords) || !$nsRecords) {
            return null;
        }
        foreach ($nsRecords as $nsRec) {
            $nsHost = $nsRec['target'] ?? null;
            if (!$nsHost) {
                continue;
            }
            $nsIps = [];
            $aRecs = @dns_get_record($nsHost, DNS_A);
            if (is_array($aRecs)) {
                foreach ($aRecs as $r) {
                    if (!empty($r['ip'])) {
                        $nsIps[] = $r['ip'];
                    }
                }
            }
            foreach ($nsIps as $nsIp) {
                $ips = self::queryA($nsIp, $domain);
                if ($ips !== null) {
                    sort($ips);
                    return ['ips' => $ips, 'ns' => $nsHost];
                }
            }
        }
        return null;
    }

    /** Minimal DNS A query over UDP. Null on any failure. */
    private static function queryA(string $serverIp, string $domain): ?array
    {
        $id = random_int(1, 65535);
        $packet = pack('nnnnnn', $id, 0x0100, 1, 0, 0, 0);
        foreach (explode('.', $domain) as $label) {
            $packet .= chr(strlen($label)) . $label;
        }
        $packet .= "\0" . pack('nn', 1, 1); // QTYPE A, QCLASS IN
        $sock = @fsockopen('udp://' . $serverIp, 53, $errno, $errstr, 2.0);
        if (!$sock) {
            return null;
        }
        stream_set_timeout($sock, 2);
        $sent = @fwrite($sock, $packet);
        if ($sent === false) {
            fclose($sock);
            return null;
        }
        $resp = @fread($sock, 2048);
        fclose($sock);
        if ($resp === false || strlen($resp) < 12) {
            return null;
        }
        $head = unpack('nid/nflags/nqd/nan/nns/nar', substr($resp, 0, 12));
        // Trust checks (M-06-R2): matching id, AA (authoritative answer)
        // bit set, RCODE = 0 (no error), TC (truncation) clear, at least
        // one answer. Anything else is not authoritative evidence.
        if ($head['id'] !== $id || $head['an'] < 1
            || ($head['flags'] & 0x0400) === 0
            || ($head['flags'] & 0x000F) !== 0
            || ($head['flags'] & 0x0200) !== 0) {
            return null;
        }
        $off = 12;
        for ($i = 0; $i < $head['qd']; $i++) {
            $off = self::skipName($resp, $off);
            $off += 4;
        }
        $ips = [];
        for ($i = 0; $i < $head['an']; $i++) {
            $off = self::skipName($resp, $off);
            if ($off + 10 > strlen($resp)) {
                return null;
            }
            $rr = unpack('ntype/nclass/Nttl/nrdlen', substr($resp, $off, 10));
            $off += 10;
            if ($rr['type'] === 1 && $rr['rdlen'] === 4 && $off + 4 <= strlen($resp)) {
                $ips[] = implode('.', unpack('C4', substr($resp, $off, 4)));
            }
            $off += $rr['rdlen'];
        }
        return $ips;
    }

    private static function skipName(string $msg, int $off): int
    {
        $len = strlen($msg);
        while ($off < $len) {
            $l = ord($msg[$off]);
            if ($l === 0) {
                return $off + 1;
            }
            if (($l & 0xC0) === 0xC0) {
                return $off + 2; // compression pointer
            }
            $off += 1 + $l;
        }
        return $off;
    }
}
