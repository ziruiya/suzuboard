{{-- SuzuBoard native-chrome layout for the custom admin pages
     (中转管理 / 企业库存 / 机器履约 / 线路健康).

     These pages are server-rendered Blade pages, but they must look and
     navigate like native pages of the prebuilt admin SPA. This layout
     replicates the SPA shell (sidebar with all native groups plus the
     运维管理 group for the custom pages, topbar with menu search, footer
     with the real backend version) using the SPA's own dist stylesheet
     and design tokens, so a dist replacement keeps the look in sync.

     The sidebar menu entries injected into the live SPA itself live in
     public/suzu-assets/admin-ext.js (loaded by admin.blade.php). --}}
@php
  $sp = admin_setting('secure_path', admin_setting('frontend_admin_path', \App\Support\AdminSecurePath::fallback()));
  $appTitle = $title ?? admin_setting('app_name', 'Suzu');
  $appVersion = app(\App\Services\UpdateService::class)->getCurrentVersion();
  $manifestPath = public_path('assets/admin/manifest.json');
  $manifest = file_exists($manifestPath) ? json_decode(file_get_contents($manifestPath), true) : null;
  $entryChunk = is_array($manifest) ? ($manifest['index.html'] ?? null) : null;
  $adminStyles = [];
  if (is_array($entryChunk)) {
    $visited = [];
    $collectCss = function ($chunkName) use (&$collectCss, &$manifest, &$visited, &$adminStyles) {
      if (isset($visited[$chunkName]) || !isset($manifest[$chunkName]) || !is_array($manifest[$chunkName])) return;
      $visited[$chunkName] = true;
      $chunk = $manifest[$chunkName];
      if (!empty($chunk['css']) && is_array($chunk['css'])) {
        foreach ($chunk['css'] as $cssFile) $adminStyles[$cssFile] = $cssFile;
      }
      if (!empty($chunk['imports']) && is_array($chunk['imports'])) {
        foreach ($chunk['imports'] as $import) $collectCss($import);
      }
    };
    $collectCss('index.html');
  }
  $active = $active ?? '';
  // Lucide icon inner SVG (24 viewBox, stroke style applied by the wrapper).
  $ic = [
    'dashboard' => '<rect width="7" height="9" x="3" y="3" rx="1"/><rect width="7" height="5" x="14" y="3" rx="1"/><rect width="7" height="9" x="14" y="12" rx="1"/><rect width="7" height="5" x="3" y="16" rx="1"/>',
    'sliders' => '<line x1="21" x2="14" y1="4" y2="4"/><line x1="10" x2="3" y1="4" y2="4"/><line x1="21" x2="12" y1="12" y2="12"/><line x1="8" x2="3" y1="12" y2="12"/><line x1="21" x2="16" y1="20" y2="20"/><line x1="12" x2="3" y1="20" y2="20"/><line x1="14" x2="14" y1="2" y2="6"/><line x1="8" x2="8" y1="10" y2="14"/><line x1="16" x2="16" y1="18" y2="22"/>',
    'wrench' => '<path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/>',
    'shapes' => '<path d="M8.3 3.7a2 2 0 0 0-3.6 0L2.5 9a2 2 0 1 0 1.7 3h7.6a2 2 0 1 0 1.7-3Z"/><rect x="3" y="14" width="7" height="7" rx="1"/><circle cx="17.5" cy="17.5" r="3.5"/>',
    'image' => '<rect width="18" height="18" x="3" y="3" rx="2" ry="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"/>',
    'megaphone' => '<path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/>',
    'card' => '<rect width="20" height="14" x="2" y="5" rx="2"/><line x1="2" x2="22" y1="10" y2="10"/>',
    'book' => '<path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"/><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"/>',
    'network' => '<rect width="6" height="6" x="9" y="2" rx="1"/><rect width="6" height="6" x="2" y="16" rx="1"/><rect width="6" height="6" x="16" y="16" rx="1"/><path d="M12 8v4a2 2 0 0 0 2 2h2"/><path d="M12 12a2 2 0 0 1-2 2H8"/>',
    'server' => '<rect width="20" height="8" x="2" y="2" rx="2" ry="2"/><rect width="20" height="8" x="2" y="14" rx="2" ry="2"/><line x1="6" x2="6.01" y1="6" y2="6"/><line x1="6" x2="6.01" y1="18" y2="18"/>',
    'list-tree' => '<path d="M21 12h-8"/><path d="M21 6H8"/><path d="M21 18h-8"/><path d="M3 6v4c0 1.1.9 2 2 2h3"/><path d="M3 10v6c0 1.1.9 2 2 2h3"/>',
    'shield' => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1.17 1.17 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/>',
    'route' => '<circle cx="6" cy="19" r="3"/><path d="M9 19h8.5a3.5 3.5 0 0 0 0-7h-11a3.5 3.5 0 0 1 0-7H15"/><circle cx="18" cy="5" r="3"/>',
    'gauge' => '<path d="m12 14 4-4"/><path d="M3.34 19a10 10 0 1 1 17.32 0z"/>',
    'swap' => '<path d="M8 3 4 7l4 4"/><path d="M4 7h16"/><path d="m16 21 4-4-4-4"/><path d="M20 17H4"/>',
    'package' => '<path d="M11 21.73a2 2 0 0 1-2 0l-4-2A2 2 0 0 1 4 18V7a2 2 0 0 1 1.59-1.85l4-1.3a2 2 0 0 1 1.24 0l4 1.28A2 2 0 0 1 20 7v11a2 2 0 0 1-1 1.73l-4 2a2 2 0 0 1-2 0Z"/><path d="M12 22V12"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="m7.5 4.27 9 5.15"/>',
    'clipboard' => '<rect width="8" height="4" x="8" y="2" rx="1" ry="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="m9 14 2 2 4-4"/>',
    'activity' => '<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>',
    'cart' => '<circle cx="8" cy="21" r="1"/><circle cx="19" cy="21" r="1"/><path d="M2.05 2.05h2l2.66 12.42a2 2 0 0 0 2 1.58h9.78a2 2 0 0 0 1.95-1.57l1.65-7.43H5.12"/>',
    'ticket' => '<path d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2Z"/><path d="M13 5v2"/><path d="M13 17v2"/><path d="M13 11v2"/>',
    'gift' => '<rect x="3" y="8" width="18" height="4" rx="1"/><path d="M12 8v13"/><path d="M19 12v7a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2v-7"/><path d="M7.5 8a2.5 2.5 0 0 1 0-5A4.8 8 0 0 1 12 8a4.8 8 0 0 1 4.5-5 2.5 2.5 0 0 1 0 5"/>',
    'users' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
    'user' => '<path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
    'message' => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
    'search' => '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
    'chev' => '<path d="m6 9 6 6 6-6"/>',
  ];
  $icon = function ($name) use ($ic) {
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' . ($ic[$name] ?? '') . '</svg>';
  };
  $navGroups = [
    ['label' => null, 'icon' => null, 'items' => [
      ['label' => '仪表盘', 'href' => '#/', 'key' => 'dashboard', 'icon' => 'dashboard'],
    ]],
    ['label' => '系统管理', 'icon' => 'sliders', 'items' => [
      ['label' => '系统配置', 'href' => '#/config/system', 'icon' => 'wrench'],
      ['label' => '插件管理', 'href' => '#/config/plugin', 'icon' => 'shapes'],
      ['label' => '主题配置', 'href' => '#/config/theme', 'icon' => 'image'],
      ['label' => '公告管理', 'href' => '#/config/notice', 'icon' => 'megaphone'],
      ['label' => '支付配置', 'href' => '#/config/payment', 'icon' => 'card'],
      ['label' => '知识库管理', 'href' => '#/config/knowledge', 'icon' => 'book'],
    ]],
    ['label' => '节点管理', 'icon' => 'network', 'items' => [
      ['label' => '服务器管理', 'href' => '#/server/machine', 'icon' => 'server'],
      ['label' => '节点管理', 'href' => '#/server/manage', 'icon' => 'list-tree'],
      ['label' => '权限组管理', 'href' => '#/server/group', 'icon' => 'shield'],
      ['label' => '路由管理', 'href' => '#/server/route', 'icon' => 'route'],
    ]],
    ['label' => '运维管理', 'icon' => 'gauge', 'items' => [
      ['label' => '中转管理', 'href' => '/' . $sp . '/suzu-relay', 'key' => 'relay', 'icon' => 'swap'],
      ['label' => '企业库存', 'href' => '/' . $sp . '/suzu-enterprise', 'key' => 'enterprise', 'icon' => 'package'],
      ['label' => '机器履约', 'href' => '/' . $sp . '/suzu-machine-orders', 'key' => 'fulfillment', 'icon' => 'clipboard'],
      ['label' => '组别管理', 'href' => '/' . $sp . '/suzu-shards', 'key' => 'shards', 'icon' => 'network'],
      ['label' => '异常队列', 'href' => '/' . $sp . '/suzu-shard-exceptions', 'key' => 'shard-exceptions', 'icon' => 'activity'],
      ['label' => '线路健康', 'href' => '/' . $sp . '/suzu-health', 'key' => 'health', 'icon' => 'activity'],
      ['label' => '分发状态', 'href' => '/' . $sp . '/suzu-distribution', 'key' => 'distribution', 'icon' => 'route'],
      ['label' => '浏览记录', 'href' => '/' . $sp . '/suzu-browse-log', 'key' => 'browse-log', 'icon' => 'search'],
      ['label' => '客服桥设置', 'href' => '/' . $sp . '/suzu-support', 'key' => 'support', 'icon' => 'message'],
      ['label' => '两步验证', 'href' => '/' . $sp . '/suzu-totp', 'key' => 'totp', 'icon' => 'shield'],
    ]],
    ['label' => '订阅管理', 'icon' => 'card', 'items' => [
      ['label' => '套餐管理', 'href' => '#/finance/plan', 'icon' => 'package'],
      ['label' => '订单管理', 'href' => '#/finance/order', 'icon' => 'cart'],
      ['label' => '优惠券管理', 'href' => '#/finance/coupon', 'icon' => 'ticket'],
      ['label' => '礼品卡管理', 'href' => '#/finance/gift-card', 'icon' => 'gift'],
    ]],
    ['label' => '用户管理', 'icon' => 'users', 'items' => [
      ['label' => '用户管理', 'href' => '#/user/manage', 'icon' => 'user'],
    ]],
  ];
  $spaHref = function ($href) use ($sp) {
    return str_starts_with($href, '#') ? '/' . $sp . $href : $href;
  };
