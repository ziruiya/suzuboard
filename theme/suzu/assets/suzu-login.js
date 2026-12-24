/* Suzu auth pages redesign v1.1 — DOM enhancer (theme layer only).
   Covers #/login, #/register and #/forgetpassword. It tags <html> with
   .suzu-login (login) or .suzu-auth (+ .suzu-register/.suzu-forget) so the
   styles in suzu-login.css apply, moves the existing logo block above the
   card, and inserts plain foreign nodes (brand texts, form head, field
   labels, register line) around the stock Vue form. Inserted texts follow
   the active locale (zh/en/ja/vi/ko/ru/fa dicts below; unlisted locales fall back to en,
   zh-TW shares the zh dict). It never touches Vue-managed nodes' behaviour:
   all links are plain hash anchors cloned from the stock routes, inputs and
   the submit button stay 100% stock. On any other route it removes its
   nodes and moves the logo block back into the card. Idempotent; a
   MutationObserver re-applies after SPA re-renders.
   v1.1 (guest walkthrough fixes, 2026-12-21): register/forget join the
   login visual system; login title + inserted texts follow the locale;
   zh wording 登入 -> 登录 unified; invitation placeholder punctuation
   cleaned; fa-IR menu label "Iran" -> "فارسی"; forget page gains a
   description head and its submit icon is swapped via CSS.
   v1.2 (wrap-up, 2026-12-22): fixTitle covers register/forget too —
   every auth page's document.title follows the active locale in the
   same "<page> | <app>" shape; the page words live in the dicts as
   title / titleRegister / titleForget (zh words match the bundle's
   hardcoded route meta: 登录 / 注册 / 重置密码). */
