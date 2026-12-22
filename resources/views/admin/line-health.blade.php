@extends('admin.layout', ['pageTitle' => '线路健康', 'pageDesc' => 'SB-AUTOHEAL 线路自愈（影子运行）＋ SB-LOG 入口探针 · 全部只读', 'active' => 'health'])

@section('content')
<div class="sz-banner" id="shadow-banner">影子运行状态待确认（正在加载运行证据）。H0 的设计约束为零自动处置；本页只展示检测与评估证据，不执行任何动作。</div>

<div class="bar">
  <button id="btn-refresh" class="primary">刷新</button>
  <span id="msg" class="muted"></span>
</div>

<div class="sz-stats" id="stats">
  <div class="sz-stat"><div class="k">监控对象</div><div class="v" id="st-objects">–</div><div class="d" id="st-objects-d"></div></div>
  <div class="sz-stat"><div class="k">健康分布</div><div class="v" id="st-health">–</div><div class="d">仅统计活动对象</div></div>
  <div class="sz-stat"><div class="k">观测（影子采样）</div><div class="v" id="st-obs">–</div><div class="d" id="st-obs-d"></div></div>
  <div class="sz-stat"><div class="k">评估</div><div class="v" id="st-eval">–</div><div class="d" id="st-eval-d"></div></div>
  <div class="sz-stat"><div class="k">未确认告警</div><div class="v" id="st-alerts">–</div><div class="d">AUTOHEAL 告警（仅记录）</div></div>
  <div class="sz-stat"><div class="k">入口探针 · 近 24h</div><div class="v" id="st-probes">–</div><div class="d" id="st-probes-d"></div></div>
</div>

<section>
  <h2>对象健康状态</h2>
  <div class="bar">
    <select id="obj-filter">
      <option value="abnormal">仅异常</option>
      <option value="all">全部对象</option>
    </select>
    <span class="muted" id="obj-count"></span>
  </div>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>对象</th><th>类型</th><th>健康状态</th><th>故障域</th><th>处置状态（影子）</th><th>最近证据</th></tr></thead>
    <tbody id="objects-body"><tr><td colspan="6" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>根事件</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>事件</th><th>故障域</th><th>状态</th><th>影响用户（故障前 → 当前）</th><th>首次发现</th><th>最近出现</th></tr></thead>
    <tbody id="roots-body"><tr><td colspan="6" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>告警</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>时间</th><th>类型</th><th>级别</th><th>消息</th><th>确认</th></tr></thead>
    <tbody id="alerts-body"><tr><td colspan="5" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>最近评估</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>时间</th><th>对象</th><th>状态变化</th><th>规则</th></tr></thead>
    <tbody id="evals-body"><tr><td colspan="4" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>动作记录（影子审计）</h2>
  <div class="sub">影子期不执行任何真实处置；此处为评估引擎的审计流水（模拟动作与状态写入记录）。</div>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>时间</th><th>表</th><th>动作</th><th>执行者</th><th>行 ID</th></tr></thead>
    <tbody id="audit-body"><tr><td colspan="5" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>模拟事务</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>时间</th><th>动作类</th><th>模式</th><th>状态</th><th>对象</th></tr></thead>
    <tbody id="sim-body"><tr><td colspan="5" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>入口探针（LOG-0）</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>入口</th><th>主机名</th><th>提供方</th><th>最近探针</th><th>目标 IP</th><th>DNS / TCP / 握手</th><th>丢包 / RTT</th><th>错误类</th><th id="daily-head">今日探针 OK / 总数</th></tr></thead>
    <tbody id="entries-body"><tr><td colspan="9" class="muted">加载中…</td></tr></tbody>
  </table></div>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>时间</th><th>入口</th><th>探针点</th><th>目标 IP</th><th>DNS</th><th>TCP</th><th>握手</th><th>丢包%</th><th>RTT ms</th><th>错误类</th></tr></thead>
    <tbody id="probes-body"><tr><td colspan="10" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>入口事件</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>事件</th><th>入口</th><th>打开</th><th>关闭</th><th>错误类</th><th>归因状态</th><th>状态</th></tr></thead>
    <tbody id="events-body"><tr><td colspan="7" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>LOG-3 目的地环巡检</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>类型</th><th>节点 / 对象</th><th>时间</th><th>覆盖 / 状态</th><th>异常明细</th></tr></thead>
    <tbody id="log3-patrol-body"><tr><td colspan="5" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>系统检查与凭据</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>检查</th><th>状态</th><th>时间</th><th>明细</th></tr></thead>
    <tbody id="checks-body"><tr><td colspan="4" class="muted">加载中…</td></tr></tbody>
  </table></div>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>凭据</th><th>类型</th><th>状态</th><th>到期</th><th>最近检查</th></tr></thead>
    <tbody id="creds-body"><tr><td colspan="5" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>
