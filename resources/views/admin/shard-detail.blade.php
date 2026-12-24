@extends('admin.layout', ['pageTitle' => '组别详情', 'pageDesc' => '组内服务器/机器管理收口于本页 · 企业承载的停用/删除/退役/改归属在页面与服务端双层拦截 · 停用前置由生命周期层强制', 'active' => 'shards'])

@section('content')
<div class="bar">
  <a href="../suzu-shards">← 返回组别列表</a>
  <button id="btn-refresh" class="primary">刷新</button>
  <span id="msg" class="muted"></span>
</div>

<section>
  <h2 id="shard-title">组别</h2>
  <div class="form">
    <div id="shard-summary" style="margin-bottom:10px"></div>
    <label>显示名 <input id="f-name" type="text"></label>
    <label>订阅主机名（逗号分隔） <input id="f-hosts" type="text" style="min-width:280px"></label>
    <button id="btn-save-fields">保存基本信息</button>
    <div style="margin-top:8px">
      <label>容量标定 <input id="f-capacity" type="number" min="0" placeholder="空 = 未标定"></label>
      <button id="btn-save-capacity">保存容量</button>
      <span class="muted">未标定（NULL）= 不进分配候选（fail-closed）；接客状态必须先有标定。</span>
    </div>
    <div style="margin-top:8px">
      <span>状态流转：</span>
      <button data-status="1">启用接客</button>
      <button data-status="2">只出不进</button>
      <button data-status="3" id="btn-disable">停用</button>
      <span class="muted">合法流转 0→1/3、1→2/3、2→1/3；停用须过下方全前置。</span>
    </div>
  </div>
</section>

<section>
  <h2>停用前置清单</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>前置</th><th>计数</th><th>状态</th><th>说明</th></tr></thead>
    <tbody id="preflight-body"><tr><td colspan="4" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>组内节点</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>#</th><th>名称</th><th>类型</th><th>地址</th><th>启用</th><th>企业</th><th>操作</th></tr></thead>
    <tbody id="servers-body"><tr><td colspan="7" class="muted">加载中…</td></tr></tbody>
  </table></div>
  <h3 style="font-size:14px">在本组新建节点</h3>
  <div class="form">
    <label>名称 <input id="ns-name" type="text"></label>
    <label>类型 <select id="ns-type">
      <option value="vless">vless</option><option value="trojan">trojan</option>
      <option value="anytls">anytls</option><option value="shadowsocks">shadowsocks</option>
      <option value="vmess">vmess</option><option value="hysteria2">hysteria2</option>
    </select></label>
    <label>主机 <input id="ns-host" type="text"></label>
    <label>端口 <input id="ns-port" type="text"></label>
    <label>权限组 IDs（逗号分隔） <input id="ns-groups" type="text"></label>
    <label>机器 ID <input id="ns-machine" type="number" placeholder="空 = 无"></label>
    <label>排序 <input id="ns-sort" type="number" value="0"></label>
    <button id="btn-create-server" class="primary">新建并落本组</button>
    <span class="muted">经现行节点保存路径创建（同一校验与机器门），创建后自动落本组；含企业组的节点会被拒绝（企业节点不进组别）。</span>
  </div>
  <h3 style="font-size:14px">未归属节点（归入候选）</h3>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>#</th><th>名称</th><th>类型</th><th>地址</th><th>企业</th><th>操作</th></tr></thead>
    <tbody id="server-candidates-body"><tr><td colspan="6" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>组内机器</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>#</th><th>名称</th><th>角色</th><th>启用</th><th>企业承载</th><th>节点数</th><th>操作</th></tr></thead>
    <tbody id="machines-body"><tr><td colspan="7" class="muted">加载中…</td></tr></tbody>
  </table></div>
  <h3 style="font-size:14px">未归属机器（归入候选）</h3>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>#</th><th>名称</th><th>角色</th><th>企业承载</th><th>操作</th></tr></thead>
    <tbody id="machine-candidates-body"><tr><td colspan="5" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>归属审计（最近 200 条）</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>时间</th><th>用户</th><th>归属变化</th><th>原因</th><th>订单</th><th>操作者</th></tr></thead>
    <tbody id="audit-body"><tr><td colspan="6" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>
@endsection

