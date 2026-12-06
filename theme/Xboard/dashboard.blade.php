<!doctype html>
<html lang="zh-CN">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,minimum-scale=1,user-scalable=no" />
  <title>{{$title}}</title>
  <script src="/theme/{{$theme}}/assets/suzu-enterprise.js?v=20261203r2" defer></script>
  <script type="module" crossorigin src="/theme/{{$theme}}/assets/umi.js?v=20261107d"></script>
  <link rel="stylesheet" href="/theme/{{$theme}}/assets/suzu-login.css?v=20261121a" />
  <link rel="stylesheet" href="/theme/{{$theme}}/assets/suzu-enterprise.css?v=20261205s1" />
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
      background_url: '{{$theme_config['background_url']}}',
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
  {!! $theme_config['custom_html'] ?? '' !!}
  <script src="/theme/{{$theme}}/assets/suzu-login.js?v=20261121a" defer></script>
  <script src="/theme/{{$theme}}/assets/suzu-subreset.js?v=20261205r1" defer></script>
</body>

</html>
