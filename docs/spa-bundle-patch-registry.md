# SPA bundle 外科补丁点登记（F-1，正本）

上游 SPA 是编译产物（用户端 `theme/suzu/assets/umi.js`、管理端
`public/assets/admin/assets/index-CEIYH7i8.js`）。仓内多批以「外科补丁」
方式直接改编译 bundle；**上游换版重编时以下补丁会整体丢失**，换版后
必须按本登记逐点重施并复验，再允许上线。

本文件为全仓唯一正本：2026-12-28 最终窗合并预备将原
`docs/bundle-patch-points.md`（BP-1…BP-10 逐点登记）内容并入本文件后
删除副本。登记口径为**叠合后全量**：A/B 段补丁点在合并树
`merge/final-20261228` 内（基点 e801f9d＋改名/fp24/SPA 三批）；C/D 段
随 main 侧 `98e9b15`（验证码批）与 `0479b66`（急修批）已在 main，
最终窗叠合时入同一棵树；E 段为合并树内的核验记录。叠合后逐点以本
登记复验，缺一不可上线。

## 重施通则

- 每点先以锚点字符串在新 bundle 中定位（必须恰好命中 1 处），命中数
  不符即停手人工核对组件结构，不得猜测改写。
- 重施后逐点读回补丁区文本，并跑该批对应的后端/流程测试。
- `node --check` 两个 bundle 文件均须通过。
- **凡改 umi.js 内容，必须同步递增壳版本指纹**（见 D 段第 2 点）。

## A. DB-02 批（b598d10＋028cc1f）

### BP-1（b598d10）— 管理端会话读取走 httpOnly cookie
- 文件：`public/assets/admin/assets/index-CEIYH7i8.js`。
- 锚点：`function Pf(){`，旁 `const Af="access_token"`。
- 补丁：`Pf()` 不再返回 web-storage token；清除 storage 中的
  `access_token`，`suzu_auth_session` cookie 存在时返回
  `{value:"cookie-session"}`，否则 `{value:null}`。
- 复验：grep `suzu_auth_session` 命中于 `Pf` 内；管理端刷新后登录态
  保持且 web storage 无 token。

### BP-2（b598d10）— 管理端登出调服务端登出端点
- 文件：同上。锚点：`function jf(){`。
- 补丁：清 storage 后 fire-and-forget `POST /api/v2/passport/auth/logout`
  （带 `X-Requested-With: XMLHttpRequest`），由服务端清 httpOnly cookie。
- 复验：grep `passport/auth/logout` 命中于 `jf` 内；登出后服务端会话
  确实失效。

### BP-3（b598d10）— cookie 会话不带 Bearer
- 文件：同上。锚点：请求拦截器内 `"cookie-session"!==`。
- 补丁：仅当会话值不是 `"cookie-session"` 时才附加 `Authorization` 头。
- 复验：grep 锚点；cookie 会话下 API 请求无 `Authorization` 头且仍
  通过鉴权。

### BP-4（b598d10）— 管理端登录不再落盘 token
- 文件：同上。锚点：`(e=>RL("/passport/auth/login",e))` 的成功回调。
- 补丁：删除返回 token 的 storage 写入（`Mf.set(Af, <token>, 259200)`）。
- 复验：登录后 web storage 无 `access_token` 键。

### BP-5（028cc1f，DB-02 rework1）— 管理端 EN 客户端带 X-Requested-With
- 文件：同上。锚点：`api/v2` axios 客户端创建处（`timeout:3e4,headers:{...}`）。
- 补丁：默认头加 `"X-Requested-With":"XMLHttpRequest"`。
- 复验：grep `X-Requested-With` 与该客户端创建相邻；cookie 桥接端点
  （访客支持）不再拒请求。

### BP-8（028cc1f，DB-02 rework1）— 用户端 TL 客户端带 X-Requested-With
- 文件：`theme/suzu/assets/umi.js`。锚点：含 `"Content-Language"` 的
  默认头块。
- 补丁：默认头加 `"X-Requested-With":"XMLHttpRequest"`。
- 复验：grep `X-Requested-With` 与该头块相邻。

## B. SPA 契约收敛批 fix/spa-contract-closeout（F-P-06-33／F-P-11-41，提交 0a6e1ea／7824983）

### BP-6（0a6e1ea，F-P-06-33）— 机器凭据走 grant→redeem 一次性揭示
- 文件：`public/assets/admin/assets/index-CEIYH7i8.js`。
- 锚点：`/server/machine/` 端点块内 `IT=async e=>`、`RT=async e=>`、
  `OT=async e=>`。
- 补丁：`IT`＝POST `revealToken {id, confirm:true}`，返回 `reveal_ticket`
  时再 POST `redeemReveal {ticket}`；`RT`＝同路走 `revealInstallCommand`；
  `OT`＝POST `resetToken` 后自动 redeem 返回票据。旧的直连 GET
  `getToken`／`installCommand` 形态不得存在（后端路由已删）。
