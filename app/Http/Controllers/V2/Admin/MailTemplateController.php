<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\MailTemplate;
use App\Services\MailService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class MailTemplateController extends Controller
{
    public function list()
    {
        $dbTemplates = MailTemplate::all()->keyBy('name');

        $result = [];
        foreach (MailTemplate::TEMPLATES as $name => $meta) {
            $db = $dbTemplates->get($name);
            $result[] = [
                'name' => $name,
                'label' => $meta['label'],
                'customized' => $db !== null,
                'subject' => $db?->subject,
                'updated_at' => $db?->updated_at?->timestamp,
            ];
        }

        return $this->success($result);
    }

    public function get(Request $request)
    {
        $name = $request->input('name');
        $meta = MailTemplate::getMeta($name);
        if (!$meta) {
            return $this->fail([404, '模板不存在']);
        }

        $db = MailTemplate::where('name', $name)->first();

        return $this->success([
            'name' => $name,
            'label' => $meta['label'],
            'required_vars' => $meta['required_vars'],
            'optional_vars' => $meta['optional_vars'],
            'customized' => $db !== null,
            'subject' => $db?->subject ?? $this->getDefaultSubject($name),
            'content' => $db?->content ?? $this->getDefaultContent($name),
        ]);
    }

    public function save(Request $request)
    {
        $params = $request->validate([
            'name' => 'required|string',
            'subject' => 'required|string|max:255',
            'content' => 'required|string',
        ]);

        $meta = MailTemplate::getMeta($params['name']);
        if (!$meta) {
            return $this->fail([404, '模板不存在']);
        }

        $errors = MailTemplate::validateContent($params['name'], $params['content']);
        if (!empty($errors)) {
            return $this->fail([422, implode('; ', $errors)]);
        }

        MailTemplate::updateOrCreate(
            ['name' => $params['name']],
            ['subject' => $params['subject'], 'content' => $params['content']]
        );
        Cache::forget("mail_template:{$params['name']}");

        return $this->success(true);
    }

    public function reset(Request $request)
    {
        $name = $request->input('name');
        $meta = MailTemplate::getMeta($name);
        if (!$meta) {
            return $this->fail([404, '模板不存在']);
        }

        MailTemplate::where('name', $name)->delete();
        Cache::forget("mail_template:{$name}");
        return $this->success(true);
    }

    public function test(Request $request)
    {
        $name = $request->input('name');
        $meta = MailTemplate::getMeta($name);
        if (!$meta) {
            return $this->fail([404, '模板不存在']);
        }

        // F-P-07-01: the recipient must be a valid email address when
        // supplied; an arbitrary string must never reach the mailer
        // under the site's name.
        $email = $request->input('email', $request->user()->email);
        if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $this->fail([422, '邮箱格式不正确']);
        }
        $testVars = $this->getTestVars($name);

        try {
            $log = MailService::sendEmail([
                'email' => $email,
                'subject' => $this->getTestSubject($name),
                'template_name' => $name,
                'template_value' => $testVars,
            ]);

            // F-P-07-03: sendEmail's return shape is not guaranteed to
            // carry an 'error' key; read it defensively.
            // F-P-07-02: SMTP / transport error details (hosts, auth
            // responses) go to the server log only, never to the client.
            $error = is_array($log) ? ($log['error'] ?? null) : null;
            if ($error) {
                Log::error('Mail template test send failed', ['template' => $name, 'error' => $error]);
                return $this->fail([500, '发送失败']);
            }
            return $this->success(true);
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '发送失败']);
        }
    }

    // F-P-07-05: test subject, test vars and default subject for one
    // template live in ONE table. Previously the template-name list was
    // written three times (getTestSubject / getTestVars /
    // getDefaultSubject) and renaming or adding a template meant editing
    // all three; the getters below now read from this single fixture.
    private function templateFixtures(string $name): array
    {
        $appName = admin_setting('app_name', 'Suzu');
        $appUrl = admin_setting('app_url', 'https://example.com');

        return match ($name) {
            'verify' => [
                'test_subject' => "{$appName} - 验证码测试",
                'default_subject' => "{$appName} - 邮箱验证码",
                'test_vars' => [
                    'name' => $appName,
                    'code' => '123456',
                    'url' => $appUrl,
                    'ttl_minutes' => 5,
                    'expires_text' => '5 分钟 / 5 minutes',
                ],
            ],
            'notify' => [
                'test_subject' => "{$appName} - 通知测试",
                'default_subject' => "{$appName} - 站点通知",
                'test_vars' => [
                    'name' => $appName,
                    'content' => '这是一封测试通知邮件。',
                    'url' => $appUrl,
                ],
            ],
            'remindExpire' => [
                'test_subject' => "{$appName} - 到期提醒测试",
                'default_subject' => "{$appName} - 服务即将到期",
                'test_vars' => [
                    'name' => $appName,
                    'url' => $appUrl,
                    'expired_at' => date('Y-m-d H:i', time() + 3600),
                ],
            ],
            'remindTraffic' => [
                'test_subject' => "{$appName} - 流量提醒测试",
                'default_subject' => "{$appName} - 流量使用提醒",
                'test_vars' => [
                    'name' => $appName,
                    'url' => $appUrl,
                    'used' => '160 GB',
                    'total' => '200 GB',
                    'percent' => 80,
                ],
            ],
            'mailLogin' => [
                'test_subject' => "{$appName} - 登录链接测试",
                'default_subject' => "{$appName} - 邮件登录",
                'test_vars' => [
                    'name' => $appName,
                    'link' => $appUrl . '/login?token=test-token',
                    'url' => $appUrl,
                    'ttl_minutes' => 5,
                    'expires_text' => '5 分钟 / 5 minutes',
                ],
            ],
            'resetSubscription' => [
                'test_subject' => "{$appName} - 订阅重置测试",
                'default_subject' => "{$appName} - 订阅链接已重置",
                'test_vars' => [
                    'name' => $appName,
                    'content' => '您的订阅链接已完成安全重置，旧链接已立即失效。',
                    'content_en' => 'Your subscription link has been securely reset and the old link is no longer valid.',
                    'url' => $appUrl,
                    'variant' => 'security_reset',
                ],
            ],
            'machine' => [
                'test_subject' => "{$appName} - 履约通知测试",
                'default_subject' => "{$appName} - 独享整机通知",
                'test_vars' => [
                    'name' => $appName,
                    'content' => '您的独享整机部署进度更新。',
                    'content_en' => 'Deployment update for your dedicated machine.',
                    'url' => $appUrl,
                    'region_name' => '东京',
                    'status' => '部署中',
                ],
            ],
            default => [
                'test_subject' => "{$appName} - 邮件测试",
                'default_subject' => "{$appName}",
                'test_vars' => ['name' => $appName, 'url' => $appUrl],
            ],
        };
    }

    private function getTestSubject(string $name): string
    {
        return $this->templateFixtures($name)['test_subject'];
    }

    private function getTestVars(string $name): array
    {
        return $this->templateFixtures($name)['test_vars'];
    }

    private function getDefaultSubject(string $name): string
    {
        return $this->templateFixtures($name)['default_subject'];
    }

    private function getDefaultContent(string $name): string
    {
        $theme = 'default';
        $viewName = "mail.{$theme}.{$name}";

        try {
            $viewPath = resource_path("views/mail/{$theme}/{$name}.blade.php");
            if (file_exists($viewPath)) {
                $blade = file_get_contents($viewPath);
                return self::bladeToPlaceholder($blade);
            }
        } catch (\Throwable $e) {
            // ignore
        }

        return self::hardcodedDefault($name);
    }

    /**
     * Convert Blade syntax to {{placeholder}} syntax for editing.
     */
    private static function bladeToPlaceholder(string $blade): string
    {
        // {{$var}} → {{var}}
        $result = preg_replace('/\{\{\s*\$([a-zA-Z_]+)\s*\}\}/', '{{$1}}', $blade);
        // {!! nl2br($var) !!} → {{var}}
        // F-P-07-04: preg_replace returns null on PCRE errors (backtrack
        // limit etc.); never feed null into the next call or the string
        // return type — fall back to the unconverted template instead.
        if ($result === null) {
            return $blade;
        }
        $result2 = preg_replace('/\{!!\s*nl2br\(\$([a-zA-Z_]+)\)\s*!!\}/', '{{$1}}', $result);
        if ($result2 === null) {
            return $blade;
        }
        // {!! $var !!} → {{var}}
        $result3 = preg_replace('/\{!!\s*\$([a-zA-Z_]+)\s*!!\}/', '{{$1}}', $result2);
        return $result3 ?? $blade;
    }

    private static function hardcodedDefault(string $name): string
    {
        $layout = fn($title, $body) => <<<HTML
<div style="background: #eee">
    <table width="600" border="0" align="center" cellpadding="0" cellspacing="0">
        <tbody>
        <tr>
            <td>
                <div style="background:#fff">
                    <table width="100%" border="0" cellspacing="0" cellpadding="0">
                        <thead>
                        <tr>
                            <td valign="middle" style="padding-left:30px;background-color:#415A94;color:#fff;padding:20px 40px;font-size: 21px;">{{name}}</td>
                        </tr>
                        </thead>
                        <tbody>
                        <tr style="padding:40px 40px 0 40px;display:table-cell">
                            <td style="font-size:24px;line-height:1.5;color:#000;margin-top:40px">{$title}</td>
                        </tr>
                        <tr>
                            <td style="font-size:14px;color:#333;padding:24px 40px 0 40px">
                                尊敬的用户您好！<br /><br />{$body}
                            </td>
                        </tr>
                        </tbody>
                    </table>
                </div>
                <div>
                    <table width="100%" border="0" cellspacing="0" cellpadding="0">
                        <tbody>
                        <tr>
                            <td style="padding:20px 40px;font-size:12px;color:#999;line-height:20px;background:#f7f7f7"><a href="{{url}}" style="font-size:14px;color:#929292">返回{{name}}</a></td>
                        </tr>
                        </tbody>
                    </table>
                </div>
            </td>
        </tr>
        </tbody>
    </table>
</div>
HTML;

        return match ($name) {
            'verify' => $layout('邮箱验证码', '您的验证码是：{{code}}，请在 5 分钟内进行验证。如果该验证码不为您本人申请，请无视。'),
            'notify' => $layout('网站通知', '{{content}}'),
            'remindExpire' => $layout('服务到期提醒', '您的服务即将在24小时内到期，如需继续使用请及时续费。'),
            'remindTraffic' => $layout('流量使用提醒', '您的流量使用已达到80%，请注意流量使用情况。'),
            'mailLogin' => $layout('登入到{{name}}', '您正在登入到{{name}}, 请在 5 分钟内点击下方链接进行登入。如果您未授权该登入请求，请无视。<a href="{{link}}">{{link}}</a>'),
            default => $layout('通知', '{{content}}'),
        };
    }
}
