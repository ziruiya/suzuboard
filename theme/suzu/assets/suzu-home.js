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
  // R1-A1 (guide revamp, PLAN 1.1 / Dot M8): the ONLY way drawer,
  // step-4 and knowledge-page entries find a tutorial is this
  // stable platform -> article_id map. Titles and categories are
  // display data owned by the content batch (R1-B) and may change
  // at any time; entries must never look articles up by title.
  const PLATFORM_ARTICLES = { windows: 3, macos: 6, android: 7, ios: 8 };
  const ARTICLE_FIRST_USE = 2;
  const ARTICLE_TERMS = 5;
  const PLATFORM_ORDER = ['windows', 'macos', 'android', 'ios'];
  const PLATFORM_LABELS = { windows: 'Windows', macos: 'Mac', android: '安卓', ios: 'iPhone' };

  function articleIdForPlatform(target) {
    return Object.prototype.hasOwnProperty.call(PLATFORM_ARTICLES, target)
      ? PLATFORM_ARTICLES[target] : null;
  }

  // ---- QR encoder (byte mode, EC level M, versions 1-10) ----
  // Used only for the drawer's "read this tutorial on your phone"
  // code; the encoded URL is the knowledge page address and never
  // carries subscription or account data. Self-contained: no
  // third-party QR service is contacted.
  const QR_EC_M = [
    null,
    { ec: 10, groups: [[1, 16]], align: [], rem: 0 },
    { ec: 16, groups: [[1, 28]], align: [6, 18], rem: 7 },
    { ec: 26, groups: [[1, 44]], align: [6, 22], rem: 7 },
    { ec: 18, groups: [[2, 32]], align: [6, 26], rem: 7 },
    { ec: 24, groups: [[2, 43]], align: [6, 30], rem: 7 },
    { ec: 16, groups: [[4, 27]], align: [6, 34], rem: 7 },
    { ec: 18, groups: [[4, 31]], align: [6, 22, 38], rem: 0 },
    { ec: 22, groups: [[2, 38], [2, 39]], align: [6, 24, 42], rem: 0 },
    { ec: 22, groups: [[3, 36], [2, 37]], align: [6, 26, 46], rem: 0 },
    { ec: 26, groups: [[4, 43], [1, 44]], align: [6, 28, 50], rem: 0 }
  ];
  const QR_GF_EXP = new Array(512);
  const QR_GF_LOG = new Array(256);
  (function () {
    let x = 1;
    for (let i = 0; i < 255; i++) {
      QR_GF_EXP[i] = x;
      QR_GF_LOG[x] = i;
      x <<= 1;
      if (x & 0x100) x ^= 0x11d;
    }
    for (let i = 255; i < 512; i++) QR_GF_EXP[i] = QR_GF_EXP[i - 255];
  })();

  function qrGfMul(a, b) {
    return a && b ? QR_GF_EXP[QR_GF_LOG[a] + QR_GF_LOG[b]] : 0;
  }

  function qrRsDivisor(degree) {
    const result = new Array(degree).fill(0);
    result[degree - 1] = 1;
    let root = 1;
    for (let i = 0; i < degree; i++) {
      for (let j = 0; j < result.length; j++) {
        result[j] = qrGfMul(result[j], root);
        if (j + 1 < result.length) result[j] ^= result[j + 1];
      }
      root = qrGfMul(root, 0x02);
    }
    return result;
  }

  function qrRsRemainder(data, degree) {
    const divisor = qrRsDivisor(degree);
    const result = new Array(degree).fill(0);
    for (const byte of data) {
      const factor = byte ^ result.shift();
      result.push(0);
      for (let i = 0; i < degree; i++) {
        result[i] ^= qrGfMul(divisor[i], factor);
      }
    }
    return result;
  }

  function qrUtf8Bytes(text) {
    const bytes = [];
    for (let i = 0; i < text.length; i++) {
      let code = text.charCodeAt(i);
      if (code < 0x80) {
        bytes.push(code);
      } else if (code < 0x800) {
        bytes.push(0xc0 | (code >> 6), 0x80 | (code & 0x3f));
      } else if (code >= 0xd800 && code <= 0xdbff && i + 1 < text.length &&
                 text.charCodeAt(i + 1) >= 0xdc00 && text.charCodeAt(i + 1) <= 0xdfff) {
        code = 0x10000 + ((code - 0xd800) << 10) + (text.charCodeAt(++i) - 0xdc00);
        bytes.push(0xf0 | (code >> 18), 0x80 | ((code >> 12) & 0x3f),
          0x80 | ((code >> 6) & 0x3f), 0x80 | (code & 0x3f));
      } else {
        bytes.push(0xe0 | (code >> 12), 0x80 | ((code >> 6) & 0x3f), 0x80 | (code & 0x3f));
      }
    }
    return bytes;
  }

  // Returns { size, modules } (modules[row][col] booleans, no quiet
  // zone) or null when the text fits no supported version.
  function qrMatrix(text) {
    const data = qrUtf8Bytes(String(text == null ? '' : text));
    let version = 0;
    let spec = null;
    let dataCwTotal = 0;
    for (let v = 1; v <= 10; v++) {
      const candidate = QR_EC_M[v];
      const total = candidate.groups.reduce((sum, g) => sum + g[0] * g[1], 0);
      const countBits = v <= 9 ? 8 : 16;
      if (4 + countBits + data.length * 8 <= total * 8) {
        version = v;
        spec = candidate;
        dataCwTotal = total;
        break;
      }
    }
    if (!spec) return null;

    const bits = [];
    const pushBits = (value, length) => {
      for (let i = length - 1; i >= 0; i--) bits.push((value >>> i) & 1);
    };
    pushBits(0x4, 4);
    pushBits(data.length, version <= 9 ? 8 : 16);
    for (const byte of data) pushBits(byte, 8);
    const capacity = dataCwTotal * 8;
    pushBits(0, Math.min(4, capacity - bits.length));
    while (bits.length % 8) bits.push(0);
    const dataCw = [];
    for (let i = 0; i < bits.length; i += 8) {
      let byte = 0;
      for (let j = 0; j < 8; j++) byte = (byte << 1) | bits[i + j];
      dataCw.push(byte);
    }
    for (let pad = 0xec; dataCw.length < dataCwTotal; pad = pad === 0xec ? 0x11 : 0xec) {
      dataCw.push(pad);
    }

    const blocks = [];
    let offset = 0;
    for (const [count, dcw] of spec.groups) {
      for (let i = 0; i < count; i++) {
        const blockData = dataCw.slice(offset, offset + dcw);
        offset += dcw;
        blocks.push({ data: blockData, ec: qrRsRemainder(blockData, spec.ec) });
      }
    }
    const codewords = [];
    const maxData = Math.max(...blocks.map(b => b.data.length));
    for (let i = 0; i < maxData; i++) {
      for (const block of blocks) if (i < block.data.length) codewords.push(block.data[i]);
    }
    for (let i = 0; i < spec.ec; i++) {
      for (const block of blocks) codewords.push(block.ec[i]);
    }
    const allBits = [];
    for (const byte of codewords) pushBitsInto(allBits, byte, 8);
    function pushBitsInto(arr, value, length) {
      for (let i = length - 1; i >= 0; i--) arr.push((value >>> i) & 1);
    }
    for (let i = 0; i < spec.rem; i++) allBits.push(0);

    const size = version * 4 + 17;
    const modules = Array.from({ length: size }, () => new Array(size).fill(false));
    const reserved = Array.from({ length: size }, () => new Array(size).fill(false));
    const setFunction = (row, col, dark) => {
      if (row >= 0 && row < size && col >= 0 && col < size) {
        modules[row][col] = Boolean(dark);
        reserved[row][col] = true;
      }
    };

    const finder = (top, left) => {
      for (let r = -1; r <= 7; r++) {
        for (let c = -1; c <= 7; c++) {
          const dark = (c >= 0 && c <= 6 && (r === 0 || r === 6)) ||
            (r >= 0 && r <= 6 && (c === 0 || c === 6)) ||
            (r >= 2 && r <= 4 && c >= 2 && c <= 4);
          setFunction(top + r, left + c, dark);
        }
      }
    };
    finder(0, 0);
    finder(0, size - 7);
    finder(size - 7, 0);
    for (let i = 8; i < size - 8; i++) {
      setFunction(6, i, i % 2 === 0);
      setFunction(i, 6, i % 2 === 0);
    }
    for (const row of spec.align) {
      for (const col of spec.align) {
        const overlapsFinder = (row <= 8 && col <= 8) || (row <= 8 && col >= size - 9) ||
          (row >= size - 9 && col <= 8);
        if (overlapsFinder) continue;
        for (let r = -2; r <= 2; r++) {
          for (let c = -2; c <= 2; c++) {
            setFunction(row + r, col + c, Math.max(Math.abs(r), Math.abs(c)) !== 1);
          }
        }
      }
    }
    setFunction(size - 8, 8, true);
    const reserveFormat = (row, col) => { reserved[row][col] = true; };
    for (let i = 0; i <= 5; i++) reserveFormat(i, 8);
    reserveFormat(7, 8);
    reserveFormat(8, 8);
    reserveFormat(8, 7);
    for (let i = 9; i < 15; i++) reserveFormat(8, 14 - i);
    for (let i = 0; i < 8; i++) reserveFormat(8, size - 1 - i);
    for (let i = 8; i < 15; i++) reserveFormat(size - 15 + i, 8);
    if (version >= 7) {
      let rem = version;
      for (let i = 0; i < 6; i++) rem = (rem << 1) ^ ((rem >>> 11) & 1 ? 0x1f25 : 0);
      const bitsVersion = (version << 12) | (rem & 0xfff);
      for (let i = 0; i < 18; i++) {
        const dark = (bitsVersion >>> i) & 1;
        setFunction(Math.floor(i / 3), size - 11 + (i % 3), dark);
        setFunction(size - 11 + (i % 3), Math.floor(i / 3), dark);
      }
    }

    const drawFormat = (mask) => {
      const dataBits = mask;
      let rem = dataBits;
      for (let i = 0; i < 10; i++) rem = (rem << 1) ^ ((rem >>> 9) & 1 ? 0x537 : 0);
      const format = ((dataBits << 10) | (rem & 0x3ff)) ^ 0x5412;
      const bit = i => ((format >>> i) & 1) === 1;
      for (let i = 0; i <= 5; i++) modules[i][8] = bit(i);
      modules[7][8] = bit(6);
      modules[8][8] = bit(7);
      modules[8][7] = bit(8);
      for (let i = 9; i < 15; i++) modules[8][14 - i] = bit(i);
      for (let i = 0; i < 8; i++) modules[8][size - 1 - i] = bit(i);
      for (let i = 8; i < 15; i++) modules[size - 15 + i][8] = bit(i);
      modules[size - 8][8] = true;
    };

    const maskApplies = (mask, row, col) => {
      switch (mask) {
        case 0: return (row + col) % 2 === 0;
        case 1: return row % 2 === 0;
        case 2: return col % 3 === 0;
        case 3: return (row + col) % 3 === 0;
        case 4: return (Math.floor(row / 2) + Math.floor(col / 3)) % 2 === 0;
        case 5: return ((row * col) % 2) + ((row * col) % 3) === 0;
        case 6: return (((row * col) % 2) + ((row * col) % 3)) % 2 === 0;
        default: return (((row + col) % 2) + ((row * col) % 3)) % 2 === 0;
      }
    };

    const placeData = (mask) => {
      let bitIndex = 0;
      for (let right = size - 1; right >= 1; right -= 2) {
        if (right === 6) right = 5;
        for (let vert = 0; vert < size; vert++) {
          for (let j = 0; j < 2; j++) {
            const col = right - j;
            const upward = ((right + 1) & 2) === 0;
            const row = upward ? size - 1 - vert : vert;
            if (reserved[row][col]) continue;
            let dark = bitIndex < allBits.length ? allBits[bitIndex] === 1 : false;
            if (maskApplies(mask, row, col)) dark = !dark;
            modules[row][col] = dark;
            bitIndex++;
          }
        }
      }
    };

    const penalty = (grid) => {
      let score = 0;
      const runPenalty = (line) => {
        let total = 0;
        let runColor = line[0];
        let runLength = 1;
        for (let i = 1; i < line.length; i++) {
          if (line[i] === runColor) {
            runLength++;
          } else {
            if (runLength >= 5) total += 3 + runLength - 5;
            runColor = line[i];
            runLength = 1;
          }
        }
        if (runLength >= 5) total += 3 + runLength - 5;
        return total;
      };
      for (let i = 0; i < size; i++) {
        score += runPenalty(grid[i]);
        score += runPenalty(grid.map(row => row[i]));
      }
      for (let r = 0; r < size - 1; r++) {
        for (let c = 0; c < size - 1; c++) {
          const color = grid[r][c];
          if (grid[r][c + 1] === color && grid[r + 1][c] === color && grid[r + 1][c + 1] === color) {
            score += 3;
          }
        }
      }
      const patternPenalty = (line) => {
        const bitsLine = line.map(v => (v ? 1 : 0)).join('');
        let total = 0;
        for (let i = 0; i + 11 <= bitsLine.length; i++) {
          const window = bitsLine.slice(i, i + 11);
          if (window === '10111010000' || window === '00001011101') total += 40;
        }
        return total;
      };
      for (let i = 0; i < size; i++) {
        score += patternPenalty(grid[i]);
        score += patternPenalty(grid.map(row => row[i]));
      }
      let darkCount = 0;
      for (const row of grid) for (const cell of row) if (cell) darkCount++;
      const percent = (darkCount * 100) / (size * size);
      const lower = Math.floor(Math.abs(percent - 50) / 5);
      const upper = Math.ceil(Math.abs(percent - 50) / 5);
      score += Math.min(lower, upper) * 10;
      return score;
    };

    let best = null;
    for (let mask = 0; mask < 8; mask++) {
      placeData(mask);
      drawFormat(mask);
      const score = penalty(modules);
      if (!best || score < best.score) {
        best = { score, grid: modules.map(row => row.slice()) };
      }
    }
    return { size, modules: best.grid };
  }

  // The knowledge page address a phone should open to read the
  // tutorials: same origin and path as the panel, hash route only.
  // It carries no subscription link, token or account data.
  function knowledgeUrl(origin, pathname) {
    return String(origin || '') + String(pathname || '/') + '#/knowledge';
  }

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

  // R1-A2 (guide revamp, PLAN 4.2): the six entitlement states the
  // dashboard first screen / step 1 / countdown line render by.
  // trialState() above stays as the legacy narrow helper (its shape
  // is pinned by older tests); entitlementState is the robust
  // classifier used by the UI. It never decides from the
  // created_at+2h heuristic alone - it combines plan_id, expired_at
  // and the traffic fields (u / d / transfer_enable):
  //
  //   loadFailed (info request failed, nothing cached) -> 'error' (6)
  //   info missing / no usable created_at              -> 'pending'
  //   plan_id null (registered, no plan ever granted)  -> 'ungranted' (1)
  //   plan present, no expiry (lifetime)               -> 'paid' (5)
  //   plan present, expired_at > now:
  //     trial-shaped (0 < expired_at-created_at <= 2h + 5min slack):
  //       traffic known and u+d >= transfer_enable     -> 'exhausted' (3)
  //       otherwise                                      -> 'trial' (2)
  //     not trial-shaped                               -> 'paid' (5)
  //   plan present, expired_at <= now:
  //     trial-shaped                                   -> 'ended' (4, trial:true)
  //     not trial-shaped                               -> 'ended' (4, trial:false)
  //
  // 'error' must NEVER be presented as "no plan / buy a plan"
  // (PLAN 4.2 state 6); the render layer owns that wording rule.
  const TRIAL_WINDOW_SLACK_SEC = 300;

  function entitlementState(info, nowSec, loadFailed) {
    if (loadFailed) return { kind: 'error' };
    if (!info || typeof info !== 'object') return { kind: 'pending' };
    const created = Number(info.created_at);
    if (!Number.isFinite(created)) return { kind: 'pending' };
    if (info.plan_id == null) return { kind: 'ungranted' };
    const expires = info.expired_at == null ? NaN : Number(info.expired_at);
    const used = Number(info.u) + Number(info.d);
    const quota = Number(info.transfer_enable);
    const trafficKnown = Number.isFinite(used) && Number.isFinite(quota) && quota > 0;
    const exhausted = trafficKnown && used >= quota;
    if (!Number.isFinite(expires)) return { kind: 'paid', remain: null, exhausted };
    const trialShaped = expires > created && (expires - created) <= TRY_HOURS * 3600 + TRIAL_WINDOW_SLACK_SEC;
    if (nowSec < expires) {
      if (trialShaped) {
        return exhausted
          ? { kind: 'exhausted', remain: expires - nowSec }
          : { kind: 'trial', remain: expires - nowSec };
      }
      return { kind: 'paid', remain: expires - nowSec, exhausted };
    }
    return { kind: 'ended', trial: trialShaped };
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
    module.exports = { detectPlatform, trialState, fmtRemain, entitlementState, DOWNLOADS, platformChoices, manualMacChoices, renderMarkdownLite, isSafeUrl, PLATFORM_ARTICLES, ARTICLE_FIRST_USE, ARTICLE_TERMS, articleIdForPlatform, qrMatrix, knowledgeUrl };
  }
  if (typeof window === 'undefined' || !window.fetch || window.__suzuHome) return;
  window.__suzuHome = true;

  const origFetch = window.fetch.bind(window);
  const tokenKey = 'VUE_NAIVE_ACCESS_TOKEN';
  const platform = detectPlatform(navigator.userAgent, navigator.maxTouchPoints);
  const infoByToken = new Map();
  const migByToken = new Map();
  // R1-A1: tutorial lookup is by PLATFORM_ARTICLES (stable IDs);
  // the former title-based tutorial map is gone on purpose.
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
  const tutorialLabel = '查看本设备安装教程';
  const cardTitleText = '捷径';
  const cardTitleReplacement = '请按下列步骤完成安装';
  const hiddenSubtitle = 'suzu-home-hidden-subtitle';

  let authHeader;
  let trialLine;
  let trialCount;
  let timer;
  // R1-A2: first-screen CTA bar + entitlement render cache. The
  // render key is kind+platform(+trial flag): while it is unchanged
  // sync() only re-seats the elements, and the 1s timer only touches
  // the remaining-time text nodes.
  let ctaBar;
  let entKey = null;
  let entInfo = null;
  let drawer;
  let requestId = 0;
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
    return { steps, cardTitle: cardTitle || null, container };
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
    if (ctaBar) ctaBar.remove();
    ctaBar = null;
    entKey = null;
    entInfo = null;
  }

  // --- R1-A2 entitlement rendering (PLAN 4.1 / 4.2 / 4.3) ---
  // One countdown/entitlement line under step 1 and one first-screen
  // CTA bar above the steps card, both driven by entitlementState().
  // Tutorial entries go through the A1 stable ID map
  // (articleIdForPlatform); the support entry opens the FAQ article
  // (id=4) because the ticket UI is removed site-wide
  // (suzu-noticket.js) - there is no ticket page to link to.
  const ARTICLE_FAQ = 4;
  const PLAN_ROUTE = '#/plan';

  function entTutorialButton(label) {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'suzu-ent-link';
    btn.textContent = label;
    btn.addEventListener('click', () => {
      const id = articleIdForPlatform(platform);
      if (id != null) showTutorial(id);
      else location.hash = '#/knowledge';
    });
    return btn;
  }

  function entFaqButton(label) {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'suzu-ent-link';
    btn.textContent = label;
    btn.addEventListener('click', () => showTutorial(ARTICLE_FAQ));
    return btn;
  }

  function entPlanLink(label) {
    const link = document.createElement('a');
    link.className = 'suzu-ent-link';
    link.href = PLAN_ROUTE;
    link.textContent = label;
    return link;
  }

  function entRetryButton() {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'suzu-ent-link';
    btn.textContent = '重试';
    btn.addEventListener('click', () => {
      const token = sessionToken();
      if (token) loadInfo(token, true, true);
    });
    return btn;
  }

  function entText(text) {
    const span = document.createElement('span');
    span.textContent = text;
    return span;
  }

  function buildEntitlement(state) {
    trialLine = document.createElement('div');
    trialLine.id = 'suzu-trial-line';
    trialLine.className = 'suzu-trial-line';
    trialCount = document.createElement('span');
    trialCount.className = 'suzu-trial-count';
    ctaBar = document.createElement('div');
    ctaBar.id = 'suzu-cta-bar';
    ctaBar.className = 'suzu-cta-bar';
    const platformName = PLATFORM_LABELS[platform] || '当前设备';
    const startBtn = document.createElement('button');
    startBtn.type = 'button';
    startBtn.className = 'suzu-cta-btn';
    startBtn.textContent = '开始安装（' + platformName + '）';
    startBtn.addEventListener('click', () => doStep2());
    if (state.kind === 'trial') {
      // PLAN 4.3 active line + PLAN 4.1 trial first screen.
      trialLine.append(entText('试用剩余 '), trialCount, entText('｜还没连接？'), entTutorialButton('查看本设备教程'));
      const ctaCount = document.createElement('span');
      ctaCount.className = 'suzu-trial-count';
      ctaBar.append(entText('试用已开通，先把设备连接起来'), entText('试用剩余 '), ctaCount, startBtn);
      ctaBar.dataset.countMirror = '1';
    } else if (state.kind === 'exhausted') {
      trialLine.append(entText('试用剩余 '), trialCount, entText('｜流量已用尽'), entTutorialButton('查看本设备教程'), entPlanLink('选择套餐'));
      ctaBar.append(entText('试用流量已用尽，选择套餐后可继续使用'), entPlanLink('选择套餐'), entTutorialButton('查看本设备教程'));
    } else if (state.kind === 'ended') {
      trialLine.classList.add('suzu-trial-ended');
      trialLine.append(entText(state.trial ? '试用已结束' : '套餐已到期'), entText('｜'), entTutorialButton('查看安装教程'), entText('｜'), entPlanLink('选择套餐'));
      ctaBar.append(entText(state.trial ? '试用已结束，教程仍可查看' : '套餐已到期，教程仍可查看'), entTutorialButton('查看安装教程'), entPlanLink('选择套餐'));
    } else if (state.kind === 'paid') {
      trialLine.append(entText('套餐有效'), entText('｜'), entTutorialButton('查看本设备教程'));
      ctaBar.append(entText('开始安装'), entText('当前设备：' + platformName), startBtn);
    } else if (state.kind === 'ungranted') {
      trialLine.append(entText('试用权益待确认'), entText('｜'), entFaqButton('查看常见问题'));
      ctaBar.append(entText('试用权益待确认'), entText('可先查看教程，权益确认后即可开始安装'), entTutorialButton('查看本设备教程'), entFaqButton('查看常见问题'));
    } else if (state.kind === 'error') {
      // PLAN 4.2 state 6: never render as unpurchased / buy-a-plan.
      trialLine.append(entText('暂时无法确认权益状态'), entText('｜'), entRetryButton());
      ctaBar.append(entText('暂时无法确认权益状态'), entRetryButton(), entTutorialButton('查看本设备教程'));
    }
  }

  function updateEntCounts() {
    if (!entInfo) { stopTimer(); return; }
    const state = entitlementState(entInfo, Math.floor(Date.now() / 1000), false);
    if (state.kind !== 'trial' && state.kind !== 'exhausted') {
      stopTimer();
      sync();
      return;
    }
    const text = fmtRemain(state.remain);
    if (trialCount && trialCount.textContent !== text) trialCount.textContent = text;
    if (ctaBar && ctaBar.dataset.countMirror) {
      const mirror = ctaBar.querySelector('.suzu-trial-count');
      if (mirror && mirror.textContent !== text) mirror.textContent = text;
    }
    if (state.remain <= 0) {
      stopTimer();
      sync();
    }
  }

  // Step-1 label/subtitle per state (PLAN 4.2): the native
  // "step 1: buy a plan" wording only survives in 'pending' (state
  // not yet known). In particular the error state must not keep it.
  const STEP1_TEXT = {
    trial: ['第一步：试用已开通', '先把设备连接起来'],
    exhausted: ['第一步：试用流量已用尽', '选择套餐后可继续使用'],
    paid: ['第一步：套餐有效', '新设备照本页教程安装即可'],
    ungranted: ['第一步：试用待确认', '权益正在确认中，可先查看教程'],
    error: ['第一步：权益状态确认中', '暂时无法确认，请稍后重试'],
  };

  function step1Texts(state) {
    if (state.kind === 'ended') {
      return state.trial
        ? ['第一步：试用已结束', '教程仍可查看，选择套餐后可继续使用']
        : ['第一步：套餐已到期', '教程仍可查看，选择套餐后可继续使用'];
    }
    return STEP1_TEXT[state.kind] || null;
  }

  function showEntitlement(match, entry) {
    const state = !entry
      ? { kind: 'pending' }
      : entitlementState(entry.data, Math.floor(Date.now() / 1000), Boolean(entry.failed && !entry.data));
    const { steps, container } = match;
    if (state.kind !== 'pending') {
      const texts = step1Texts(state);
      if (texts) {
        setText(steps[0].label, texts[0]);
        if (steps[0].subtitle) setText(steps[0].subtitle, texts[1]);
      }
    }
    if (state.kind === 'pending') {
      removeTrial();
      return;
    }
    const key = state.kind + '|' + platform + '|' + (state.trial ? 't' : '');
    if (entKey !== key || !trialLine || !trialLine.isConnected || !ctaBar || !ctaBar.isConnected) {
      const wasLine = trialLine;
      const wasBar = ctaBar;
      entInfo = entry && entry.data ? entry.data : null;
      buildEntitlement(state);
      if (wasLine && wasLine !== trialLine) wasLine.remove();
      if (wasBar && wasBar !== ctaBar) wasBar.remove();
      entKey = key;
    } else if (entry && entry.data) {
      entInfo = entry.data;
    }
    if (steps[0].row.nextElementSibling !== trialLine) steps[0].row.after(trialLine);
    if (container && container.parentElement && container.previousElementSibling !== ctaBar) {
      container.before(ctaBar);
    }
    if (state.kind === 'trial' || state.kind === 'exhausted') {
      updateEntCounts();
      if (timer == null) timer = setInterval(updateEntCounts, 1000);
    } else {
      stopTimer();
    }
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
      entry.failed = false;
      entry.fetchedAt = Date.now();
      sync();
    }).catch(() => {
      if (entry.reqGen !== reqGen) return;
      entry.pending = false;
      if (!isCurrent()) return;
      // R1-A2 state 6: a failed load with nothing cached must be
      // visible as "temporarily unconfirmed" (entitlementState
      // loadFailed), never as a missing trial line. The retryAt
      // below keeps this sync from re-issuing the request at once.
      entry.failed = true;
      entry.retryAt = Date.now() + 5000;
      sync();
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

  // Step 2 download drawer. The 2026-12-17 step-12 ruling made the
  // drawer show only the visitor's own platform; the guide revamp
  // (PLAN 4.1, Duet M18) supersedes that single point: the drawer
  // still OPENS on the visitor's own platform, but a switcher at
  // the top lets them view every other platform's downloads and
  // tutorial without leaving the drawer. Every platform now gets
  // the tutorial button (Android included, R1-A1 P0), always by
  // stable article ID. iOS has no install package hosted here: the
  // drawer states that plainly, names the official App Store route
  // (the recommended clients are NOT listed in the mainland-China
  // App Store, so a mainland account cannot download them directly;
  // they are sold in e.g. the US and JP stores), and still offers
  // the tutorial. A QR code at the bottom opens the knowledge page
  // on a phone; it encodes only that page address.
  let drawerPlatform = null;

  function qrSvg(matrix) {
    const svgNs = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(svgNs, 'svg');
    const extent = matrix.size + 8;
    svg.setAttribute('viewBox', '0 0 ' + extent + ' ' + extent);
    svg.setAttribute('class', 'suzu-qr-svg');
    svg.setAttribute('role', 'img');
    svg.setAttribute('aria-label', '教程页二维码');
    const bg = document.createElementNS(svgNs, 'rect');
    bg.setAttribute('width', String(extent));
    bg.setAttribute('height', String(extent));
    bg.setAttribute('fill', '#ffffff');
    svg.append(bg);
    let d = '';
    for (let row = 0; row < matrix.size; row++) {
      for (let col = 0; col < matrix.size; col++) {
        if (matrix.modules[row][col]) {
          d += 'M' + (col + 4) + ' ' + (row + 4) + 'h1v1h-1z';
        }
      }
    }
    const path = document.createElementNS(svgNs, 'path');
    path.setAttribute('d', d);
    path.setAttribute('fill', '#000000');
    svg.append(path);
    return svg;
  }

  function renderDownloadDrawer(content) {
    const target = drawerPlatform;
    content.innerHTML = '';
    const switcher = document.createElement('div');
    switcher.className = 'suzu-platform-switch';
    switcher.setAttribute('role', 'group');
    switcher.setAttribute('aria-label', '切换平台');
    for (const candidate of PLATFORM_ORDER) {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'suzu-platform-btn' + (candidate === target ? ' suzu-platform-btn-active' : '');
      btn.textContent = PLATFORM_LABELS[candidate];
      btn.setAttribute('aria-pressed', candidate === target ? 'true' : 'false');
      btn.addEventListener('click', () => {
        if (drawerPlatform === candidate) return;
        drawerPlatform = candidate;
        renderDownloadDrawer(content);
      });
      switcher.append(btn);
    }
    content.append(switcher);

    const note = document.createElement('p');
    if (target === 'windows' || target === 'macos') {
      note.textContent = '桌面客户端采用开源软件 Clash Verge Rev 官方版（第三方软件，非本站开发），本站提供官方安装包镜像。';
    } else if (target === 'android') {
      note.textContent = '安卓客户端为本站 SuzuProxy 应用。';
    } else {
      note.textContent = 'iOS 暂无本站安装包，请按教程使用。教程推荐的客户端请从 App Store 正式获取：Clash Mi 与 Shadowrocket 均未上架中国大陆区 App Store，使用中国大陆 Apple 账户无法直接下载；美国区、日本区等 App Store 有售。请使用能下载该 App 的 Apple 账户获取，不要用别人的账号登录 iCloud。';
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
    const articleId = articleIdForPlatform(target);
    if (articleId != null) {
      const tutorialBtn = document.createElement('button');
      tutorialBtn.type = 'button';
      tutorialBtn.className = 'suzu-dl-btn';
      tutorialBtn.textContent = '查看图文教程';
      tutorialBtn.addEventListener('click', () => showTutorial(articleId));
      content.append(tutorialBtn);
    }
    const matrix = qrMatrix(knowledgeUrl(location.origin, location.pathname));
    if (matrix) {
      const qrBlock = document.createElement('div');
      qrBlock.className = 'suzu-qr-block';
      const qrText = document.createElement('p');
      qrText.textContent = '用手机看本教程：扫码在手机上打开教程页';
      qrBlock.append(qrText);
      qrBlock.append(qrSvg(matrix));
      content.append(qrBlock);
    }
  }

  function showDownloadDrawer(target) {
    drawerPlatform = target;
    const content = openDrawer('下载软件');
    renderDownloadDrawer(content);
  }

  // Tutorial rendering by stable article ID (R1-A1): the detail
  // endpoint is addressed with the ID from PLATFORM_ARTICLES (or
  // the fixed first-use / terms IDs), never with a title lookup,
  // so R1-B title/category changes cannot break any entry. The
  // article body itself is zh-CN-only today; the fetch keeps the
  // existing zh-CN behaviour, and because the ID is language
  // independent the entry survives zh-CN/zh-TW/en-US UI switches.
  // Failure keeps the historical fallback: land on the knowledge
  // page (a no-op when already there).
  async function showTutorial(articleId) {
    const content = openDrawer('教程');
    const request = requestId;
    const token = authHeader;
    const isCurrent = () =>
      request === requestId && token === sessionToken() &&
      (currentRoute() === '/dashboard' || currentRoute() === '/knowledge');
    try {
      const result = await api('/user/knowledge/fetch?id=' + encodeURIComponent(articleId) + '&language=zh-CN');
      if (!isCurrent()) return;
      if (!result.data || typeof result.data.body !== 'string') throw new Error('Missing article body');
      drawer.querySelector('#suzu-home-title').textContent = result.data.title || '教程';
      content.innerHTML = renderMarkdownLite(result.data.body);
    } catch (e) {
      if (!isCurrent()) return;
      closeDrawer();
      if (currentRoute() !== '/knowledge') location.hash = '#/knowledge';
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
    const tutorial = inRow(3) && articleIdForPlatform(platform) != null;
    if (!download && !iosDownload && !androidImport && !tutorial) return;

    event.preventDefault();
    event.stopPropagation();
    if (download || iosDownload) doStep2();
    else if (androidImport) showAndroidImportHint();
    else if (tutorial) showTutorial(articleIdForPlatform(platform));
  }

  function showAndroidImportHint() {
    const content = openDrawer('导入订阅');
    const note = document.createElement('p');
    note.textContent = '在软件中登录本站账号即可使用：打开安卓客户端，使用本站账号登录后订阅会自动导入。';
    content.append(note);
  }

  // Knowledge page (route /knowledge) enhancements (R1-A1, PLAN
  // 4.1): a device picker plus a first-use entry pinned above the
  // article list, and a terms badge on the terms article (id=5).
  // Everything is keyed by stable article ID: the picker buttons
  // open articles by ID, and the terms row is found by taking the
  // CURRENT title of article id=5 from the list API (so an R1-B
  // retitle keeps the badge working) — never by a baked-in title.
  // The sidebar entry itself already reads 「教程」 with the book
  // icon at position 2 (fieldwork-verified), so it is not touched.
  let kbListPromise = null;
  let kbListToken = null;

  function loadKnowledgeList(token) {
    if (kbListToken !== token) {
      kbListToken = token;
      kbListPromise = null;
    }
    if (!kbListPromise) {
      kbListPromise = api('/user/knowledge/fetch?language=zh-CN').then(result => {
        const groups = result.data && typeof result.data === 'object' ? Object.values(result.data) : [];
        return groups.flat().filter(item => item && typeof item === 'object');
      }).catch(() => null);
    }
    return kbListPromise;
  }

  function ensureKbToolbar() {
    if (document.getElementById('suzu-kb-toolbar')) return;
    const inputs = Array.from(document.querySelectorAll('input'));
    const searchInput = inputs.find(el => /文档|文件|document/i.test(el.placeholder || '')) || inputs[0];
    if (!searchInput) return;
    let anchor = searchInput;
    for (let depth = 0; depth < 4 && anchor.parentElement && anchor.parentElement !== document.body; depth++) {
      anchor = anchor.parentElement;
    }
    if (!anchor.parentElement) return;
    const bar = document.createElement('div');
    bar.id = 'suzu-kb-toolbar';
    bar.className = 'suzu-kb-toolbar';
    const label = document.createElement('span');
    label.className = 'suzu-kb-label';
    label.textContent = '选择你的设备：';
    bar.append(label);
    for (const candidate of PLATFORM_ORDER) {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'suzu-kb-btn';
      btn.textContent = PLATFORM_LABELS[candidate];
      btn.addEventListener('click', () => showTutorial(articleIdForPlatform(candidate)));
      bar.append(btn);
    }
    const firstUse = document.createElement('button');
    firstUse.type = 'button';
    firstUse.className = 'suzu-kb-btn suzu-kb-first';
    firstUse.textContent = '第一次使用';
    firstUse.addEventListener('click', () => showTutorial(ARTICLE_FIRST_USE));
    bar.append(firstUse);
    anchor.parentElement.insertBefore(bar, anchor);
  }

  function markTermsItem(items) {
    if (document.querySelector('.suzu-terms-badge')) return;
    const terms = items.find(item => Number(item.id) === ARTICLE_TERMS);
    if (!terms || typeof terms.title !== 'string' || !terms.title.trim()) return;
    const titleText = terms.title.trim();
    const element = smallestText(document, text => text === titleText);
    if (!element) return;
    const badge = document.createElement('span');
    badge.className = 'suzu-terms-badge';
    badge.textContent = '条款';
    element.append(badge);
  }

  function syncKnowledge() {
    const token = sessionToken();
    if (!token) return;
    ensureKbToolbar();
    loadKnowledgeList(token).then(items => {
      if (!items) return;
      if (currentRoute() !== '/knowledge' || sessionToken() !== token) return;
      markTermsItem(items);
    });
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
      kbListPromise = null;
      kbListToken = null;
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
      // The tutorial drawer is a knowledge-page feature too
      // (R1-A1): only close it when leaving for a route that
      // does not use it, or this cleanup would kill the drawer
      // the knowledge picker just opened (the mutation observer
      // fires on the drawer's own insertion).
      if (drawer && currentRoute() !== '/knowledge') closeDrawer();
      if (currentRoute() === '/knowledge') {
        try { syncKnowledge(); } catch (e) { /* knowledge extras never break the page */ }
      }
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
    // R1-A2: step-1 wording is state-driven (showEntitlement); keep
    // its label/subtitle out of restore() once a state is known.
    const infoEntry = infoByToken.get(token);
    const entState = infoEntry
      ? entitlementState(infoEntry.data, Math.floor(Date.now() / 1000), Boolean(infoEntry.failed && !infoEntry.data))
      : { kind: 'pending' };
    if (entState.kind !== 'pending') {
      keep.push(steps[0].label);
      if (steps[0].subtitle) keep.push(steps[0].subtitle);
    }
    if (platform === 'android' && !mig) {
      keep.push(steps[2].label);
      if (steps[2].subtitle) keep.push(steps[2].subtitle);
    }
    restore(keep);
    if (cardTitle) setText(cardTitle, cardTitleReplacement);
    if (platform === 'android' && !mig) {
      setText(steps[2].label, androidTitle);
      if (steps[2].subtitle) {
        setText(steps[2].subtitle, '');
        steps[2].subtitle.classList.add(hiddenSubtitle);
      }
    }
    // R1-A1 P0: the fourth row is a tutorial entry on EVERY
    // platform, Android included (it used to be hidden on Android,
    // leaving the side-bar entry as the only way in). One unified
    // label everywhere; the click opens this platform's tutorial
    // by stable article ID (see handleClick).
    setText(steps[3].label, tutorialLabel);
    showEntitlement(match, infoByToken.get(token));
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
