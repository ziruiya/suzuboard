@extends('admin.layout', ['pageTitle' => '异常队列', 'pageDesc' => '已付未履约异常（四值 reason）＋订阅拒绝面 F/G 实时类 · 修复处置以订单/归属/权益/处置审计四项终态读回为闭环判据 · 退款关闭只记账不经手资金（本站不退款政策；资金退回走用户管理余额调整）', 'active' => 'shard-exceptions'])

@section('content')
<div class="hint" id="reason-bar">加载中…</div>

<div class="bar">
  <button id="btn-refresh" class="primary">刷新</button>
  <label>状态 <select id="f-state">
    <option value="open">未决</option><option value="resolved">已解决</option>
    <option value="refunded">已退款关闭</option><option value="all">全部</option>
  </select></label>
  <a href="suzu-shards">组别管理</a>
  <span id="msg" class="muted"></span>
</div>

<section>
  <h2>履约异常</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr>
      <th>#</th><th>订单</th><th>用户</th><th>当前归属</th><th>原因</th><th>状态</th><th>进入时间</th><th>处置人</th><th>操作</th>
    </tr></thead>
    <tbody id="queue-body"><tr><td colspan="9" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section id="detail-section" class="hidden">
  <h2>异常详情 <span id="detail-title" class="muted"></span></h2>
  <div class="form">
    <div id="detail-summary" style="margin-bottom:10px"></div>
    <fieldset style="border:1px solid #e5e7eb;border-radius:8px;margin:10px 0">
      <legend>修复归属并重开订单（处置闭环）</legend>
      <label>目标组别 <select id="repair-target"></select></label>
      <button id="btn-repair" class="primary">修复并重开</button>
      <span class="muted">修复后以同一开通路径重走订单开通，返回订单/归属/权益/审计四项终态；仍不能履约时异常保持未决并回报原因。</span>
      <div id="repair-result" style="margin-top:8px"></div>
    </fieldset>
    <div class="bar">
      <button id="btn-resolve">人工关闭（不履约订单）</button>
      <label>退款参考 <input id="refund-note" type="text" placeholder="如 余额调整单号"></label>
      <button id="btn-refund">退款关闭（仅记账）</button>
    </div>
    <h3 style="font-size:14px">归属审计</h3>
    <div class="sz-tablewrap"><table>
      <thead><tr><th>时间</th><th>归属变化</th><th>原因</th><th>订单</th><th>操作者</th></tr></thead>
      <tbody id="audit-body"><tr><td colspan="5" class="muted">—</td></tr></tbody>
    </table></div>
  </div>
</section>

<section>
  <h2>订阅拒绝面（F/G 实时类，与每日 shard:inspect 同口径）</h2>
  <div class="muted" style="margin-bottom:6px">F = 归属指向未启用组别；G = 非法 plan×kind 组合。此类用户无异常单（无关联订单），处置 = 直接修复归属。同一用户同属两类时合并一行显示。</div>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>用户</th><th>类</th><th>当前归属</th><th>套餐</th><th>到期</th><th>修复目标</th><th>操作</th></tr></thead>
    <tbody id="refusals-body"><tr><td colspan="7" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>
@endsection

