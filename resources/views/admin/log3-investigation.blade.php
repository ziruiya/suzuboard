@extends('admin.layout', ['pageTitle' => 'LOG-3 调查工作台', 'pageDesc' => '逐用户目的地调查 · 三层证据 · 冻结生命周期 · 独立研判与审计', 'active' => 'log3-investigation'])

@section('content')
<div class="bar"><span>日常查询（谁看了什么）请用<a href="suzu-browse-log">浏览记录</a>，本页仅作取证深挖。</span></div>
<div class="bar">
  <label>入口映射 <select id="mapping"></select></label>
  <label>开始（UTC） <input id="from"></label>
  <label>结束（UTC） <input id="to"></label>
  <label>访问理由 <input id="reason" placeholder="必填，例如：确认入口封禁事件"></label>
  <button id="refresh" class="primary">加载</button>
  <span id="msg" class="muted"></span>
</div>

<section>
  <h2>L1 · 入口异常事件与影响范围</h2>
  <div class="sz-tablewrap"><table><thead><tr><th>时间</th><th>映射 / 版本</th><th>信号</th><th>用户</th><th>证据质量</th><th>指标</th></tr></thead><tbody id="l1-body"><tr><td colspan="6" class="muted">加载中…</td></tr></tbody></table></div>
</section>

<section>
  <h2>L2 · 逐用户形态对比（AMBIGUOUS 单独展示）</h2>
  <div class="sz-tablewrap"><table><thead><tr><th>用户</th><th>时间</th><th>流量份额</th><th>失败率</th><th>集中度</th><th>目的地基数</th><th>基线偏离</th><th>证据质量</th></tr></thead><tbody id="l2-body"><tr><td colspan="8" class="muted">加载中…</td></tr></tbody></table></div>
  <div class="sz-tablewrap"><table><thead><tr><th>AMBIGUOUS 用户</th><th>节点 / 代次</th><th>时间</th><th>状态 / 原因</th></tr></thead><tbody id="ambiguous-body"><tr><td colspan="4" class="muted">无数据</td></tr></tbody></table></div>
</section>

<section>
  <h2>L3 · 事件冻结切片证据</h2>
  <div id="l3-summary" class="muted">选择上方 L1 事件以加载限定证据。</div>
  <div class="sz-tablewrap"><table><thead><tr><th>事实来源</th><th>类别（规则解析）</th><th>域名 / IP / 端口</th><th>窗口 / 节点 / 用户</th><th>计数</th><th>溢出 / omitted</th><th>证据质量</th></tr></thead><tbody id="l3-body"><tr><td colspan="7" class="muted">未选择事件</td></tr></tbody></table></div>
</section>

<section>
  <h2>冻结操作与生命周期</h2>
  <div class="form">
    <label>事件引用 <input id="freeze-event" placeholder="必填，填写真实事件引用"></label>
    <label>用户 ID（逗号分隔） <input id="freeze-users" placeholder="42,43"></label>
    <button id="freeze" class="danger">冻结切片</button>
  </div>
  <div class="sz-tablewrap"><table><thead><tr><th>命令</th><th>事件</th><th>状态</th><th>pin / upload / ack</th><th>切片</th><th>到期</th></tr></thead><tbody id="freeze-body"><tr><td colspan="6" class="muted">加载中…</td></tr></tbody></table></div>
</section>

<section>
  <h2>调查案例与研判</h2>
  <div class="form">
    <label>事件 ID <input id="case-event" type="number" min="1"></label>
    <button id="case-open">创建/打开案例</button>
  </div>
  <div class="sz-tablewrap"><table><thead><tr><th>案例</th><th>事件</th><th>状态</th><th>结论</th><th>规则版本</th><th>外部证据引用</th><th>操作</th></tr></thead><tbody id="cases-body"><tr><td colspan="7" class="muted">加载中…</td></tr></tbody></table></div>
</section>

<section>
  <h2>S4 类别规则（每次编辑创建新版本）</h2>
  <div class="form">
    <label>名称 <input id="rule-name"></label>
    <label>匹配形状 <select id="rule-type"><option value="domain_suffix">域名后缀</option><option value="ip_cidr">IP CIDR</option><option value="port">端口</option></select></label>
    <label>匹配值 <input id="rule-value"></label>
    <label>依据 <input id="rule-basis"></label>
    <label>误报复核 <input id="rule-fp"></label>
    <button id="rule-create">新增版本</button>
  </div>
  <div class="sz-tablewrap"><table><thead><tr><th>名称</th><th>版本</th><th>形状 / 值</th><th>状态</th><th>依据</th><th>误报复核</th><th>更新时间</th></tr></thead><tbody id="rules-body"><tr><td colspan="7" class="muted">加载中…</td></tr></tbody></table></div>