- 复验：grep `server/machine/getToken` 与 `server/machine/installCommand`
  ＝0 命中；`redeemReveal` 在三函数中均出现；管理端机器揭示端到端可用
  （前置：`machine_reveal_admin_ids` 设置已播种）。

### BP-7（0a6e1ea，F-P-06-33）— 新建机器弹窗 redeem 票据
- 文件：同上。锚点：机器 save 成功回调的 `"add"===` 分支（旁
  `"messages.createSuccess"`）。
- 补丁：save 响应带 `reveal_ticket` 时先 redeem，再用 redeem 响应填
  弹窗的 token／install_command（原直接读 `data.token`／
  `data.install_command`）。
- 复验：grep 处理函数内 `data.reveal_ticket`；新建机器后弹窗显示
  token＋安装命令。

### BP-9（7824983，F-P-11-41）— token2Login 端点清单 method 改 POST
- 文件：`theme/suzu/assets/umi.js`。
- 锚点：`{url:"/passport/auth/token2Login",method:"POST"}`。
- 补丁：端点清单中 `token2Login` 的 method 由 `GET` 改 `POST`
  （后端对 GET 兑换在消费票据前回 400）。
- 复验：grep 锚点恰好 1 处；`token2Login",method:"GET"`＝0。

### BP-10（7824983，F-P-11-41）— 邮件链接兑换走 POST body
- 文件：`theme/suzu/assets/umi.js`。
- 锚点：`EN.post("/passport/auth/token2Login",{verify:`。
- 补丁：`?verify=…&redirect=…` 邮件链接兑换改为 POST body
  `{verify, redirect}`（GET 会在 400 时白白烧掉一次性票据）。
- 复验：grep 锚点；`token2Login?verify=`＝0 命中；邮件登录链接可
  完成登录。
- 附：`theme/suzu/assets/suzu-totp.js`（受维护源码，非补丁点）同批
  切换：分类移到 send() 时、仅 POST＋body 含 verify 才算票据兑换。

## C. 本地验证码切换批 feat/local-captcha-switch（98e9b15，2026-12-28）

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

## D. 验证码访客白名单修复批 fix/captcha-guest-whitelist（0479b66，2026-12-28，基于 98e9b15）

事故：98e9b15 上线后真实浏览器里本地验证码弹层图片空白（API 级冒烟全过、
浏览器面未过）。根因：LC() 用站内 axios 实例 EN 拉图，而 EN 的请求拦截器
TN 对未登录请求只放行访客白名单 od（8 条），`GET /guest/comm/captcha`
不在名单内 → 请求在拦截器层被拒（网络层零请求）；错误拦截器 RN 又把拒绝
包装成已解决的 `{code:-1,message:"未知错误"}` 并弹同名 toast，LC 读
`r.data=undefined` → `img.src=""` 静默空白。

1. **od 白名单补条**：文件 `theme/suzu/assets/umi.js`，锚点
   `{url:"/guest/comm/config",method:"GET"}` → 其后追加
   `,{url:"/guest/comm/captcha",method:"GET"}`，使 LC 的 EN.get 与其他
   访客端点同路放行（zN 解包 body 后 LC 读 r.data 即 payload）。
2. **壳版本指纹**：文件 `theme/suzu/dashboard.blade.php`（public/theme 为
   ops:publish 生成物、不入仓），umi.js 引用 `?v=20261221e` →
   `?v=20261228cap1`。动因：该 URL 自 2026-12-21 未变而 bundle 内容已多次
   变更，`Cache-Control: max-age=86400` 使 CF 边缘与浏览器最长 24 小时续供
   旧 bundle（2026-12-28 实证：新版部署后部分边缘节点仍以 HIT 供
   Turnstile 时代旧 bundle，旧 bundle 不识 captcha_type=local、发码请求
   无验证码字段被后端以 "Please complete the captcha verification"
   拒绝）。**今后凡改 umi.js 内容，必须同步递增此版本号。**

复验：`node --check theme/suzu/assets/umi.js`；真实浏览器（headless Chrome）
注册页/登录页点发送 → 弹层出图（img naturalWidth>0）、错码拒、对码
（HMAC 预言机）放行发码。仅 API 级验证不算数（本事故即因此漏检）。

## E. token2Login POST 白名单核验（2026-12-28 最终窗合并预备新增记录）

背景（与 D 段同型缺陷）：EN 拦截器 TN 只放行 od 白名单内的未登录请求；
SPA 契约批（7824983）把 token2Login 兑换改为只走 POST 后，若 od 内该
条目仍登记 GET，邮件链接登录的 POST 兑换会被拦截器在发出前吞掉（与
D 段事故同型：网络层零请求、错误被包装成「未知错误」）。

核验结论：**合并树内该条目已由 7824983 本批自带修正，无需另补。**
git 史实证——基点 e801f9d 与 0a6e1ea 的 od 数组均为
`{url:"/passport/auth/token2Login",method:"GET"}`；7824983 提交内同步
改为 `method:"POST"`（与 BP-9 清单改 POST、BP-10 兑换改 EN.post 同
一提交）。合并树亲验：该 POST 条目在 umi.js 全文恰好 1 处、
`token2Login",method:"GET"` 在两 bundle 全文 0 命中、
`node --check` 通过。

