<!doctype html>
<html lang="zh-CN">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,minimum-scale=1,user-scalable=no" />
  <title>{{$title}}</title>
  <script src="/theme/{{$theme}}/assets/suzu-enterprise.js?v=20261221hs1" defer></script>
  <script type="module" crossorigin src="/theme/{{$theme}}/assets/umi.js?v=20261221e"></script>
  <link rel="stylesheet" href="/theme/{{$theme}}/assets/suzu-login.css?v=20261221c" />
  <link rel="stylesheet" href="/theme/{{$theme}}/assets/suzu-enterprise.css?v=20261221hs1" />
  <link rel="stylesheet" href="/theme/{{$theme}}/assets/suzu-home.css?v=20261221b" />
  <link rel="stylesheet" href="/theme/{{$theme}}/assets/suzu-topup.css?v=20261210c" />
  <link rel="stylesheet" href="/theme/{{$theme}}/assets/suzu-uifix.css?v=20261217a" />
</head>

<body>

  <script>
    window.routerBase = "/";
    window.settings = {
      title: '{{$title}}',
      assets_path: '/theme/{{$theme}}/assets',
      theme: {
        color: '{{ $theme_config['theme_color'] ?? "default" }}',
      },
      version: '{{$version}}',
      background_url: '{{$theme_config['background_url'] ?? ''}}',
      description: '{{$description}}',
      i18n: [
        'zh-CN',
        'en-US',
        'ja-JP',
        'vi-VN',
        'ko-KR',
        'zh-TW',
        'fa-IR'
      ],
      logo: '{{$logo}}'
    }
  </script>
  <div id="app"></div>
  {{-- F-T-04-08: custom_html is admin-configured markup; never trust the
       caller - sanitize at the output point (allowlist) as defense in depth
       on top of ThemeService save/read sanitization. --}}
  {!! app(\App\Services\CustomHtmlSanitizer::class)->sanitize($theme_config['custom_html'] ?? '') !!}
  <script src="/theme/{{$theme}}/assets/suzu-login.js?v=20261222a" defer></script>
  {{-- BRC phase 2 frontend: admin TOTP login challenge (U-4/D-PERM-2) --}}
  <script src="/theme/{{$theme}}/assets/suzu-totp.js?v=20261215a" defer></script>
  <script src="/theme/{{$theme}}/assets/suzu-subreset.js?v=20261215a" defer></script>
  {{-- BRC Phase 1 (spec A4-2): ops registry public config, versioned, before suzu-home.js --}}
  <script src="/runtime-config.js?v={{$ops_registry_version ?? ''}}"></script>
  <script src="/theme/{{$theme}}/assets/suzu-home.js?v=20261210b" defer></script>
  <script src="/theme/{{$theme}}/assets/suzu-topup.js?v=20261210c" defer></script>
  <script src="/theme/{{$theme}}/assets/suzu-noticket.js?v=20261210a" defer></script>
  {{-- GLOBAL-ENTRY-20261221: global-site sidebar entry (clones the Traffic item); talks to the same-origin SSO relay only --}}
  <script src="/theme/{{$theme}}/assets/suzu-global.js?v=20261221b" defer></script>
</body>

</html>
