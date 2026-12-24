@extends('admin.layout', ['pageTitle' => '两步验证（TOTP）', 'pageDesc' => 'BRC 二期 · 管理员登录二次验证：验证器验证码 / 恢复码 · 与登录门（密码登录、邮件链接登录）联动，启用后登录须过 totp_required 挑战', 'active' => 'totp'])

@section('content')
<div class="bar">
  <button id="btn-refresh" class="primary">刷新状态</button>
  <span id="msg" class="muted"></span>
</div>

<section>
  <div class="sz-card">
    <h3>当前状态</h3>
    <div id="status-body" class="muted">加载中…</div>
  </div>
</section>

<section id="setup-section" class="hidden">
  <div class="form">
    <h3 style="margin-top:0;">开启两步验证</h3>
    <div class="sub">第 1 步：生成专属密钥并添加到验证器应用（如 Google Authenticator / Microsoft Authenticator / 1Password）。</div>
    <div class="bar">
      <button id="btn-setup" class="primary">生成密钥</button>
      <span id="setup-msg" class="muted"></span>
    </div>
    <div id="setup-result" class="hidden">
      <label style="display:block;font-size:.75rem;color:hsl(var(--muted-foreground));">密钥（手动输入时使用）</label>
      <code class="cmd" id="setup-secret"></code>
      <label style="display:block;font-size:.75rem;color:hsl(var(--muted-foreground));">otpauth 链接（可导入验证器）</label>
      <code class="cmd" id="setup-url"></code>
      <div class="sub" style="margin-top:1rem;">第 2 步：输入验证器显示的 6 位验证码并启用。启用成功后会一次性显示 10 条恢复码，请立即保存。</div>
      <div class="bar">
        <label>验证码 <input type="text" id="enable-code" inputmode="numeric" autocomplete="one-time-code" placeholder="6 位验证码"></label>
        <button id="btn-enable" class="primary">启用两步验证</button>
        <span id="enable-msg" class="muted"></span>
      </div>
    </div>
  </div>
</section>

<section id="manage-section" class="hidden">
  <div class="form">
    <h3 style="margin-top:0;">管理两步验证</h3>
    <div class="sub">以下操作均需同时验证账号密码与第二因子（验证码或一条未使用的恢复码）。</div>
    <div class="bar">
      <label>账号密码 <input type="password" id="manage-password" autocomplete="current-password"></label>
      <label>验证码 / 恢复码 <input type="text" id="manage-code" autocomplete="one-time-code"></label>
    </div>
    <div class="bar">
      <button id="btn-regen">重新生成恢复码</button>
      <button id="btn-disable" class="danger">关闭两步验证</button>
      <span id="manage-msg" class="muted"></span>
    </div>
    <div class="hint">重新生成恢复码后，旧恢复码立即全部作废。关闭两步验证将同时删除密钥与全部恢复码。</div>
  </div>

  <div class="form">
    <h3 style="margin-top:0;">为其他管理员重置</h3>
    <div class="sub">对方验证器丢失时使用：清除其密钥与恢复码，对方下次登录不再被挑战，之后可重新开启。需要你自己的账号密码与第二因子确认（须填你自己的验证码或一条未使用的恢复码）；不能重置自己（请用上方「关闭两步验证」）。</div>
    <div class="bar">
      <label>对方管理员 ID <input type="number" id="reset-target" min="1" style="width:8rem;"></label>
      <label>我的账号密码 <input type="password" id="reset-password" autocomplete="current-password"></label>
      <label>我的验证码 / 恢复码 <input type="text" id="reset-code" autocomplete="one-time-code"></label>
      <button id="btn-reset" class="danger">重置对方两步验证</button>
      <span id="reset-msg" class="muted"></span>
    </div>
  </div>
</section>

<section id="codes-section" class="hidden">
  <div class="sz-card">
    <h3>恢复码（仅显示这一次）</h3>
    <div class="hint">每条恢复码只能使用一次，可代替验证码完成登录或管理操作。关闭或刷新本页后无法再次查看，请立即抄写或保存到安全位置。</div>
    <div id="codes-list" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(9rem,1fr));gap:.5rem;font-family:monospace;font-size:1rem;"></div>
    <div class="bar" style="margin-top:1rem;">
      <button id="btn-copy-codes">复制全部恢复码</button>
      <span id="codes-msg" class="muted"></span>
    </div>
  </div>
</section>
@endsection

