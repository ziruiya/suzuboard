@extends('admin.layout', ['pageTitle' => '浏览记录', 'pageDesc' => '逐用户浏览记录 · 目的地与时间 · 保留 7 天', 'active' => 'browse-log'])

@section('content')
@php
  $fmtTime = function ($hourTs, $off) {
      return \Carbon\CarbonImmutable::createFromTimestamp((int) $hourTs + (int) $off, 'UTC')
          ->setTimezone('Asia/Tokyo')->format('m-d H:i:s');
  };
  $pageParams = array_filter([
      'user' => $filters['user'], 'dest' => $filters['dest'],
      'from' => $filters['from'], 'to' => $filters['to'],
      'reason' => $filters['reason'], 'submitted' => 1,
  ], static fn ($v) => $v !== '');
@endphp

<div class="bar">
  @if($coverage['updated_label'])
    <span>数据更新至 {{ $coverage['updated_label'] }}（JST）· 保留 7 天</span>
  @else
    <span>暂无数据 · 保留 7 天</span>
  @endif
  @if($coverage['gap_nodes_24h'] > 0)
    <span style="color:#b45309">⚠ {{ $coverage['gap_nodes_24h'] }} 个节点近 24h 有缺报</span>
  @endif
</div>

<form method="get" class="bar" id="browse-filter">
  <input type="hidden" name="submitted" value="1">
  <label>用户 <input name="user" value="{{ $filters['user'] }}" placeholder="邮箱或用户 ID"></label>
  <label>目的地 <input name="dest" value="{{ $filters['dest'] }}" placeholder="关键词，逗号分隔 OR，≥3 字符"></label>
  <label>开始日期 <input name="from" id="f-from" value="{{ $filters['from'] }}" placeholder="YYYY-MM-DD（JST）"></label>
  <label>结束日期 <input name="to" id="f-to" value="{{ $filters['to'] }}" placeholder="YYYY-MM-DD（JST）"></label>
  <label>访问理由 <input name="reason" value="{{ $filters['reason'] }}" placeholder="必填"></label>
  <button type="submit" class="primary">查询</button>
  <button type="button" data-quick="today">今日</button>
  <button type="button" data-quick="yesterday">昨日</button>
  <button type="button" data-quick="week">近 7 天</button>
</form>

@if(!empty($errors))
  <div class="bar" style="color:#b91c1c">
    @foreach($errors as $fieldErrors)
      @foreach($fieldErrors as $message)<div>{{ $message }}</div>@endforeach
    @endforeach
  </div>
@endif

@if($result === null && empty($errors))
  <p class="muted">填写筛选条件与访问理由后查询。数据保留 7 天，推送滞后约 1 小时。</p>
@elseif($result !== null && $result['mode'] === 'list')
  <section>
    <div class="muted">共 {{ $result['total'] }} 条 · 第 {{ $result['page'] }} 页</div>
    <div class="sz-tablewrap"><table>
      <thead><tr><th>时间（JST）</th><th>用户</th><th>目的地（观测）</th></tr></thead>
      <tbody>
      @forelse($result['rows'] as $row)
        <tr>
          <td>{{ $fmtTime($row->hour_ts, $row->first_off) }}@if($row->last_off !== $row->first_off)–{{ $fmtTime($row->hour_ts, $row->last_off) }}@endif</td>
          <td><a href="?{{ http_build_query(array_merge($pageParams, ['user' => $row->user_id])) }}">{{ $row->email ?? '(已删除用户)' }}（#{{ $row->user_id }}）</a></td>
          <td>{{ $row->dest }}@if((int) $row->kind === 1) <span class="muted">无域名</span>@endif</td>
        </tr>
      @empty
        <tr><td colspan="3" class="muted">该范围内无记录（数据保留 7 天，推送滞后约 1 小时）</td></tr>
      @endforelse
      </tbody>
    </table></div>
    <div class="bar">
      @if($result['page'] > 1)
        <a href="?{{ http_build_query(array_merge($pageParams, ['page' => $result['page'] - 1])) }}">上一页</a>
      @endif
      @if($result['page'] * $result['page_size'] < $result['total'])
        <a href="?{{ http_build_query(array_merge($pageParams, ['page' => $result['page'] + 1])) }}">下一页</a>
      @endif
    </div>
  </section>
@elseif($result !== null && $result['mode'] === 'timeline')
  <section>
    <div class="bar">
      <span><strong>{{ $result['user']->email }}（#{{ $result['user']->id }}）</strong></span>
      <span>套餐：{{ $result['plan_name'] ?? '—' }}</span>
      <span>到期：{{ $result['user']->expired_at ? \Carbon\CarbonImmutable::createFromTimestamp((int) $result['user']->expired_at, 'UTC')->setTimezone('Asia/Tokyo')->format('Y-m-d H:i') : '—' }}</span>
      <a href="?{{ http_build_query(array_merge($pageParams, ['user' => ''])) }}">返回列表</a>
    </div>
    @if($result['truncated'])<p class="muted">结果已截断（上限 {{ 1000 }} 条），请缩小日期范围。</p>@endif
    @forelse($result['days'] as $date => $day)
      <h3>{{ $date }} · {{ $day['distinct'] }} 个目的地</h3>
      <div class="sz-tablewrap"><table>
        <thead><tr><th>时间（JST）</th><th>目的地（观测）</th></tr></thead>
        <tbody>
        @foreach($day['rows'] as $row)
          <tr>
            <td>{{ $fmtTime($row->hour_ts, $row->first_off) }}@if($row->last_off !== $row->first_off)–{{ $fmtTime($row->hour_ts, $row->last_off) }}@endif</td>
            <td>{{ $row->dest }}@if((int) $row->kind === 1) <span class="muted">无域名</span>@endif</td>
          </tr>
        @endforeach
        </tbody>
      </table></div>
    @empty
      <p class="muted">该范围内无记录（数据保留 7 天，推送滞后约 1 小时）</p>
    @endforelse
  </section>
@endif

<script>
document.querySelectorAll('[data-quick]').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var fmt = function (d) { return d.toISOString().slice(0, 10); };
        var today = new Date(new Date().toLocaleString('en-US', { timeZone: 'Asia/Tokyo' }));
        var from = new Date(today), to = new Date(today);
        if (btn.dataset.quick === 'yesterday') { from.setDate(from.getDate() - 1); to.setDate(to.getDate() - 1); }
        if (btn.dataset.quick === 'week') { from.setDate(from.getDate() - 6); }
        document.getElementById('f-from').value = fmt(from);
        document.getElementById('f-to').value = fmt(to);
        document.getElementById('browse-filter').submit();
    });
});
</script>
@endsection