(function () {
  if (window.__suzuLoginRedesign) return;
  window.__suzuLoginRedesign = true;

  var I18N = {
    zh: {
      brandSub: "安全连接 · 轻松管理",
      formTitle: "欢迎回来",
      formDesc: "登录您的账号，管理订阅与连接服务。",
      email: "邮箱",
      password: "密码",
      forgot: "忘记密码？",
      noAccount: "还没有账号？",
      registerNow: "立即注册",
      regTitle: "创建账号",
      regDesc: "注册一个账号，开始使用订阅与连接服务。",
      forgetTitle: "重置密码",
      forgetDesc: "输入您的注册邮箱，我们将发送验证码以重置密码。",
      title: "登录",
      titleRegister: "注册",
      titleForget: "重置密码"
    },
    en: {
      brandSub: "Secure connection · Easy management",
      formTitle: "Welcome back",
      formDesc: "Log in to your account to manage subscriptions and connections.",
      email: "Email",
      password: "Password",
      forgot: "Forgot password?",
      noAccount: "Don't have an account?",
      registerNow: "Sign up",
      regTitle: "Create account",
      regDesc: "Create an account to start using subscriptions and connections.",
      forgetTitle: "Reset Password",
      forgetDesc: "Enter your registered email address and we'll send you a verification code to reset your password.",
      title: "Login",
      titleRegister: "Register",
      titleForget: "Reset Password"
    },
    ja: {
      brandSub: "安全な接続 · 簡単管理",
      formTitle: "おかえりなさい",
      formDesc: "アカウントにログインして、サブスクリプションと接続サービスを管理します。",
      email: "メールアドレス",
      password: "パスワード",
      forgot: "パスワードをお忘れですか？",
      noAccount: "アカウントをお持ちでないですか？",
      registerNow: "新規登録",
      regTitle: "アカウント作成",
      regDesc: "アカウントを作成して、サブスクリプションと接続サービスを利用しましょう。",
      forgetTitle: "パスワード再設定",
      forgetDesc: "登録したメールアドレスを入力してください。パスワード再設定用の認証コードをお送りします。",
      title: "ログイン",
      titleRegister: "新規登録",
      titleForget: "パスワード再設定"
    },
    vi: {
      brandSub: "Kết nối an toàn · Quản lý dễ dàng",
      formTitle: "Chào mừng trở lại",
      formDesc: "Đăng nhập vào tài khoản của bạn để quản lý gói đăng ký và dịch vụ kết nối.",
      email: "Email",
      password: "Mật khẩu",
      forgot: "Quên mật khẩu?",
      noAccount: "Chưa có tài khoản?",
      registerNow: "Đăng ký ngay",
      regTitle: "Tạo tài khoản",
      regDesc: "Tạo tài khoản để bắt đầu sử dụng gói đăng ký và dịch vụ kết nối.",
      forgetTitle: "Đặt lại mật khẩu",
      forgetDesc: "Nhập địa chỉ email đã đăng ký, chúng tôi sẽ gửi mã xác minh để đặt lại mật khẩu.",
      title: "Đăng nhập",
      titleRegister: "Đăng ký",
      titleForget: "Đặt lại mật khẩu"
    },
    ko: {
      brandSub: "안전한 연결 · 간편한 관리",
      formTitle: "다시 오신 것을 환영합니다",
      formDesc: "계정에 로그인하여 구독과 연결 서비스를 관리하세요.",
      email: "이메일",
      password: "비밀번호",
      forgot: "비밀번호를 잊으셨나요?",
      noAccount: "계정이 없으신가요?",
      registerNow: "지금 가입",
      regTitle: "계정 만들기",
      regDesc: "계정을 만들어 구독과 연결 서비스를 시작하세요.",
      forgetTitle: "비밀번호 재설정",
      forgetDesc: "가입한 이메일 주소를 입력하시면 비밀번호 재설정용 인증 코드를 보내드립니다.",
      title: "로그인",
      titleRegister: "회원 가입",
      titleForget: "비밀번호 재설정"
    },
    ru: {
      brandSub: "Безопасное подключение · Удобное управление",
      formTitle: "С возвращением",
      formDesc: "Войдите в аккаунт, чтобы управлять подписками и подключениями.",
      email: "Эл. почта",
      password: "Пароль",
      forgot: "Забыли пароль?",
      noAccount: "Нет аккаунта?",
      registerNow: "Зарегистрироваться",
      regTitle: "Создать аккаунт",
      regDesc: "Создайте аккаунт, чтобы пользоваться подписками и подключениями.",
      forgetTitle: "Сброс пароля",
      forgetDesc: "Введите адрес эл. почты, указанный при регистрации, и мы отправим код подтверждения для сброса пароля.",
      title: "Вход",
      titleRegister: "Регистрация",
      titleForget: "Сброс пароля"
    },
    fa: {
      brandSub: "اتصال امن · مدیریت آسان",
      formTitle: "خوش برگشتید",
      formDesc: "برای مدیریت اشتراک‌ها و خدمات اتصال وارد حساب خود شوید.",
      email: "ایمیل",
      password: "گذرواژه",
      forgot: "گذرواژه را فراموش کرده‌اید؟",
      noAccount: "حساب ندارید؟",
      registerNow: "ثبت‌نام کنید",
      regTitle: "ایجاد حساب",
      regDesc: "برای شروع استفاده از اشتراک‌ها و خدمات اتصال، یک حساب ایجاد کنید.",
      forgetTitle: "بازنشانی گذرواژه",
      forgetDesc: "نشانی ایمیل ثبت‌شده را وارد کنید تا کد تأیید بازنشانی گذرواژه را ارسال کنیم.",
      title: "ورود",
      titleRegister: "ثبت‌نام",
      titleForget: "بازنشانی گذرواژه"
    }
  };

  function locale() {
    var v = null;
    try {
      var raw = localStorage.getItem("VUE_NAIVE_LOCALE");
      if (raw) { var o = JSON.parse(raw); if (o && o.value) v = o.value; }
    } catch (e) { /* storage unavailable */ }
    /* the language button label is the live UI state and wins on conflict */
    var btn = document.querySelector(".n-card .flex.justify-between button");
    var label = btn ? btn.textContent.trim() : "";
    var byLabel = {
      "简体中文": "zh-CN", "繁體中文": "zh-TW", "English": "en-US",
      "日本語": "ja-JP", "Tiếng Việt": "vi-VN", "한국어": "ko-KR",
      "Русский": "ru-RU", "Iran": "fa-IR", "فارسی": "fa-IR"
    }[label];
    if (byLabel) return byLabel;
    return v || "en-US";
  }
  function lang() {
    var l = locale();
    if (l === "zh-CN" || l === "zh-TW") return "zh";
    if (l === "ja-JP") return "ja";
    if (l === "vi-VN") return "vi";
    if (l === "ko-KR") return "ko";
    if (l === "ru-RU") return "ru";
    if (l === "fa-IR") return "fa";
    return "en";
  }
  function t() { return I18N[lang()]; }

  function route() {
    var h = location.hash || "";
    if (/^#\/login(\?.*)?$/.test(h)) return "login";
    if (/^#\/register(\?.*)?$/.test(h)) return "register";
    if (/^#\/forgetpassword(\?.*)?$/.test(h)) return "forget";
    return null;
  }
  function isLogin() { return route() === "login"; }

  function visibleWrap(content, type) {
    var wraps = content.querySelectorAll(":scope > div.mt-5");
    for (var i = 0; i < wraps.length; i++) {
      var input = wraps[i].querySelector('input[type="' + type + '"]');
      if (input && getComputedStyle(wraps[i]).display !== "none") return wraps[i];
    }
    return null;
  }

  /* Inserted nodes are built with textContent only — never via an HTML-string sink —
     so no string (dictionary, site name, future dynamic copy) can ever
     become markup in these nodes (F-T-03-06). */
  function mk(tag, cls, text) {
    var e = document.createElement(tag);
    e.className = cls;
    if (text != null) e.textContent = text;
    return e;
  }
  function mkChild(parent, tag, cls, text) {
    var c = mk(tag, cls, text);
    parent.appendChild(c);
    return c;
  }

  function parts() {
    var card = document.querySelector(".n-card");
    if (!card) return null;
    var content = card.querySelector(".n-card__content .p-6");
    if (!content) return null;
    var outer = card.parentElement;
    if (!outer) return null;
    return { card: card, content: content, outer: outer };
  }

  /* brand: move the stock logo block above the card, add brand texts.
     The logo block is the DIV.text-center that contains the <img>; the
     muted <h5> also carries a text-center class and must never match. */
  function brandify(p) {
    var logoWrap = p.content.querySelector("div.text-center");
    if (logoWrap && !logoWrap.querySelector("img")) logoWrap = null;
    if (logoWrap && p.outer) {
      logoWrap.classList.add("suzu-logo-wrap");
      p.outer.insertBefore(logoWrap, p.card);
    }
    /* the brand block is (re)inserted independently of the logo move: on
       SPA hash navigations the already-moved logo wrap survives outside
       the card while this block was dropped with the old page nodes */
    if (p.outer && !p.outer.querySelector(".suzu-brand")) {
      var brand = mk("div", "suzu-brand suzu-ins");
      mkChild(brand, "div", "suzu-brand-title", "Suzu");
      mkChild(brand, "div", "suzu-brand-sub", t().brandSub);
      p.outer.insertBefore(brand, p.card);
    }
  }

  function enhanceLogin() {
    var p = parts();
    if (!p) return;
    var content = p.content;
    brandify(p);

    /* form head */
    var emailWrap = visibleWrap(content, "email");
    var staleHead = content.querySelector(".suzu-form-head");
    if (staleHead && staleHead.getAttribute("data-suzu-kind") !== "login") staleHead.remove();
    if (emailWrap && !content.querySelector(".suzu-form-head")) {
      var head = mk("div", "suzu-form-head suzu-ins");
      mkChild(head, "div", "suzu-form-title", t().formTitle);
      mkChild(head, "p", "suzu-form-desc", t().formDesc);
      head.setAttribute("data-suzu-kind", "login");
      emailWrap.parentElement.insertBefore(head, emailWrap);
    }

    /* email label */
    if (emailWrap && !emailWrap.querySelector(".suzu-field-label")) {
      emailWrap.insertBefore(mk("div", "suzu-field-label suzu-ins", t().email), emailWrap.firstChild);
    }

    /* password label row with forgot-password link */
    var pwWrap = visibleWrap(content, "password");
    if (pwWrap && !pwWrap.querySelector(".suzu-field-label-row")) {
      var row = mk("div", "suzu-field-label-row suzu-ins");
      mkChild(row, "span", "suzu-field-label", t().password);
      mkChild(row, "a", "", t().forgot).setAttribute("href", "#/forgetpassword");
      pwWrap.insertBefore(row, pwWrap.firstChild);
    }

    /* register line under the submit button */
    var btn = content.querySelector("button.n-button--primary-type.h-9");
    var btnWrap = btn ? btn.closest("div.mt-5") : null;
    if (btnWrap && !content.querySelector(".suzu-register-line")) {
      var rl = mk("div", "suzu-register-line suzu-ins");
      rl.appendChild(document.createTextNode(t().noAccount));
      mkChild(rl, "a", "", t().registerNow).setAttribute("href", "#/register");
      btnWrap.parentElement.insertBefore(rl, btnWrap.nextSibling);
    }

    fixTitle();
  }

  function enhanceAuth(kind) {
    var p = parts();
    if (!p) return;
    var content = p.content;
    brandify(p);

    /* form head (register: title+desc; forget: title+the description the
       page was missing, guest walkthrough #10) */
    var staleHeadA = content.querySelector(".suzu-form-head");
    if (staleHeadA && staleHeadA.getAttribute("data-suzu-kind") !== kind) staleHeadA.remove();
    if (!content.querySelector(".suzu-form-head")) {
      var d = t();
      var title = kind === "register" ? d.regTitle : d.forgetTitle;
      var desc = kind === "register" ? d.regDesc : d.forgetDesc;
      var head = mk("div", "suzu-form-head suzu-ins");
      mkChild(head, "div", "suzu-form-title", title);
      mkChild(head, "p", "suzu-form-desc", desc);
      head.setAttribute("data-suzu-kind", kind);
      var first = content.querySelector(":scope > div.mt-5");
      if (first) first.parentElement.insertBefore(head, first);
    }

    if (kind === "register") cleanInvite(content);

    fixTitle();
  }

  /* auth page titles follow the active locale instead of the bundle's
     hardcoded zh route meta (the bundle composes "<zh word> | <app>"
     in every locale). Login since v1.1; register/forget since v1.2. */
  function fixTitle() {
    var r = route();
    if (!r) return;
    var d = t();
    var page = r === "login" ? d.title
      : r === "register" ? d.titleRegister : d.titleForget;
    var app = (window.settings && window.settings.title) || "";
    var want = app ? page + " | " + app : page;
    if (document.title !== want) document.title = want;
  }

  /* zh wording unification: the bundle's zh packs render 登入 / 返回登入;
     the site standard is 登录 / 返回登录 (visual text only) */
  function unifyZh() {
    if (lang() !== "zh") return;
    var map = { "登入": "登录", "返回登入": "返回登录" };
    var nodes = document.querySelectorAll(
      ".n-card button.n-button--primary-type .n-button__content, .n-card .flex.justify-between a");
    for (var i = 0; i < nodes.length; i++) {
      var txt = nodes[i].textContent.trim();
      if (map[txt]) nodes[i].textContent = map[txt];
    }
  }

  /* fa-IR is labelled "Iran" (a country) in the bundle's locale-name map;
     rename the open language menu's option to the language name */
  function fixLangMenu() {
    var menu = document.querySelector(".n-popselect-menu");
    if (!menu) return;
    var opts = menu.querySelectorAll(".n-base-select-option");
    for (var i = 0; i < opts.length; i++) {
      if (opts[i].textContent.trim() === "Iran") {
        var walker = document.createTreeWalker(opts[i], NodeFilter.SHOW_TEXT);
        var node;
        while ((node = walker.nextNode())) {
          if (node.nodeValue.trim() === "Iran") node.nodeValue = node.nodeValue.replace("Iran", "فارسی");
        }
      }
    }
  }

  /* invitation placeholder: the bundle composes "Invitation Code,（Optional）"
     (stray comma + full-width parens; zh: "邀请码，（选填）"). Normalise the
     punctuation in every locale, keeping each locale's own words. */
  function cleanInvite(content) {
    var inputs = content.querySelectorAll("input");
    for (var i = 0; i < inputs.length; i++) {
      var ph = inputs[i].getAttribute("placeholder") || "";
      if (ph.indexOf("（") < 0) continue;
      var clean = ph.replace(/[,，]?\s*（/g, " (").replace(/）/g, ")");
      if (clean !== ph) inputs[i].setAttribute("placeholder", clean);
      var holder = inputs[i].parentElement;
      var span = holder ? holder.querySelector(".n-input__placeholder span") : null;
      if (span && span.textContent.indexOf("（") >= 0) {
        span.textContent = span.textContent.replace(/[,，]?\s*（/g, " (").replace(/）/g, ")");
      }
    }
  }

  /* F-T-03-02: tag the stock footer row's children by what they ARE —
     the child holding a <button> is the language switcher, the other
     child is the links block — so suzu-login.css can target semantic
     classes instead of :first-child/:last-child positions, which break
     silently if the bundle adds or reorders a node in that row. */
  function tagFooter() {
    var rows = document.querySelectorAll(".n-card__content > div.flex.justify-between");
    for (var i = 0; i < rows.length; i++) {
      var kids = rows[i].children;
      for (var j = 0; j < kids.length; j++) {
        var isLang = !!kids[j].querySelector("button");
        kids[j].classList.toggle("suzu-footer-lang", isLang);
        kids[j].classList.toggle("suzu-footer-links", !isLang);
      }
    }
  }

  function removeIns() {
    var nodes = document.querySelectorAll(".suzu-ins");
    for (var i = 0; i < nodes.length; i++) nodes[i].remove();
  }

  function cleanup() {
    removeIns();
    var logoWrap = document.querySelector(".suzu-logo-wrap");
    if (logoWrap) {
      var content = document.querySelector(".n-card__content .p-6");
      if (content && logoWrap.parentElement !== content) {
        content.insertBefore(logoWrap, content.firstChild);
      }
      logoWrap.classList.remove("suzu-logo-wrap");
    }
  }

  var lastRoute = null;
  var lastLang = null;
  function apply() {
    var r = route();
    var lg = lang();
    var root = document.documentElement;
    root.classList.toggle("suzu-login", r === "login");
    root.classList.toggle("suzu-auth", r === "register" || r === "forget");
    root.classList.toggle("suzu-register", r === "register");
    root.classList.toggle("suzu-forget", r === "forget");
    /* locale changed under our feet: rebuild inserted nodes in the new
       language (the logo wrap is locale-neutral and stays) */
    if (lastLang !== null && lg !== lastLang && r) removeIns();
    /* login/register/forget share one stock component whose DOM is reused
       across hash navigations: inserted nodes from the previous page would
       otherwise leak into the next one */
    if (lastRoute !== null && r !== null && lastRoute !== r) removeIns();
    if (r) tagFooter();
    if (r === "login") enhanceLogin();
    else if (r === "register" || r === "forget") enhanceAuth(r);
    else if (lastRoute) cleanup();
    if (r) { unifyZh(); fixLangMenu(); }
    lastRoute = r;
    lastLang = lg;
  }

  window.addEventListener("hashchange", function () { setTimeout(apply, 80); });
  var timer = null;
  var mo = new MutationObserver(function () {
    clearTimeout(timer);
    timer = setTimeout(apply, 150);
  });
  /* F-T-03-05: the stock router can rewrite document.title AFTER its
     render settles, with no further body mutation — the body observer
     above then never re-fires and the title stays stale. Watch the
     <title> element itself (head subtree + characterData) and re-apply
     fixTitle on any title change; fixTitle only writes when the value
     differs, so this cannot loop. */
  var titleTimer = null;
  var titleMo = new MutationObserver(function () {
    clearTimeout(titleTimer);
    titleTimer = setTimeout(fixTitle, 50);
  });
  function boot() {
    apply();
    if (document.body) mo.observe(document.body, { childList: true, subtree: true });
    if (document.head) titleMo.observe(document.head, { childList: true, subtree: true, characterData: true });
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", boot);
  else boot();
})();
