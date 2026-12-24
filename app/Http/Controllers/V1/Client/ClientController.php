<?php

namespace App\Http\Controllers\V1\Client;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Protocols\General;
use App\Services\Plugin\HookManager;
use App\Services\ServerService;
use App\Services\Shard\ShardDeliveryGuard;
use App\Services\SubscribeUpdateIntervalService;
use App\Services\UserService;
use App\Utils\Helper;
use Illuminate\Http\Request;

class ClientController extends Controller
{
    /**
     * Protocol prefix mapping for server names
     */
    private const PROTOCOL_PREFIXES = [
        'hysteria' => [
            1 => '[Hy]',
            2 => '[Hy2]'
        ],
        'vless' => '[vless]',
        'shadowsocks' => '[ss]',
        'vmess' => '[vmess]',
        'trojan' => '[trojan]',
        'tuic' => '[tuic]',
        'socks' => '[socks]',
        'anytls' => '[anytls]'
    ];


    public function subscribe(Request $request)
    {
        HookManager::call('client.subscribe.before');
        $request->validate([
            'types' => ['nullable', 'string'],
            'filter' => ['nullable', 'string'],
            'flag' => ['nullable', 'string'],
        ]);

        $user = $request->user();
        $userService = new UserService();

        if (!$userService->isAvailable($user)) {
            HookManager::call('client.subscribe.unavailable');
            return response('', 403, ['Content-Type' => 'text/plain']);
        }

        $response = $this->doSubscribe($request, $user);

        // SB-SUB-FRESH: a subscription response must never be served stale
        // from a cache, and every client format must be told how often to
        // re-check. Protocols that already advertise
        // `profile-update-interval` (Clash family, SingBox, Stash) keep
        // their own header; all other formats (Shadowrocket, QuantumultX,
        // General, Loon, Surge, Surfboard) gain it here so the advertised
        // interval is uniform across formats.
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');
        if (!$response->headers->has('profile-update-interval')) {
            $response->headers->set(
                'profile-update-interval',
                (string) app(SubscribeUpdateIntervalService::class)->hours()
            );
        }

        return $response;
    }

    public function doSubscribe(Request $request, $user, $servers = null)
    {
        if ($servers === null) {
            $authorised = ServerService::getAvailableServers($user);
            $servers = HookManager::filter('client.subscribe.servers', $authorised, $user, $request);
            // Shard B3 (INV-01 / 修-4): the filter is a
            // post-authorisation rewrite surface - while the
            // boundary switch is on, its result is constrained
            // back to the authorised set by ShardDeliveryGuard;
            // while off, the guard returns it untouched.
            $servers = ShardDeliveryGuard::constrain($user, $servers, $authorised);
        } else {
            // Explicit $servers injection is held to the same
            // boundary: it may narrow, never widen, the authorised
            // set (INV-01).
            $servers = ShardDeliveryGuard::constrain($user, $servers);
        }

        $clientInfo = $this->getClientInfo($request);

        $requestedTypes = $this->parseRequestedTypes($request->input('types'));
        $filterKeywords = $this->parseFilterKeywords($request->input('filter'));

        $protocolClassName = app('protocols.manager')->matchProtocolClassName($clientInfo['flag'])
            ?? General::class;

        $serversFiltered = $this->filterServers(
            servers: $servers,
            allowedTypes: $requestedTypes,
            filterKeywords: $filterKeywords
        );

        // F-P-04-02: the "filtered out" notice counts only servers the
        // keyword filter removed; servers the user excluded themselves
        // via the types parameter are not "filtered" by us.
        $afterTypes = $this->filterServers($servers, $requestedTypes, null);
        $this->setSubscribeInfoToServers($serversFiltered, $user, count($afterTypes) - count($serversFiltered));
        $serversFiltered = $this->addPrefixToServerName($serversFiltered);

        // Instantiate the protocol class with filtered servers and client info
        $protocolInstance = app()->make($protocolClassName, [
            'user' => $user,
            'servers' => $serversFiltered,
            'clientName' => $clientInfo['name'] ?? null,
            'clientVersion' => $clientInfo['version'] ?? null,
            'userAgent' => $clientInfo['flag'] ?? null
        ]);

        return $protocolInstance->handle();
    }

    /**
     * Parses the input string for requested server types.
     */
    private function parseRequestedTypes(?string $typeInputString): array
    {
        if (blank($typeInputString) || $typeInputString === 'all') {
            return Server::VALID_TYPES;
        }

        $requested = collect(preg_split('/[|,｜]+/', $typeInputString))
            ->map(fn($type) => trim($type))
            ->filter() // Remove empty strings that might result from multiple delimiters
            ->all();

        return array_values(array_intersect($requested, Server::VALID_TYPES));
    }

