<?php

namespace App\Services;

use App\Jobs\SendEmailJob;
use App\Models\MailLog;
use App\Models\MailTemplate;
use App\Models\User;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class MailService
{
    // Render {{key}} / {{key|default}} placeholders.
    private static function renderPlaceholders(string $template, array $vars): string
    {
        if ($template === '' || empty($vars)) {
            return $template;
        }

        return (string) preg_replace_callback('/\{\{\s*([a-zA-Z0-9_.-]+)(?:\|([^}]*))?\s*\}\}/', function ($m) use ($vars) {
            $key = $m[1] ?? '';
            $default = array_key_exists(2, $m) ? trim((string) $m[2]) : null;

            if (!array_key_exists($key, $vars) || $vars[$key] === null || $vars[$key] === '') {
                return $default !== null ? $default : $m[0];
            }

            $value = $vars[$key];
            if (is_bool($value)) {
                return $value ? '1' : '0';
            }
            if (is_scalar($value)) {
                return (string) $value;
            }

            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        }, $template);
    }

    /**
     * 获取需要发送提醒的用户总数
     */
    public function getTotalUsersNeedRemind(): int
    {
        return User::where(function ($query) {
            $query->where('remind_expire', true)
                ->orWhere('remind_traffic', true);
        })
            ->where('banned', false)
            ->whereNotNull('email')
            ->count();
    }

    /**
     * 分块处理用户提醒邮件
     */
    public function processUsersInChunks(int $chunkSize, ?callable $progressCallback = null): array
    {
        $statistics = [
            'processed_users' => 0,
            'expire_emails' => 0,
            'traffic_emails' => 0,
            'errors' => 0,
            'skipped' => 0,
        ];

        User::select('id', 'email', 'expired_at', 'transfer_enable', 'u', 'd', 'remind_expire', 'remind_traffic')
            ->where(function ($query) {
                $query->where('remind_expire', true)
                    ->orWhere('remind_traffic', true);
            })
            ->where('banned', false)
            ->whereNotNull('email')
            ->chunk($chunkSize, function ($users) use (&$statistics, $progressCallback) {
                $this->processUserChunk($users, $statistics);

                if ($progressCallback) {
                    $progressCallback();
                }

                // 定期清理内存
                if ($statistics['processed_users'] % 2500 === 0) {
                    gc_collect_cycles();
                }
            });

        return $statistics;
    }

    /**
     * 处理用户块
     */
    private function processUserChunk($users, array &$statistics): void
    {
        foreach ($users as $user) {
            try {
                $statistics['processed_users']++;
                $emailsSent = 0;

                // 检查并发送过期提醒
                if ($user->remind_expire && $this->shouldSendExpireRemind($user)) {
                    // F-P-25-04: count only reminders actually dispatched;
                    // a dedup/guard early return is not a sent email.
                    if ($this->remindExpire($user)) {
                        $statistics['expire_emails']++;
                        $emailsSent++;
                    }
                }

                // 检查并发送流量提醒
                if ($user->remind_traffic && $this->shouldSendTrafficRemind($user)) {
                    if ($this->remindTraffic($user)) {
                        $statistics['traffic_emails']++;
                        $emailsSent++;
                    }
                }

                if ($emailsSent === 0) {
                    $statistics['skipped']++;
                }

            } catch (\Exception $e) {
                $statistics['errors']++;

                Log::error('发送提醒邮件失败', [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'error' => $e->getMessage()
                ]);
            }
        }
    }

    /**
     * 检查是否应该发送过期提醒
     */
    private function shouldSendExpireRemind(User $user): bool
    {
        if ($user->expired_at === NULL) {
            return false;
        }
        $expiredAt = $user->expired_at;
        $now = time();
        if (($expiredAt - 86400) < $now && $expiredAt > $now) {
            return true;
        }
        return false;
    }

    /**
     * 检查是否应该发送流量提醒
     */
    private function shouldSendTrafficRemind(User $user): bool
    {
        if ($user->transfer_enable <= 0) {
            return false;
        }

        $usedBytes = $user->u + $user->d;
        $usageRatio = $usedBytes / $user->transfer_enable;

        // 流量使用超过80%时发送提醒
        return $usageRatio >= 0.8;
    }

    public function remindTraffic(User $user): bool
    {
        if (!$user->remind_traffic)
            return false;
        if (!$this->remindTrafficIsWarnValue($user->u, $user->d, $user->transfer_enable))
            return false;
        $flag = CacheKey::get('LAST_SEND_EMAIL_REMIND_TRAFFIC', $user->id);
        // F-P-25-02: Cache::add is atomic — the previous get-then-put
        // check-then-act let two concurrent calls both pass the check
        // and dispatch duplicate reminders.
        if (!Cache::add($flag, 1, 24 * 3600))
            return false;

        $usedBytes = (int) $user->u + (int) $user->d;
        $totalBytes = (int) $user->transfer_enable;
        $percent = $totalBytes > 0 ? (int) floor(($usedBytes / $totalBytes) * 100) : 0;

        SendEmailJob::dispatch([
            'email' => $user->email,
            'event_key' => 'remind_traffic',
            'template_name' => 'remindTraffic',
            'template_value' => [
                'name' => admin_setting('app_name', 'Suzu'),
                'url' => admin_setting('app_url'),
                'used' => self::formatBytes($usedBytes),
                'total' => self::formatBytes($totalBytes),
                'percent' => $percent,
            ]
        ]);
        return true;
    }

    public function remindExpire(User $user): bool
    {
        if (!$this->shouldSendExpireRemind($user)) {
            return false;
        }

        // F-P-25-03: same 24h atomic dedup flag as remindTraffic; the
        // shouldSend window is 24h wide, so without it every scheduler
        // rerun / manual rerun / concurrent instance re-sent the reminder.
        $flag = CacheKey::get('LAST_SEND_EMAIL_REMIND_EXPIRE', $user->id);
        if (!Cache::add($flag, 1, 24 * 3600)) {
            return false;
        }

        SendEmailJob::dispatch([
            'email' => $user->email,
            'event_key' => 'remind_expire',
            'template_name' => 'remindExpire',
            'template_value' => [
                'name' => admin_setting('app_name', 'Suzu'),
                'url' => admin_setting('app_url'),
                'expired_at' => $user->expired_at ? date('Y-m-d H:i', (int) $user->expired_at) : '',
            ]
        ]);
        return true;
    }

    /** Human-readable byte size, used so mail copy and trigger maths share one source. */
    public static function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = (int) floor(log($bytes, 1024));
        $i = min($i, count($units) - 1);
        $value = $bytes / (1024 ** $i);
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.') . ' ' . $units[$i];
    }

    private function remindTrafficIsWarnValue($u, $d, $transfer_enable)
    {
        $ud = $u + $d;
        if (!$ud)
            return false;
        if (!$transfer_enable)
            return false;
        $percentage = ($ud / $transfer_enable) * 100;
        // F-P-25-04: aligned with shouldSendTrafficRemind() (>= 0.8); the
        // former >= 100% cap silently suppressed reminders for exactly
        // the users most over quota.
        if ($percentage < 80)
            return false;
        return true;
    }

    /**
     * 发送邮件
     *
     * @param array $params 包含邮件参数的数组，必须包含以下字段：
     *   - email: 收件人邮箱地址
     *   - subject: 邮件主题
     *   - template_name: 邮件模板名称，例如 "welcome" 或 "password_reset"
     *   - template_value: 邮件模板变量，一个关联数组，包含模板中需要替换的变量和对应的值
     * @return array 包含邮件发送结果的数组，包含以下字段：
     *   - email: 收件人邮箱地址
     *   - subject: 邮件主题
     *   - template_name: 邮件模板名称
     *   - error: 如果邮件发送失败，包含错误信息；否则为 null
     * @throws \InvalidArgumentException 如果 $params 参数缺少必要的字段，抛出此异常
     */
    public static function sendEmail(array $params)
    {
        // F-P-25-05: enforce the docblock contract — a missing recipient
        // (or neither subject nor event_key to resolve one from, and
        // neither template_name nor event_key) is an InvalidArgumentException,
        // not an undefined-key error deep in the send/log path.
        $missing = [];
        if (empty($params['email']) || !is_string($params['email'])) {
            $missing[] = 'email';
        }
        if (empty($params['subject']) && empty($params['event_key'])) {
            $missing[] = 'subject';
        }
        if (empty($params['template_name']) && empty($params['event_key'])) {
            $missing[] = 'template_name';
        }
        if ($missing) {
            throw new \InvalidArgumentException('MailService::sendEmail missing required field(s): ' . implode(', ', $missing));
        }
        if (admin_setting('email_host')) {
            Config::set('mail.host', admin_setting('email_host', config('mail.host')));
            Config::set('mail.port', admin_setting('email_port', config('mail.port')));
            Config::set('mail.encryption', admin_setting('email_encryption', config('mail.encryption')));
            Config::set('mail.username', admin_setting('email_username', config('mail.username')));
            Config::set('mail.password', admin_setting('email_password', config('mail.password')));
            Config::set('mail.from.address', admin_setting('email_from_address', config('mail.from.address')));
            Config::set('mail.from.name', admin_setting('app_name', 'Suzu'));
            // F-C-01-13: the framework mailer resolves mail.mailers.smtp.*,
            // so the same admin overrides are mirrored there; the legacy
            // keys above alone no longer configure the transport.
            Config::set('mail.default', 'smtp');
            Config::set('mail.mailers.smtp.host', config('mail.host'));
            Config::set('mail.mailers.smtp.port', (int) config('mail.port'));
            Config::set('mail.mailers.smtp.encryption', config('mail.encryption'));
            Config::set('mail.mailers.smtp.username', config('mail.username'));
            Config::set('mail.mailers.smtp.password', config('mail.password'));
        }
        $email = $params['email'];
        $subject = $params['subject'] ?? '';
        $templateName = $params['template_name'] ?? '';

        // F2-E / M-1: event_key resolves the registered subject/template
        // and fixed body copy, so call sites carry no literal subjects.
        $eventKey = $params['event_key'] ?? null;
        if ($eventKey) {
            $event = MailEventRegistry::get((string) $eventKey);
            if ($event) {
                if ($templateName === '') {
                    $templateName = (string) ($event['template'] ?? '');
                    $params['template_name'] = $templateName;
                }
                if ($subject === '' && ($event['subject_mode'] ?? null) !== 'caller') {
                    $subject = MailEventRegistry::subjectFor((string) $eventKey, admin_setting('app_name', 'Suzu'));
                    $params['subject'] = $subject;
                }
                $tv = $params['template_value'] ?? [];
                if (is_array($tv) && !isset($tv['content'])) {
                    $zh = MailEventRegistry::contentFor((string) $eventKey, 'zh', is_array($tv) ? $tv : []);
                    if ($zh !== null) {
                        $tv['content'] = $zh;
                    }
                    $en = MailEventRegistry::contentFor((string) $eventKey, 'en', is_array($tv) ? $tv : []);
                    if ($en !== null && !isset($tv['content_en'])) {
                        $tv['content_en'] = $en;
                    }
                    $params['template_value'] = $tv;
                }
            }
        }

        $templateValue = $params['template_value'] ?? [];
        $vars = is_array($templateValue) ? ($templateValue['vars'] ?? []) : [];
        $contentMode = is_array($templateValue) ? ($templateValue['content_mode'] ?? null) : null;

        if (is_array($vars) && !empty($vars)) {
            $subject = self::renderPlaceholders((string) $subject, $vars);

            if (is_array($templateValue) && isset($templateValue['content']) && is_string($templateValue['content'])) {
                $templateValue['content'] = self::renderPlaceholders($templateValue['content'], $vars);
            }
        }

        if ($templateName !== 'notify' && $contentMode === 'text' && is_array($templateValue) && isset($templateValue['content']) && is_string($templateValue['content'])) {
            $templateValue['content'] = e($templateValue['content']);
        }

        $params['template_value'] = $templateValue;

        // Check for DB template override (cached to avoid per-email queries in bulk sends).
        // Cache 'none' sentinel for templates that don't exist in DB.
        $cacheKey = "mail_template:{$templateName}";
        $cached = Cache::get($cacheKey);
        if ($cached === null) {
            $dbTemplate = MailTemplate::where('name', $templateName)->first();
            Cache::put($cacheKey, $dbTemplate ?: 'none', 3600);
        } else {
            $dbTemplate = ($cached === 'none') ? null : $cached;
        }

        try {
            if ($dbTemplate) {
                $renderVars = self::buildSafeVars($templateValue, $templateName === 'notify');
                $renderedSubject = self::renderPlaceholders($dbTemplate->subject, $renderVars);
                $renderedContent = self::renderPlaceholders($dbTemplate->content, $renderVars);
                $subject = $renderedSubject ?: $subject;

                Mail::html($renderedContent, function ($message) use ($email, $subject) {
                    $message->to($email)->subject($subject);
                });
                $params['template_name'] = 'db:' . $templateName;
            } else {
                $params['template_name'] = 'mail.default.' . $templateName;
                Mail::send(
                    $params['template_name'],
                    $params['template_value'],
                    function ($message) use ($email, $subject) {
                        $message->to($email)->subject($subject);
                    }
                );
            }
            $error = null;
        } catch (\Throwable $e) {
            // F-P-25-06: \Error/TypeError must be recorded as a send
            // failure too, not escape past the MailLog entirely.
            Log::error($e);
            $error = $e->getMessage();
        }
        $log = [
            'email' => $email,
            // F-P-25-05: log the resolved local $subject, not the raw
            // $params entry that may never have been set.
            'subject' => $subject,
            'template_name' => $params['template_name'],
            'error' => $error
        ];
        try {
            MailLog::create($log);
        } catch (\Throwable $e) {
            // F-P-25-06: the log write sits outside the send outcome — a
            // logging failure after a successful send must not surface as
            // a send failure (the job would retry and double-deliver).
            Log::error('[MailService] MailLog write failed: ' . $e->getMessage());
        }
        return $log;
    }

    /**
     * Build HTML-escaped vars for DB template rendering.
     */
    private static function buildSafeVars(array $templateValue, bool $notify): array
    {
        $safe = [];
        foreach ($templateValue as $key => $value) {
            if (is_scalar($value)) {
                $safe[$key] = e((string) $value);
            }
        }
        if (isset($templateValue['content'])) {
            $content = (string) $templateValue['content'];
            $contentMode = $templateValue['content_mode'] ?? null;
            $safe['content'] = match (true) {
                $notify => nl2br(e($content)),
                $contentMode === 'text' => nl2br($content),
                default => $content,
            };
        }
        return $safe;
    }
}
