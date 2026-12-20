@extends('admin.layout', ['pageTitle' => '分发状态', 'pageDesc' => '落地页分发层与发放层现状 · 只读', 'active' => 'distribution'])

@section('content')
<div class="sz-stats">
  <div class="sz-stat"><div class="k">ACTIVE 总数</div><div class="v">{{ $activeTotal }}</div></div>
  <div class="sz-stat"><div class="k">可发放数</div><div class="v">{{ count($issuableNames) }}</div></div>
  <div class="sz-stat"><div class="k">落地层名单数</div><div class="v">{{ count($landingNames) }}</div></div>
  <div class="sz-stat"><div class="k">两层冲突数</div><div class="v">{{ count($conflicts) }}</div></div>
</div>

@if(!$landingConfigured)
<div class="sz-banner" style="border-color: rgb(244 63 94 / .5); background: rgb(244 63 94 / .08);">
  <strong style="color:#e11d48;">落地名未配置：DIST_LANDING_NAMES 未注入或无有效条目，/go 与发放端点已 fail-closed 返回 503，请在部署配置中注入落地名。</strong>
</div>
@endif

@if(count($invalidLandingEntries) > 0)
<div class="sz-banner" style="border-color: rgb(245 158 11 / .5); background: rgb(245 158 11 / .08);">
  <strong style="color:#b45309;">落地名配置含非法条目（格式不合法，不参与任何发放逻辑）：</strong>
  <ul style="margin:.5rem 0 0;">
    @foreach($invalidLandingEntries as $entry)<li><code>{{ $entry }}</code></li>@endforeach
  </ul>
</div>
@endif

<div class="sz-card">
  <h3>分配口径</h3>
  <p class="muted">访客以 vid cookie 标识（Max-Age 30 天、SameSite=Lax、Secure、HttpOnly）；同一访客恒定发放一名：rendezvous（HRW）算法以 sha256(vid) 与候选名组合的 sha256(vid|name) 为分数取最大者，集合增减只改派 argmax 发生变化的访客。计数定义：可发放数＝通过发放谓词的名字数（注册表状态 ACTIVE 且父域 enabled，且不属于落地层名单），与发放端点实际发放的集合完全同口径；ACTIVE 总数＝注册表中 state 为 ACTIVE 的全部标签数（不论父域是否启用、是否与落地层冲突）。死名状态（隔离 QUARANTINED／退役 RETIRED，含哨兵确证污染后被隔离的名）不发放；落地名未配置（未注入／为空／全部条目非法）时 /go 与发放端点一律 503（fail-closed）且不含任何名字；可发放集为空时发放端点返回 503 且不含任何名字。</p>
</div>

@if(count($conflicts) > 0)
<div class="sz-banner" style="border-color: rgb(244 63 94 / .5); background: rgb(244 63 94 / .08);">
  <strong style="color:#e11d48;">两层冲突：以下名字同时出现在落地层与发放层，已在发放侧拒绝使用，请修正部署配置或注册表：</strong>
  <ul style="margin:.5rem 0 0;">
    @foreach($conflicts as $name)<li><code>{{ $name }}</code></li>@endforeach
  </ul>
</div>
@endif

<section>
  <h2>分发层（落地名）</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>名字</th><th>说明</th></tr></thead>
    <tbody>
    @forelse($landingNames as $name)
      <tr><td><code>{{ $name }}</code></td><td class="muted">落地页所在名，永不作为发放目标</td></tr>
    @empty
      <tr><td colspan="2" class="muted">未配置（部署时经 DIST_LANDING_NAMES 注入）</td></tr>
    @endforelse
    </tbody>
  </table></div>
</section>

<section>
  <h2>发放层（可发放名）</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>名字</th><th>状态</th></tr></thead>
    <tbody>
    @forelse($issuableNames as $name)
      <tr><td><code>{{ $name }}</code></td><td><span class="badge ok">可发放</span></td></tr>
    @empty
      <tr><td colspan="2" class="muted">当前无可发放名（发放端点返回 503）</td></tr>
    @endforelse
    </tbody>
  </table></div>
</section>

<section>
  <h2>已剔除名单</h2>
  <div class="sz-tablewrap"><table>
    <thead><tr><th>名字</th><th>注册表状态</th><th>剔除依据</th></tr></thead>
    <tbody>
    @forelse($excluded as $row)
      <tr>
        <td><code>{{ $row['fqdn'] }}</code></td>
        <td>{{ $row['state'] }}</td>
        <td>
          @if($row['reason'] === 'LANDING_CONFLICT')<span class="badge quarantined">与落地层同名冲突，发放侧拒绝</span>
          @elseif($row['reason'] === 'PARENT_DISABLED')父域未启用
          @else状态 {{ $row['state'] }} 非 ACTIVE
          @endif
        </td>
      </tr>
    @empty
      <tr><td colspan="3" class="muted">无剔除记录</td></tr>
    @endforelse
    </tbody>
  </table></div>
</section>
@endsection