@endsection

@section('scripts')
<script>
(function () {
  var base = @json($apiBase, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
  var overviewBase = @json($overviewBase, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
  @include('admin.partials.api-token')

  var KNOWN_STATES = { HEALTHY: 1, DEGRADED: 1, SUSPECT: 1, FAILED: 1, DOWN: 1, UNKNOWN: 1, RECOVERING: 1 };
  var state = { loaded: false, lastOkAt: null, inFlight: false, generation: 0 };
  var overview = null, activity = null;

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function msg(t, isErr) { var el = document.getElementById('msg'); el.textContent = t || ''; el.className = isErr ? 'err' : 'muted'; }
  function badge(text) { return '<span class="badge ' + esc(String(text == null ? '' : text).toLowerCase()) + '">' + esc(text == null ? '—' : text) + '</span>'; }
  function parseTime(s) {
    if (!s) return null;
    var str = String(s);
    // Append the UTC designator only when the value carries no timezone
    // of its own (review M-07): ISO values with Z / ±hh:mm parse as-is.
    if (!/([zZ]|[+-]\d{2}:?\d{2})$/.test(str)) str = str.replace(' ', 'T') + 'Z';
    else str = str.replace(' ', 'T');
    var d = new Date(str);
    return isNaN(d) ? null : d;
  }
  function ts(s) {
    var d = parseTime(s);
    return d ? d.toLocaleString() : '<span class="muted">—</span>';
  }
  function empty(cols, text) { return '<tr><td colspan="' + cols + '" class="muted">' + text + '</td></tr>'; }
  function unavailable(cols) { return empty(cols, '数据不可用（接口异常或字段缺失）'); }

  function fetchJson(url, signal) {
    return fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json' }, signal: signal })
      .then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.json();
      });
  }
  function validOverview(j) {
    return j && typeof j === 'object' && Array.isArray(j.objects)
      && Array.isArray(j.root_events) && Array.isArray(j.alerts)
      && Array.isArray(j.sim_transactions) && Array.isArray(j.system_checks)
      && Array.isArray(j.credential_checks);
  }
  function validActivity(j) {
    return j && typeof j === 'object' && j.counters && typeof j.counters === 'object'
      && Array.isArray(j.evaluations) && Array.isArray(j.shadow_audit)
      && Array.isArray(j.log_entries) && Array.isArray(j.log_probes)
      && Array.isArray(j.log_entry_events) && typeof j.daily_date_cst === 'string';
  }

  function isActive(o) {
    // lifecycle_state enum (real migration): ACTIVE / MAINTENANCE /
    // RETIRED / DISABLED. Only RETIRED and DISABLED leave the active
    // health verdict; MAINTENANCE objects still count.
    return !o.lifecycle_state || (o.lifecycle_state !== 'RETIRED' && o.lifecycle_state !== 'DISABLED');
  }
  function renderStats() {
    var c = activity.counters;
    var objs = overview.objects;
    var active = objs.filter(isActive);
    var inactive = objs.length - active.length;
    var dist = {}, unknown = 0, abnormal = 0;
    active.forEach(function (o) {
      var k = typeof o.health_state === 'string' && o.health_state ? o.health_state : 'UNKNOWN';
      if (!KNOWN_STATES[k]) { unknown++; k = 'UNKNOWN'; }
      dist[k] = (dist[k] || 0) + 1;
      if (k !== 'HEALTHY') abnormal++;
    });
    document.getElementById('st-objects').textContent = active.length;
    document.getElementById('st-objects-d').textContent =
      Object.keys(dist).map(function (k) { return k + ' ' + dist[k]; }).join(' · ')
      + (inactive ? ' · 已退役/停用 ' + inactive : '') + (unknown ? ' · 未知状态 ' + unknown : '');
    document.getElementById('st-health').textContent =
      active.length === 0 ? '暂无监控对象' : (abnormal === 0 ? '全健康' : abnormal + ' 异常');
    document.getElementById('st-obs').textContent = Number(c.observations_total).toLocaleString();
    document.getElementById('st-obs-d').textContent = '近 24h 新增 ' + Number(c.observations_24h).toLocaleString();
    document.getElementById('st-eval').textContent = Number(c.evaluations_total).toLocaleString();
    document.getElementById('st-eval-d').textContent = '近 24h 新增 ' + Number(c.evaluations_24h).toLocaleString();
    document.getElementById('st-alerts').textContent = c.alerts_open;
    document.getElementById('st-probes').textContent = Number(c.log_probes_24h).toLocaleString();
    document.getElementById('st-probes-d').textContent = '失败 ' + Number(c.log_probes_failed_24h).toLocaleString() + ' · AUTOHEAL 探针运行 ' + Number(c.probe_runs_24h).toLocaleString();
    // Shadow banner (review M-06): separate the design constraint from
    // live evidence; report the observation span, never a formal
    // shadow-period day count.
    var latest = parseTime(c.latest_observation_at);
    var earliest = parseTime(c.earliest_observation_at);
    var sampling = '采样证据不可用';
    if (latest) {
      var ageMin = Math.max(0, Math.round((Date.now() - latest.getTime()) / 60000));
      sampling = ageMin <= 15 ? '采样进行中（最近观测 ' + latest.toLocaleString() + '）'
        : '采样可能中断（最近观测 ' + latest.toLocaleString() + '，已 ' + ageMin + ' 分钟无新观测）';
    }
    document.getElementById('shadow-banner').innerHTML =
      'H0 影子模式 · 设计约束为零自动处置（只检测、只评估、只记录）。当前证据：' + sampling
      + (earliest && latest ? '；保留观测跨度 ' + earliest.toLocaleString() + ' ～ ' + latest.toLocaleString() : '')
      + '；影子审计累计 ' + Number(c.shadow_audit_total).toLocaleString() + ' 条。'
      + '影子期满 7 天是 H1 的验收条件之一，不代表到期自动放行。';
  }

  function renderObjects() {
    var mode = document.getElementById('obj-filter').value;
    var objs = overview.objects.slice();
    objs.sort(function (a, b) {
      var ah = (a.health_state || 'UNKNOWN') === 'HEALTHY' ? 1 : 0;
      var bh = (b.health_state || 'UNKNOWN') === 'HEALTHY' ? 1 : 0;
      return ah - bh || String(a.display_name).localeCompare(String(b.display_name));
    });
    var shown = mode === 'all' ? objs : objs.filter(function (o) { return (o.health_state || 'UNKNOWN') !== 'HEALTHY'; });
    document.getElementById('obj-count').textContent = '显示 ' + shown.length + ' / ' + objs.length;
    document.getElementById('objects-body').innerHTML = shown.length ? shown.map(function (o) {
      var st = typeof o.health_state === 'string' && o.health_state ? o.health_state : 'UNKNOWN';
      var stCell = KNOWN_STATES[st] ? badge(st) : badge('UNKNOWN') + ' <span class="muted">' + esc(st) + '</span>';
      return '<tr><td>' + esc(o.display_name || o.object_key) + (isActive(o) ? '' : ' <span class="muted">（' + esc(o.lifecycle_state) + '）</span>') + '</td><td>' + esc(o.object_type) + '</td>'
        + '<td>' + stCell + '</td><td>' + esc(o.fault_domain || '—') + '</td>'
        + '<td>' + esc(o.remediation_state || '—') + '</td><td>' + ts(o.last_evidence_at) + '</td></tr>';
    }).join('') : empty(6, mode === 'all' ? '暂无监控对象' : '当前无异常对象');
  }

  function renderOverviewTables() {
    var roots = overview.root_events;
    document.getElementById('roots-body').innerHTML = roots.length ? roots.map(function (e) {
      var imp = e.impact ? (esc(e.impact.pre_fault_active_users == null ? '?' : e.impact.pre_fault_active_users) + ' → ' + esc(e.impact.current_active_users == null ? '?' : e.impact.current_active_users)) : '<span class="muted">—</span>';
      return '<tr><td>' + esc(e.title) + '</td><td>' + esc(e.fault_domain || '—') + '</td><td>' + badge(e.status) + '</td>'
        + '<td>' + imp + '</td><td>' + ts(e.first_seen_at) + '</td><td>' + ts(e.last_seen_at) + '</td></tr>';
    }).join('') : empty(6, '暂无根事件');
    var alerts = overview.alerts;
    document.getElementById('alerts-body').innerHTML = alerts.length ? alerts.map(function (a) {
      return '<tr><td>' + ts(a.created_at) + '</td><td>' + esc(a.kind) + '</td><td>' + badge(a.severity) + '</td><td>' + esc(a.message) + '</td><td>' + (a.acked_at ? ts(a.acked_at) : '<span class="muted">未确认</span>') + '</td></tr>';
    }).join('') : empty(5, '暂无告警');
    var sims = overview.sim_transactions;
    document.getElementById('sim-body').innerHTML = sims.length ? sims.map(function (t) {
      return '<tr><td>' + ts(t.created_at) + '</td><td>' + esc(t.action_class) + '</td><td>' + esc(t.mode) + '</td><td>' + badge(t.status) + '</td><td>#' + esc(t.object_id) + '</td></tr>';
    }).join('') : empty(5, '暂无模拟事务');
    var checks = overview.system_checks;
    document.getElementById('checks-body').innerHTML = checks.length ? checks.map(function (c) {
      return '<tr><td>' + esc(c.check_name) + '</td><td>' + badge(c.status) + '</td><td>' + ts(c.checked_at) + '</td><td class="muted">' + esc(c.detail || '') + '</td></tr>';
    }).join('') : empty(4, '暂无系统检查记录');
    var creds = overview.credential_checks;
    document.getElementById('creds-body').innerHTML = creds.length ? creds.map(function (c) {
      return '<tr><td>' + esc(c.name) + '</td><td>' + esc(c.kind) + '</td><td>' + badge(c.status) + '</td><td>' + ts(c.expires_at) + '</td><td>' + ts(c.last_checked_at) + '</td></tr>';
    }).join('') : empty(5, '暂无凭据检查记录');
  }

  function renderActivityTables() {
    var evals = activity.evaluations;
    document.getElementById('evals-body').innerHTML = evals.length ? evals.map(function (e) {
      return '<tr><td>' + ts(e.evaluated_at) + '</td><td>' + esc(e.display_name || ('#' + e.object_id)) + '</td>'
        + '<td>' + esc(e.from_state || '—') + ' → ' + esc(e.to_state || '—') + '</td><td>' + esc(e.rule || '') + '</td></tr>';
    }).join('') : empty(4, '暂无评估记录');
    var audit = activity.shadow_audit;
    document.getElementById('audit-body').innerHTML = audit.length ? audit.map(function (a) {
      return '<tr><td>' + ts(a.created_at) + '</td><td>' + esc(a.table_name) + '</td><td>' + esc(a.action) + '</td><td>' + esc(a.actor) + '</td><td>' + esc(a.row_id) + '</td></tr>';
    }).join('') : empty(5, '暂无审计记录');
    document.getElementById('daily-head').textContent = '今日（CST ' + activity.daily_date_cst + '）探针 OK / 总数';
    var entries = activity.log_entries;
    document.getElementById('entries-body').innerHTML = entries.length ? entries.map(function (en) {
      var p = en.latest_probe || {};
      var probeAt = parseTime(p.checked_at);
      var stale = probeAt && (Date.now() - probeAt.getTime() > 10 * 60000);
      var daily = en.daily_today ? (esc(en.daily_today.probe_ok) + ' / ' + esc(en.daily_today.probe_total)) : '<span class="muted">今日暂无数据</span>';
      return '<tr><td>' + esc(en.entry_key) + '</td><td>' + esc(en.hostname) + '</td><td>' + esc(en.provider) + '</td>'
        + '<td>' + ts(p.checked_at) + (stale ? ' ' + badge('陈旧') : '') + '</td><td>' + esc(p.target_ip || '—') + '</td>'
        + '<td>' + esc(p.dns_state || '—') + ' / ' + esc(p.tcp_state || '—') + ' / ' + esc(p.handshake_state || '—') + '</td>'
        + '<td>' + esc(p.loss_pct == null ? '—' : p.loss_pct) + ' / ' + esc(p.rtt_ms == null ? '—' : p.rtt_ms) + '</td>'
        + '<td class="err">' + esc(p.error_class || '') + '</td><td>' + daily + '</td></tr>';
    }).join('') : empty(9, '暂无登记入口');
    var probes = activity.log_probes;
    document.getElementById('probes-body').innerHTML = probes.length ? probes.map(function (p) {
      return '<tr><td>' + ts(p.checked_at) + '</td><td>' + esc(p.entry_key || p.entry_id) + '</td><td>' + esc(p.probe_point) + '</td>'
        + '<td>' + esc(p.target_ip || '—') + '</td><td>' + esc(p.dns_state || '—') + '</td><td>' + esc(p.tcp_state || '—') + '</td>'
        + '<td>' + esc(p.handshake_state || '—') + '</td><td>' + esc(p.loss_pct == null ? '—' : p.loss_pct) + '</td>'
        + '<td>' + esc(p.rtt_ms == null ? '—' : p.rtt_ms) + '</td><td class="err">' + esc(p.error_class || '') + '</td></tr>';
    }).join('') : empty(10, '暂无探针结果');
    var evs = activity.log_entry_events;
    document.getElementById('events-body').innerHTML = evs.length ? evs.map(function (e) {
      return '<tr><td>' + esc(e.incident_id) + '</td><td>' + esc(e.entry_id) + '</td><td>' + ts(e.opened_at) + '</td><td>' + ts(e.closed_at) + '</td>'
        + '<td>' + esc(e.error_class || '') + '</td><td>' + esc(e.attribution_status || '') + '</td><td>' + badge(e.status) + '</td></tr>';
    }).join('') : empty(7, '暂无入口事件');
    var log3 = activity.log3 || {};
    var patrol = [];
    [
      ['取证窗口覆盖', log3.forensic_coverage_shortfalls_status],
      ['切片清理审计', log3.slice_expiry_outcomes_status],
      ['切片元数据', log3.slices_status],
      ['心跳元数据', log3.heartbeat_coverage_metadata_status],
      ['LOG-3 环覆盖', log3.ring_coverage_status]
    ].forEach(function (source) {
      patrol.push('<tr><td>' + esc(source[0]) + '</td><td colspan="3">数据源状态</td><td>' + esc(source[1] || 'unknown') + '</td></tr>');
    });
    (log3.forensic_coverage_shortfalls || []).forEach(function (r) {
      patrol.push('<tr><td>取证窗口覆盖短缺</td><td>节点 ' + esc(r.node_id) + '</td><td>' + ts(r.window_start_utc) + '</td><td>' + esc(r.coverage_ratio) + ' / ' + esc(r.coverage_state) + '</td><td>取证窗口数据；非 LOG-3 环覆盖</td></tr>');
    });
    (log3.slices || []).forEach(function (s) {
      patrol.push('<tr><td>切片到期结果</td><td>节点 ' + esc(s.node_id) + ' / 切片 #' + esc(s.id) + '</td><td>' + ts(s.received_at) + '</td><td>到期 ' + ts(s.expires_at) + '</td><td>' + (s.deleted_at ? '已删除 ' + ts(s.deleted_at) : '未删除（需巡检）') + '；行数 ' + esc(s.row_count) + '</td></tr>');
    });
    (log3.anomalies || []).forEach(function (a) {
      if (a.kind === 'cleanup_log_anomaly') patrol.push('<tr><td>清理日志异常</td><td>切片 #' + esc(a.target_id) + '</td><td>' + ts(a.created_at) + '</td><td>cleanup</td><td>' + esc(JSON.stringify(a.scope || {})) + '</td></tr>');
    });
    (log3.heartbeat_coverage_metadata || []).forEach(function (h) {
      patrol.push('<tr><td>Agent 心跳覆盖元数据</td><td>节点 ' + esc(h.node_id) + '</td><td>' + ts(h.last_seen_at) + '</td><td>' + (h.is_active ? 'active' : 'inactive') + '</td><td>72h 环覆盖需结合最近心跳与覆盖窗判定</td></tr>');
    });
    document.getElementById('log3-patrol-body').innerHTML = patrol.length ? patrol.join('') : empty(5, 'LOG-3 暂无覆盖、清理或心跳异常');
  }

  function renderUnavailable() {
    document.getElementById('objects-body').innerHTML = unavailable(6);
    document.getElementById('roots-body').innerHTML = unavailable(6);
    document.getElementById('alerts-body').innerHTML = unavailable(5);
    document.getElementById('evals-body').innerHTML = unavailable(4);
    document.getElementById('audit-body').innerHTML = unavailable(5);
    document.getElementById('sim-body').innerHTML = unavailable(5);
    document.getElementById('entries-body').innerHTML = unavailable(9);
    document.getElementById('probes-body').innerHTML = unavailable(10);
    document.getElementById('events-body').innerHTML = unavailable(7);
    document.getElementById('checks-body').innerHTML = unavailable(4);
    document.getElementById('creds-body').innerHTML = unavailable(5);
    document.getElementById('st-health').textContent = '数据不可用';
  }

  function refresh() {
    if (state.inFlight) return;
    state.inFlight = true;
    var gen = ++state.generation;
    var btn = document.getElementById('btn-refresh');
    btn.disabled = true;
    msg('加载中…');
    var ctl = typeof AbortController !== 'undefined' ? new AbortController() : null;
    var timer = ctl ? setTimeout(function () { ctl.abort(); }, 15000) : null;
    var sig = ctl ? ctl.signal : undefined;
    Promise.all([fetchJson(overviewBase + '/overview', sig), fetchJson(base + '/activity', sig)])
      .then(function (r) {
        if (timer) clearTimeout(timer);
        if (gen !== state.generation) return;
        var ov = r[0], ac = r[1];
        if (ac && ac.status === 'success') ac = ac.data;
        if (!validOverview(ov)) throw new Error('overview 响应结构异常');
        if (!validActivity(ac)) throw new Error('activity 响应结构异常');
        overview = ov; activity = ac;
        renderStats(); renderObjects(); renderOverviewTables(); renderActivityTables();
        state.loaded = true;
        state.lastOkAt = new Date();
        msg('已更新 ' + state.lastOkAt.toLocaleString());
      })
      .catch(function (e) {
        if (timer) clearTimeout(timer);
        if (gen !== state.generation) return;
        if (state.loaded && state.lastOkAt) {
          msg('刷新失败（' + e.message + '），以下为上次成功数据（' + state.lastOkAt.toLocaleString() + '）', true);
        } else {
          renderUnavailable();
          msg('加载失败：' + e.message, true);
        }
      })
      .finally(function () {
        state.inFlight = false;
        btn.disabled = false;
      });
  }
  document.getElementById('btn-refresh').addEventListener('click', refresh);
  document.getElementById('obj-filter').addEventListener('change', function () { if (overview) renderObjects(); });
  refresh();
})();
</script>
@endsection
