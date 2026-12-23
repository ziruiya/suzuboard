@extends('admin.layout', ['pageTitle' => '客服桥设置', 'pageDesc' => '在线咨询浮窗 ↔ Telegram 客服机器人（@suzucs_bot）桥接配置 · 工单系统已于 v1.4.57 删除，客服只走浮窗', 'active' => 'support'])

@section('content')
<div class="sz-banner">用户在面板右下角「在线咨询」浮窗发送的消息，会经客服桥转发到机主的 Telegram（机器人 @suzucs_bot）；机主在 Telegram 里回复那条转发消息，内容即回写到用户的浮窗。在这里填写机器人密钥后，桥会在数秒内自动重启并应用新配置，无需再改服务器上的文件。</div>

<section>
  <h2>桥接配置</h2>
  <div class="sub">两个字段都留空＝沿用桥本机现行配置（.env / state.json）。填写后以本页为准。</div>
  <div class="sz-form">
    <label for="sb-token">机器人 Token（@suzucs_bot）</label>
    <input id="sb-token" type="password" autocomplete="off" spellcheck="false" placeholder="未配置（沿用桥本机 .env）">
    <label for="sb-chat">机主 Chat ID</label>
    <input id="sb-chat" type="number" inputmode="numeric" placeholder="未配置（沿用桥的绑定结果）">
  </div>
  <div class="bar">
    <button id="btn-save" class="primary">保存</button>
    <button id="btn-reload">重新读取</button>
    <span id="msg" class="muted"></span>
  </div>
  <div class="sub" id="sb-state">正在读取当前配置…</div>
</section>

<style>
  .sz-form { display: grid; grid-template-columns: 220px minmax(280px, 560px); gap: 10px 14px; align-items: center; margin: 14px 0 6px; }
  .sz-form label { font-weight: 500; }
  .sz-form input { padding: 7px 10px; border: 1px solid hsl(var(--border)); border-radius: var(--radius); background: hsl(var(--background)); color: hsl(var(--foreground)); font: inherit; }
</style>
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
  function msg(t, isErr) { var el = document.getElementById('msg'); el.textContent = t || ''; el.className = isErr ? 'err' : 'muted'; }

  function load() {
    msg('');
    return api('/fetch?key=support_bridge').then(function (data) {
      var cfg = (data && data.support_bridge) || {};
      // F-V-02-04: token is write-only. fetch() returns only a set-marker
      // and an 8-char fingerprint, never plaintext; the input is never
      // populated from the server and empty on save means "unchanged".
      var tokenSet = !!cfg.support_bridge_bot_token_set;
      var tokenFp = cfg.support_bridge_bot_token_fingerprint || "";
      var chat = cfg.support_bridge_chat_id || "";
      var tokenInput = document.getElementById("sb-token");
      tokenInput.value = "";
      tokenInput.placeholder = tokenSet ? "已配置（留空＝不修改，输入新 Token 才替换）" : "未配置（沿用桥本机 .env）";
      document.getElementById("sb-chat").value = chat === "" ? "" : String(chat);
      document.getElementById("sb-state").textContent =
        "当前状态：Token " + (tokenSet ? "已在本页配置（指纹 " + tokenFp + "，明文不回读）" : "未配置，桥沿用本机 .env") +
        "；Chat ID " + (chat !== "" && chat != null ? "已在本页配置" : "未配置，桥沿用绑定结果") + "。";
    }).catch(function (e) {
      document.getElementById('sb-state').textContent = '读取失败：' + e.message;
    });
  }

  function save() {
    var token = document.getElementById('sb-token').value.trim();
    var chatRaw = document.getElementById('sb-chat').value.trim();
    var body = {
      support_bridge_bot_token: token === '' ? null : token,
      support_bridge_chat_id: chatRaw === '' ? null : Number(chatRaw)
    };
    if (chatRaw !== '' && !Number.isInteger(body.support_bridge_chat_id)) {
      msg('Chat ID 必须是整数', true);
      return;
    }
    msg('保存中…');
    api('/save', { method: 'POST', body: JSON.stringify(body) }).then(function () {
      msg('已保存。桥将在数秒内自动重启并应用新配置。');
      return load();
    }).catch(function (e) {
      msg('保存失败：' + e.message, true);
    });
  }

  document.getElementById('btn-save').addEventListener('click', save);
  document.getElementById('btn-reload').addEventListener('click', load);
  load();
})();
</script>
@endsection