@section('scripts')
<script>
(function () {
  var base = @json($apiBase, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
  @include('admin.partials.api-token')
  var REASONS = {
    no_candidate: '无候选组别',
    attribution_missing: '归属缺失',
    group_unavailable: '组别不可服务',
    autosign_suspended: '自动分配暂停'
  };
  var KIND = { 0: '未归属', 1: '正式', 2: '临时', 3: '历史' };
  var servingShards = [];
  var currentId = null;

  function api(path, opts) {
    opts = opts || {};
    opts.headers = Object.assign({ 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' }, opts.headers || {});
    return fetch(base + path, opts).then(function (r) { return r.json(); }).then(function (j) {
      if (j && j.status === 'success') return j.data;
      var err = new Error((j && j.message) || 'request failed');
      err.data = j && j.data;
      throw err;
    });
  }
  function post(path, body) { return api(path, { method: 'POST', body: JSON.stringify(body || {}) }); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function msg(t, isErr) { var el = document.getElementById('msg'); el.textContent = t || ''; el.className = isErr ? 'err' : 'muted'; }
  function fmtTs(ts) { return ts ? new Date(ts * 1000).toLocaleString('zh-CN', { hour12: false }) : '—'; }
  function shardOptions(selected) {
    return servingShards.map(function (s) {
      return '<option value="' + s.id + '"' + (selected === s.id ? ' selected' : '') + '>' + esc(s.name) + '（#' + s.id + '）</option>';
    }).join('');
  }

  function load() {
    var state = document.getElementById('f-state').value;
    msg('加载中…');
    return api('/exceptions?state=' + encodeURIComponent(state)).then(function (data) {
      servingShards = data.serving_shards || [];
      var counts = data.open_by_reason || {};
      document.getElementById('reason-bar').innerHTML = '<b>未决分布：</b>' + Object.keys(REASONS).map(function (r) {
        return esc(REASONS[r]) + ' ' + (counts[r] || 0);
      }).join(' · ');
      var body = document.getElementById('queue-body');
      body.innerHTML = data.items.length ? data.items.map(function (e) {
        return '<tr><td>' + e.id + '</td>' +
          '<td>' + esc(e.trade_no || ('#' + e.order_id)) + '<br><span class="muted">订单状态 ' + esc(e.order_status) + '</span></td>' +
          '<td>' + esc(e.user_email || ('#' + e.user_id)) + '</td>' +
          '<td>' + (e.user_shard_id === null ? '未归属' : '#' + e.user_shard_id) + ' / ' + (KIND[e.user_shard_kind] || esc(e.user_shard_kind)) + '</td>' +
          '<td>' + esc(REASONS[e.reason] || e.reason) + '</td>' +
          '<td><span class="badge">' + esc(e.state) + '</span></td>' +
          '<td>' + fmtTs(e.created_at) + '</td>' +
          '<td>' + esc(e.handler || '—') + '</td>' +
          '<td>' + (e.state === 'open' ? '<button data-detail="' + e.id + '">处置</button>' : '') + '</td></tr>';
      }).join('') : '<tr><td colspan="9" class="muted">暂无异常</td></tr>';
      var rbody = document.getElementById('refusals-body');
      rbody.innerHTML = data.refusals.length ? data.refusals.map(function (r) {
        return '<tr><td>' + esc(r.email || ('#' + r.user_id)) + '</td>' +
          '<td>' + r.classes.map(function (c) { return '<span class="badge">' + esc(c) + '</span>'; }).join(' ') + '</td>' +
          '<td>' + (r.shard_id === null ? '未归属' : '#' + r.shard_id) + ' / ' + (KIND[r.shard_kind] || esc(r.shard_kind)) + '</td>' +
          '<td>' + (r.plan_id || '—') + '</td><td>' + fmtTs(r.expired_at) + '</td>' +
          '<td><select data-refusal-target="' + r.user_id + '">' + shardOptions(null) + '</select></td>' +
          '<td><button data-refusal-repair="' + r.user_id + '">修复归属</button></td></tr>';
      }).join('') : '<tr><td colspan="7" class="muted">暂无 F/G 拒绝面用户</td></tr>';
      msg('');
    }).catch(function (e) { msg(e.message, true); });
  }

  function openDetail(id) {
    currentId = id;
    return api('/exceptions/' + id).then(function (data) {
      var e = data.exception;
      document.getElementById('detail-section').classList.remove('hidden');
      document.getElementById('detail-title').textContent = '#' + e.id + ' · ' + (REASONS[e.reason] || e.reason);
      document.getElementById('detail-summary').innerHTML =
        '订单 ' + esc(e.trade_no || ('#' + e.order_id)) + '（状态 ' + esc(e.order_status) + '） · 用户 ' +
        esc(e.user_email || ('#' + e.user_id)) + ' · 当前归属 ' +
        (e.user_shard_id === null ? '未归属' : '#' + e.user_shard_id) + ' / ' + (KIND[e.user_shard_kind] || esc(e.user_shard_kind)) +
        ' · 进入队列 ' + fmtTs(e.created_at);
      document.getElementById('repair-target').innerHTML = shardOptions(e.user_shard_id);
      document.getElementById('repair-result').innerHTML = '';
      document.getElementById('audit-body').innerHTML = data.audit.length ? data.audit.map(function (log) {
        return '<tr><td>' + fmtTs(log.created_at) + '</td>' +
          '<td>' + (log.from_shard_id === null ? '—' : '#' + log.from_shard_id) + '/' + (KIND[log.from_kind] || esc(log.from_kind)) +
          ' → ' + (log.to_shard_id === null ? '—' : '#' + log.to_shard_id) + '/' + (KIND[log.to_kind] || esc(log.to_kind)) + '</td>' +
          '<td>' + esc(log.reason) + '</td><td>' + (log.order_id || '—') + '</td><td>' + esc(log.actor) + '</td></tr>';
      }).join('') : '<tr><td colspan="5" class="muted">暂无审计记录</td></tr>';
    }).catch(function (e) { msg(e.message, true); });
  }

  document.getElementById('btn-refresh').addEventListener('click', load);
  document.getElementById('f-state').addEventListener('change', load);
  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (t.hasAttribute('data-detail')) {
      openDetail(parseInt(t.getAttribute('data-detail'), 10));
    } else if (t.hasAttribute('data-refusal-repair')) {
      var userId = t.getAttribute('data-refusal-repair');
      var target = document.querySelector('[data-refusal-target="' + userId + '"]').value;
      post('/users/' + userId + '/repair', { target_shard_id: parseInt(target, 10) })
        .then(function () { msg('归属已修复'); return load(); })
        .catch(function (e) { msg(e.message, true); });
    }
  });
  document.getElementById('btn-repair').addEventListener('click', function () {
    if (!currentId) return;
    var target = parseInt(document.getElementById('repair-target').value, 10);
    post('/exceptions/' + currentId + '/repair', { target_shard_id: target }).then(function (data) {
      document.getElementById('repair-result').innerHTML =
        '<b>' + (data.closed ? '闭环完成' : '未闭环') + '</b> · 订单状态 ' + (data.order ? esc(data.order.status) : '—') +
        ' · 归属 ' + (data.attribution ? ('#' + data.attribution.shard_id + ' / ' + (KIND[data.attribution.shard_kind] || '')) : '—') +
        ' · 权益 plan ' + (data.entitlement ? data.entitlement.plan_id : '—') + ' 到期 ' + fmtTs(data.entitlement ? data.entitlement.expired_at : null) +
        ' · 异常状态 ' + esc(data.exception.state) +
        (data.open_error ? '<br><span class="err">重开失败：' + esc(data.open_error) + '</span>' : '');
      return load().then(function () { return openDetail(currentId); });
    }).catch(function (e) { msg(e.message + (e.data && e.data.reason ? '（' + e.data.reason + '）' : ''), true); });
  });
  document.getElementById('btn-resolve').addEventListener('click', function () {
    if (!currentId) return;
    if (!window.confirm('确认人工关闭？此操作不履约订单，仅关闭异常行，处置人会被记录。')) return;
    post('/exceptions/' + currentId + '/resolve', {})
      .then(function () { msg('已人工关闭'); return load(); })
      .catch(function (e) { msg(e.message, true); });
  });
  document.getElementById('btn-refund').addEventListener('click', function () {
    if (!currentId) return;
    var note = document.getElementById('refund-note').value.trim();
    if (!note) { msg('请填写退款参考（资金退回的外部凭据）', true); return; }
    if (!window.confirm('确认退款关闭？本动作只记账不经手资金；资金退回须已在用户管理页完成余额调整。')) return;
    post('/exceptions/' + currentId + '/refund-close', { note: note })
      .then(function () { msg('已退款关闭'); return load(); })
      .catch(function (e) { msg(e.message, true); });
  });

  load();
})();
</script>
@endsection
