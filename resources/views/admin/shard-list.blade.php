@extends('admin.layout', ['pageTitle' => '组别管理', 'pageDesc' => '组别分片总览 · 有效付费人数（分配排序口径）与占用人数（容量闸门口径）是两个不同的数，勿混 · 三开关可在此翻动（关闭订阅双匹配受设计 §5.2 守卫）；阶段激活只由上线序写入，本页不可激活', 'active' => 'shards'])

@section('content')
<div class="hint" id="phase-bar">加载中…</div>

<div class="bar">
  <button id="btn-refresh" class="primary">刷新</button>
  <a href="suzu-shard-exceptions" id="link-exceptions">异常队列</a>
  <span id="msg" class="muted"></span>
</div>

<section>
  <h2>组别列表</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr>
      <th>#</th><th>组别</th><th>状态</th><th>容量</th><th>有效付费</th><th>占用</th>
      <th>节点</th><th>机器</th><th>归属用户</th><th>未决异常</th><th>订阅主机名</th><th>操作</th>
    </tr></thead>
    <tbody id="shards-body"><tr><td colspan="12" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>迁组单</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr>
      <th>#</th><th>用户</th><th>原组</th><th>目标组</th><th>状态</th><th>发起</th><th>提交</th><th>收敛</th><th>失败原因</th><th>操作</th>
    </tr></thead>
    <tbody id="moves-body"><tr><td colspan="10" class="muted">加载中…</td></tr></tbody>
  </table></div>
  <div class="muted">执行＝把归属切到目标组（迁组开关关闭时不推进）；核验＝按设计 §7.2 三项判据评估收敛（首次拉取一致后还须等一个刷新周期复拉）；失败处置须写明原因，committed 的单还要选是否把归属退回原组。</div>
</section>

<section>
  <h2>新建组别</h2>
  <div class="form">
    <label>显示名 <input id="new-name" type="text" placeholder="如 组别 2"></label>
    <button id="btn-create" class="primary">新建（未启用）</button>
    <span class="muted">新建组别为未启用状态；容量标定与状态流转在组别详情页完成，接客前置见设计 §10.1。</span>
  </div>
</section>
@endsection

