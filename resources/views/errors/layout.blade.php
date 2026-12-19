<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>@yield('title')</title>
<style>
    * { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; }
    body {
        min-height: 100vh;
        display: flex;
        align-items: center;
        justify-content: center;
        background: #f7f7f8;
        color: #26262b;
        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", "PingFang SC", "Hiragino Sans GB", "Microsoft YaHei", sans-serif;
        -webkit-font-smoothing: antialiased;
    }
    .error-box { text-align: center; padding: 2rem 1.5rem; max-width: 32rem; }
    .error-code { font-size: 3.5rem; font-weight: 600; line-height: 1.1; letter-spacing: .02em; color: #26262b; }
    .error-message { margin-top: .75rem; font-size: 1.125rem; color: #6b6b72; }
    .error-home { display: inline-block; margin-top: 1.75rem; font-size: .9375rem; color: #4a6cf7; text-decoration: none; }
    .error-home:hover { text-decoration: underline; }
    @media (prefers-color-scheme: dark) {
        body { background: #17171a; color: #ececf1; }
        .error-code { color: #ececf1; }
        .error-message { color: #9a9aa3; }
    }
</style>
</head>
<body>
<div class="error-box">
    <div class="error-code">@yield('code')</div>
    <div class="error-message">@yield('message')</div>
    <a class="error-home" href="/">{{ __('Back to home') }}</a>
</div>
</body>
</html>
