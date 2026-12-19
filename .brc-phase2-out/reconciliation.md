# BRC 二期支付批冻结条款对账

对账依据为工作树 BRC-PHASE2-SPEC.md 全文，冻结稿章节编号沿用该规格。范围为施工及自测，未作上线签收。

| 规格与冻结条款 | 实现和核对位置 |
|---|---|
| §0 INV-8、§0.2 M06 | 采用提供的六文件绑定与查单契约。Epay Plugin 仅访问配置 URL 的 api.php，pid 与 key 联合鉴权，trade_no 是上游身份，api_trade_no 只写 detail。币种来源 contract。 |
| §1.1–1.2、§2.1 CR-15 | VerifiedPaymentFact 只读、私有构造，PaymentSource 四来源，PaymentVerdict 十一项。PaymentEvents 单独接收人工、插件和迁移事件。VerifiedPaymentTest 检查枚举、摘要和重放追加。 |
| §1.3 R3-B M05 | query 先判可用性、已付身份、订单、pid、渠道，再找同实例冻结报价。同额最新、历史单列、跨实例无法区分留待确认。recheck 复核锁内订单、实例和报价。PaymentSettlement 查绑定及两个旧账本。 |
| §1.4 M06 | 2026_12_15_000001 幂等建表、整型时间、独立绑定唯一索引。事件仅 INSERT，追加性由应用写路径保证。收据 callback_no 使用真实上游号。 |
| §1.5 十步 | ① Epay 2s/5s 单次请求，不跟随重定向 ② query 生成事实 ③ OrderService 开事务 ④ lockCurrentOrder ⑤ recheck ⑥ settle 查询交易占用 ⑦ 事件、绑定及 PROCESSING 原子写入 ⑧ 提交 ⑨ afterCommit dispatchSync ⑩ CheckOrder 重派。VerifiedPaymentTest 验证事务层级、写失败回滚。 |
| §1.6、§2.1 SEC-B | Guest notify 先验签，再验能力并查单。拒绝、不可用不答成功。已付及取消的不同交易进入独立收据，重放核对订单、金额、币种。 |
| §2.1–2.2 SEC-C1、§2.2 M11、DR-18 | Kernel 每五分钟单服务器互斥，PollPendingPayments 180 秒至两小时，近七天取消单第二段按事件去重。PollPaymentVerificationJob 在 order_handle 重试三次，间隔 15/60 秒。PaymentQueue 提供未收敛订单和积压计数，包含未绑定已付事实。 |
| §2.3 R3-C M09/M10 | PaymentReleaseStateService 从 v2_settings 实时读，迁移命令、十五分钟门、日志、告警、事件。观察和准备期同样隔离并记 legacy_would，强制期拒绝旧网关证据，暂停保留事实不自动发放。 |
| §2.4 U5 | SEC-C2 后置及范围差异见 open-items。 |
| §3.1、冻结 §2.0 E1–E9 | config/payment-entrypoints.php 登记入口、位置、信任锚、处置。VerifiedPaymentTest 检查清单及 E1。 |
| §3.2 M08、DR-16 | PaymentInterface 和 AbstractPlugin 缺省无能力，只有 Epay 覆盖。Guest、PaymentService、轮询及管理保存和启用均校验。评审号只放行管理启用。PaymentGovernanceTest 假插件。 |
| §4 M-12、M12、月度对账 | Admin OrderController 校验 note，OrderService 同事务写 manual_paid 和记名备注。PaymentMonthlyReport 关联绑定的原始核验事件，重放不增加分子，人工逐笔输出。 |
| §4、冻结 §2.8/§2.9 CR-13 | PaymentSecurityAlertService 仅管理员 Telegram。重复交易、签后查无、高频不可用、积压、任务失败、迟到付款、暂停、历史报价、额外收款、迁移分级。测试替身不实际发送。 |
| §5、冻结 §2.3 DR-20、M14 | PaymentSecretStore 先匹配 OpsRegistry 和补充映射，路径约束，JSON key/version/rotated_at，失败抛错及高警。PaymentService 内存注钥，后台指纹、版本、来源、空钥保留，写入原子替换。风险边界和裁决草案见 open-items。 |
| §6 R3-B M07 | PaymentFaultWindowsTest 以同步队列事件、模型回调和 Hook 等效中断。W1 提交后首次派发，W2 用户保存后订单完成前，W3 完成提交后返回前，W4 第二单入队，W5 两次查单交错，W6 连续三次任务失败并调用 failed 后手动扫描。未杀进程。 |
| §7 | test-evidence 保留各套件基线和候选原始输出。既有测试预期调整见 CHANGELOG-draft。 |

## 可复核环境与命令

- 基线在 0b2bb3d 原始工作树运行，候选源码在基线五组结束后才写入应用路径。PHP 8.4.28，PHPUnit 11.5.27。初始工作树无 vendor，按 composer.lock 安装，未改锁文件。主机缺少 ext-curl，Composer 安装时忽略该平台检查，两轮环境相同。HTTP 使用 Laravel 假响应，不代表真实网络联通性。
- 测试环境用 phpunit.xml，回环 Redis 127.0.0.1:25871，关闭持久化。进程记录见 test-evidence/redis.txt。每组独立串行，原始标准输出及错误输出合并保存在对应 txt。Payment 全组已含 candidate-new 的用例，汇总不重复计数。
- 每组调用 `flock /root/brc-build.lock nice -n 10 taskset -c 0-3 vendor/bin/phpunit --colors=never <目录>`，目录依次为 tests/Feature/Payment、tests/Feature/OpsRegistry、tests/Unit、tests/Feature/Subscribe、tests/Feature/Passport。新增套件另附 --testdox 逐例输出。
- 事务外断言使用查询时的数据库事务层级与请求前层级相等，以排除 RefreshDatabase 包裹测试本身的外层事务。W1–W3 用真实 OrderHandleJob 校验权益有效期，W4–W6 用同步队列和重放校验。并发等效为确定性顺序交错，未在生产数据库上做并发压测。

## 回归结果

| 套件 | 基线用例 / 断言 | 候选用例 / 断言 | 结果 |
|---|---:|---:|---|
| Payment | 74 / 349 | 108 / 569 | 全过 |
| OpsRegistry | 20 / 81 | 20 / 81 | 全过 |
| Unit | 119 / 389 | 119 / 389 | 全过 |
| Subscribe | 57 / 507 | 57 / 507 | 全过 |
| Passport | 39 / 121 | 39 / 121 | 两轮均失败 2、跳过 5 |
| 合计 | 309 / 1447 | 343 / 1667 | 未新增失败或跳过 |

新增套件独立执行 34 项、221 个断言全部通过，含 M07 六窗。全部候选代码对应 e99542e。Passport 两轮原始输出去除 Time 行后相同。
