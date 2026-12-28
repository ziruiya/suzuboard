@extends('admin.layout', ['pageTitle' => '待处理订单（独享整机）', 'pageDesc' => '业务套餐-独享整机履约队列 · 付款确认后 72 小时合同交付期限 · 3 小时仅为内部目标 · 超时只给用户两个选择（继续等原地区 / 免费改派其他地区），本站不退款', 'active' => 'fulfillment'])

@section('content')
<div class="hint" id="hints"></div>

<div class="bar">
  <button id="btn-refresh" class="primary">刷新</button>
  <span id="msg" class="muted"></span>
</div>

<section>
  <h2>履约中订单</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr>
      <th>#</th><th>订单 / 用户</th><th>地区</th><th>状态</th><th>付款时间</th>
      <th>3h 内部目标 / 72h 合同期限</th><th>公网 IP / 机器</th><th>租期到期</th><th>标记</th><th>操作</th>
    </tr></thead>
    <tbody id="queue-body"><tr><td colspan="10" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section id="detail-section" class="hidden">
  <h2>履约详情 <span id="detail-title" class="muted"></span></h2>
  <div class="form">
    <div id="detail-summary" style="margin-bottom:10px"></div>
    <div id="install-wrap" class="hidden">
      <div class="muted">节点安装命令（粘贴到 VPS 执行）：</div>
      <button id="btn-reveal-install" type="button">显示安装命令</button>
      <code class="cmd hidden" id="install-command"></code>
    </div>
    <fieldset style="border:1px solid #e5e7eb;border-radius:8px;margin:10px 0">
      <legend>采购回填</legend>
      <label>公网 IP <input id="f-ip" type="text" placeholder="如 203.0.113.10"></label>
      <label>供应商 <input id="f-vendor" type="text"></label>
      <label>实例 ID <input id="f-instance" type="text"></label>
      <label>资源到期日 <input id="f-expires" type="text" placeholder="2026-12-25 00:00:00"></label>
      <label>购买记录 <input id="f-note" type="text" placeholder="订单号 / 金额"></label>
      <div>
        <button id="btn-backfill" class="primary">回填 IP 并预注册机器</button>
        <span class="muted">回填后系统自动建机器、专属组与 3 条专线，并生成上方安装命令。</span>
      </div>
    </fieldset>
    <div class="bar">
      <button id="btn-purchase">开始采购</button>
      <button id="btn-blocked">标记采购受阻</button>
      <button id="btn-verify">重新验收</button>
      <button id="btn-suspend">暂停权益</button>
      <button id="btn-resume">恢复权益</button>
    </div>
    <div id="reclaim-wrap" class="hidden">
      <h3 style="font-size:14px">回收清单</h3>
      <div id="reclaim-steps"></div>
    </div>
    <h3 style="font-size:14px">履约日志</h3>
    <div class="sz-tablewrap"><table>
      <thead><tr><th>时间</th><th>操作者</th><th>事件</th><th>详情</th></tr></thead>
      <tbody id="logs-body"><tr><td colspan="4" class="muted">—</td></tr></tbody>
    </table></div>
  </div>
</section>
@endsection