@endphp
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $pageTitle ?? '' }} · {{ $appTitle }}</title>
<style>
  /* Fallback design tokens (SPA light theme). The dist stylesheet is
     linked after this block and overrides these values when present;
     they only take effect if the manifest/CSS is unavailable (M-10). */
  :root { --background: 0 0% 100%; --foreground: 222.2 84% 4.9%; --card: 0 0% 100%; --card-foreground: 222.2 84% 4.9%; --popover: 0 0% 100%; --popover-foreground: 222.2 84% 4.9%; --primary: 222.2 47.4% 11.2%; --primary-foreground: 210 40% 98%; --secondary: 210 40% 96.1%; --secondary-foreground: 222.2 47.4% 11.2%; --muted: 210 40% 96.1%; --muted-foreground: 215.4 16.3% 46.9%; --accent: 210 40% 96.1%; --accent-foreground: 222.2 47.4% 11.2%; --destructive: 0 84.2% 60.2%; --border: 214.3 31.8% 91.4%; --input: 214.3 31.8% 91.4%; --ring: 222.2 84% 4.9%; --radius: .5rem; }
</style>
@foreach($adminStyles as $css)
  <link rel="stylesheet" crossorigin href="/assets/admin/{{ $css }}" />
@endforeach
<style>
  html, body { height: 100%; }
  body { background: hsl(var(--background)); color: hsl(var(--foreground)); }
  .sz-side { position: fixed; top: 0; bottom: 0; left: 0; width: 16rem; z-index: 50; display: flex; flex-direction: column; background: hsl(var(--background)); border-right: 2px solid hsl(var(--muted)); }
  .sz-brand { display: flex; align-items: center; gap: .5rem; padding: .75rem 1rem; box-shadow: 0 1px 2px rgb(0 0 0 / .06); }
  .sz-brand svg { height: 2rem; width: 2rem; flex: none; }
  .sz-brand span { font-weight: 500; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .sz-nav { flex: 1; overflow-y: auto; overscroll-behavior: contain; padding: .5rem 0; }
  .sz-item, .sz-grouphead { display: flex; align-items: center; width: 100%; height: 3rem; padding: 0 1.5rem; font-size: .875rem; font-weight: 500; color: hsl(var(--foreground)); text-decoration: none; background: none; border: none; cursor: pointer; text-align: left; }
  .sz-item:hover, .sz-grouphead:hover { background: hsl(var(--accent)); color: hsl(var(--accent-foreground)); }
  .sz-item.active { background: hsl(var(--secondary)); color: hsl(var(--secondary-foreground)); }
  .sz-item .sz-ic, .sz-grouphead .sz-ic { margin-right: .5rem; display: inline-flex; flex: none; }
  .sz-item .sz-ic svg, .sz-grouphead .sz-ic svg { height: 18px; width: 18px; }
  .sz-grouphead .sz-chev { margin-left: auto; display: inline-flex; transition: transform .2s; }
  .sz-grouphead .sz-chev svg { height: 16px; width: 16px; }
  .sz-group[data-open="true"] .sz-chev { transform: rotate(-180deg); }
  .sz-group ul { list-style: none; margin: 0; padding: 0; display: none; }
  .sz-group[data-open="true"] ul { display: block; }
  .sz-group li { margin: .25rem 0 .25rem 2rem; }
  .sz-subitem { display: flex; align-items: center; width: 100%; height: 2.5rem; padding: 0 .5rem; border-left: 1px solid #64748b; font-size: .875rem; font-weight: 500; color: hsl(var(--foreground)); text-decoration: none; }
  .sz-subitem:hover { background: hsl(var(--accent)); color: hsl(var(--accent-foreground)); }
  .sz-subitem.active { background: hsl(var(--secondary)); color: hsl(var(--secondary-foreground)); }
  .sz-subitem .sz-ic { margin-right: .5rem; display: inline-flex; flex: none; }
  .sz-subitem .sz-ic svg { height: 18px; width: 18px; }
  .sz-ver { border-top: 1px solid hsl(var(--border) / .5); padding: .625rem 1rem; font-size: .75rem; color: hsl(var(--muted-foreground)); display: flex; align-items: center; gap: .375rem; }
  .sz-dot { height: .375rem; width: .375rem; border-radius: 999px; background: #22c55e; flex: none; }
  .sz-main { margin-left: 16rem; min-height: 100vh; display: flex; flex-direction: column; }
  .sz-top { height: 4rem; flex: none; display: flex; align-items: center; gap: 1rem; padding: 0 1.5rem; border-bottom: 1px solid hsl(var(--border)); background: hsl(var(--background)); position: sticky; top: 0; z-index: 40; }
  .sz-search { position: relative; width: 24rem; max-width: 45vw; }
  .sz-search > svg { position: absolute; left: .625rem; top: 50%; transform: translateY(-50%); height: 1rem; width: 1rem; color: hsl(var(--muted-foreground)); pointer-events: none; }
  .sz-search input { width: 100%; height: 2.5rem; border: 1px solid hsl(var(--input)); border-radius: var(--radius); background: transparent; padding: 0 3.5rem 0 2.25rem; font-size: .875rem; color: hsl(var(--foreground)); outline: none; }
  .sz-search input:focus { box-shadow: 0 0 0 1px hsl(var(--ring)); }
  .sz-search kbd { position: absolute; right: .5rem; top: 50%; transform: translateY(-50%); font-size: .6875rem; color: hsl(var(--muted-foreground)); border: 1px solid hsl(var(--border)); border-radius: .375rem; padding: .125rem .375rem; background: hsl(var(--muted)); pointer-events: none; }
  .sz-results { position: absolute; top: calc(100% + .375rem); left: 0; right: 0; background: hsl(var(--popover)); color: hsl(var(--popover-foreground)); border: 1px solid hsl(var(--border)); border-radius: var(--radius); box-shadow: 0 8px 24px rgb(0 0 0 / .12); padding: .375rem; display: none; max-height: 20rem; overflow-y: auto; z-index: 60; }
  .sz-results.open { display: block; }
  .sz-results a { display: flex; align-items: center; gap: .5rem; padding: .5rem .625rem; border-radius: .375rem; font-size: .875rem; color: inherit; text-decoration: none; }
  .sz-results a:hover { background: hsl(var(--accent)); }
  .sz-results .sz-g { font-size: .6875rem; color: hsl(var(--muted-foreground)); margin-left: auto; }
  .sz-top-right { margin-left: auto; display: flex; align-items: center; gap: .75rem; }
  .sz-avatar { height: 2rem; width: 2rem; border-radius: 999px; background: hsl(var(--primary)); color: hsl(var(--primary-foreground)); display: inline-flex; align-items: center; justify-content: center; font-size: .8125rem; font-weight: 600; }
  .sz-content { padding: 1.5rem; flex: 1; width: 100%; }
  .sz-pagehead { margin-bottom: 1.5rem; }
  .sz-pagehead h2 { font-size: 1.5rem; font-weight: 700; letter-spacing: -0.025em; margin: 0; }
  .sz-pagehead p { color: hsl(var(--muted-foreground)); font-size: .875rem; margin: .25rem 0 0; }
  /* ---- page components (SPA visual language) ---- */
  .sz-card { background: hsl(var(--card)); color: hsl(var(--card-foreground)); border: 1px solid hsl(var(--border)); border-radius: .75rem; box-shadow: 0 1px 2px rgb(0 0 0 / .05); padding: 1.25rem; margin-bottom: 1.5rem; }
  .sz-card h3 { font-size: 1rem; font-weight: 600; margin: 0 0 .75rem; }
  table { width: 100%; border-collapse: collapse; font-size: .875rem; background: hsl(var(--card)); }
  .sz-tablewrap { background: hsl(var(--card)); border: 1px solid hsl(var(--border)); border-radius: .75rem; box-shadow: 0 1px 2px rgb(0 0 0 / .05); overflow-x: auto; margin-bottom: 1.5rem; }
  .sz-tablewrap table { margin-bottom: 0; }
  th { text-align: left; padding: .625rem 1rem; color: hsl(var(--muted-foreground)); font-weight: 500; font-size: .8125rem; border-bottom: 1px solid hsl(var(--border)); white-space: nowrap; background: transparent; }
  td { padding: .625rem 1rem; border-bottom: 1px solid hsl(var(--border)); vertical-align: top; }
  tbody tr:last-child td { border-bottom: none; }
  tbody tr:hover { background: hsl(var(--muted) / .5); }
  button, .sz-btn { display: inline-flex; align-items: center; justify-content: center; gap: .375rem; height: 2.25rem; padding: 0 .875rem; border-radius: var(--radius); border: 1px solid hsl(var(--border)); background: hsl(var(--background)); color: hsl(var(--foreground)); font-size: .875rem; font-weight: 500; cursor: pointer; white-space: nowrap; }
  button:hover, .sz-btn:hover { background: hsl(var(--accent)); color: hsl(var(--accent-foreground)); }
  button.primary { background: hsl(var(--primary)); color: hsl(var(--primary-foreground)); border-color: transparent; }
  button.primary:hover { background: hsl(var(--primary) / .9); color: hsl(var(--primary-foreground)); }
  button.danger { background: hsl(var(--destructive)); color: #fff; border-color: transparent; }
  button.danger:hover { background: hsl(var(--destructive) / .9); color: #fff; }
  button:disabled { opacity: .5; pointer-events: none; }
  select, input[type="text"], input[type="number"], input:not([type]), textarea { height: 2.25rem; border: 1px solid hsl(var(--input)); border-radius: var(--radius); background: transparent; padding: 0 .625rem; font-size: .875rem; color: hsl(var(--foreground)); outline: none; }
  textarea { height: auto; padding: .5rem .625rem; }
  select:focus, input:focus, textarea:focus { box-shadow: 0 0 0 1px hsl(var(--ring)); }
  .badge { display: inline-flex; align-items: center; padding: .125rem .5rem; border-radius: 999px; font-size: .75rem; font-weight: 500; background: hsl(var(--secondary)); color: hsl(var(--secondary-foreground)); white-space: nowrap; }
  .badge.applied, .badge.enabled, .badge.ok, .badge.healthy, .badge.pass, .badge.ready, .badge.delivered { background: rgb(16 185 129 / .15); color: #059669; }
  .badge.broken, .badge.down, .badge.conflict, .badge.bad, .badge.failed, .badge.critical, .badge.quarantined, .badge.sla_overdue, .badge.purchase_blocked, .badge.verify_failed { background: rgb(244 63 94 / .15); color: #e11d48; }
  .badge.applying, .badge.draining, .badge.suspect, .badge.unknown, .badge.warn, .badge.degraded, .badge.held, .badge.reserved, .badge.grace_held, .badge.waiting_install, .badge.installing, .badge.verifying, .badge.purchasing, .badge.building, .badge.recovering { background: rgb(245 158 11 / .15); color: #d97706; }
  .badge.info, .badge.assigned, .badge.assigned_legacy { background: rgb(59 130 246 / .15); color: #2563eb; }
  .hint { background: rgb(245 158 11 / .08); border: 1px solid rgb(245 158 11 / .4); border-radius: .75rem; padding: .625rem .875rem; font-size: .8125rem; margin-bottom: 1rem; }
  code.cmd { display: block; background: #0f172a; color: #a7f3d0; padding: .625rem .75rem; border-radius: .5rem; font-size: .75rem; white-space: pre-wrap; word-break: break-all; margin: .375rem 0; }
  .hidden { display: none !important; }
  .muted { color: hsl(var(--muted-foreground)); }
  .err { color: hsl(var(--destructive)); }
  .bar { display: flex; gap: .5rem; flex-wrap: wrap; margin-bottom: 1rem; align-items: center; }
  .sub { color: hsl(var(--muted-foreground)); font-size: .875rem; margin-bottom: 1rem; }
  section h2 { font-size: 1.125rem; font-weight: 600; margin: 1.5rem 0 .5rem; }
  section:first-of-type h2 { margin-top: 0; }
  .form { background: hsl(var(--card)); border: 1px solid hsl(var(--border)); border-radius: .75rem; box-shadow: 0 1px 2px rgb(0 0 0 / .05); padding: 1.25rem; margin-bottom: 1.5rem; }
  .form label { display: inline-flex; flex-direction: column; gap: .25rem; font-size: .75rem; color: hsl(var(--muted-foreground)); margin: 0 .625rem .625rem 0; }
  .sz-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr)); gap: 1rem; margin-bottom: 1.5rem; }
  .sz-stat { background: hsl(var(--card)); border: 1px solid hsl(var(--border)); border-radius: .75rem; box-shadow: 0 1px 2px rgb(0 0 0 / .05); padding: 1rem 1.25rem; }
  .sz-stat .k { font-size: .8125rem; color: hsl(var(--muted-foreground)); font-weight: 500; }
  .sz-stat .v { font-size: 1.5rem; font-weight: 700; letter-spacing: -0.025em; margin-top: .25rem; }
  .sz-stat .d { font-size: .75rem; color: hsl(var(--muted-foreground)); margin-top: .125rem; }
  .sz-banner { border: 1px solid rgb(245 158 11 / .4); background: rgb(245 158 11 / .08); border-radius: .75rem; padding: .875rem 1.25rem; font-size: .875rem; margin-bottom: 1.5rem; }
  .sz-mobilebar { display: none; }
  @media (max-width: 767px) {
    .sz-side { display: none; }
    .sz-main { margin-left: 0; }
    .sz-mobilebar { display: flex; align-items: center; gap: .75rem; padding: .625rem 1rem; border-bottom: 1px solid hsl(var(--border)); background: hsl(var(--background)); overflow-x: auto; white-space: nowrap; }
    .sz-mobilebar .sz-mb-title { font-weight: 600; margin-right: .25rem; }
    .sz-mobilebar a { color: hsl(var(--foreground)); text-decoration: none; font-size: .875rem; font-weight: 500; padding: .25rem .5rem; border-radius: var(--radius); }
    .sz-mobilebar a.active { background: hsl(var(--secondary)); }
  }
</style>
  <link rel="stylesheet" href="/suzu-assets/suzu-uifix.css?v={{ $appVersion }}" />
</head>
<body>
<aside class="sz-side">
  <div class="sz-brand">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 256 256"><rect width="256" height="256" fill="none"/><line x1="208" y1="128" x2="128" y2="208" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="16"/><line x1="192" y1="40" x2="40" y2="192" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="16"/></svg>
    <span>{{ $appTitle }}</span>
  </div>
  <nav class="sz-nav" id="sz-nav">
    @foreach($navGroups as $group)
      @if($group['label'] === null)
        @foreach($group['items'] as $item)
          <a class="sz-item{{ ($item['key'] ?? '') === $active ? ' active' : '' }}" href="{{ $spaHref($item['href']) }}"><span class="sz-ic">{!! $icon($item['icon']) !!}</span>{{ $item['label'] }}</a>
        @endforeach
      @else
        <div class="sz-group" data-open="true">
          <button type="button" class="sz-grouphead"><span class="sz-ic">{!! $icon($group['icon']) !!}</span>{{ $group['label'] }}<span class="sz-chev">{!! $icon('chev') !!}</span></button>
          <ul>
            @foreach($group['items'] as $item)
              <li><a class="sz-subitem{{ ($item['key'] ?? '') === $active ? ' active' : '' }}" href="{{ $spaHref($item['href']) }}"><span class="sz-ic">{!! $icon($item['icon']) !!}</span>{{ $item['label'] }}</a></li>
            @endforeach
          </ul>
        </div>
      @endif
    @endforeach
  </nav>
  <div class="sz-ver"><span class="sz-dot"></span><span>v{{ $appVersion }}</span></div>
</aside>
<div class="sz-main">
  <div class="sz-mobilebar">
    <span class="sz-mb-title">{{ $appTitle }}</span>
    <a href="/{{ $sp }}#/">管理台</a>
    <a href="/{{ $sp }}/suzu-relay"@if($active === 'relay') class="active"@endif>中转管理</a>
    <a href="/{{ $sp }}/suzu-enterprise"@if($active === 'enterprise') class="active"@endif>企业库存</a>
    <a href="/{{ $sp }}/suzu-machine-orders"@if($active === 'fulfillment') class="active"@endif>机器履约</a>
    <a href="/{{ $sp }}/suzu-shards"@if($active === 'shards') class="active"@endif>组别管理</a>
    <a href="/{{ $sp }}/suzu-shard-exceptions"@if($active === 'shard-exceptions') class="active"@endif>异常队列</a>
    <a href="/{{ $sp }}/suzu-health"@if($active === 'health') class="active"@endif>线路健康</a>
    <a href="/{{ $sp }}/suzu-distribution"@if($active === 'distribution') class="active"@endif>分发状态</a>
    <a href="/{{ $sp }}/suzu-browse-log"@if($active === 'browse-log') class="active"@endif>浏览记录</a>
    <a href="/{{ $sp }}/suzu-totp"@if($active === 'totp') class="active"@endif>两步验证</a>
  </div>
  <header class="sz-top">
    <div class="sz-search">
      {!! $icon('search') !!}
      <input id="sz-q" type="text" placeholder="搜索菜单和功能..." autocomplete="off">
      <kbd>⌘K</kbd>
      <div class="sz-results" id="sz-results"></div>
    </div>
    <div class="sz-top-right">
      <span class="sz-avatar" id="sz-avatar">A</span>
    </div>
  </header>
  <main class="sz-content">
    <div class="sz-pagehead">
      <h2>{{ $pageTitle ?? '' }}</h2>
      @isset($pageDesc)<p>{{ $pageDesc }}</p>@endisset
    </div>
    @yield('content')
  </main>
</div>
<script>
  (function () {
    document.querySelectorAll('.sz-grouphead').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var g = btn.closest('.sz-group');
        g.dataset.open = g.dataset.open === 'true' ? 'false' : 'true';
      });
    });
    var items = [];
    document.querySelectorAll('.sz-nav a').forEach(function (a) {
      var group = '';
      var g = a.closest('.sz-group');
      if (g) { var h = g.querySelector('.sz-grouphead'); if (h) group = h.textContent.trim(); }
      items.push({ label: a.textContent.trim(), href: a.getAttribute('href'), group: group });
    });
    var q = document.getElementById('sz-q'), box = document.getElementById('sz-results');
    function render(list) {
      // Build results with DOM APIs only (review M-03): labels and hrefs
      // come from parsed DOM values and must never be re-serialized into
      // an HTML string. Only same-origin absolute paths are accepted.
      box.textContent = '';
      if (!list.length) { box.classList.remove('open'); return; }
      list.forEach(function (it) {
        if (typeof it.href !== 'string' || it.href.charAt(0) !== '/') return;
        var a = document.createElement('a');
        a.setAttribute('href', it.href);
        var label = document.createElement('span');
        label.textContent = it.label;
        a.appendChild(label);
        if (it.group) {
          var g = document.createElement('span');
          g.className = 'sz-g';
          g.textContent = it.group;
          a.appendChild(g);
        }
        box.appendChild(a);
      });
      box.classList.toggle('open', box.childElementCount > 0);
    }
    q.addEventListener('input', function () {
      var v = q.value.trim();
      if (!v) { render([]); return; }
      render(items.filter(function (it) { return it.label.indexOf(v) !== -1; }).slice(0, 8));
    });
    q.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') { var first = box.querySelector('a'); if (first) location.href = first.getAttribute('href'); }
      if (e.key === 'Escape') render([]);
    });
    document.addEventListener('click', function (e) { if (!e.target.closest('.sz-search')) render([]); });
    document.addEventListener('keydown', function (e) {
      if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); q.focus(); }
    });
  })();
</script>
@yield('scripts')
</body>
</html>
