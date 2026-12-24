@extends('admin.layout', ['pageTitle' => '中转管理', 'pageDesc' => '站内原生中转 · 端口池 20000–28999 · 配置通道（Outbox + 全量拉取 + 应用回执）', 'active' => 'relay'])

@section('content')
<div class="bar">
  <button id="btn-refresh" class="primary">刷新</button>
  <span id="msg" class="muted"></span>
</div>

<section>
  <h2>机器</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr>
      <th>机器</th><th>在线</th><th>中转状态</th><th>档位 / 上限</th><th>规则数</th>
      <th>配置版本（已发布 / 已应用）</th><th>今日流量</th><th>本月流量</th><th>最近错误</th><th>操作</th>
    </tr></thead>
    <tbody id="machines-body"><tr><td colspan="10" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>中转线路 <span id="rules-machine-name" class="muted"></span></h2>
  <div class="sz-tablewrap"><table>
    <thead><tr>
      <th>编号</th><th>名称</th><th>协议</th><th>监听</th><th>目标</th><th>状态</th>
      <th>配置版本</th><th>今日 / 本月</th><th>最近错误</th><th>操作</th>
    </tr></thead>
    <tbody id="rules-body"><tr><td colspan="10" class="muted">先在上方选择一台机器</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>添加中转</h2>
  <div class="form">
    <label>名称 <input id="f-name" type="text" placeholder="如 VIP-香港入口"></label>
    <label>协议
      <select id="f-transport"><option value="both">TCP+UDP</option><option value="tcp">TCP</option><option value="udp">UDP</option></select>
    </label>
    <label>监听 IP <input id="f-listen-ip" type="text" value="0.0.0.0"></label>
    <label>监听端口（20000–28999）<input id="f-listen-port" type="number" min="20000" max="28999"></label>
    <label>目标方式
      <select id="f-target-type"><option value="NODE">选择节点（自动跟随）</option><option value="MANUAL">手动地址</option></select>
    </label>
    <label id="wrap-node">目标节点 <select id="f-node"></select></label>
    <label id="wrap-manual-host" style="display:none">目标主机 <input id="f-target-host" type="text" placeholder="IP 或域名"></label>
    <label id="wrap-manual-port" style="display:none">目标端口 <input id="f-target-port" type="number" min="1" max="65535"></label>
    <label id="wrap-allowlist" style="display:none">来源白名单 CIDR（逗号分隔，手动目标必填）
      <input id="f-allowlist" type="text" placeholder="如 203.0.113.0/24（仅填可信来源网段）">
    </label>
    <label id="wrap-allowlist-ok" style="display:none">白名单已审批
      <input id="f-allowlist-approved" type="checkbox">
    </label>
    <div>
      <button id="btn-add" disabled class="primary">添加中转</button>
      <span class="muted">端口合法性在提交时由服务端复检；手动目标走公网监听必须配白名单并审批。</span>
    </div>
  </div>
</section>

<section>
  <h2>配置版本（Outbox）</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>版本</th><th>哈希</th><th>状态</th><th>创建时间</th><th>操作</th></tr></thead>
    <tbody id="outbox-body"><tr><td colspan="5" class="muted">—</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>审计日志</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>时间</th><th>操作者</th><th>动作</th><th>详情</th></tr></thead>
    <tbody id="audit-body"><tr><td colspan="4" class="muted">—</td></tr></tbody>
  </table></div>
</section>
@endsection

