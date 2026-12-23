@extends('admin.layout', ['pageTitle' => '企业专属线路库存', 'pageDesc' => 'SB-ENT-INV-01 · 每 SKU 目标库存 3 套（主线+备线）· 分配后自动补库 · 库存节点对普通用户不可见 · 企业线路可按购买用户筛选', 'active' => 'enterprise'])

@section('content')
<div class="bar">
  <label>SKU
    <select id="f-purpose"><option value="">全部</option></select>
  </label>
  <label>状态
    <select id="f-status">
      <option value="">全部</option>
      <option>BUILDING</option><option>VERIFYING</option><option>READY</option>
      <option>HELD</option><option>RESERVED</option><option>ASSIGNED</option>
      <option>ASSIGNED_LEGACY</option><option>GRACE_HELD</option><option>QUARANTINED</option>
    </select>
  </label>
  <button id="btn-refresh" class="primary">刷新</button>
  <button id="btn-build">手动补一套</button>
  <span id="msg" class="muted"></span>
</div>

<div class="sz-tablewrap"><table>
  <thead><tr>
    <th>SKU</th><th>套件</th><th>状态</th><th>主线 / 备线</th><th>DNS 别名</th>
    <th>当前用户 / 订单</th><th>最近探测</th><th>失败次数</th><th>创建时间</th><th>操作</th>
  </tr></thead>
  <tbody id="kits-body"><tr><td colspan="10" class="muted">加载中…</td></tr></tbody>
</table></div>

<section>
  <h2>企业线路</h2>
  <div class="bar">
    <label>购买用户
      <select id="lf-buyer"><option value="">全部</option><option value="unassigned">未分配（库存）</option></select>
    </label>
    <label>SKU
      <select id="lf-purpose"><option value="">全部</option></select>
    </label>
    <button id="btn-lines-refresh" class="primary">刷新线路</button>
    <span id="lines-msg" class="muted"></span>
  </div>
  <div class="sz-tablewrap"><table>
    <thead><tr>
      <th>线路</th><th>套件 / SKU</th><th>主 / 备</th><th>入口别名 · 端口</th>
      <th>落地端口</th><th>套件状态</th><th>购买用户</th><th>订单</th><th>分配时间</th>
    </tr></thead>
    <tbody id="lines-body"><tr><td colspan="9" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>待处理告警</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>时间</th><th>类型</th><th>SKU</th><th>套件</th><th>内容</th><th>状态</th><th>操作</th></tr></thead>
    <tbody id="alerts-body"><tr><td colspan="7" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>等待库存的已付订单</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>时间</th><th>用户</th><th>订单</th><th>SKU</th><th>等待开始</th></tr></thead>
    <tbody id="intents-body"><tr><td colspan="5" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>
@endsection