@section('scripts')
<script>
(function () {
  var base = @json($apiBase, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
  var revealInstallUrl = @json($revealInstallUrl, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
  var redeemRevealUrl = @json($redeemRevealUrl, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
  @include('admin.partials.api-token')
  var current = null;
  var selection = 0;
  var detailRequest = 0;
  var queueRequest = 0;

  function api(path, opts) {
    opts = opts || {};
    opts.headers = Object.assign({ 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' }, opts.headers || {});
    return fetch(base + path, opts).then(function (r) { return r.json(); }).then(function (j) {
      if (j && j.status === 'success') return j.data;
      throw new Error((j && j.message) || 'request failed');
    });
  }
  function post(path, body) {
    body = Object.assign({ confirm: true }, body || {});
    return api(path, { method: 'POST', body: JSON.stringify(body) });
  }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function msg(t, isErr) { var el = document.getElementById('msg'); el.textContent = t || ''; el.className = isErr ? 'err' : 'muted'; }
  function badge(text) { return '<span class="badge ' + esc(String(text).toLowerCase()) + '">' + esc(text) + '</span>'; }
  function fmtRemain(sec) {
    if (sec == null) return '—';
    var neg = sec < 0; sec = Math.abs(sec);
    var h = Math.floor(sec / 3600), m = Math.floor((sec % 3600) / 60);
    return (neg ? '已超时 ' : '剩 ') + h + ' 小时 ' + m + ' 分';
  }

  function loadQueue() {
    var request = ++queueRequest;
    return api('/queue').then(function (data) {
      if (request !== queueRequest) return;
      var hints = data.purchase_hints || {};
      document.getElementById('hints').innerHTML =
        '<b>采购提示：</b>' + esc(hints.min_spec || '') + '<br>' + esc(hints.cost_cap || '') + '<br>' + esc(hints.flow || '');
      var items = data.items || [];
      var body = document.getElementById('queue-body');
      if (!items.length) { body.innerHTML = '<tr><td colspan="10" class="muted">暂无履约中订单</td></tr>'; return; }
      body.innerHTML = items.map(function (f) {
        var flags = [];
        if (f.sla_overdue) flags.push('<span class="badge sla_overdue">SLA 超时</span>');
        if (f.contract_overdue) flags.push('<span class="badge sla_overdue">合同逾期</span>');
        if (f.termination_review) flags.push('<span class="badge sla_overdue">终止审查</span>');
        if (f.lease_expiring_soon) flags.push('<span class="badge waiting_install">租期将到期</span>');
        if (f.user_choice) flags.push(esc(f.user_choice));
        return '<tr>' +
          '<td>' + esc(f.id) + '</td>' +
          '<td>' + esc(f.trade_no || ('订单 ' + f.order_id)) + '<br><span class="muted">' + esc(f.user_email || '') + '</span></td>' +
          '<td>' + esc(f.region_name || '') + '</td>' +
          '<td>' + badge(f.status) + '</td>' +
          '<td>' + esc(f.paid_at || '—') + '</td>' +
          '<td>内部目标：' + esc(f.delivery_deadline_at || '—') + '<br><span class="muted">' + fmtRemain(f.sla_remaining_seconds) + '</span><br>合同期限：' + esc(f.contract_deadline_at || '—') + '</td>' +
          '<td>' + esc(f.public_ip || '—') + '<br><span class="muted">' + esc(f.machine_name || '') + '</span></td>' +
          '<td>' + esc(f.resource_expires_at || '—') + '</td>' +
          '<td>' + flags.join(' ') + '</td>' +
          '<td><button data-open="' + esc(f.id) + '">查看</button></td>' +
          '</tr>';
      }).join('');
      body.querySelectorAll('[data-open]').forEach(function (b) {
        b.addEventListener('click', function () { openDetail(Number(b.getAttribute('data-open'))); });
      });
    }).catch(function (e) { if (request === queueRequest) msg(e.message, true); });
  }

  // F-P-06-33 convergence batch: the install command is fetched on
  // demand through the gated reveal channel (grant a single-use
  // 60-second ticket, redeem it exactly once), never embedded in the
  // fulfilment payload.
  function rawPost(url, body) {
    return fetch(url, {
      method: 'POST',
      headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' },
      body: JSON.stringify(body || {})
    }).then(function (r) { return r.json(); }).then(function (j) {
      if (j && j.status === 'success') return j.data;
      throw new Error((j && j.message) || 'request failed');
    });
  }
  function wireRevealInstall(machineId) {
    var btn = document.getElementById('btn-reveal-install');
    if (!btn) return;
    btn.onclick = function () {
      btn.disabled = true;
      rawPost(revealInstallUrl, { id: machineId, confirm: true }).then(function (g) {
        return rawPost(redeemRevealUrl, { ticket: g.reveal_ticket });
      }).then(function (d) {
        var cmdEl = document.getElementById('install-command');
        cmdEl.textContent = d.command || '';
        cmdEl.classList.remove('hidden');
        btn.disabled = false;
      }).catch(function (e) { btn.disabled = false; msg(e.message, true); });
    };
  }

  function openDetail(id) {
    ++selection;
    return loadDetail(id);
  }

  function loadDetail(id) {
    var generation = ++detailRequest;
    current = null;
    document.getElementById('detail-section').classList.add('hidden');
    return api('/' + id).then(function (d) {
      if (generation !== detailRequest) return;
      current = id;
      document.getElementById('detail-section').classList.remove('hidden');
      document.getElementById('detail-title').textContent = '# ' + d.id + ' · ' + (d.user_email || '') + ' · ' + (d.region_name || '');
      document.getElementById('detail-summary').innerHTML =
        '状态 ' + badge(d.status) + ' · 付款 ' + esc(d.paid_at || '—') + ' · 3h 内部目标 ' + esc(d.delivery_deadline_at || '—') + ' · 72h 合同期限 ' + esc(d.contract_deadline_at || '—') +
        (d.verify_report ? '<br>验收报告：' + esc(JSON.stringify(d.verify_report)) : '');
      var wrap = document.getElementById('install-wrap');
      var cmdEl = document.getElementById('install-command');
      cmdEl.textContent = '';
      cmdEl.classList.add('hidden');
      if (d.machine && d.machine.id) {
        wrap.classList.remove('hidden');
        wireRevealInstall(Number(d.machine.id));
      } else { wrap.classList.add('hidden'); }
      document.getElementById('f-ip').value = d.public_ip || '';
      document.getElementById('f-vendor').value = d.vendor_name || '';
      document.getElementById('f-instance').value = d.vendor_instance_id || '';
      document.getElementById('f-expires').value = d.resource_expires_at || '';
      document.getElementById('f-note').value = d.purchase_note || '';
      var logs = document.getElementById('logs-body');
      logs.innerHTML = (d.logs || []).map(function (l) {
        return '<tr><td>' + esc(l.created_at || '') + '</td><td>' + esc(l.actor_type || '') + '</td><td>' + esc(l.event || '') + '</td><td>' + esc(l.detail || '') + '</td></tr>';
      }).join('') || '<tr><td colspan="4" class="muted">—</td></tr>';
      var rw = document.getElementById('reclaim-wrap');
      if (d.status === 'RECLAIM_PENDING' || d.status === 'GRACE_HELD') {
        rw.classList.remove('hidden');
        var cl = d.reclaim_checklist || {};
        var steps = document.getElementById('reclaim-steps');
        var evidence = (cl._evidence || {});
        var verificationDone = evidence.f02b_legacy_access_revoked;
        if (d.status === 'RECLAIM_PENDING') {
          steps.innerHTML = '<div>' + (verificationDone ? '☑' : '☐') + ' legacy access verification ' +
            (!verificationDone ? '<button id="btn-record-verification">Record legacy access verification</button>' : '') +
            '</div>' + (d.reclaim_steps || []).map(function (s) {
              var done = cl[s] && cl[s].done;
              return '<div>' + (done ? '☑' : '☐') + ' ' + esc(s) +
                (done ? '' : ' <button data-step="' + esc(s) + '">标记完成</button>') + '</div>';
            }).join('');
          var verificationButton = document.getElementById('btn-record-verification');
          if (verificationButton) {
            verificationButton.addEventListener('click', function () {
              var method = prompt('旧订阅 / 权限核验方法');
              if (method === null) return;
              var checkedAt = prompt('核验时间（日期时间）');
              if (checkedAt === null) return;
              var accessRef = prompt('访问证据引用（非空）');
              if (accessRef === null) return;
              var results = {};
              var confirmed = true;
              var nodeIds = d.node_ids || [];
              for (var i = 0; i < nodeIds.length; i++) {
                if (!confirm('确认节点 ' + nodeIds[i] + ' 已拒绝旧订阅和旧 grant？')) { confirmed = false; break; }
                results[nodeIds[i]] = 'denied';
              }
              if (!confirmed) return;
              act('/record-legacy-access-verification', {
                checked_at: checkedAt,
                method: method,
                access_evidence_ref: accessRef,
                results: results
              }, '旧订阅访问核验已记录');
            });
          }
        } else {
          steps.innerHTML = (d.reclaim_steps || []).map(function (s) {
            var done = cl[s] && cl[s].done;
            return '<div>' + (done ? '☑' : '☐') + ' ' + esc(s) +
              (done ? '' : ' <button data-step="' + esc(s) + '">标记完成</button>') + '</div>';
          }).join('');
        }
        steps.querySelectorAll('[data-step]').forEach(function (b) {
          b.addEventListener('click', function () {
            if (generation !== detailRequest) return;
            var step = b.getAttribute('data-step');
            var body = { step: step };
            if (step === 'vps_confirmed_stopped') {
              var vendorName = prompt('供应商名称');
              if (vendorName === null) return;
              var instanceId = prompt('供应商实例 ID');
              if (instanceId === null) return;
              var disposalAction = prompt('处置动作（stopped 或 destroyed）');
              if (disposalAction === null) return;
              var confirmedAt = prompt('处置确认时间（日期时间）');
              if (confirmedAt === null) return;
              var feeAction = prompt('费用终止方式（auto_renew_cancelled / contract_terminated / prepaid_no_renewal）');
              if (feeAction === null) return;
              var feeNote = prompt('费用备注（可空）');
              if (feeNote === null) return;
              var disposalEvidenceRef = prompt('处置证据引用（非空）');
              if (disposalEvidenceRef === null) return;
              body.vendor_name = vendorName;
              body.vendor_instance_id = instanceId;
              body.disposal_action = disposalAction;
              body.disposal_confirmed_at = confirmedAt;
              body.fee_action = feeAction;
              body.fee_note = feeNote;
              body.disposal_evidence_ref = disposalEvidenceRef;
            }
            act('/reclaim-step', body, '回收步骤已记录');
          });
        });
      } else { rw.classList.add('hidden'); }
    }).catch(function (e) {
      if (generation === detailRequest) msg(e.message, true);
    });
  }

  function act(path, body, successMessage) {
    var id = current;
    var generation = selection;
    if (!id) return;
    post('/' + id + path, body || {})
      .then(function () {
        if (generation === selection) {
          msg(successMessage || '已更新');
          loadDetail(id);
        }
        loadQueue();
      })
      .catch(function (e) {
        if (generation === selection) msg(e.message, true);
      });
  }

  document.getElementById('btn-refresh').addEventListener('click', loadQueue);
  document.getElementById('btn-backfill').addEventListener('click', function () {
    act('/backfill-ip', {
      public_ip: document.getElementById('f-ip').value,
      vendor_name: document.getElementById('f-vendor').value,
      vendor_instance_id: document.getElementById('f-instance').value,
      resource_expires_at: document.getElementById('f-expires').value || null,
      purchase_note: document.getElementById('f-note').value
    });
  });
  document.getElementById('btn-purchase').addEventListener('click', function () { if (!confirm('确认开始采购？将推进该订单进入采购流程。')) return; act('/start-purchase'); });
  document.getElementById('btn-blocked').addEventListener('click', function () {
    if (!confirm('确认标记采购受阻？')) return;
    var note = prompt('受阻原因（可空）');
    if (note === null) return;
    act('/mark-blocked', { note: note });
  });
  document.getElementById('btn-verify').addEventListener('click', function () { if (!confirm('确认重新验收该订单？')) return; act('/retry-verify'); });
  document.getElementById('btn-suspend').addEventListener('click', function () { if (!confirm('确认暂停权益？该用户将立即失去独享整机权益。')) return; act('/suspend'); });
  document.getElementById('btn-resume').addEventListener('click', function () { if (!confirm('确认恢复权益？')) return; act('/resume'); });

  loadQueue();
})();
</script>
@endsection
