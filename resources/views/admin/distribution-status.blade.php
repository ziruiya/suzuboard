@extends('admin.layout', ['pageTitle' => '分发状态', 'pageDesc' => '落地页分发层与发放层现状 · 只读', 'active' => 'distribution'])

@section('content')
<div class="sz-stats">
  <div class="sz-stat"><div class="k">ACTIVE 总数</div><div class="v" id="st-active">–</div></div>
  <div class="sz-stat"><div class="k">可发放数</div><div class="v" id="st-issuable">–</div></div>
  <div class="sz-stat"><div class="k">落地层名单数</div><div class="v" id="st-landing">–</div></div>
  <div class="sz-stat"><div class="k">两层冲突数</div><div class="v" id="st-conflicts">–</div></div>
</div>

<div class="sz-banner" id="load-msg">加载中…</div>
<div class="sz-banner" id="error-banner" style="display:none;border-color: rgb(244 63 94 / .5); background: rgb(244 63 94 / .08);">
  <strong style="color:#e11d48;" id="error-text"></strong>
</div>

<div class="sz-banner" id="not-configured-banner" style="display:none;border-color: rgb(244 63 94 / .5); background: rgb(244 63 94 / .08);">
  <strong style="color:#e11d48;">落地名未配置：DIST_LANDING_NAMES 未注入或无有效条目，/go 与发放端点已 fail-closed 返回 503，请在部署配置中注入落地名。</strong>
</div>

<div class="sz-banner" id="invalid-banner" style="display:none;border-color: rgb(245 158 11 / .5); background: rgb(245 158 11 / .08);">
  <strong style="color:#b45309;">落地名配置含非法条目（格式不合法，不参与任何发放逻辑）：</strong>
  <ul style="margin:.5rem 0 0;" id="invalid-list"></ul>
</div>

<div class="sz-card">
  <h3>分配口径</h3>
  <p class="muted">访客以 vid cookie 标识（Max-Age 30 天、SameSite=Lax、Secure、HttpOnly）；同一访客恒定发放一名：rendezvous（HRW）算法以 sha256(vid) 与候选名组合的 sha256(vid|name) 为分数取最大者，集合增减只改派 argmax 发生变化的访客。计数定义：可发放数＝通过发放谓词的名字数（注册表状态 ACTIVE 且父域 enabled，且不属于落地层名单），与发放端点实际发放的集合完全同口径；ACTIVE 总数＝注册表中 state 为 ACTIVE 的全部标签数（不论父域是否启用、是否与落地层冲突）。死名状态（隔离 QUARANTINED／退役 RETIRED，含哨兵确证污染后被隔离的名）不发放；落地名未配置（未注入／为空／全部条目非法）时 /go 与发放端点一律 503（fail-closed）且不含任何名字；可发放集为空时发放端点返回 503 且不含任何名字。</p>
</div>

<div class="sz-banner" id="conflict-banner" style="display:none;border-color: rgb(244 63 94 / .5); background: rgb(244 63 94 / .08);">
  <strong style="color:#e11d48;">两层冲突：以下名字同时出现在落地层与发放层，已在发放侧拒绝使用，请修正部署配置或注册表：</strong>
  <ul style="margin:.5rem 0 0;" id="conflict-list"></ul>
</div>

<section>
  <h2>分发层（落地名）</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>名字</th><th>说明</th></tr></thead>
    <tbody id="landing-body"><tr><td colspan="2" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>发放层（可发放名）</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>名字</th><th>状态</th></tr></thead>
    <tbody id="issuable-body"><tr><td colspan="2" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>

<section>
  <h2>已剔除名单</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>名字</th><th>注册表状态</th><th>剔除依据</th></tr></thead>
    <tbody id="excluded-body"><tr><td colspan="3" class="muted">加载中…</td></tr></tbody>
  </table></div>
</section>
@endsection

