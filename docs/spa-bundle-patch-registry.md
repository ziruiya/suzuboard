# SPA bundle 外科补丁点登记（F-1）

上游 SPA 是编译产物（`theme/suzu/assets/umi.js`、管理端 bundle）。仓内多批
以「外科补丁」方式直接改编译 bundle；**上游换版重编时以下补丁会整体丢失**，
换版后必须按本登记逐点重施并复验，再允许上线。

## 补丁点清单

### A. DB-02 批（管理端 bundle）
- 文件：管理端编译 bundle（`index-*.js`，DB-02 当时版本）。
- 内容与锚点以 DB-02 批日志为准（fix-round2 审卷 DB-02）。

### B. SPA 契约收敛批 fix/spa-contract-closeout（F-P-06-33 / F-P-11-41，提交 0a6e1ea / 7824983）
- 管理端 bundle `index-CEIYH7i8.js`：机器页改走 reveal grant→redeem、
  删除对 getToken/installCommand 的调用。
- `theme/suzu/assets/umi.js`：邮件链接票据兑换改 POST（`EN.post` 带
  `{verify, redirect}`），端点清单 method GET→POST；`theme/suzu/assets/suzu-totp.js`
  同批切换。
- 细节以该批日志为准：Mac `~/merge-train-20261227/spa-contract-log.md`。

### C. 本地验证码切换批 feat/local-captcha-switch（2026-12-28）
文件：`theme/suzu/assets/umi.js`，唯一消费 captcha 的 auth 组件，共 4 点：

1. **w 计算属性**：锚点 `void 0:o.turnstile_site_key))}));function k(e){`
   → 在 `||` 组内追加 `||"local"===C.value&&"local"`，使 captcha_type=local
   时 w 为真值字符串 `"local"`，A() 的 `!!w.value` 闸门放行。
2. **k() 字段组装**：锚点 `switch(C.value){case"recaptcha":` → 在 switch
   首位插入 `case"local":{const n=e.slice(6).split(":");t.captcha_id=n[0],t.captcha_answer=n[1];break}`，
   把内部 token 串 `local:<captcha_id>:<answer>` 拆为后端字段。
3. **A() 分支**：锚点 `:(T(),h.value=!0,!0)` →
   `:("local"===C.value?(LC(),!0):(T(),h.value=!0,!0))`，local 时不打开
   Turnstile/recaptcha 弹窗（h 不置真，challenges.cloudflare.com 不加载）。
4. **LC() 函数**：锚点 `m.value="",f.value=""}function A(e){return v(this,null,(function*(){return!!w.value`
   → 在 T() 之后、A() 之前（同一 setup 作用域）插入 `LC()`：自建弹层，
   `EN.get("/guest/comm/captcha")` 拉图（响应 envelope 的 data 段含
   captcha_id/captcha_image），点击图片刷新，5 位数字校验后以
   `S("local:"+cid+":"+answer)` 回注既有 token 通道。

复验：`node --check theme/suzu/assets/umi.js`；本地实例注册页走
发码→输码全流程（后端 E2E 见
`tests/Feature/Passport/WebLocalCaptchaSwitchE2ETest.php`）。

## 重施通则
- 每点先以锚点字符串在新 bundle 中定位（必须恰好命中 1 处），命中数不符
  即停手人工核对组件结构，不得猜测改写。
- 重施后逐点读回补丁区文本，并跑该批对应的后端/流程测试。
