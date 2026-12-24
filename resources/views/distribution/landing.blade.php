<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>页面跳转</title>
<style>
  * { box-sizing: border-box; }
  body { margin: 0; font-family: -apple-system, "Segoe UI", "PingFang SC", "Microsoft YaHei", sans-serif;
         background: #f6f7f9; color: #1c2333; display: flex; min-height: 100vh;
         align-items: center; justify-content: center; }
  .card { background: #fff; border: 1px solid #e3e6ec; border-radius: 12px;
          padding: 32px 28px; max-width: 420px; width: calc(100% - 32px); text-align: center;
          box-shadow: 0 2px 12px rgba(20,30,60,.06); }
  button.btn { display: block; width: 100%; background: #F39800; color: #201609; border: none;
          padding: 13px 0; border-radius: 8px; font-size: 16px; font-weight: 600; cursor: pointer; }
  button.btn:disabled { background: #FBC98B; cursor: default; }
</style>
</head>
<body>
  <div class="card">
    <button class="btn" id="go" type="button">点击跳转到主页</button>
  </div>
<script>
(function () {
  var goEl = document.getElementById('go');
  goEl.addEventListener('click', function () {
    goEl.disabled = true;
    fetch('/api/current-name', { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { if (!r.ok) throw new Error('bad'); return r.json(); })
      .then(function (d) {
        if (!d || !d.url) throw new Error('empty');
        var target;
        try { target = new URL(d.url); } catch (e) { throw new Error('bad url'); }
        if (target.protocol !== 'https:' || target.username || target.password || target.port) throw new Error('bad url');
        if (!/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/i.test(target.hostname)) throw new Error('bad url');
        if (target.hostname === window.location.hostname) throw new Error('bad url');
        window.location.href = target.href;
      })
      .catch(function () {
        goEl.disabled = false;
        goEl.textContent = '暂时无法打开，请稍后重试';
      });
  });
})();
</script>
</body>
</html>
