<!doctype html>
<html lang="zh-CN">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,minimum-scale=1,user-scalable=no" />
  {{-- CSP fallback via <meta> (same policy as theme/suzu/index.html); the
       authoritative policy must still be sent as a real response header
       by the server/CDN. --}}
  <meta http-equiv="Content-Security-Policy" content="default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval' https://challenges.cloudflare.com https://www.recaptcha.net https://www.google.com; style-src 'self' 'unsafe-inline' https:; img-src 'self' data: blob: https:; font-src 'self' data: https:; connect-src 'self' https://api.iconify.design https://api.simplesvg.com https://api.unisvg.com wss:; frame-src 'self' https://challenges.cloudflare.com https://www.recaptcha.net https://www.google.com; worker-src 'self' blob:; media-src 'self' data: blob: https:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'">
  <title>{{$title}}</title>
  <script src="/theme/{{$theme}}/assets/suzu-enterprise.js?v=20261221hs1" defer></script>
  <script type="module" crossorigin src="/theme/{{$theme}}/assets/umi.js?v=20261228fin1"></script>
  <link rel="stylesheet" href="/theme/{{$theme}}/assets/suzu-login.css?v=20261221c" />
  <link rel="stylesheet" href="/theme/{{$theme}}/assets/suzu-enterprise.css?v=20261221hs1" />
  <link rel="stylesheet" href="/theme/{{$theme}}/assets/suzu-home.css?v=20270102r1a2" />
  <link rel="stylesheet" href="/theme/{{$theme}}/assets/suzu-topup.css?v=20261210c" />
  <link rel="stylesheet" href="/theme/{{$theme}}/assets/suzu-uifix.css?v=20261217a" />
</head>

<body>

  <script>
    window.routerBase = "/";
    window.settings = {
      title: {!! json_encode($title ?? '', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) !!},
      assets_path: '/theme/{{$theme}}/assets',
      theme: {
        color: '{{ $theme_config['theme_color'] ?? "default" }}',
      },
      version: '{{$version}}',
      background_url: {!! json_encode($theme_config['background_url'] ?? '', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) !!},
      description: {!! json_encode($description ?? '', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) !!},
      i18n: [
        'zh-CN',
        'en-US',
        'ja-JP',
        'vi-VN',
        'ko-KR',
        'zh-TW',
        'fa-IR'
      ],
      logo: {!! json_encode($logo ?? '', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) !!}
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
  <script src="/theme/{{$theme}}/assets/suzu-home.js?v=20270102r1a2" defer></script>
  <script src="/theme/{{$theme}}/assets/suzu-topup.js?v=20261210c" defer></script>
  <script src="/theme/{{$theme}}/assets/suzu-noticket.js?v=20261210a" defer></script>
  {{-- GLOBAL-ENTRY-20261221: global-site sidebar entry (clones the Traffic item); talks to the same-origin SSO relay only --}}
  <script src="/theme/{{$theme}}/assets/suzu-global.js?v=20261221b" defer></script>
</body>

</html>
