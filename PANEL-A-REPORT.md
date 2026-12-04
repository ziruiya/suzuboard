# PANEL-A 施工报告

分支 `fix/audit-panel-a`，基线 `7250a155`。覆盖 H-05、H-01、H-09。提交留在本地，未推送、未部署，未访问生产容器或生产数据库。

## 改动文件

| 项目 | 文件 |
| --- | --- |
| H-05 共用发证与吊销事务 | `app/Services/AuthService.php` |
| H-05 三个签发入口及认证快照 | `app/Http/Controllers/V1/Passport/AuthController.php`、`app/Services/Auth/LoginService.php`、`app/Services/Auth/RegisterService.php`、`app/Services/Auth/MailLinkService.php` |
| H-05 自助改密、后台改密、后台封禁及命令行重置 | `app/Http/Controllers/V1/User/UserController.php`、`app/Http/Controllers/V2/Admin/UserController.php`、`app/Console/Commands/ResetPassword.php` |
| H-01 webhook 精确校验 | `app/Http/Controllers/V1/Guest/TelegramController.php`、`app/Http/Middleware/TrimStrings.php` |
| H-09 生成与限次查重 | `app/Models/GiftCardCode.php` |
| 测试 | `tests/Feature/Passport/AuthIssuanceMysqlTest.php`、`tests/Feature/Passport/AuthTicketRevocationTest.php`、`tests/Feature/Audit/TelegramWebhookValidationTest.php`、`tests/Feature/Audit/GiftCardCodeGenerationTest.php` |
| 报告 | `PANEL-A-REPORT.md` |

## 定向验证

H-05 使用 UMIDORI 上既有 MySQL 8.0 镜像和 LOG-2 的隔离 Docker 网络做法，使用迁移初始化独立空库。MySQL 8.0.46 上通过 5 项、41 个断言。

| 用例 | 结果 |
| --- | --- |
| a 发证先持用户行锁 | 通过。进程间屏障放行吊销，在 `performance_schema` 观察到吊销连接等待 `v2_user` 行锁。发证提交后吊销提交，该用户存活令牌为 0。 |
| b 吊销先提交 | 通过。第二连接提交吊销后，先前完成认证的请求进入发证事务，返回 403，存活令牌为 0。 |
| c 改密先提交 | 通过。初始连接用旧密码完成认证，第二连接完成真实密码重置，随后发证返回 403，存活令牌为 0。 |
| d 封禁期间登录 | 通过。封禁后密码登录被拒；已完成认证的请求在锁内也被拒绝发证，返回 403。 |
| e 新凭据登录 | 通过。第二连接重置密码并吊销后，新密码通过认证并签发 1 枚可查询会话。 |

H-01 共 12 项通过。正确摘要返回 200；错误摘要、空配置、缺失配置、纯空白配置、缺失输入、null、整数、布尔、数组、对象、带空格摘要均返回 401。

H-09 共 3 项通过。批量生成 256 枚 `PROMO-` 码，全部匹配 12 位大写十六进制后缀且互异；桩固定首个候选为数据库已有值，生成器重试后采用下一候选；连续 10 次碰撞后抛异常。MySQL 实测 `v2_gift_card_code.code` 已有唯一索引 `v2_gift_card_code_code_unique`。

H-01、H-09 与既有票据回归的最终串行定向组合通过 23 项、303 个断言。全部变更 PHP 文件通过语法检查。

## 全量回归对账

串行运行仓库配置下的完整 PHPUnit 套件，使用独立 SQLite 文件以保持与归档基线的运行方式一致。真实 MySQL 的 a–e 已另行通过。

| 项目 | 结果 |
| --- | ---: |
| 用例 | 982 |
| 断言 | 65,373 |
| 错误 | 36 |
| 失败 | 7 |
| 跳过 | 9 |
| 匹配基线的错误及失败名称 | 43 |
| 新增名称 | 0 |
| 缺失名称 | 0 |

基线取自前批 `/root/baseline-sorted.txt`，与 `/root/log2-2a-panel-failures2.txt` 的 43 个名称一致。直接从本次 JUnit 提取错误及失败的完整测试名并逐名比对。五个 MySQL 专项在默认全量运行中跳过，在独立 MySQL 测试中全部通过。

验证日志和 JUnit 位于 `/tmp/panel-a-evidence/`。逐名对账结果见 `matched.txt`、`added.txt`、`missing.txt`。

## 范围与环境

- 无偏离施工单。所有应用发证入口均传版本快照。快捷登录在锁内复核原会话。自助改密继续保留当前会话。命令行重置纳入版本更新和旧会话吊销。
- 跳过字符串去空白仅作用于 webhook 的 `access_token`，确保带空白的摘要被拒。ConfigController 注册链及 `personal_access_tokens` 表结构保持原样。
- PHPUnit 串行。PHP 绑定一个 CPU 核且内存上限 2 GiB，独立 MySQL 容器限制为 0.65 核及 2 GiB。测试容器、专用网络及匿名卷已清理，监测期间无 Docker unhealthy 事件。