- 锚点：od 数组内 `{url:"/passport/auth/token2Login",method:"POST"}`。
- 复验：grep 该锚点＝1；grep GET 形态＝0；叠合后（与 D 段白名单补条
  同数组）须同时成立——最终 od 应为 9 条：login POST、token2Login
  POST、register POST×2、config GET、**captcha GET**、sendEmailVerify
  POST、forget POST、telegramLogin POST。
- 注意：token2Login 的真实路径是 `/passport/auth/token2Login`（不在
  `/guest/comm/` 下）；登记与 grep 均以此为准。

## 叠合后专项复验（最终窗叠合 C/D 段入树后、出上线前）

1. `node --check` 两 bundle。
2. od 数组逐条读回：9 条齐全（见 E 段），token2Login＝POST、
   captcha＝GET 各恰好 1 处。
3. LC() 存在且 A() 分支、C 段 4 点逐点 grep 命中。
4. BP-9/BP-10 锚点命中；`token2Login?verify=`＝0。
5. 壳版本指纹已随叠合后的 umi.js 内容再次递增（D 段第 2 点通则）。
6. 跑 `MachineRevealTest`、`AccountPolicyTest`、`AdminTotpLoginTest`、
   `WebLocalCaptchaSwitchE2ETest` 与 suzu-totp JS 测试。
7. 人工冒烟：管理端登录/登出、机器 token＋安装命令揭示、新建机器
   弹窗、邮件登录链接、注册/登录本地验证码全流程（真实浏览器，
   不许只用 API 级验证）。

## F. 最终窗叠合指纹递增（2026-12-28，正式搬家关账窗）

叠合（87aa370 入 main@0479b66）后 umi.js 内容再变（B 段 BP-9/BP-10
入树），按 D 段第 2 点通则同步递增壳版本指纹：
`theme/suzu/dashboard.blade.php` 中 umi.js 引用
`?v=20261228cap1` → `?v=20261228fin1`。叠合后 od 白名单 9 条
（E 段口径）、C 段 4 点、BP-9/BP-10 锚点已逐点复验在位，
两 bundle `node --check` 通过。

## G. R1-A1 教程入口批（2027-01-02，指南改版 R1 线）

`suzu-home.js` / `suzu-home.css` 为受维护源码（非 bundle 补丁点），
本节只登记其壳指纹递增与改动面备查：

- 指纹：`theme/suzu/dashboard.blade.php` 中 `suzu-home.js?v=20261210b`
  → `?v=20270102r1a1`；`suzu-home.css?v=20261221b` → `?v=20270102r1a1`。
- 改动面：教程入口全面改为稳定 `platform → article_id` 映射
  （windows 3／macos 6／android 7／ios 8，删除原 tutorialTitles
  标题映射）；安卓仪表盘第四行由隐藏改为直达 id=7、第四行文案
  四平台统一「查看本设备安装教程」；下载抽屉内可切换平台并带
  安卓教程按钮、iOS 商店口径文案与知识库页二维码（自带 QR
  编码、无订阅信息）；知识库列表页顶部设备选择＋「第一次使用」
  入口、id=5 条款徽标（按 ID 取现行标题定位）。
- 复验：`node --check theme/suzu/assets/suzu-home.js`；
  `tests/js/suzu-home-*.test.js` 与 `tests/js/suzu-r2p2075-home.test.js`
  （含 R1-A1 新增 `suzu-home-guide-r1a1.test.js`：映射断言＋QR
  矩阵与独立实现交叉对账）。

## H. R1-A2 权益六状态批（2027-01-02，指南改版 R1 线）

`suzu-home.js` / `suzu-home.css` 为受维护源码（非 bundle 补丁点），
本节只登记其壳指纹递增与改动面备查：

- 指纹：`theme/suzu/dashboard.blade.php` 中 `suzu-home.js?v=20270102r1a1`
  → `?v=20270102r1a2`；`suzu-home.css?v=20270102r1a1` → `?v=20270102r1a2`。
- 改动面：新增 `entitlementState` 六状态判定（组合 plan_id／
  expired_at／u+d 与 transfer_enable，不单靠 created_at+2h 启发式）；
  首屏「开始安装」CTA 条（含当前平台名，试用中显示开通文案＋实时
  剩余时间）；第一步标题/副标题按六状态改写；倒计时行按 PLAN 4.3
  两态文案并直达本平台教程（A1 ID 映射）；权益读取失败显示
  「暂时无法确认」＋重试，禁止呈现为未购买；窄屏上下两行排布。
- 复验：`node --check theme/suzu/assets/suzu-home.js`；
  `tests/js/suzu-home-*.test.js`（含 R1-A2 新增
  `suzu-home-guide-r1a2.test.js`：六状态判定表＋DOM 呈现断言）。