@section('scripts')
<script>
(function () {
  var base = @json($apiBase, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
  var SHARD_ID = @json($shardId, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
  @include('admin.partials.api-token')
  var STATUS = { 0: '未启用', 1: '接客中', 2: '只出不进', 3: '已停用' };
  var KIND = { 0: '未归属', 1: '正式', 2: '临时', 3: '历史' };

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
  function depsText(deps) {
    return (deps || []).map(function (d) { return esc(d.type) + '#' + esc(d.id) + ' ' + esc(d.label) + '（' + esc(d.detail) + '）'; }).join('；');
  }
  function fmtTs(ts) { return ts ? new Date(ts * 1000).toLocaleString('zh-CN', { hour12: false }) : '—'; }

  function renderPreflight(checks) {
    var body = document.getElementById('preflight-body');
    body.innerHTML = (checks || []).map(function (c) {
      return '<tr><td>' + esc(c.label) + '</td><td>' + (c.count === null ? '—' : esc(c.count)) + '</td>' +
        '<td>' + (c.ok ? '<span class="badge">通过</span>' : '<span class="badge sla_overdue">未过</span>') + '</td>' +
        '<td class="muted">' + esc(c.detail) + '</td></tr>';
    }).join('');
    var allOk = (checks || []).every(function (c) { return c.ok; });
    document.getElementById('btn-disable').disabled = !allOk;
  }

  function serverRow(s, inShard) {
    var ops = '';
    if (s.carries_enterprise) {
      ops = '<span class="muted">企业节点：归属锁定（' + depsText(s.enterprise_dependencies) + '）</span>';
    } else if (inShard) {
      ops = '<button data-unassign-server="' + esc(s.id) + '">移出本组</button>';
    } else {
      ops = '<button data-assign-server="' + esc(s.id) + '">归入本组</button>';
    }
    return '<tr><td>' + esc(s.id) + '</td><td>' + esc(s.name) + '</td><td>' + esc(s.type) + '</td>' +
      '<td>' + esc(s.host) + ':' + esc(s.port) + '</td>' +
      (inShard ? '<td>' + (s.enabled ? '是' : '否') + '</td>' : '') +
      '<td>' + (s.carries_enterprise ? '<span class="badge sla_overdue">企业</span>' : '—') + '</td>' +
      '<td>' + ops + '</td></tr>';
  }

  function machineRow(m, inShard) {
    var ops = '';
    if (m.carries_enterprise) {
      ops = '<span class="muted">企业承载：归属锁定（' + depsText(m.enterprise_dependencies) + '）</span>';
    } else if (inShard) {
      ops = '<button data-unassign-machine="' + esc(m.id) + '">移出本组</button>';
    } else {
      ops = '<button data-assign-machine="' + esc(m.id) + '">归入本组</button>';
    }
    if (inShard) {
      ops += ' <button data-carries="' + esc(m.id) + '" data-value="' + (m.carries_enterprise_flag ? '0' : '1') + '">' +
        (m.carries_enterprise_flag ? '解除承载标记' : '标记企业承载') + '</button>';
    }
    return '<tr><td>' + esc(m.id) + '</td><td>' + esc(m.name) + '</td><td>' + esc(m.role) + '</td>' +
      (inShard ? '<td>' + (m.is_active ? '是' : '否') + '</td>' : '') +
      '<td>' + (m.carries_enterprise ? '<span class="badge sla_overdue">企业</span>' : '—') + '</td>' +
      (inShard ? '<td>' + esc(m.server_count) + '</td>' : '') +
      '<td>' + ops + '</td></tr>';
  }

  function load() {
    msg('加载中…');
    return api('/' + SHARD_ID).then(function (data) {
      var s = data.shard;
      document.getElementById('shard-title').textContent = '组别 #' + s.id + ' ' + s.name;
      document.getElementById('shard-summary').innerHTML =
        '状态 <b>' + esc(STATUS[s.status] || s.status) + '</b> · 容量 ' + (s.capacity === null ? '未标定' : esc(s.capacity)) +
        ' · 有效付费 ' + esc(s.effective_paid) + ' · 占用 ' + esc(s.occupancy) +
        ' · 归属用户 ' + esc(s.attributed_users) + ' · 未决异常 ' + esc(s.open_exceptions);
      document.getElementById('f-name').value = s.name || '';
      document.getElementById('f-hosts').value = (s.subscribe_hosts || []).join(', ');
      document.getElementById('f-capacity').value = s.capacity === null ? '' : s.capacity;
      renderPreflight(data.disable_preflight);
      document.getElementById('servers-body').innerHTML =
        data.servers.length ? data.servers.map(function (x) { return serverRow(x, true); }).join('')
          : '<tr><td colspan="7" class="muted">组内暂无节点</td></tr>';
      document.getElementById('server-candidates-body').innerHTML =
        data.server_candidates.length ? data.server_candidates.map(function (x) { return serverRow(x, false); }).join('')
          : '<tr><td colspan="6" class="muted">暂无未归属节点</td></tr>';
      document.getElementById('machines-body').innerHTML =
        data.machines.length ? data.machines.map(function (x) { return machineRow(x, true); }).join('')
          : '<tr><td colspan="7" class="muted">组内暂无机器</td></tr>';
      document.getElementById('machine-candidates-body').innerHTML =
        data.machine_candidates.length ? data.machine_candidates.map(function (x) { return machineRow(x, false); }).join('')
          : '<tr><td colspan="5" class="muted">暂无未归属机器</td></tr>';
      msg('');
      return api('/' + SHARD_ID + '/audit');
    }).then(function (data) {
      var body = document.getElementById('audit-body');
      body.innerHTML = data.items.length ? data.items.map(function (log) {
        return '<tr><td>' + fmtTs(log.created_at) + '</td>' +
          '<td>' + esc(log.user_email || ('#' + log.user_id)) + '</td>' +
          '<td>' + (log.from_shard_id === null ? '—' : '#' + esc(log.from_shard_id)) + '/' + esc(KIND[log.from_kind] || log.from_kind) +
          ' → ' + (log.to_shard_id === null ? '—' : '#' + esc(log.to_shard_id)) + '/' + esc(KIND[log.to_kind] || log.to_kind) + '</td>' +
          '<td>' + esc(log.reason) + '</td><td>' + esc(log.order_id || '—') + '</td><td>' + esc(log.actor) + '</td></tr>';
      }).join('') : '<tr><td colspan="6" class="muted">暂无审计记录</td></tr>';
    }).catch(function (e) { msg(e.message, true); });
  }

  document.getElementById('btn-refresh').addEventListener('click', load);
  document.getElementById('btn-save-fields').addEventListener('click', function () {
    post('/' + SHARD_ID + '/update', {
      name: document.getElementById('f-name').value,
      subscribe_hosts: document.getElementById('f-hosts').value
    }).then(function () { msg('已保存'); return load(); }).catch(function (e) { msg(e.message, true); });
  });
  document.getElementById('btn-save-capacity').addEventListener('click', function () {
    var v = document.getElementById('f-capacity').value;
    post('/' + SHARD_ID + '/capacity', { capacity: v === '' ? null : parseInt(v, 10) })
      .then(function () { msg('容量已保存'); return load(); }).catch(function (e) { msg(e.message, true); });
  });
  document.querySelectorAll('[data-status]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var target = parseInt(btn.getAttribute('data-status'), 10);
      if (target === 3 && !window.confirm('确认停用本组？停用前置将由服务端强制校验。')) return;
      post('/' + SHARD_ID + '/status', { status: target })
        .then(function () { msg('状态已更新'); return load(); })
        .catch(function (e) {
          var extra = e.data && e.data.checks ? ' 未过前置：' + e.data.checks.filter(function (c) { return !c.ok; })
            .map(function (c) { return c.label + '=' + c.count; }).join('；') : '';
          msg(e.message + extra, true);
        });
    });
  });
  document.getElementById('btn-create-server').addEventListener('click', function () {
    var groups = document.getElementById('ns-groups').value.split(',').map(function (x) { return parseInt(x.trim(), 10); }).filter(function (x) { return !isNaN(x); });
    var machine = document.getElementById('ns-machine').value;
    post('/servers/create-in-shard', {
      shard_id: SHARD_ID,
      name: document.getElementById('ns-name').value,
      type: document.getElementById('ns-type').value,
      host: document.getElementById('ns-host').value,
      port: document.getElementById('ns-port').value,
      group_ids: groups,
      machine_id: machine === '' ? null : parseInt(machine, 10),
      sort: parseInt(document.getElementById('ns-sort').value || '0', 10),
      enabled: true, show: true
    }).then(function () { msg('节点已新建并落本组'); return load(); }).catch(function (e) { msg(e.message, true); });
  });

  document.addEventListener('click', function (ev) {
    var t = ev.target;
    function done(text) { return function () { msg(text); return load(); }; }
    function fail(e) {
      var extra = e.data && e.data.dependencies ? ' 依赖：' + depsText(e.data.dependencies) : '';
      msg(e.message + extra, true);
    }
    if (t.hasAttribute('data-assign-server')) {
      post('/servers/' + t.getAttribute('data-assign-server') + '/assign', { shard_id: SHARD_ID }).then(done('已归入'), fail);
    } else if (t.hasAttribute('data-unassign-server')) {
      post('/servers/' + t.getAttribute('data-unassign-server') + '/assign', { shard_id: null }).then(done('已移出'), fail);
    } else if (t.hasAttribute('data-assign-machine')) {
      post('/machines/' + t.getAttribute('data-assign-machine') + '/assign', { shard_id: SHARD_ID }).then(done('已归入'), fail);
    } else if (t.hasAttribute('data-unassign-machine')) {
      post('/machines/' + t.getAttribute('data-unassign-machine') + '/assign', { shard_id: null }).then(done('已移出'), fail);
    } else if (t.hasAttribute('data-carries')) {
      post('/machines/' + t.getAttribute('data-carries') + '/carries', { value: t.getAttribute('data-value') === '1' })
        .then(done('承载标记已更新'), fail);
    }
  });

  load();
})();
</script>
@endsection