@section('scripts')
<script>
(function () {
  var base = @json($apiBase, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
  @include('admin.partials.api-token')

  function api(path, opts) {
    opts = opts || {};
    opts.headers = Object.assign({ 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' }, opts.headers || {});
    return fetch(base + path, opts).then(function (r) { return r.json(); }).then(function (j) {
      if (j && j.status === 'success') return j.data;
      throw new Error((j && j.message) || 'request failed');
    });
  }
  function post(path, body) { return api(path, { method: 'POST', body: JSON.stringify(body || {}) }); }
  function el(id) { return document.getElementById(id); }
  function setMsg(id, t, isErr) { var e = el(id); if (e) { e.textContent = t || ''; e.className = isErr ? 'err' : 'muted'; } }
  function fmtTs(ts) { return ts ? new Date(Number(ts) * 1000).toLocaleString('zh-CN', { hour12: false }) : '-'; }

  var lastCodes = [];

  function showCodes(codes) {
    lastCodes = codes || [];
    var list = el('codes-list');
    list.textContent = '';
    lastCodes.forEach(function (c) {
      var chip = document.createElement('div');
      chip.className = 'badge info';
      chip.style.fontFamily = 'monospace';
      chip.style.fontSize = '1rem';
      chip.textContent = c;
      list.appendChild(chip);
    });
    el('codes-section').classList.remove('hidden');
    el('codes-section').scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  function loadStatus() {
    setMsg('msg', '加载中…');
    return api('/status').then(function (s) {
      setMsg('msg', '');
      var body = el('status-body');
      body.textContent = '';
      var badge = document.createElement('span');
      if (s && s.enabled) {
        badge.className = 'badge enabled';
        badge.textContent = '已开启';
        body.appendChild(badge);
        body.appendChild(document.createTextNode('　启用时间：' + fmtTs(s.confirmed_at)
          + '　剩余恢复码：' + String(s.recovery_codes_remaining) + ' 条'));
        el('setup-section').classList.add('hidden');
        el('manage-section').classList.remove('hidden');
      } else {
        badge.className = 'badge warn';
        badge.textContent = '未开启';
        body.appendChild(badge);
        body.appendChild(document.createTextNode('　当前账号登录时不要求第二因子。'));
        el('manage-section').classList.add('hidden');
        el('setup-section').classList.remove('hidden');
      }
    }).catch(function (e) { setMsg('msg', e.message, true); });
  }

  el('btn-refresh').addEventListener('click', loadStatus);

  el('btn-setup').addEventListener('click', function () {
    setMsg('setup-msg', '生成中…');
    post('/setup').then(function (d) {
      setMsg('setup-msg', '');
      el('setup-secret').textContent = d.secret;
      el('setup-url').textContent = d.otpauth_url;
      el('setup-result').classList.remove('hidden');
    }).catch(function (e) { setMsg('setup-msg', e.message, true); });
  });

  el('btn-enable').addEventListener('click', function () {
    var code = el('enable-code').value.trim();
    if (!code) { setMsg('enable-msg', '请输入验证码。', true); return; }
    setMsg('enable-msg', '启用中…');
    post('/enable', { code: code }).then(function (d) {
      setMsg('enable-msg', '已启用。');
      el('setup-result').classList.add('hidden');
      showCodes(d.recovery_codes);
      loadStatus();
    }).catch(function (e) { setMsg('enable-msg', e.message, true); });
  });

  el('btn-regen').addEventListener('click', function () {
    var password = el('manage-password').value;
    var code = el('manage-code').value.trim();
    if (!password || !code) { setMsg('manage-msg', '请填写账号密码与验证码。', true); return; }
    setMsg('manage-msg', '处理中…');
    post('/recovery/regenerate', { password: password, code: code }).then(function (d) {
      setMsg('manage-msg', '恢复码已重新生成，旧码全部作废。');
      showCodes(d.recovery_codes);
      loadStatus();
    }).catch(function (e) { setMsg('manage-msg', e.message, true); });
  });

  el('btn-disable').addEventListener('click', function () {
    var password = el('manage-password').value;
    var code = el('manage-code').value.trim();
    if (!password || !code) { setMsg('manage-msg', '请填写账号密码与验证码。', true); return; }
    if (!window.confirm('确认关闭两步验证？密钥与全部恢复码将被删除。')) return;
    setMsg('manage-msg', '处理中…');
    post('/disable', { password: password, code: code }).then(function () {
      setMsg('manage-msg', '两步验证已关闭。');
      el('codes-section').classList.add('hidden');
      loadStatus();
    }).catch(function (e) { setMsg('manage-msg', e.message, true); });
  });

  el('btn-reset').addEventListener('click', function () {
    var target = el('reset-target').value.trim();
    var password = el('reset-password').value;
    var code = el('reset-code').value.trim();
    if (!target || !password || !code) { setMsg('reset-msg', '请填写对方管理员 ID、我的账号密码与我的验证码 / 恢复码。', true); return; }
    if (!window.confirm('确认重置管理员 #' + target + ' 的两步验证？其密钥与恢复码将被清除。')) return;
    setMsg('reset-msg', '处理中…');
    post('/reset/' + encodeURIComponent(target), { password: password, code: code }).then(function () {
      setMsg('reset-msg', '已重置管理员 #' + target + ' 的两步验证。');
    }).catch(function (e) { setMsg('reset-msg', e.message, true); });
  });

  el('btn-copy-codes').addEventListener('click', function () {
    if (!lastCodes.length) { setMsg('codes-msg', '没有可复制的恢复码。', true); return; }
    var text = lastCodes.join('\n');
    function fallbackCopy() {
      var ta = document.createElement('textarea');
      ta.value = text;
      ta.style.position = 'fixed'; ta.style.opacity = '0';
      document.body.appendChild(ta);
      ta.select();
      var ok = false;
      try { ok = document.execCommand('copy'); } catch (err) { ok = false; }
      document.body.removeChild(ta);
      return ok;
    }
    function done(ok) {
      if (ok) { setMsg('codes-msg', '已复制。'); }
      else { setMsg('codes-msg', '复制失败：请手动选中上方恢复码复制保存，确认保存前不要关闭本页。', true); }
    }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(function () { done(true); }, function () { done(fallbackCopy()); });
    } else {
      done(fallbackCopy());
    }
  });

  loadStatus();
})();
</script>
@endsection