@section('scripts')
<script>
(function () {
  var base = @json($apiBase, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
  @include('admin.partials.api-token')
  var purposes = [];

  function api(path, opts) {
    opts = opts || {};
    opts.headers = Object.assign({ 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' }, opts.headers || {});
    return fetch(base + path, opts).then(function (r) { return r.json(); }).then(function (j) {
      if (j && j.status === 'success') return j.data;
      throw new Error((j && j.message) || 'request failed');
    });
  }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function msg(t, isErr) { var el = document.getElementById('msg'); el.textContent = t || ''; el.className = isErr ? 'err' : 'muted'; }
  function nodeText(n) { return n ? (esc(n.name || ('#' + n.server_id)) + ' · ' + esc(n.port)) : '-'; }

  function loadPurposes() {
    return api('/purposes').then(function (list) {
      purposes = list || [];
      var sel = document.getElementById('f-purpose');
      var lsel = document.getElementById('lf-purpose');
      purposes.forEach(function (p) {
        var o = document.createElement('option');
        o.value = p.id; o.textContent = p.name + '（库存 ' + p.current_level + '/' + p.target_level + ' · 可用规则 ' + p.ready_rules + '）';
        sel.appendChild(o);
        var lo = document.createElement('option');
        lo.value = p.id; lo.textContent = p.name;
        lsel.appendChild(lo);
      });
    });
  }

  function loadLineBuyers() {
    return api('/lines/buyers').then(function (data) {
      var sel = document.getElementById('lf-buyer');
      var keep = sel.value;
      while (sel.options.length > 2) sel.remove(2);
      sel.options[1].textContent = '未分配（库存 ' + (data ? data.unassigned_lines : 0) + ' 条）';
      (data && data.buyers || []).forEach(function (b) {
        var o = document.createElement('option');
        o.value = b.user_id;
        o.textContent = (b.email || ('用户 ' + b.user_id)) + '（' + b.kits + ' 套 · ' + b.lines + ' 条）';
        sel.appendChild(o);
      });
      sel.value = keep;
    });
  }

  function loadLines() {
    var q = [];
    var buyer = document.getElementById('lf-buyer').value;
    var pid = document.getElementById('lf-purpose').value;
    if (buyer) q.push('buyer=' + encodeURIComponent(buyer));
    if (pid) q.push('purpose_id=' + encodeURIComponent(pid));
    return api('/lines' + (q.length ? '?' + q.join('&') : '')).then(function (data) {
      var tb = document.getElementById('lines-body');
      var lines = (data && data.lines) || [];
      var c = (data && data.counts) || {};
      document.getElementById('lines-msg').textContent =
        '企业线路共 ' + (c.total != null ? c.total : lines.length) + ' 条 · 已分配 ' + (c.assigned != null ? c.assigned : 0) +
        ' · 未分配 ' + (c.unassigned != null ? c.unassigned : 0) + (q.length ? ' · 当前筛选 ' + lines.length + ' 条' : '');
      if (!lines.length) { tb.innerHTML = '<tr><td colspan="9" class="muted">暂无符合条件的线路</td></tr>'; return; }
      tb.innerHTML = lines.map(function (l) {
        return '<tr><td>' + esc(l.name || ('#' + l.server_id)) + '<br><span class="muted">#' + esc(l.server_id) + ' · ' + esc(l.type || '') + '</span></td>' +
          '<td>套件 #' + esc(l.kit_id) + '<br><span class="muted">' + esc(l.purpose_name || '') + '</span></td>' +
          '<td>' + (l.role === 'primary' ? '主线' : '备线') + '</td>' +
          '<td>' + esc(l.dns_alias || '-') + '<br><span class="muted">入口 ' + esc(l.port != null ? l.port : '-') + '</span></td>' +
          '<td>' + esc(l.landing_port != null ? l.landing_port : '-') + '</td>' +
          '<td><span class="badge ' + esc(String(l.kit_status).toLowerCase()) + '">' + esc(l.kit_status) + '</span></td>' +
          '<td>' + (l.buyer ? (esc(l.buyer.email || ('用户 ' + l.buyer.id)) + '<br><span class="muted">用户 ' + esc(l.buyer.id) + '</span>') : '<span class="muted">未分配</span>') + '</td>' +
          '<td>' + (l.order_id ? esc(l.order_id) : '<span class="muted">-</span>') + '</td>' +
          '<td>' + esc(l.assigned_at || '-') + '</td></tr>';
      }).join('');
    });
  }

  function loadKits() {
    var q = [];
    var pid = document.getElementById('f-purpose').value;
    var st = document.getElementById('f-status').value;
    if (pid) q.push('purpose_id=' + encodeURIComponent(pid));
    if (st) q.push('status=' + encodeURIComponent(st));
    return api('/kits' + (q.length ? '?' + q.join('&') : '')).then(function (list) {
      var tb = document.getElementById('kits-body');
      if (!list || !list.length) { tb.innerHTML = '<tr><td colspan="10" class="muted">暂无套件</td></tr>'; return; }
      tb.innerHTML = list.map(function (k) {
        var byRole = {}; (k.nodes || []).forEach(function (n) { byRole[n.role] = n; });
        var acts = '';
        if (k.status === 'QUARANTINED') acts += '<button data-act="rebuild" data-id="' + esc(k.id) + '">重建</button> ';
        if (k.status === 'ASSIGNED' || k.status === 'ASSIGNED_LEGACY') acts += '<button data-act="revoke" data-id="' + esc(k.id) + '">撤销分配</button> ';
        acts += '<button data-act="verify" data-id="' + esc(k.id) + '">全量验收</button>';
        return '<tr><td>' + esc(k.purpose_name) + '</td><td>#' + esc(k.id) + '<br><span class="muted">' + esc(k.group_name || '') + '</span></td>' +
          '<td><span class="badge ' + esc(String(k.status).toLowerCase()) + '">' + esc(k.status) + '</span></td>' +
          '<td>主：' + nodeText(byRole.primary) + '<br>备：' + nodeText(byRole.backup) + '</td>' +
          '<td>' + esc(k.dns_alias || '-') + '</td>' +
          '<td>' + (k.current_user_id ? ('用户 ' + esc(k.current_user_id) + '<br>订单 ' + esc(k.current_order_id || '-')) : '<span class="muted">-</span>') + '</td>' +
          '<td>' + esc(k.last_probe_at || '-') + '</td><td>' + esc(k.health_fail_count) + '</td><td>' + esc(k.created_at || '-') + '</td>' +
          '<td>' + acts + '</td></tr>';
      }).join('');
    });
  }

  function loadAlerts() {
    return api('/alerts?status=open').then(function (list) {
      var tb = document.getElementById('alerts-body');
      if (!list || !list.length) { tb.innerHTML = '<tr><td colspan="7" class="muted">无待处理告警</td></tr>'; return; }
      tb.innerHTML = list.map(function (a) {
        return '<tr><td>' + esc(a.created_at) + '</td><td>' + esc(a.alert_type) + '</td><td>' + esc(a.purpose_id || '-') + '</td><td>' + esc(a.kit_id || '-') + '</td><td>' + esc(a.message) + '</td><td>' + esc(a.status) + '</td>' +
          '<td><button data-act="ack" data-id="' + esc(a.id) + '">确认</button> <button data-act="resolve" data-id="' + esc(a.id) + '">已处理</button></td></tr>';
      }).join('');
    });
  }

  function loadIntents() {
    return api('/intents?status=PAID_WAITING_INVENTORY').then(function (list) {
      var tb = document.getElementById('intents-body');
      if (!list || !list.length) { tb.innerHTML = '<tr><td colspan="5" class="muted">无等待订单</td></tr>'; return; }
      tb.innerHTML = list.map(function (i) {
        return '<tr><td>' + esc(i.created_at) + '</td><td>' + esc(i.user ? i.user.email : i.user_id) + '</td><td>' + esc(i.order_id || '-') + '</td><td>' + esc(i.purpose ? i.purpose.name : i.purpose_id) + '</td><td>' + esc(i.waiting_since || '-') + '</td></tr>';
      }).join('');
    });
  }

  function refresh() {
    msg('加载中…');
    Promise.all([loadKits(), loadAlerts(), loadIntents(), loadLineBuyers().then(loadLines)])
      .then(function () { msg(''); }).catch(function (e) { msg(e.message, true); });
  }

  document.getElementById('btn-refresh').addEventListener('click', refresh);
  document.getElementById('f-purpose').addEventListener('change', loadKits);
  document.getElementById('f-status').addEventListener('change', loadKits);
  document.getElementById('btn-lines-refresh').addEventListener('click', function () { loadLineBuyers().then(loadLines).catch(function (e) { msg(e.message, true); }); });
  document.getElementById('lf-buyer').addEventListener('change', loadLines);
  document.getElementById('lf-purpose').addEventListener('change', loadLines);
  document.getElementById('btn-build').addEventListener('click', function () {
    var pid = document.getElementById('f-purpose').value;
    if (!pid) { msg('请先选择 SKU', true); return; }
    if (!confirm('为该 SKU 手动补建一套库存？')) return;
    api('/kits/build', { method: 'POST', body: JSON.stringify({ purpose_id: Number(pid), confirm: true }) })
      .then(function () { msg('已触发补库'); refresh(); }).catch(function (e) { msg(e.message, true); });
  });
  document.body.addEventListener('click', function (ev) {
    var btn = ev.target.closest('button[data-act]');
    if (!btn) return;
    var act = btn.getAttribute('data-act'), id = Number(btn.getAttribute('data-id'));
    if (act === 'ack' || act === 'resolve') {
      api('/alerts/ack', { method: 'POST', body: JSON.stringify({ id: id, resolve: act === 'resolve', confirm: true }) }).then(refresh).catch(function (e) { msg(e.message, true); });
      return;
    }
    if (act === 'verify') {
      api('/kits/verify', { method: 'POST', body: JSON.stringify({ kit_id: id, mode: 'full', confirm: true }) }).then(function (r) { msg(r && r.ok ? '验收通过' : '验收未通过', !(r && r.ok)); refresh(); }).catch(function (e) { msg(e.message, true); });
      return;
    }
    if (act === 'rebuild' && confirm('重建该套件？旧节点将停用、规则作废，重新领取一对规则。')) {
      api('/kits/rebuild', { method: 'POST', body: JSON.stringify({ kit_id: id, confirm: true }) }).then(refresh).catch(function (e) { msg(e.message, true); });
      return;
    }
    if (act === 'revoke' && confirm('撤销该套件的客户分配？客户将立即失去专属线路与 VIP 组访问。')) {
      api('/kits/revoke', { method: 'POST', body: JSON.stringify({ kit_id: id, confirm: true }) }).then(refresh).catch(function (e) { msg(e.message, true); });
    }
  });

  loadPurposes().then(refresh).catch(function (e) { msg(e.message, true); });
})();
</script>
@endsection
