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
        // F-P-15-25: a label longer than 63 bytes cannot be encoded in
        // the single length byte (chr() wraps modulo 256 and the packet
        // length desynchronises from the content). Reject oversized
        // labels / names outright instead of emitting a malformed query.
        $labels = explode('.', $domain);
        foreach ($labels as $label) {
            if ($label === '' || strlen($label) > 63) {
                return null;
            }
        }
        if (strlen($domain) > 253) {
            return null;
        }
        $id = random_int(1, 65535);
        $packet = pack('nnnnnn', $id, 0x0100, 1, 0, 0, 0);
        foreach ($labels as $label) {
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
        // F-P-15-26: only collect A records whose owner is the queried
        // name or a name reached from it through the answer's own CNAME
        // chain. A records owned by unrelated names in the same answer
        // must not pollute the expected IP set.
        $ips = [];
        $expected = strtolower(rtrim($domain, '.'));
        for ($i = 0; $i < $head['an']; $i++) {
            [$owner, $nameEnd] = self::readName($resp, $off);
            if ($nameEnd === null) {
                return null;
            }
            $off = $nameEnd;
            if ($off + 10 > strlen($resp)) {
                return null;
            }
            $rr = unpack('ntype/nclass/Nttl/nrdlen', substr($resp, $off, 10));
            $off += 10;
            if ($off + $rr['rdlen'] > strlen($resp)) {
                return null;
            }
            if (strtolower($owner) === $expected && $rr['type'] === 5 && $rr['rdlen'] > 0) {
                // CNAME: the chain continues at the target name.
                [$target] = self::readName($resp, $off);
                if ($target === null) {
                    return null;
                }
                $expected = strtolower($target);
            } elseif (strtolower($owner) === $expected && $rr['type'] === 1 && $rr['rdlen'] === 4) {
                $ips[] = implode('.', unpack('C4', substr($resp, $off, 4)));
            }
            $off += $rr['rdlen'];
        }
        return $ips;
    }

    /**
     * Expand a possibly-compressed DNS name at $off.
     *
     * @return array{0: ?string, 1: ?int} the lower-cased-comparison-ready
     *         name (as written) and the offset just past the name in the
     *         original stream (past the first compression pointer when
     *         one is used); [null, null] on malformed input.
     */
    private static function readName(string $msg, int $off): array
    {
        $len = strlen($msg);
        $labels = [];
        $end = null;
        $jumps = 0;
        while ($off < $len) {
            $l = ord($msg[$off]);
            if ($l === 0) {
                return [implode('.', $labels), $end ?? $off + 1];
            }
            if (($l & 0xC0) === 0xC0) {
                if ($off + 1 >= $len) {
                    return [null, null];
                }
                if ($end === null) {
                    $end = $off + 2;
                }
                $off = (($l & 0x3F) << 8) | ord($msg[$off + 1]);
                if (++$jumps > 10) {
                    return [null, null];
                }
                continue;
            }
            if (($l & 0xC0) !== 0 || $off + 1 + $l > $len) {
                return [null, null];
            }
            $labels[] = substr($msg, $off + 1, $l);
            $off += 1 + $l;
        }
        return [null, null];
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
