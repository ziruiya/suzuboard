<?php

return [
    /*
     * SB-RELAY-01 relay listen-port pool (F-P-29-08). Defaults are the
     * 2026-11-25 preflight inventory (20000-28999, zero listeners on
     * every reachable machine). Move the pool here (or via env) when a
     * deployment needs a different range — no code change required.
     */
    'port_pool_min' => (int) env('RELAY_PORT_POOL_MIN', 20000),
    'port_pool_max' => (int) env('RELAY_PORT_POOL_MAX', 28999),
];
