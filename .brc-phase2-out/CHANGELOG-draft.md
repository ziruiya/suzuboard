# BRC 二期支付批变更草案

基线 0b2bb3d，分支 brc-phase2-pay。未发布版本。路径均相对工作树。

| 文件 | 变更 |
|---|---|
| .gitignore | 排除 storage/secrets |
| app/Contracts/PaymentInterface.php | 声明独立核验和查单 |
| app/Services/Plugin/AbstractPlugin.php | 不支持查单的缺省实现 |
| plugins-core/Epay/Plugin.php | 单次配置端点查单，超时及传输失败关闭完成权 |
| app/Services/PaymentService.php | 解析运行时密钥，限定实例、能力，表单空钥 |
| app/Services/Payment/PaymentSecretException.php | 无明文的解析异常 |
| app/Services/Payment/PaymentSecretStore.php | 路径登记、校验、读取与原子轮换 |
| app/Services/Payment/PaymentSecurityAlertService.php | 管理员消息及失败日志 |
| app/Services/Payment/PaymentVerdict.php | 事实结论枚举 |
| app/Services/Payment/PaymentSource.php | 四来源枚举 |
| app/Services/Payment/VerifiedPaymentFact.php | 身份优先的查询、冻结报价匹配和复核 |
| app/Services/Payment/PaymentEvents.php | 规范摘要与只追加事件 |
| app/Services/Payment/PaymentSettlement.php | 锁内冲突、收据、重放、状态推进，提交后告警 |
| app/Services/Payment/PaymentQueue.php | 待确认范围、取消订单去重与积压 |
| app/Services/Payment/PaymentReleaseState.php | 四状态枚举 |
| app/Services/Payment/PaymentReleaseStateService.php | 数据库状态与合法迁移 |
| app/Services/OrderService.php | 完成权事务、提交后派发、人工审计和旧路径限制 |
| app/Http/Controllers/V1/Guest/PaymentController.php | 签后核验替换回调自报证据 |
| app/Http/Controllers/V2/Admin/OrderController.php | 强制非空备注、记录操作者 |
| app/Http/Controllers/V2/Admin/PaymentController.php | 保存与启用硬门、读审计、指纹和写入 |
| app/Jobs/PollPaymentVerificationJob.php | 补偿查单、失败重试和终态高警 |
| app/Console/Commands/PollPendingPayments.php | 双段扫描、成功时间和积压告警 |
| app/Console/Commands/PaymentMonthlyReport.php | 分列对账和人工逐笔明细 |
| app/Console/Commands/PaymentRelease.php | 状态查询及迁移命令 |
| app/Console/Kernel.php | 每五分钟互斥调度 |
| config/payment-entrypoints.php | E1–E9 正本 |
| config/payment-secrets.php | 空的补充引用登记 |
| database/migrations/2026_12_15_000001_create_payment_verification_tables.php | 核验事件和交易绑定 |
| tests/Feature/Payment/PaymentFixtures.php | 提取原有订单及插件夹具 |
| tests/Feature/Payment/QueriesTestPayments.php | 旧测试补齐冻结报价和虚构查单响应 |
| tests/Feature/Payment/VerificationCase.php | HTTP 和 Telegram 替身、用户及订单 |
| tests/Feature/Payment/VerifiedPaymentTest.php | 判定、状态机、数据库约束和补偿 |
| tests/Feature/Payment/PaymentGovernanceTest.php | 插件、密钥、人工和报表 |
| tests/Feature/Payment/PaymentFaultWindowsTest.php | W1–W6 中断恢复 |
| tests/Feature/Payment/MoneyBatch1FixTest.php | 取消收据、人工备注 |
| tests/Feature/Payment/MoneyP2FixTest.php | 历史实例和收据冲突改走查单事实 |
| tests/Feature/Payment/PaymentNotifyReconciliationTest.php | 回调并发、收据和币种 |
| tests/Feature/Payment/PaymentP1FixTest.php | 签名、查单和币种契约 |

## 旧断言变更明细

- MoneyBatch1Fix 首笔取消迟付从订单字段改查收据表，订单 paid_at、callback_no 保持空。低于冻结报价从应答成功改为 400。缺金额仍失败，缺自报币种改为按独立查单 CNY 合同入账。
- MoneyBatch1Fix 重复通知只留一笔收据。第二笔不同交易与陈旧快照并发用例均检查两笔独立收据且订单未变。保存被否决的注入点移到 OrderReceipt。两笔人工确认各补独立备注。
- PaymentNotifyReconciliation 三个取消状态到达场景均将首笔计入收据，完成单和待付单仍检查单次发放。回调自称外币不能覆盖上游单币种合同。
- MoneyP2Fix 原先通过反射调用 handle 的历史报价、额外付款、跨单同号和异额重放改经查单及事务。币种冲突改为账本已有 USD 与查单 CNY 冲突，拒绝覆盖。删去按回调自报外币直接应答成功的旧分支。
- PaymentP1Fix 缺自报币种改查 CNY 契约，缺查单金额继续拒绝。EPay 入口缺签名所需金额仍 422。正常、少付、手续费等既有 HTTP 夹具增加 attempt 和查单替身，不以回调自报作为付款依据。

## 审查包

- CHANGELOG-draft.md 为本清单，reconciliation.md 为条款及回归对照，open-items.md 为未决项和 M14 草案。
- test-evidence 下 baseline 和 candidate 各有 Payment、OpsRegistry、Unit、Subscribe、Passport 原始输出。candidate-new.txt 单列新增测试，redis.txt 记录临时服务启停。