@section('scripts')
<script>
(function () {
  var base = @json($apiBase, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
  @include('admin.partials.api-token')
  var STATUS = { 0: '未启用', 1: '接客中', 2: '只出不进', 3: '已停用' };

  function api(path, opts) {
    opts = opts || {};
    opts.headers = Object.assign({ 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' }, opts.headers || {});
    return fetch(base + path, opts).then(function (r) { return r.json(); }).then(function (j) {
      if (j && j.status === 'success') return j.data;
      throw new Error((j && j.message) || 'request failed');
    });
  }
  function post(path, body) {
    return api(path, { method: 'POST', body: JSON.stringify(body || {}) });
  }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function msg(t, isErr) { var el = document.getElementById('msg'); el.textContent = t || ''; el.className = isErr ? 'err' : 'muted'; }
  function onoff(v) { return v ? '开' : '关'; }
  function swbtn(key, label, v) {
    return esc(label) + ' ' + onoff(v) + ' <button class="sw-flip" data-key="' + key + '" data-value="' + (v ? '0' : '1') + '">' + (v ? '关闭' : '开启') + '</button>';
  }
  var MOVESTATE = { prepared: '已备妥', committed: '已提交', converged: '已收敛', failed: '失败' };

  function load() {
    msg('加载中…');
    return api('/list').then(function (data) {
      var p = data.phase || {};
      document.getElementById('phase-bar').innerHTML =
        '<b>阶段：</b>' + esc(p.activation_state === 'activated' ? '已激活' : '未激活') +
        ' · ' + swbtn('autosign', '自动分配', p.autosign_enabled) +
        ' · ' + swbtn('boundary', '订阅双匹配', p.boundary_enabled) +
        ' · ' + swbtn('move', '迁组总开关', p.move_enabled) +
        ' · 未归属节点 ' + esc(data.unassigned_servers) +
        ' · 未决异常合计 ' + esc(data.open_exceptions_total);
      Array.prototype.forEach.call(document.querySelectorAll('.sw-flip'), function (b) {
        b.addEventListener('click', function () {
          post('/switches', { key: b.getAttribute('data-key'), value: b.getAttribute('data-value') === '1' })
            .then(function () { msg('开关已更新'); return load(); })
            .catch(function (e) { msg(e.message, true); });
        });
      });
      document.getElementById('link-exceptions').textContent = '异常队列（未决 ' + data.open_exceptions_total + '）';
      var body = document.getElementById('shards-body');
      var shards = data.shards || [];
      if (!shards.length) { body.innerHTML = '<tr><td colspan="12" class="muted">暂无组别</td></tr>'; msg(''); return; }
      body.innerHTML = shards.map(function (s) {
        return '<tr>' +
          '<td>' + s.id + '</td>' +
          '<td>' + esc(s.name) + '</td>' +
          '<td><span class="badge">' + esc(STATUS[s.status] || s.status) + '</span></td>' +
          '<td>' + (s.capacity === null ? '未标定' : s.capacity) + '</td>' +
          '<td>' + s.effective_paid + '</td>' +
          '<td>' + s.occupancy + '</td>' +
          '<td>' + s.server_count + '</td>' +
          '<td>' + s.machine_count + '</td>' +
          '<td>' + s.attributed_users + '</td>' +
          '<td>' + s.open_exceptions + '</td>' +
          '<td>' + esc((s.subscribe_hosts || []).join(', ') || '—') + '</td>' +
          '<td><a href="suzu-shards/' + s.id + '">详情</a></td>' +
          '</tr>';
      }).join('');
      msg('');
    }).catch(function (e) { msg(e.message, true); });
  }

  function loadMoves() {
    return api('/moves').then(function (data) {
      var body = document.getElementById('moves-body');
      var moves = data.moves || [];
      if (!moves.length) { body.innerHTML = '<tr><td colspan="10" class="muted">暂无迁组单</td></tr>'; return; }
      body.innerHTML = moves.map(function (m) {
        var acts = '';
        if (m.state === 'prepared') {
          acts = '<button class="mv-commit" data-id="' + m.id + '">执行</button> <button class="mv-withdraw" data-id="' + m.id + '">撤回</button>';
        } else if (m.state === 'committed') {
          acts = '<button class="mv-verify" data-id="' + m.id + '">核验</button> <button class="mv-fail" data-id="' + m.id + '">失败处置</button>';
        }
        return '<tr>' +
          '<td>' + m.id + '</td>' +
          '<td>' + esc(m.user_email || ('#' + m.user_id)) + '</td>' +
          '<td>' + (m.from_shard_id == null ? '—' : esc(m.from_shard_id)) + '</td>' +
          '<td>' + esc(m.to_shard_id) + '</td>' +
          '<td><span class="badge">' + esc(MOVESTATE[m.state] || m.state) + '</span></td>' +
          '<td>' + esc(m.prepared_at || '—') + '</td>' +
          '<td>' + esc(m.committed_at || '—') + '</td>' +
          '<td>' + esc(m.converged_at || '—') + '</td>' +
          '<td>' + esc(m.failure_reason || '') + '</td>' +
          '<td>' + acts + '</td>' +
          '</tr>';
      }).join('');
      function bind(cls, fn) {
        Array.prototype.forEach.call(document.querySelectorAll('.' + cls), function (b) {
          b.addEventListener('click', function () { fn(parseInt(b.getAttribute('data-id'), 10)); });
        });
      }
      bind('mv-commit', function (id) {
        post('/moves/' + id + '/commit', {}).then(function (r) {
          msg('迁组单 ' + id + ' → ' + r.move.state); return load();
        }).catch(function (e) { msg(e.message, true); });
      });
      bind('mv-withdraw', function (id) {
        post('/moves/' + id + '/withdraw', {}).then(function () {
          msg('迁组单 ' + id + ' 已撤回'); return load();
        }).catch(function (e) { msg(e.message, true); });
      });
      bind('mv-verify', function (id) {
        post('/moves/' + id + '/verify', {}).then(function (r) {
          msg('迁组单 ' + id + ' 核验：' + (r.converged ? '已收敛' : '未收敛 ' + JSON.stringify(r.checks)));
          return load();
        }).catch(function (e) { msg(e.message, true); });
      });
      bind('mv-fail', function (id) {
        var reason = window.prompt('失败原因（必填，记入迁组单）');
        if (!reason) return;
        var rollback = window.confirm('把该用户归属退回原组？\n确定＝退回原组；取消＝归属留在目标组待人工处置（超时口径）');
        post('/moves/' + id + '/fail', { reason: reason, rollback: rollback }).then(function (r) {
          msg('迁组单 ' + id + ' → ' + r.move.state); return load();
        }).catch(function (e) { msg(e.message, true); });
      });
    }).catch(function (e) { msg(e.message, true); });
  }

  var load0 = load;
  load = function () { return load0().then(loadMoves); };

  document.getElementById('btn-refresh').addEventListener('click', load);
  document.getElementById('btn-create').addEventListener('click', function () {
    var name = document.getElementById('new-name').value.trim();
    if (!name) { msg('请填写显示名', true); return; }
    post('/create', { name: name }).then(function () {
      document.getElementById('new-name').value = '';
      msg('已新建');
      return load();
    }).catch(function (e) { msg(e.message, true); });
  });

  load();
})();
</script>
@endsection
