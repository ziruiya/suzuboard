(function () {
  'use strict';

  const TRY_HOURS = 2;
  // Download URLs come from the ops registry public config
  // (window.__SUZU_OPS__, loaded from /runtime-config.js before this
  // script). No addresses are inlined here any more: when
  // __SUZU_OPS__ or a key is missing, the entry stays linkless (empty
  // table / manual options without URLs) and a warning is logged.
  const OPS_DOWNLOADS = (function () {
    const ops = (typeof window !== 'undefined' && window.__SUZU_OPS__)
      || (typeof globalThis !== 'undefined' && globalThis.__SUZU_OPS__)
      || null;
    if (!ops || !ops.download_urls) {
      if (typeof console !== 'undefined' && console.warn) {
        console.warn('[suzu-home] window.__SUZU_OPS__ missing; download links disabled');
      }
      return {};
    }
    const src = ops.download_urls;
    const map = { android: 'android', windows: 'windows', macos: 'macos', macosIntel: 'macos_intel' };
    const out = {};
    for (const key of Object.keys(map)) {
      const value = src[map[key]];
      // Same gate as markdown URLs (isSafeUrl below, hoisted): a
      // poisoned runtime-config must not be able to hand the user a
      // javascript:/data: href or an arbitrary installer address.
      if (typeof value === 'string' && value && isSafeUrl(value)) out[key] = value;
    }
    if (Object.keys(out).length === 0 && typeof console !== 'undefined' && console.warn) {
      console.warn('[suzu-home] window.__SUZU_OPS__.download_urls has no usable entries; download links disabled');
    }
    return out;
  })();
  const DOWNLOADS = OPS_DOWNLOADS;

  // Per-platform drawer choices (deploy-window step 12, 2026-12-17
  // ruling): the step-2 drawer only ever offers the visitor's own
  // platform — there is no cross-platform manual selection anywhere
  // in this download flow. The Windows/Mac installers are the official
  // Clash Verge Rev builds (third-party open-source client, not this
  // site's software), mirrored byte-for-byte here; the Android package
  // is this site's own SuzuProxy app. UA detection cannot tell an
  // Intel Mac from an Apple-silicon one (identical UA strings), so
  // macOS keeps both builds (default build listed first is the
  // Apple-silicon/aarch64 one), and iOS has no install package
  // (download_urls.ios is null), so it gets a tutorial-only drawer.
  function manualMacChoices() {
    return [
      { key: 'macos', label: 'Mac（苹果芯片）', url: DOWNLOADS.macos },
      { key: 'macosIntel', label: 'Mac（Intel）', url: DOWNLOADS.macosIntel }
    ];
  }

  function platformChoices(target) {
    if (target === 'android') {
      return DOWNLOADS.android ? [{ key: 'android', label: '安卓 APK', url: DOWNLOADS.android }] : [];
    }
    if (target === 'windows') {
      return DOWNLOADS.windows ? [{ key: 'windows', label: 'Windows 版', url: DOWNLOADS.windows }] : [];
    }
    if (target === 'macos') return manualMacChoices().filter(choice => choice.url);
    return [];
  }

  function detectPlatform(ua, maxTouchPoints) {
    if (/iPhone|iPad|iPod/i.test(ua) || (/Macintosh/i.test(ua) && maxTouchPoints > 1)) return 'ios';
    if (/Android/i.test(ua)) return 'android';
    if (/Windows NT/i.test(ua)) return 'windows';
    if (/Macintosh|Mac OS X/i.test(ua)) return 'macos';
    return 'other';
  }

  function trialState(info, nowSec) {
    if (!info || info.created_at == null || info.expired_at == null) return { show: false };
    const deadline = Number(info.created_at) + TRY_HOURS * 3600;
    const expiration = Number(info.expired_at);
    if (!Number.isFinite(deadline) || !Number.isFinite(expiration) ||
        Math.abs(expiration - deadline) > 60) return { show: false };
    if (nowSec < deadline) return { show: true, active: true, remain: deadline - nowSec };
    return { show: true, active: false, remain: 0 };
  }

  function fmtRemain(sec) {
    const whole = Math.max(0, Math.floor(sec));
    return [Math.floor(whole / 3600), Math.floor(whole / 60) % 60, whole % 60]
      .map(part => String(part).padStart(2, '0')).join(':');
  }

  // URL policy for markdown links/images: validate the raw
  // URL string first (no trimming — leading/trailing whitespace or any
  // control character or backslash rejects outright), then confirm
  // absolute URLs with the standard URL parser: only http:/https: with a
  // real hostname pass. Protocol-relative URLs are rejected; relative
  // references pass only when their first segment carries no colon (so
  // entity-obfuscated schemes cannot slip through). The candidate comes
  // from the already HTML-escaped source, where a literal & can only
  // appear as &amp;; that single entity is decoded for parsing, and the
  // emitted attribute keeps the escaped form.
  function isSafeUrl(raw) {
    if (typeof raw !== 'string' || !raw) return false;
    if (/[\u0000-\u0020\u007f\\]/.test(raw)) return false;
    const url = raw.replace(/&amp;/g, '&');
    if (!url || url.startsWith('//')) return false;
    // Any entity still present after the &amp; decode (numeric, hex or
    // named) is an obfuscation attempt, never a legitimate URL.
    if (/&(#\d+|#x[0-9a-f]+|amp|quot|lt|gt);/i.test(url)) return false;
    const scheme = /^([a-zA-Z][a-zA-Z0-9+.-]*):/.exec(url);
    if (scheme) {
      if (!/^https?$/i.test(scheme[1])) return false;
      try {
        const parsed = new URL(url);
        return (parsed.protocol === 'http:' || parsed.protocol === 'https:') &&
          Boolean(parsed.hostname);
      } catch (e) {
        return false;
      }
    }
    return !url.split(/[/?#]/)[0].includes(':');
  }

  function renderMarkdownLite(src) {
    const entities = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
    const escaped = String(src == null ? '' : src).replace(/[&<>"']/g, char => entities[char]);

    function inline(line) {
      return line.replace(/(!?)\[([^\]]*)\]\(([^\s)]+)\)|\*\*(.+?)\*\*/g,
        (match, image, label, url, bold) => {
          if (bold !== undefined) return '<strong>' + inline(bold) + '</strong>';
          if (!isSafeUrl(url)) return match;
          return image ? '<img src="' + url + '" alt="' + label + '" referrerpolicy="no-referrer">' :
            '<a href="' + url + '" target="_blank" rel="noopener noreferrer">' + label + '</a>';
        });
    }

    return escaped.split(/\r?\n/).map(line => {
      const heading = /^(#{2,3})\s+(.+)$/.exec(line);
      if (heading) {
        const tag = 'h' + heading[1].length;
        return '<' + tag + '>' + inline(heading[2]) + '</' + tag + '>';
      }
      return line.trim() ? '<p>' + inline(line) + '</p>' : '';
    }).join('\n');
  }

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = { detectPlatform, trialState, fmtRemain, DOWNLOADS, platformChoices, manualMacChoices, renderMarkdownLite, isSafeUrl };
  }
  if (typeof window === 'undefined' || !window.fetch || window.__suzuHome) return;
  window.__suzuHome = true;

  const origFetch = window.fetch.bind(window);
  const tokenKey = 'VUE_NAIVE_ACCESS_TOKEN';
  const platform = detectPlatform(navigator.userAgent, navigator.maxTouchPoints);
  const infoByToken = new Map();
  const migByToken = new Map();
  const tutorialTitles = {
    windows: 'clash verge具体使用方法',
    macos: 'Clash Verge 具体使用方法（Mac）',
    ios: 'iPhone 使用方法'
  };
  // The dashboard step rows are plain flex divs rendered by the SPA (not
  // n-list items): locate them by their exact title text, climb to the
  // first common container, and take each label's direct child of that
  // container as the row. zh-CN + zh-TW label variants are accepted.
  const titleVariants = [
    ['第一步：购买套餐', '第一步：購買套餐'],
    ['第二步：下载软件', '第二步：下載軟件', '第二步：下載軟體'],
    ['第三步：导入订阅', '第三步：導入訂閱'],
    ['第四步：查看教程', '第四步：查看教學']
  ];
  const subtitleVariants = [
    ['选择最适合您的计划', '选择最适合你的计划', '選擇最適合您的計劃'],
    ['下载各设备客户端', '下載各設備客戶端'],
    ['快速将节点导入对应客户端进行使用', '快速將節點導入對應客戶端進行使用'],
    ['学习如何使用 用户中心', '學習如何使用 用戶中心']
  ];
  const androidTitle = '在软件中登录本站账号即可使用';
  const tutorialLabel = '查看软件具体使用方法';
  const cardTitleText = '捷径';
  const cardTitleReplacement = '请按下列步骤完成安装';
  const hiddenSubtitle = 'suzu-home-hidden-subtitle';

  let authHeader;
  let trialLine;
  let trialCount;
  let timer;
  let drawer;
  let requestId = 0;
  let hiddenRow;
  let hiddenDisplay;
  const changedText = new Map();

  function sessionToken() {
    // DB-02: the credential lives in the httpOnly suzu_auth_token
    // cookie (bridged server-side by CookieAuthBridge). JS only reads
    // the suzu_auth_session presence fingerprint, used purely as the
    // session identity for change detection - never as a credential.
    try {
      const m = document.cookie.match(/(?:^|;\s*)suzu_auth_session=([^;]*)/);
      const v = m ? decodeURIComponent(m[1]) : '';
      return v ? 'cookie:' + v : null;
    } catch (e) {
      return null;
    }
  }

  async function api(path) {
    const response = await origFetch('/api/v1' + path, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    if (!response.ok) throw new Error('Request failed');
    return response.json();
  }

  function currentRoute() {
    return (location.hash.slice(1) || location.pathname).split('?')[0];
  }

  function smallestText(root, matches) {
    return Array.from(root.querySelectorAll('*')).reverse().find(element =>
      matches(element.textContent.trim(), element));
  }

  function matchesVariant(element, variants) {
    const text = element.textContent.trim();
    if (variants.includes(text)) return true;
    const change = changedText.get(element);
    return Boolean(change && variants.includes(change.original));
  }

  function findSteps() {
    const labels = titleVariants.map(variants =>
      smallestText(document, (text, element) => matchesVariant(element, variants)));
    if (labels.some(label => !label)) return null;

    let container = labels[0];
    while (container && container !== document.body &&
           !labels.every(label => container.contains(label))) {
      container = container.parentElement;
    }
    if (!container || container === document.body) return null;

    const steps = labels.map((label, index) => {
      let row = label;
      while (row && row.parentElement !== container) row = row.parentElement;
      if (!row) return null;
      const subtitle = smallestText(row, (text, element) =>
        matchesVariant(element, subtitleVariants[index]) ||
        (index === 2 && element.classList.contains(hiddenSubtitle)));
      return { row, label, subtitle: subtitle || null };
    });
    if (steps.some(step => !step)) return null;
    if (new Set(steps.map(step => step.row)).size !== labels.length) return null;

    let cardTitle = null;
    let scope = container;
    for (let depth = 0; depth < 4 && scope && scope.parentElement && !cardTitle; depth++) {
      scope = scope.parentElement;
      cardTitle = smallestText(scope, (text, element) =>
        !container.contains(element) && matchesVariant(element, [cardTitleText]));
    }
    return { steps, cardTitle: cardTitle || null };
  }

  function setText(element, replacement) {
    if (!element || element.textContent === replacement) return;
    changedText.set(element, { original: element.textContent, replacement });
    element.textContent = replacement;
  }

  function restore(keep = []) {
    for (const [element, change] of changedText) {
      if (keep.includes(element)) continue;
      if (element.textContent === change.replacement) element.textContent = change.original;
      element.classList.remove(hiddenSubtitle);
      changedText.delete(element);
    }
    if (hiddenRow && !keep.includes(hiddenRow)) {
      hiddenRow.style.display = hiddenDisplay;
      hiddenRow = null;
    }
  }

  function stopTimer() {
    if (timer != null) clearInterval(timer);
    timer = null;
  }

  function removeTrial() {
    stopTimer();
    if (trialLine) trialLine.remove();
    trialLine = null;
    trialCount = null;
  }

  function updateTrial(info) {
    const state = trialState(info, Math.floor(Date.now() / 1000));
    const text = state.active ? fmtRemain(state.remain) : '已结束';
    if (trialCount.textContent !== text) trialCount.textContent = text;
    if (!state.active) {
      trialLine.classList.add('suzu-trial-ended');
      stopTimer();
    }
  }

  function showTrial(row, info) {
    const state = trialState(info, Math.floor(Date.now() / 1000));
    if (!state.show) {
      removeTrial();
      return;
    }
    if (!trialLine) {
      trialLine = document.createElement('div');
      trialLine.id = 'suzu-trial-line';
      trialLine.className = 'suzu-trial-line';
      trialCount = document.createElement('span');
      trialCount.className = 'suzu-trial-count';
      trialLine.append('新注册用户可以免费使用两小时', trialCount);
    }
    if (row.nextElementSibling !== trialLine) row.after(trialLine);
    updateTrial(info);
    if (state.active && timer == null) timer = setInterval(() => updateTrial(info), 1000);
  }

  // Info cache: a successful response is only trusted for
  // INFO_TTL_MS, so a purchase inside the same SPA session is picked up
  // when the dashboard is re-entered / syncs after the TTL. Failures get
  // a real scheduled retry (cancelled on token change / route leave),
  // not just a timestamp that waits for an unrelated DOM mutation.
  const INFO_TTL_MS = 30000;
  let retryTimer = null;

  // Dashboard lifecycle generation: entering the dashboard starts a new generation;
  // leaving it, or a token change, ends the generation. Every request
  // captures the lifecycle generation plus a per-entry request
  // generation. A completion whose generations no longer match is
  // discarded wholesale: it must not write the cache, schedule a
  // retry, or touch the page. Entering while a request is still in
  // flight starts a NEW request (bumping the request generation),
  // so a stale pre-purchase response can never land and re-arm the
  // TTL; a failure that lands after the user left belongs
  // to a dead generation and creates no retry task.
  let dashGen = 0;

  function clearRetry() {
    if (retryTimer != null) clearTimeout(retryTimer);
    retryTimer = null;
  }

  function loadInfo(token, force, supersede) {
    const cached = infoByToken.get(token);
    // Pending dedupe applies to ordinary syncs and to same-lifecycle
    // retries; only a lifecycle edge (dashboard entry or
    // token change) may supersede an in-flight request.
    if (cached && cached.pending && !supersede) return;
    if (cached && !force) {
      if ('data' in cached && Date.now() - cached.fetchedAt < INFO_TTL_MS) return;
      if (cached.retryAt && Date.now() < cached.retryAt) return;
    }
    const entry = cached && 'data' in cached ? cached : {};
    entry.reqGen = (entry.reqGen || 0) + 1;
    const reqGen = entry.reqGen;
    const gen = dashGen;
    entry.pending = true;
    delete entry.retryAt;
    infoByToken.set(token, entry);
    const isCurrent = () => infoByToken.get(token) === entry && sessionToken() === token &&
      entry.reqGen === reqGen && dashGen === gen;
    api('/user/info').then(result => {
      if (entry.reqGen !== reqGen) return;
      entry.pending = false;
      if (!result.data || typeof result.data !== 'object') throw new Error('Missing user info');
      if (!isCurrent()) return;
      entry.data = result.data;
      entry.fetchedAt = Date.now();
      sync();
    }).catch(() => {
      if (entry.reqGen !== reqGen) return;
      entry.pending = false;
      if (!isCurrent()) return;
      entry.retryAt = Date.now() + 5000;
      clearRetry();
      retryTimer = setTimeout(() => {
        retryTimer = null;
        if (sessionToken() === token && dashGen === gen && currentRoute() === '/dashboard') {
          // A retry is not a lifecycle edge: it must not supersede a
          // request a normal sync started in the meantime.
          loadInfo(token, true, false);
        }
      }, 5000);
    });
  }

  // Drawer focus management: focus moves into the dialog on open,
  // Tab is trapped inside the panel, Escape closes, and focus returns to
  // the element that opened the drawer.
  let drawerLastFocus = null;

  // if focus escapes the drawer (async SPA rendering, a
  // background component grabbing focus, ...), pull it back inside.
  function drawerFocusIn(event) {
    if (!drawer || drawer.contains(event.target)) return;
    const closeBtn = drawer.querySelector('.suzu-home-close');
    if (closeBtn) closeBtn.focus();
  }

  function drawerKeydown(event) {
    if (!drawer) return;
    if (event.key === 'Escape') {
      event.preventDefault();
      event.stopPropagation();
      closeDrawer();
      return;
    }
    if (event.key !== 'Tab') return;
    const focusable = Array.from(drawer.querySelectorAll(
      'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])'))
      .filter(el => !el.disabled && el.getClientRects().length > 0);
    if (!focusable.length) return;
    const first = focusable[0];
    const last = focusable[focusable.length - 1];
    if (event.shiftKey && document.activeElement === first) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault();
      first.focus();
    }
  }

  // Android coexistence with the subscription-reset extension: a
  // legacy account that still owes the subscription-token migration
  // must keep the native step-3 behaviour — the migration guide is
  // swapped into the import list by the subscription-reset extension when the panel opens.
  // States: 'needed' and 'unknown' (not yet loaded, loading, or failed)
  // both preserve the native behaviour; only a server-confirmed
  // 'not_needed' applies the Android step-3 rules. Failures are NOT
  // cached as not_needed: they back off 5s and may be retried. The
  // server fact is refreshed on dashboard entry and when it goes stale
  // (MIG_TTL_MS), so a completed migration is picked up without ever
  // inferring completion from frontend clicks. The state is only
  // exposed by /user/getSubscribe (not /user/info).
  const MIG_TTL_MS = 30000;

  function loadMigration(token, force, supersede) {
    if (platform !== 'android' || !token) return;
    const cached = migByToken.get(token);
    if (cached && cached.pending && !supersede) return;
    if (cached && !force) {
      if ('needed' in cached && Date.now() - cached.fetchedAt < MIG_TTL_MS) return;
      if (cached.retryAt && Date.now() < cached.retryAt) return;
    }
    const entry = cached && 'needed' in cached ? cached : {};
    entry.reqGen = (entry.reqGen || 0) + 1;
    const reqGen = entry.reqGen;
    const gen = dashGen;
    entry.pending = true;
    delete entry.retryAt;
    migByToken.set(token, entry);
    const isCurrent = () => migByToken.get(token) === entry && sessionToken() === token &&
      entry.reqGen === reqGen && dashGen === gen;
    api('/user/getSubscribe').then(result => {
      if (entry.reqGen !== reqGen) return;
      entry.pending = false;
      const mig = result.data && result.data.token_migration;
      if (!mig || typeof mig.needed !== 'boolean') throw new Error('Missing migration state');
      if (!isCurrent()) return;
      entry.needed = mig.needed;
      entry.fetchedAt = Date.now();
      entry.okGen = gen;
      entry.failed = false;
      sync();
    }).catch(() => {
      if (entry.reqGen !== reqGen) return;
      entry.pending = false;
      if (!isCurrent()) return;
      // a failed refresh marks the entry failed; migState then
      // reports 'unknown' instead of trusting a stale cached value.
      entry.failed = true;
      entry.retryAt = Date.now() + 5000;
      // reflect the failure on the page immediately — the
      // internal state must not diverge from what is displayed while
      // waiting for an unrelated DOM mutation. The retryAt above
      // keeps this sync from immediately re-issuing the query.
      sync();
    });
  }

  function migState(token) {
    if (platform !== 'android') return 'not_needed';
    const entry = migByToken.get(token);
    if (!entry || !('needed' in entry)) return 'unknown';
    // strict three-state semantics as frozen — a request in
    // flight or a failed latest attempt is 'unknown', and a cached
    // value only governs when it is the success of the current
    // dashboard lifecycle. The native step-3 behaviour is the safe
    // default in every other case.
    if (entry.failed || entry.pending) return 'unknown';
    if (entry.okGen !== dashGen) return 'unknown';
    return entry.needed ? 'needed' : 'not_needed';
  }

  function closeDrawer() {
    requestId++;
    document.removeEventListener('keydown', drawerKeydown, true);
    document.removeEventListener('focusin', drawerFocusIn, true);
    if (drawer) drawer.remove();
    drawer = null;
    if (drawerLastFocus && document.contains(drawerLastFocus)) drawerLastFocus.focus();
    drawerLastFocus = null;
  }

  function openDrawer(title) {
    closeDrawer();
    drawerLastFocus = document.activeElement;
    drawer = document.createElement('div');
    drawer.id = 'suzu-home-drawer';
    drawer.className = 'suzu-home-drawer';
    drawer.innerHTML = '<div class="suzu-home-mask"></div>' +
      '<section class="suzu-home-panel" role="dialog" aria-modal="true" aria-labelledby="suzu-home-title">' +
      '<header class="suzu-home-header"><h2 id="suzu-home-title"></h2>' +
      '<button class="suzu-home-close" type="button" aria-label="关闭">×</button></header>' +
      '<div class="suzu-home-content"></div></section>';
    drawer.querySelector('#suzu-home-title').textContent = title;
    drawer.querySelector('.suzu-home-close').addEventListener('click', closeDrawer);
    drawer.querySelector('.suzu-home-mask').addEventListener('click', closeDrawer);
    document.body.append(drawer);
    document.addEventListener('keydown', drawerKeydown, true);
    document.addEventListener('focusin', drawerFocusIn, true);
    drawer.querySelector('.suzu-home-close').focus();
    return drawer.querySelector('.suzu-home-content');
  }

  // Step 2 download drawer (deploy-window step 12, 2026-12-17 ruling):
  // one unified right-side drawer for every platform, reusing the
  // desktop drawer's form — explanatory note, the platform's own
  // download button(s), the post-install guide and the tutorial
  // button where a tutorial exists. The drawer only ever contains
  // the visitor's own platform: Android gets only the APK button,
  // Windows only the exe button, macOS both dmg builds (same system,
  // two architectures), and iOS — which has no install package —
  // gets only the tutorial guidance and no download item at all.
  // (The pre-step-12 iOS drawer listed third-party apps and an
  // external purchase site; that cross-app choice is removed, the
  // in-site iOS tutorial 'iPhone 使用方法' is the guidance kept.)
  function showDownloadDrawer(target) {
    const content = openDrawer('下载软件');
    const note = document.createElement('p');
    if (target === 'windows' || target === 'macos') {
      note.textContent = '桌面客户端采用开源软件 Clash Verge Rev 官方版（第三方软件，非本站开发），本站提供官方安装包镜像。';
    } else if (target === 'android') {
      note.textContent = '安卓客户端为本站 SuzuProxy 应用。';
    } else {
      note.textContent = 'iOS 暂无本站安装包，请按教程使用。';
    }
    content.append(note);
    for (const choice of platformChoices(target)) {
      const link = document.createElement('a');
      link.className = 'suzu-dl-btn';
      link.href = choice.url;
      link.setAttribute('download', '');
      link.textContent = choice.label + '（点击下载）';
      content.append(link);
    }
    if (target === 'windows' || target === 'macos') {
      const guide = document.createElement('p');
      guide.textContent = '安装完成后：回到仪表盘「第三步：导入订阅」按提示导入，或复制订阅链接后在 Clash Verge Rev 的「订阅」页粘贴导入，然后在「代理」页选择节点即可连接。';
      content.append(guide);
    } else if (target === 'android') {
      const guide = document.createElement('p');
      guide.textContent = '安装完成后：打开 SuzuProxy 登录即可使用。';
      content.append(guide);
    }
    if (tutorialTitles[target]) {
      const tutorialBtn = document.createElement('button');
      tutorialBtn.type = 'button';
      tutorialBtn.className = 'suzu-dl-btn';
      tutorialBtn.textContent = '查看图文教程';
      tutorialBtn.addEventListener('click', () => showTutorial(tutorialTitles[target]));
      content.append(tutorialBtn);
    }
  }

  async function showTutorial(title) {
    const content = openDrawer(title);
    const request = requestId;
    const token = authHeader;
    const isCurrent = () =>
      request === requestId && token === sessionToken() && currentRoute() === '/dashboard';
    try {
      const list = await api('/user/knowledge/fetch?language=zh-CN');
      if (!isCurrent()) return;
      const groups = list.data && typeof list.data === 'object' ? Object.values(list.data) : [];
      const article = groups.flat().find(item => item && item.title === title) ||
        (Array.isArray(list.data) ? list.data.find(item => item && item.title === title) : null);
      if (!article || !article.id) throw new Error('Missing article');
      const result = await api('/user/knowledge/fetch?id=' + encodeURIComponent(article.id) + '&language=zh-CN');
      if (!isCurrent()) return;
      if (!result.data || typeof result.data.body !== 'string') throw new Error('Missing article body');
      drawer.querySelector('#suzu-home-title').textContent = result.data.title || title;
      content.innerHTML = renderMarkdownLite(result.data.body);
    } catch (e) {
      if (!isCurrent()) return;
      closeDrawer();
      location.hash = '#/knowledge';
    }
  }

  let step2Poll = null;

  function clearStep2Poll() {
    if (step2Poll != null) clearInterval(step2Poll);
    step2Poll = null;
  }

  function doStep2() {
    if (platform === 'windows' || platform === 'macos' || platform === 'android' || platform === 'ios') {
      showDownloadDrawer(platform);
    } else {
      // Unsupported platforms keep the SPA's native fallback —
      // go to the knowledge page and jump to the download category,
      // mirroring the stock handler's behaviour. The poll is bound
      // to this navigation: it dies when the user leaves the
      // knowledge page or the dashboard lifecycle ends, so a stale
      // timer can never call another page's same-named jump helper.
      location.hash = '#/knowledge';
      clearStep2Poll();
      let tries = 0;
      step2Poll = setInterval(() => {
        if (currentRoute() !== '/knowledge') {
          clearStep2Poll();
        } else if (typeof window.jump === 'function') {
          clearStep2Poll();
          window.jump(2);
        } else if (++tries > 50) {
          clearStep2Poll();
        }
      }, 120);
    }
  }

  // The SPA's step-2 click handler calls window.suzuOpenDownload when it
  // exists (stock fallback navigates to the knowledge page). Defining it
  // gives the per-platform download behaviour through the app's own hook;
  // the capture-phase interceptor below covers the same action if the row
  // click reaches us first (both paths are mutually exclusive per click).
  window.suzuOpenDownload = function () {
    if (currentRoute() !== '/dashboard') return;
    doStep2();
  };

  // Click interception is anchored to the real steps card only
  // a step is resolved exclusively through findSteps() — the
  // four rows of the actual steps container — plus a contains() check
  // on the clicked node. Text elsewhere on the page that merely
  // mentions a step title can never trigger a step action. Clicks
  // inside our own drawer are ignored as well.
  function handleClick(event) {
    if (currentRoute() !== '/dashboard') return;
    if (!event.target || !event.target.closest) return;
    if (drawer && drawer.contains(event.target)) return;
    const match = findSteps();
    if (!match) return;
    const steps = match.steps;
    const inRow = index => steps[index].row.contains(event.target);
    // Gate on the choices actually offered for this platform, not a
    // single DOWNLOADS key: macOS may only have the Intel build
    // configured, and platformChoices still yields a drawer then.
    const download = inRow(1) && platform !== 'ios' && platformChoices(platform).length > 0;
    const iosDownload = inRow(1) && platform === 'ios';
    const androidImport = inRow(2) && platform === 'android' && migState(authHeader) === 'not_needed';
    const tutorial = inRow(3) && Boolean(tutorialTitles[platform]);
    if (!download && !iosDownload && !androidImport && !tutorial) return;

    event.preventDefault();
    event.stopPropagation();
    if (download || iosDownload) doStep2();
    else if (androidImport) showAndroidImportHint();
    else if (tutorial) showTutorial(tutorialTitles[platform]);
  }

  function showAndroidImportHint() {
    const content = openDrawer('导入订阅');
    const note = document.createElement('p');
    note.textContent = '在软件中登录本站账号即可使用：打开安卓客户端，使用本站账号登录后订阅会自动导入。';
    content.append(note);
  }

  let onDashboard = false;

  function sync() {
    const token = sessionToken();
    // a token change is a lifecycle edge just like a
    // dashboard entry — it must force a refresh of the new identity,
    // never reuse the target token's cache from a previous lifecycle
    // or sit behind its stale pending request.
    const tokenChanged = token !== authHeader;
    if (tokenChanged) {
      authHeader = token;
      dashGen++;
      clearRetry();
      clearStep2Poll();
      // Per-token caches must not outlive the identity that produced
      // them: a previous account's info/migration entries (keyed by
      // its token) would otherwise sit in memory for the whole page
      // lifetime and stay readable to any same-page script.
      infoByToken.clear();
      migByToken.clear();
      removeTrial();
      closeDrawer();
    }
    if (currentRoute() !== '/dashboard') {
      // Leaving ends the dashboard lifecycle: in-flight
      // completions from this generation are discarded wholesale.
      if (onDashboard) dashGen++;
      onDashboard = false;
      restore();
      clearRetry();
      clearStep2Poll();
      removeTrial();
      if (drawer) closeDrawer();
      return;
    }
    // re-entering the dashboard forces one refresh; the TTL
    // remains the in-stay policy. The same edge refreshes the Android
    // migration fact. Entering also opens a new lifecycle
    // generation, and a forced load supersedes any in-flight request
    // from the previous generation.
    const entering = !onDashboard;
    if (entering) dashGen++;
    onDashboard = true;
    const forceRefresh = entering || tokenChanged;
    if (token) loadInfo(token, forceRefresh, forceRefresh);
    if (token) loadMigration(token, forceRefresh, forceRefresh);

    const match = findSteps();
    if (!match) {
      restore();
      removeTrial();
      return;
    }
    const { steps, cardTitle } = match;
    const mig = migState(token) !== 'not_needed';
    const keep = [steps[3].label];
    if (cardTitle) keep.push(cardTitle);
    if (platform === 'android') {
      keep.push(steps[3].row);
      if (!mig) {
        keep.push(steps[2].label);
        if (steps[2].subtitle) keep.push(steps[2].subtitle);
      }
    }
    restore(keep);
    if (cardTitle) setText(cardTitle, cardTitleReplacement);
    if (platform === 'android') {
      if (!mig) {
        setText(steps[2].label, androidTitle);
        if (steps[2].subtitle) {
          setText(steps[2].subtitle, '');
          steps[2].subtitle.classList.add(hiddenSubtitle);
        }
      }
      // Re-track on node identity, not first capture only: when the
      // SPA re-renders the step card, steps[3].row is a fresh node
      // and the detached old row must not keep the hidden state.
      if (hiddenRow !== steps[3].row) {
        if (hiddenRow && hiddenRow.isConnected) hiddenRow.style.display = hiddenDisplay;
        hiddenRow = steps[3].row;
        hiddenDisplay = hiddenRow.style.display;
      }
      if (hiddenRow.style.display !== 'none') hiddenRow.style.display = 'none';
    } else {
      setText(steps[3].label, tutorialLabel);
    }
    const entry = infoByToken.get(token);
    showTrial(steps[0].row, entry && entry.data);
  }

  let syncScheduled = false;

  function scheduleSync() {
    // Coalesce mutation bursts: sync() rescans the whole document,
    // and its own text rewrites feed back into characterData
    // observations, so an unthrottled observer rescans per mutation.
    if (syncScheduled) return;
    syncScheduled = true;
    const run = () => {
      syncScheduled = false;
      try { sync(); } catch (e) { /* observer-driven sync must never break the host page */ }
    };
    if (typeof queueMicrotask === 'function') queueMicrotask(run);
    else setTimeout(run, 0);
  }

  function start() {
    new MutationObserver(scheduleSync).observe(document.body, { childList: true, subtree: true, characterData: true });
    document.addEventListener('click', handleClick, true);
    window.addEventListener('hashchange', sync);
    window.addEventListener('popstate', sync);
    window.addEventListener('storage', sync);
    sync();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
  else start();
})();