</section>

<section>
  <h2>访问审计</h2>
  <div class="bar">
    <label>操作者 <input id="audit-actor"></label>
    <label>事件 <input id="audit-event"></label>
    <label>开始 <input id="audit-from"></label>
    <label>结束 <input id="audit-to"></label>
    <button id="audit-search">查询</button>
  </div>
  <div class="sz-tablewrap"><table><thead><tr><th>时间</th><th>操作者</th><th>动作</th><th>目标</th><th>范围</th><th>访问理由</th></tr></thead><tbody id="audit-body"><tr><td colspan="6" class="muted">加载中…</td></tr></tbody></table></div>
</section>
@endsection

@section('scripts')
<script>
(function () {
  var base = @json($apiBase, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
  @include('admin.partials.api-token')
  // Default query window: the last 24 hours ending now (was a hard-coded
  // historical window that made the page always load stale data).
  (function () {
    function isoZ(d) { return d.toISOString().replace(/\.\d{3}Z$/, 'Z'); }
    var now = new Date();
    document.getElementById('from').value = isoZ(new Date(now.getTime() - 24 * 60 * 60 * 1000));
    document.getElementById('to').value = isoZ(now);
  })();
  var l1Events = [];
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); }
  function reason() { return document.getElementById('reason').value.trim(); }
  function api(path, opts) {
    opts = opts || {}; opts.headers = Object.assign({
      'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json', 'X-Log3-Reason': encodeURIComponent(reason())
    }, opts.headers || {});
    if (!reason()) return Promise.reject(new Error('访问理由为必填'));
    return fetch(base + path, opts).then(function (r) { return r.json().then(function (j) { if (!r.ok) throw new Error(j.message || (j.errors && (j.errors.reason || j.errors.conclusion || j.errors.state) || '请求失败')); return j; }); }).then(function(j) { if (j.status === 'success') return j.data; if (j.data !== undefined) return j.data; return j; });
  }
  function mappingLoad() {
    return api('/entry-mappings').then(function (list) {
      document.getElementById('mapping').innerHTML = list.map(function (m) { return '<option value="'+esc(m.id)+'">'+esc(m.mapping_version)+' · '+esc(m.entry_kind)+' · #'+m.id+'</option>'; }).join('');
    });
  }
  function loadAll() {
    var id = Number(document.getElementById('mapping').value), from = document.getElementById('from').value, to = document.getElementById('to').value;
    if (!id) return;
    Promise.all([
      api('/investigations/'+id+'/l1-workbench?window_start_utc='+encodeURIComponent(from)+'&window_end_utc='+encodeURIComponent(to)),
      api('/investigations/'+id+'/l2-workbench?window_start_utc='+encodeURIComponent(from)+'&window_end_utc='+encodeURIComponent(to)),
      api('/freeze/status'), api('/cases'), api('/rules')
    ]).then(function (r) {
      l1Events = r[0].events || [];
      document.getElementById('l1-body').innerHTML = l1Events.length ? l1Events.map(function(e) {
        return '<tr><td>'+esc(e.window_start_utc)+'</td><td>#'+esc(e.entry_mapping_id)+' · '+esc(e.mapping_version)+'</td><td>'+esc(e.signal_kind)+'</td><td>'+esc(e.subject_user_id ?? '-')+'</td><td>'+esc(e.evidence_quality)+'</td><td><button data-event="'+esc(e.id)+'">查看 L3</button> '+esc(JSON.stringify(e.metrics))+'</td></tr>';
      }).join('') : '<tr><td colspan="6" class="muted">暂无触发事件</td></tr>';
      document.getElementById('l2-body').innerHTML = (r[1].rows || []).length ? r[1].rows.map(function(x) {
        return '<tr><td>'+esc(x.subject_user_id)+'</td><td>'+esc(x.window_start_utc)+'</td><td>'+((x.flow_share == null)?'-':(x.flow_share*100).toFixed(2)+'%')+'</td><td>'+((x.dial_fail_rate == null)?'-':(x.dial_fail_rate*100).toFixed(2)+'%')+'</td><td>'+esc(x.concentration_top1)+'</td><td>'+esc(x.distinct_destinations_ip_estimate)+'</td><td>'+esc(x.deviation_multiple)+'</td><td>'+esc(x.evidence_quality)+'</td></tr>';
      }).join('') : '<tr><td colspan="8" class="muted">暂无逐用户形态</td></tr>';
      var ambiguous = r[1].ambiguous_users || [];
      document.getElementById('ambiguous-body').innerHTML = ambiguous.length ? ambiguous.map(function(x) {
        return '<tr><td>'+esc(x.subject_user_id)+'</td><td>'+esc(x.node_id)+' / '+esc(x.agent_generation)+'</td><td>'+esc(x.window_start_utc)+'</td><td>AMBIGUOUS · '+esc(x.reason)+'</td></tr>';
      }).join('') : '<tr><td colspan="4" class="muted">无 AMBIGUOUS 用户</td></tr>';
      document.getElementById('freeze-body').innerHTML = r[2].length ? r[2].map(function(x) {
        return '<tr><td>#'+x.command_id+'</td><td>'+esc(x.event_ref)+'</td><td>'+esc(x.status)+'</td><td>'+esc('pin '+x.pinned+' / upload '+x.uploaded+' / ack '+x.acknowledged)+'</td><td>'+esc(x.slice_id||'-')+'</td><td>'+esc(x.expires_at||'-')+'</td></tr>';
      }).join('') : '<tr><td colspan="6" class="muted">暂无冻结</td></tr>';
      renderCases(r[3]); renderRules(r[4]);
    }).catch(function(e) { document.getElementById('msg').textContent=e.message; });
  }
  function renderCases(list) {
    document.getElementById('cases-body').innerHTML = list.length ? list.map(function(c) {
      var ops = c.state === 'open' ? '<button data-case-state="'+esc(c.id)+'" data-state="evidence-gathering">进入证据收集</button>'
        : c.state === 'evidence-gathering' ? '<button data-case-state="'+esc(c.id)+'" data-state="adjudication">进入研判</button>'
        : c.state === 'adjudication' ? '<select data-conclusion="'+esc(c.id)+'"><option value="temporal_correlation">temporal_correlation</option><option value="behavioral_anomaly">behavioral_anomaly</option><option value="external_block_evidence">external_block_evidence</option><option value="confirmed_cause">confirmed_cause</option></select><input data-ref="'+esc(c.id)+'" placeholder="confirmed_cause 必填外部证据引用"><button data-adjudicate="'+esc(c.id)+'">提交结论</button> <button data-case-state="'+esc(c.id)+'" data-state="closed">关闭</button>' : '-';
      return '<tr><td>#'+esc(c.id)+'</td><td>'+esc(c.event_id)+'</td><td>'+esc(c.state)+'</td><td>'+esc(c.conclusion||'-')+'</td><td>'+esc(c.rule_version||'-')+'</td><td>'+esc(c.external_evidence_ref||'-')+'</td><td>'+ops+'</td></tr>';
    }).join('') : '<tr><td colspan="7" class="muted">暂无案例</td></tr>';
  }
  function renderRules(list) {
    document.getElementById('rules-body').innerHTML = list.length ? list.map(function(r) {
      return '<tr><td>'+esc(r.name)+'</td><td>v'+esc(r.rule_version)+'</td><td>'+esc(r.match_type)+' / '+esc(r.match_value)+'</td><td>'+esc(r.active?'active':'historical')+'</td><td>'+esc(r.basis)+'</td><td>'+esc(r.false_positive_notes||'-')+'</td><td>'+esc(r.updated_at)+'</td></tr>';
    }).join('') : '<tr><td colspan="7" class="muted">暂无规则</td></tr>';
  }
  function loadL3(eventId) {
    api('/investigations/events/'+eventId+'/l3').then(function(d) {
      var coverage = d.coverage || {};
      var coverageLabel = 'Agent ring coverage: '+esc(coverage.agent_ring_coverage || 'not_reported')
        +'; panel copy expires at '+esc(coverage.panel_copy_expires_at || '-')
        +' (panel copy lifetime '+esc(coverage.panel_copy_lifetime_hours == null ? '-' : coverage.panel_copy_lifetime_hours)
        +' hours; not agent ring coverage).';
      document.getElementById('l3-summary').textContent = d.slice_available
        ? ('切片 #'+d.slice_id+' · 质量 '+d.evidence_quality+' · omitted_count '+d.omitted_count+' · '+coverageLabel)
        : ('暂无事件限定切片 · 质量 '+d.evidence_quality+' · '+esc(d.reason || (d.coverage_gaps || []).join(','))+' · '+coverageLabel);
      var rows=[]; Object.keys(d.facts_by_source||{}).forEach(function(source) { d.facts_by_source[source].forEach(function(r) { rows.push('<tr><td>'+esc(source)+'</td><td>'+esc(r.resolved_category)+'</td><td>'+esc(r.dest_domain||r.dest_ip||'-')+' / '+esc(r.dest_port)+'</td><td>'+esc(r.window_start_utc)+' / '+esc(r.node_id)+' / '+esc(r.user_id)+'</td><td>sessions='+esc(r.sessions)+' established='+esc(r.established)+' dial_fail='+esc(r.dial_fail)+'</td><td>overflow='+esc(r.overflow?'true':'false')+' / omitted_count='+esc(r.omitted_count)+'</td><td>'+esc(r.evidence_quality)+'</td></tr>'); }); });
      document.getElementById('l3-body').innerHTML = rows.length ? rows.join('') : '<tr><td colspan="7" class="muted">没有可用事实；请检查冻结切片或覆盖缺口</td></tr>';
    }).catch(function(e) { document.getElementById('l3-summary').textContent=e.message; });
  }
  document.getElementById('refresh').addEventListener('click', loadAll);
  document.getElementById('mapping').addEventListener('change', loadAll);
  document.getElementById('l1-body').addEventListener('click', function(ev) { var b=ev.target.closest('button[data-event]'); if(b) loadL3(Number(b.getAttribute('data-event'))); });
  document.getElementById('freeze').addEventListener('click', function() {
    var id=Number(document.getElementById('mapping').value);
    var users=document.getElementById('freeze-users').value.split(',').map(function(x){return Number(x.trim())}).filter(function(x){return x>0});
    var from=document.getElementById('from').value,to=document.getElementById('to').value;
    api('/freeze',{method:'POST',body:JSON.stringify({entry_mapping_id:id,user_ids:users,window_start_utc:from,window_end_utc:to,reason:reason(),event_ref:document.getElementById('freeze-event').value})}).then(loadAll).catch(function(e){document.getElementById('msg').textContent=e.message});
  });
  document.getElementById('case-open').addEventListener('click', function() { api('/cases/open',{method:'POST',body:JSON.stringify({event_id:Number(document.getElementById('case-event').value)})}).then(loadAll).catch(function(e){document.getElementById('msg').textContent=e.message}); });
  document.getElementById('cases-body').addEventListener('click', function(ev) {
    var s=ev.target.closest('[data-case-state]');
    if(s) { var id=Number(s.getAttribute('data-case-state')), state=s.getAttribute('data-state'); api('/cases/'+id+'/state',{method:'POST',body:JSON.stringify({state:state,closed_reason:state==='closed'?reason():null})}).then(loadAll).catch(function(e){document.getElementById('msg').textContent=e.message}); return; }
    var a=ev.target.closest('[data-adjudicate]');
    if(a) { var cid=Number(a.getAttribute('data-adjudicate')); var sel=document.querySelector('[data-conclusion="'+cid+'"]'), inp=document.querySelector('[data-ref="'+cid+'"]'); api('/cases/'+cid+'/adjudicate',{method:'POST',body:JSON.stringify({conclusion:sel.value,external_evidence_ref:inp.value})}).then(loadAll).catch(function(e){document.getElementById('msg').textContent=e.message}); }
  });
  document.getElementById('rule-create').addEventListener('click', function() {
    api('/rules',{method:'POST',body:JSON.stringify({name:document.getElementById('rule-name').value,match_type:document.getElementById('rule-type').value,match_value:document.getElementById('rule-value').value,basis:document.getElementById('rule-basis').value,false_positive_notes:document.getElementById('rule-fp').value})}).then(loadAll).catch(function(e){document.getElementById('msg').textContent=e.message});
  });
  document.getElementById('audit-search').addEventListener('click', function() {
    var q=[]; [['audit-actor','actor'],['audit-event','event'],['audit-from','from'],['audit-to','to']].forEach(function(x){var v=document.getElementById(x[0]).value.trim();if(v)q.push(x[1]+'='+encodeURIComponent(v));});
    api('/audit'+(q.length?'?'+q.join('&'):'')).then(function(rows){document.getElementById('audit-body').innerHTML=rows.length?rows.map(function(r){return '<tr><td>'+esc(r.created_at)+'</td><td>'+esc(r.actor_id||'-')+'</td><td>'+esc(r.action)+'</td><td>'+esc(r.target_type)+' #'+esc(r.target_id)+'</td><td>'+esc(r.scope||'-')+'</td><td>'+esc(r.reason||'-')+'</td></tr>';}).join(''):'<tr><td colspan="6" class="muted">无审计记录</td></tr>';}).catch(function(e){document.getElementById('msg').textContent=e.message});
  });
  mappingLoad().then(loadAll);
})();
</script>
@endsection