    /**
     * Parses the input string for filter keywords.
     */
    private function parseFilterKeywords(?string $filterInputString): ?array
    {
        if (blank($filterInputString)) {
            return null;
        }

        // F-P-04-03: the 20-char cap applies per keyword, not to the
        // whole string; an over-long single keyword is dropped on its
        // own instead of silently discarding the whole filter.
        $keywords = collect(preg_split('/[|,｜]+/', $filterInputString))
            ->map(fn($keyword) => trim($keyword))
            ->filter(fn($keyword) => $keyword !== '' && mb_strlen($keyword) <= 20)
            ->all();

        return $keywords !== [] ? $keywords : null;
    }

    /**
     * Filters servers based on allowed types and keywords.
     */
    private function filterServers(array $servers, array $allowedTypes, ?array $filterKeywords): array
    {
        return collect($servers)->filter(function ($server) use ($allowedTypes, $filterKeywords) {
            // Condition 1: Server type must be in the list of allowed types
            if (!in_array($server['type'], $allowedTypes, true)) {
                return false; // Filter out (don't keep)
            }

            // Condition 2: If filterKeywords are provided, at least one keyword must match
            if (!empty($filterKeywords)) { // Check if $filterKeywords is not empty
                $keywordMatch = collect($filterKeywords)->contains(function ($keyword) use ($server) {
                    return stripos($server['name'], $keyword) !== false
                        || in_array($keyword, $server['tags'] ?? []);
                });
                if (!$keywordMatch) {
                    return false; // Filter out if no keywords match
                }
            }
            // Keep the server if its type is allowed AND (no filter keywords OR at least one keyword matched)
            return true;
        })->values()->all();
    }

    private function getClientInfo(Request $request): array
    {
        $flag = strtolower($request->input('flag') ?? $request->header('User-Agent', ''));

        $clientName = null;
        $clientVersion = null;
        $flags = collect(app('protocols.flags'))->sortByDesc(fn($name) => strlen($name));
        foreach ($flags as $name) {
            if (!str_contains($flag, $name)) {
                continue;
            }

            $clientName = $name;
            $pattern = '/' . preg_quote($name, '/') . '[\/\s]+v?(\d+(?:\.\d+)*)(?=$|[\s\/;(])/';
            if (preg_match($pattern, $flag, $matches)) {
                $clientVersion = $matches[1];
            }
            break;
        }

        return [
            'flag' => $flag,
            'name' => $clientName,
            'version' => $clientVersion
        ];
    }

    // F-P-04-04: info rows are built from the first real server's
    // shape (protocol renderers need the keys) but must never be
    // connectable or indistinguishable from a real line: connection
    // fields are neutralised and the row is flagged subscribe_info.
    private function infoNode(array $template, string $name): array
    {
        return array_merge($template, [
            'name' => $name,
            'host' => 'info.invalid',
            'server_port' => 0,
            'port' => 0,
            'uuid' => '00000000-0000-0000-0000-000000000000',
            'subscribe_info' => true,
        ]);
    }

    private function setSubscribeInfoToServers(&$servers, $user, $rejectServerCount = 0)
    {
        if (!isset($servers[0]))
            return;
        if ($rejectServerCount > 0) {
            array_unshift($servers, $this->infoNode($servers[0], "过滤掉{$rejectServerCount}条线路"));
        }
        if (!(int) admin_setting('show_info_to_server_enable', 0))
            return;
        $useTraffic = $user['u'] + $user['d'];
        $totalTraffic = $user['transfer_enable'];
        $remainingTraffic = Helper::trafficConvert($totalTraffic - $useTraffic);
        $expiredDate = $user['expired_at'] ? date('Y-m-d', $user['expired_at']) : __('长期有效');
        $userService = new UserService();
        $resetDay = $userService->getResetDay($user);
        array_unshift($servers, $this->infoNode($servers[0], "套餐到期：{$expiredDate}"));
        if ($resetDay) {
            array_unshift($servers, $this->infoNode($servers[0], "距离下次重置剩余：{$resetDay} 天"));
        }
        array_unshift($servers, $this->infoNode($servers[0], "剩余流量：{$remainingTraffic}"));
    }

    private function addPrefixToServerName(array $servers): array
    {
        if (!admin_setting('show_protocol_to_server_enable', false)) {
            return $servers;
        }
        return collect($servers)
            ->map(function (array $server): array {
                $server['name'] = $this->getPrefixedServerName($server);
                return $server;
            })
            ->all();
    }

    private function getPrefixedServerName(array $server): string
    {
        $type = $server['type'] ?? '';
        if (!isset(self::PROTOCOL_PREFIXES[$type])) {
            return $server['name'] ?? '';
        }
        $prefix = is_array(self::PROTOCOL_PREFIXES[$type])
            ? self::PROTOCOL_PREFIXES[$type][$server['protocol_settings']['version'] ?? 1] ?? ''
            : self::PROTOCOL_PREFIXES[$type];
        return $prefix . ($server['name'] ?? '');
    }
}