@section('scripts')
<script>
(function () {
  var base = @json($apiBase, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
  @include('admin.partials.api-token')
  var roleUrl = @json($roleUrl, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
  var currentMachine = null;
  var selection = 0;
  var detailRequest = 0;
  var machinesRequest = 0;
  var machines = [];

  function api(path, opts, url) {
    opts = opts || {};
    opts.headers = Object.assign({ 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' }, opts.headers || {});
    return fetch(url || base + path, opts).then(function (r) { return r.json(); }).then(function (j) {
      if (j && j.status === 'success') return j.data;
      throw new Error((j && j.message) || 'request failed');
    });
  }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function msg(t, isErr) { var el = document.getElementById('msg'); el.textContent = t || ''; el.className = isErr ? 'err' : 'muted'; }
  function fmtBytes(n) {
    n = Number(n || 0);
    if (n >= 1073741824) return (n / 1073741824).toFixed(2) + ' GB';
    if (n >= 1048576) return (n / 1048576).toFixed(1) + ' MB';
    if (n >= 1024) return (n / 1024).toFixed(1) + ' KB';
    return n + ' B';
  }
  function badge(text) { return '<span class="badge ' + esc(String(text).toLowerCase()) + '">' + esc(text) + '</span>'; }

  function loadMachines() {
    var request = ++machinesRequest;
    return api('/machines').then(function (list) {
      if (request !== machinesRequest) return;
      machines = list || [];
      var body = document.getElementById('machines-body');
      if (!machines.length) { body.innerHTML = '<tr><td colspan="10" class="muted">暂无机器</td></tr>'; return; }
      body.innerHTML = machines.map(function (m) {
        var op = m.relay_status === 'DRAINING'
          ? '<span class="muted">排空…</span>'
          : (m.relay_enabled
              ? '<button data-act="disable" data-id="' + esc(m.id) + '" class="danger">取消中转机</button>'
              : (m.role === 'relay'
                  ? '<button data-act="enable" data-id="' + esc(m.id) + '">设为中转机</button>'
                  : '<span class="muted">落地机 · 角色二选一</span>'));
        var nextRole = m.role === 'relay' ? 'landing' : 'relay';
        var roleButton = '<button data-role="' + esc(nextRole) + '" data-id="' + esc(m.id) + '">'
          + (nextRole === 'relay' ? '切换为中转机' : '切换为落地机') + '</button>';
        var limits = m.limits || {};
        var trafficToday = m.traffic_today || {};
        var trafficMonth = m.traffic_month || {};
        return '<tr data-mid="' + esc(m.id) + '" style="cursor:pointer">'
          + '<td>' + esc(m.name) + ' <span class="muted">#' + esc(m.id) + '</span><br><span class="muted">'
          + (m.role === 'relay' ? '中转机' : '落地机') + ' · ' + esc(m.public_address || '未填公网地址') + '</span>'
          + (m.role === 'relay' && !m.relay_enabled && m.notes
              ? '<br><span class="muted">' + esc(m.notes) + '</span>' : '')
          + '</td>'
          + '<td>' + (m.last_seen_at ? new Date(m.last_seen_at * 1000).toLocaleString() : '<span class="muted">未见</span>') + '</td>'
          + '<td>' + badge(m.relay_status) + '</td>'
          + '<td>' + esc(m.relay_tier) + ' · 规则≤' + esc(limits.rules == null ? '-' : limits.rules) + ' TCP≤' + esc(limits.tcp == null ? '-' : limits.tcp) + ' UDP≤' + esc(limits.udp == null ? '-' : limits.udp) + '</td>'
          + '<td>' + esc(m.rule_count) + '</td>'
          + '<td>v' + esc(m.config_version) + ' / v' + esc(m.applied_version) + '</td>'
          + '<td>' + fmtBytes((trafficToday.u || 0) + (trafficToday.d || 0)) + '</td>'
          + '<td>' + fmtBytes((trafficMonth.u || 0) + (trafficMonth.d || 0)) + '</td>'
          + '<td class="err">' + esc(m.last_error || '') + '</td>'
          + '<td>' + op + ' ' + roleButton + ' <button data-act="rules" data-id="' + esc(m.id) + '">线路</button></td></tr>';
      }).join('');
      body.querySelectorAll('button').forEach(function (b) {
        b.addEventListener('click', function (ev) {
          ev.stopPropagation();
          var id = Number(b.getAttribute('data-id'));
          var action = b.getAttribute('data-act');
          var role = b.getAttribute('data-role');
          var generation = selection;
          if (action === 'rules') { selectMachine(id); return; }
          var write;
          if (role) {
            if (!confirm('确认将机器 #' + id + ' ' + b.textContent + '？')) return;
            write = api('', { method: 'POST', body: JSON.stringify({ id: id, role: role }) }, roleUrl);
          } else {
            if (!confirm('确认' + (action === 'enable' ? '设为' : '取消') + '中转机？')) return;
            write = api('/machines/toggle', { method: 'POST', body: JSON.stringify({ machine_id: id, action: action, confirm: true }) });
          }
          write.then(function () { msg('已提交'); return refresh(id, generation); })
            .catch(function (e) { msg(e.message, true); });
        });
      });
      body.querySelectorAll('tr').forEach(function (tr) {
        tr.addEventListener('click', function () { selectMachine(Number(tr.getAttribute('data-mid'))); });
      });
    });
  }

  function isSelected(id, selectedAt) {
    return id === currentMachine && selectedAt === selection;
  }

  function selectMachine(id) {
    currentMachine = id;
    ++selection;
    return loadMachineDetail(id);
  }

  function loadMachineDetail(id) {
    var generation = ++detailRequest;
    var m = machines.find(function (machine) { return Number(machine.id) === id; });
    document.getElementById('rules-machine-name').textContent = m ? ('· ' + m.name) : '';
    [['rules-body', 10], ['outbox-body', 5], ['audit-body', 4]].forEach(function (table) {
      document.getElementById(table[0]).innerHTML = '<tr><td colspan="' + table[1] + '" class="muted">加载中…</td></tr>';
    });
    document.getElementById('f-node').innerHTML = '';
    document.getElementById('btn-add').disabled = true;
    return Promise.all([loadRules(id, generation), loadOutbox(id, generation), loadAudit(id, generation), loadNodes(id, generation)])
      .then(function () {
        if (generation === detailRequest) document.getElementById('btn-add').disabled = false;
      })
      .catch(function (e) {
        if (generation === detailRequest) msg(e.message, true);
      });
  }

  function loadRules(machineId, generation) {
    return api('/rules?machine_id=' + machineId).then(function (list) {
      if (generation !== detailRequest) return;
      var body = document.getElementById('rules-body');
      if (!list.length) { body.innerHTML = '<tr><td colspan="10" class="muted">暂无线路</td></tr>'; return; }
      body.innerHTML = list.map(function (r) {
        var target = r.target_type === 'NODE'
          ? esc(r.target_node_name || ('节点 #' + r.target_node_id)) + ' <span class="muted">(' + esc(r.snapshot_host || r.target_host) + ':' + esc(r.snapshot_port || r.target_port) + ')</span>'
          : esc(r.target_host) + ':' + esc(r.target_port);
        return '<tr><td>' + esc(r.rule_code) + '</td><td>' + esc(r.name) + '</td><td>' + esc(r.transport) + '</td>'
          + '<td>' + esc(r.listen_ip) + ':' + esc(r.listen_port) + '</td><td>' + target + '</td>'
          + '<td>' + badge(r.status) + (r.enabled ? '' : ' <span class="muted">已停用</span>') + '</td>'
          + '<td>v' + esc(r.config_version) + '</td>'
          + '<td>' + fmtBytes(((r.traffic_today || {}).u || 0) + ((r.traffic_today || {}).d || 0)) + ' / ' + fmtBytes(((r.traffic_month || {}).u || 0) + ((r.traffic_month || {}).d || 0)) + '</td>'
          + '<td class="err">' + esc(r.last_error || '') + '</td>'
          + '<td><button data-act="' + (r.enabled ? 'off' : 'on') + '" data-id="' + esc(r.id) + '">' + (r.enabled ? '停用' : '启用') + '</button> '
          + '<button data-act="drop" data-id="' + esc(r.id) + '" class="danger">删除</button></td></tr>';
      }).join('');
      body.querySelectorAll('button').forEach(function (b) {
        b.addEventListener('click', function () {
          if (generation !== detailRequest) return;
          var selectedAt = selection;
          var id = Number(b.getAttribute('data-id')), act = b.getAttribute('data-act');
          if (act === 'drop') {
            if (!confirm('确认删除这条中转线路？')) return;
            api('/rules/drop', { method: 'POST', body: JSON.stringify({ id: id, confirm: true }) }).then(function () { return refresh(machineId, selectedAt); }).catch(function (e) { msg(e.message, true); });
          } else {
            api('/rules/toggle', { method: 'POST', body: JSON.stringify({ id: id, enabled: act === 'on', confirm: true }) }).then(function () { return refresh(machineId, selectedAt); }).catch(function (e) { msg(e.message, true); });
          }
        });
      });
    });
  }

  function loadOutbox(machineId, generation) {
    return api('/outbox?machine_id=' + machineId).then(function (list) {
      if (generation !== detailRequest) return;
      var body = document.getElementById('outbox-body');
      if (!list.length) { body.innerHTML = '<tr><td colspan="5" class="muted">暂无发布</td></tr>'; return; }
      body.innerHTML = list.map(function (o) {
        return '<tr><td>v' + esc(o.version) + '</td><td class="muted">' + esc(String(o.config_hash).slice(0, 12)) + '…</td>'
          + '<td>' + badge(o.status) + '</td><td>' + esc(o.created_at || '') + '</td>'
          + '<td><button data-ver="' + esc(o.version) + '">回滚到此版内容</button></td></tr>';
      }).join('');
      body.querySelectorAll('button').forEach(function (b) {
        b.addEventListener('click', function () {
          if (generation !== detailRequest) return;
          var selectedAt = selection;
          if (!confirm('把 v' + b.getAttribute('data-ver') + ' 的内容以新版本重新发布（回滚）？')) return;
          api('/rollback', { method: 'POST', body: JSON.stringify({ machine_id: machineId, to_version: Number(b.getAttribute('data-ver')), confirm: true }) })
            .then(function () { return refresh(machineId, selectedAt); }).catch(function (e) { msg(e.message, true); });
        });
      });
    });
  }

  function loadAudit(machineId, generation) {
    return api('/audit?machine_id=' + machineId).then(function (list) {
      if (generation !== detailRequest) return;
      var body = document.getElementById('audit-body');
      if (!list.length) { body.innerHTML = '<tr><td colspan="4" class="muted">暂无记录</td></tr>'; return; }
      body.innerHTML = list.map(function (l) {
        return '<tr><td>' + esc(l.created_at || '') + '</td><td>' + esc(l.actor_type) + (l.actor_id ? ' #' + esc(l.actor_id) : '') + '</td>'
          + '<td>' + esc(l.action) + '</td><td class="muted">' + esc(l.detail || '') + '</td></tr>';
      }).join('');
    });
  }

  function loadNodes(machineId, generation) {
    return api('/nodes').then(function (list) {
      if (generation !== detailRequest) return;
      var sel = document.getElementById('f-node');
      sel.innerHTML = (list || []).map(function (n) {
        return '<option value="' + esc(n.id) + '">' + esc(n.name) + ' (' + esc(n.host) + ':' + esc(n.server_port) + ')</option>';
      }).join('');
    });
  }

  function refresh(machineId, generation) {
    return loadMachines().then(function () {
      if (machineId && isSelected(machineId, generation)) return loadMachineDetail(machineId);
    }).catch(function (e) { msg(e.message, true); });
  }

  document.getElementById('btn-refresh').addEventListener('click', function () { refresh(currentMachine, selection); });
  document.getElementById('f-target-type').addEventListener('change', function () {
    var manual = this.value === 'MANUAL';
    document.getElementById('wrap-node').style.display = manual ? 'none' : '';
    document.getElementById('wrap-manual-host').style.display = manual ? '' : 'none';
    document.getElementById('wrap-manual-port').style.display = manual ? '' : 'none';
    document.getElementById('wrap-allowlist').style.display = manual ? '' : 'none';
    document.getElementById('wrap-allowlist-ok').style.display = manual ? '' : 'none';
  });
  document.getElementById('btn-add').addEventListener('click', function () {
    var machineId = currentMachine;
    var generation = selection;
    if (!machineId || this.disabled) return;
    var type = document.getElementById('f-target-type').value;
    var payload = {
      machine_id: machineId, confirm: true,
      name: document.getElementById('f-name').value,
      transport: document.getElementById('f-transport').value,
      listen_ip: document.getElementById('f-listen-ip').value,
      listen_port: Number(document.getElementById('f-listen-port').value),
      target_type: type
    };
    if (type === 'NODE') {
      payload.target_node_id = Number(document.getElementById('f-node').value);
    } else {
      payload.target_host = document.getElementById('f-target-host').value;
      payload.target_port = Number(document.getElementById('f-target-port').value);
      payload.allowlist_cidrs = document.getElementById('f-allowlist').value;
      payload.allowlist_approved = document.getElementById('f-allowlist-approved').checked;
    }
    api('/rules', { method: 'POST', body: JSON.stringify(payload) })
      .then(function () { msg('已添加'); return refresh(machineId, generation); })
      .catch(function (e) { msg(e.message, true); });
  });

  refresh(null, selection);
})();
</script>
@endsection