@section('scripts')
<script>
(function () {
  var apiBase = @json($apiBase, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
  @include('admin.partials.api-token')

  function el(tag, text, cls) {
    var node = document.createElement(tag);
    if (text != null) node.textContent = text;
    if (cls) node.className = cls;
    return node;
  }
  function codeCell(text) {
    var td = el('td');
    td.appendChild(el('code', text));
    return td;
  }
  function emptyRow(tbody, cols, text) {
    tbody.textContent = '';
    var tr = el('tr');
    var td = el('td', text, 'muted');
    td.colSpan = cols;
    tr.appendChild(td);
    tbody.appendChild(tr);
  }
  function nameList(ul, names) {
    ul.textContent = '';
    names.forEach(function (name) {
      var li = el('li');
      li.appendChild(el('code', String(name)));
      ul.appendChild(li);
    });
  }
  function showError(text) {
    document.getElementById('load-msg').style.display = 'none';
    document.getElementById('error-text').textContent = text;
    document.getElementById('error-banner').style.display = '';
    emptyRow(document.getElementById('landing-body'), 2, '数据不可用');
    emptyRow(document.getElementById('issuable-body'), 2, '数据不可用');
    emptyRow(document.getElementById('excluded-body'), 3, '数据不可用');
  }
  function render(data) {
    document.getElementById('load-msg').style.display = 'none';
    document.getElementById('st-active').textContent = data.activeTotal;
    document.getElementById('st-issuable').textContent = data.issuableNames.length;
    document.getElementById('st-landing').textContent = data.landingNames.length;
    document.getElementById('st-conflicts').textContent = data.conflicts.length;
    if (!data.landingConfigured) {
      document.getElementById('not-configured-banner').style.display = '';
    }
    if (data.invalidLandingEntries.length > 0) {
      nameList(document.getElementById('invalid-list'), data.invalidLandingEntries);
      document.getElementById('invalid-banner').style.display = '';
    }
    if (data.conflicts.length > 0) {
      nameList(document.getElementById('conflict-list'), data.conflicts);
      document.getElementById('conflict-banner').style.display = '';
    }
    var landingBody = document.getElementById('landing-body');
    if (data.landingNames.length === 0) {
      emptyRow(landingBody, 2, '未配置（部署时经 DIST_LANDING_NAMES 注入）');
    } else {
      landingBody.textContent = '';
      data.landingNames.forEach(function (name) {
        var tr = el('tr');
        tr.appendChild(codeCell(String(name)));
        tr.appendChild(el('td', '落地页所在名，永不作为发放目标', 'muted'));
        landingBody.appendChild(tr);
      });
    }
    var issuableBody = document.getElementById('issuable-body');
    if (data.issuableNames.length === 0) {
      emptyRow(issuableBody, 2, '当前无可发放名（发放端点返回 503）');
    } else {
      issuableBody.textContent = '';
      data.issuableNames.forEach(function (name) {
        var tr = el('tr');
        tr.appendChild(codeCell(String(name)));
        var td = el('td');
        td.appendChild(el('span', '可发放', 'badge ok'));
        tr.appendChild(td);
        issuableBody.appendChild(tr);
      });
    }
    var excludedBody = document.getElementById('excluded-body');
    if (data.excluded.length === 0) {
      emptyRow(excludedBody, 3, '无剔除记录');
    } else {
      excludedBody.textContent = '';
      data.excluded.forEach(function (row) {
        var tr = el('tr');
        tr.appendChild(codeCell(String(row.fqdn)));
        tr.appendChild(el('td', String(row.state)));
        var td = el('td');
        if (row.reason === 'LANDING_CONFLICT') {
          td.appendChild(el('span', '与落地层同名冲突，发放侧拒绝', 'badge quarantined'));
        } else if (row.reason === 'PARENT_DISABLED') {
          td.textContent = '父域未启用';
        } else {
          td.textContent = '状态 ' + String(row.state) + ' 非 ACTIVE';
        }
        tr.appendChild(td);
        excludedBody.appendChild(tr);
      });
    }
  }

  fetch(apiBase + '/status', {headers: {'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/json'}})
    .then(function (r) {
      if (r.status === 403) {
        showError('无权限：当前登录状态无权查看分发状态（需要管理员权限），请重新登录管理员账号后再试。');
        return null;
      }
      if (!r.ok) throw new Error('HTTP ' + r.status);
      return r.json();
    })
    .then(function (data) {
      if (data === null) return;
      if (!data || !Array.isArray(data.landingNames) || !Array.isArray(data.issuableNames)
        || !Array.isArray(data.conflicts) || !Array.isArray(data.excluded)
        || !Array.isArray(data.invalidLandingEntries)) {
        showError('加载失败：接口响应结构异常，未显示任何数据。');
        return;
      }
      render(data);
    })
    .catch(function (e) {
      showError('加载失败：' + e.message + '，未显示任何数据。');
    });
})();
</script>
@endsection
