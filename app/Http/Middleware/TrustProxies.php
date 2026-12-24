<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

/**
 * Bunny 列表由 ops/brc-phase4/scripts/gen-bunny-ranges.sh 生成。
 * 刷新后同时审查 nginx/PHP 两份差异，重跑链路测试并在发布时重载常驻进程。
 * 仅信任名单内的直接对端，未列出的公网对端即使伪造 XFF 也保留原 IP。
 */
class TrustProxies extends Middleware
{
    /**
     * 可信代理列表
     * @var array<int, string>|string|null
     */
    protected $proxies = [
        "173.245.48.0/20",
        "103.21.244.0/22",
        "103.22.200.0/22",
        "103.31.4.0/22",
        "141.101.64.0/18",
        "108.162.192.0/18",
        "190.93.240.0/20",
        "188.114.96.0/20",
        "197.234.240.0/22",
        "198.41.128.0/17",
        "162.158.0.0/15",
        "104.16.0.0/13",
        "104.24.0.0/14",
        "172.64.0.0/13",
        "131.0.72.0/22",
        // F-P-10-24: only loopback is trusted unconditionally. Whole
        // private ranges (10/8, 172.16/12, 192.168/16, 169.254/16) are
        // no longer trusted by default: any peer that can reach the
        // origin from inside the network (including an SSRF landing
        // point) could otherwise forge X-Forwarded-* and thus the
        // client IP / host / scheme. Deployments whose reverse proxy
        // genuinely sits on a private address must list that exact
        // address/range in config/trustedproxy-private.php (see the
        // constructor below).
        "127.0.0.0/8",
        "::1/128",
    ];

    public function __construct()
    {
        // F-P-10-23: the generated Bunny range file is optional at
        // runtime — a missing file must degrade to the static list
        // above, never fatal every request in the constructor.
        $bunnyFile = config_path('trustedproxy-bunny.php');
        if (is_file($bunnyFile)) {
            $bunny = require $bunnyFile;
            if (is_array($bunny)) {
                $this->proxies = array_merge($this->proxies, $bunny);
            }
        }
        $privateFile = config_path('trustedproxy-private.php');
        if (is_file($privateFile)) {
            $private = require $privateFile;
            if (is_array($private)) {
                $this->proxies = array_merge($this->proxies, $private);
            }
        }
    }

    /**
     * 代理头映射
     * @var int
     */
    // F-P-10-24: X-Forwarded-Host is no longer trusted — host判定 must
    // not be forgeable by a proxy peer (see ServerController handshake,
    // F-P-10-08). FOR / PORT / PROTO / AWS_ELB remain for the listed
    // CDN ranges above.
    protected $headers =
    Request::HEADER_X_FORWARDED_FOR |
    Request::HEADER_X_FORWARDED_PORT |
    Request::HEADER_X_FORWARDED_PROTO |
    Request::HEADER_X_FORWARDED_AWS_ELB;
}
