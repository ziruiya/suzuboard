<?php

namespace Plugin\Telegram;

use App\Models\Order;
use App\Models\User;
use App\Services\Plugin\AbstractPlugin;
use App\Services\Plugin\HookManager;
use App\Services\TelegramService;
use App\Utils\Helper;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class Plugin extends AbstractPlugin
{
  protected array $commands = [];
  protected TelegramService $telegramService;

  protected array $commandConfigs = [
    '/start' => ['description' => '开始使用', 'handler' => 'handleStartCommand'],
    '/bind' => ['description' => '绑定账号', 'handler' => 'handleBindCommand'],
    '/traffic' => ['description' => '查看流量', 'handler' => 'handleTrafficCommand'],
    '/getlatesturl' => ['description' => '获取订阅链接', 'handler' => 'handleGetLatestUrlCommand'],
    '/unbind' => ['description' => '解绑账号', 'handler' => 'handleUnbindCommand'],
  ];

  public function boot(): void
  {
    $this->telegramService = new TelegramService();
    $this->registerDefaultCommands();

    $this->filter('telegram.message.handle', [$this, 'handleMessage'], 10);
    $this->listen('telegram.message.unhandled', [$this, 'handleUnknownCommand'], 10);
    $this->listen('telegram.message.error', [$this, 'handleError'], 10);
    $this->filter('telegram.bot.commands', [$this, 'addBotCommands'], 10);
    $this->listen('payment.notify.success', [$this, 'sendPaymentNotify'], 10);
  }

  public function sendPaymentNotify(Order $order): void
  {
    if (!$this->getConfig('enable_payment_notify', true)) {
      return;
    }

    $payment = $order->payment;
    if (!$payment) {
      Log::warning('支付通知失败：订单关联的支付方式不存在', ['order_id' => $order->id]);
      return;
    }

    $user = User::find($order->user_id);
    if (!$user) {
      Log::warning('支付通知失败：订单关联的用户不存在', ['order_id' => $order->id]);
      return;
    }

    $plan = $order->plan;

    $message = sprintf(
      "💰成功收款%s元\n" .
      "———————————————\n" .
      "支付接口：%s\n" .
      "支付渠道：%s\n" .
      "本站订单：`%s`\n" .
      "购买套餐：%s\n" .
      "用户编号：%s\n" .
      "用户账号：%s",
      // F-G-01-49: fixed two-decimal rendering (10.50, not 10.5).
      number_format($order->total_amount / 100, 2, '.', ''),
      Helper::escapeMarkdown($payment->payment),
      Helper::escapeMarkdown($payment->name),
      $order->trade_no,
      $plan ? Helper::escapeMarkdown($plan->name) : '未知套餐',
      $order->user_id,
      Helper::escapeMarkdown($user->email)
    );
    $this->telegramService->sendMessageWithAdmin($message, true);
  }

  protected function registerDefaultCommands(): void
  {
    foreach ($this->commandConfigs as $command => $config) {
      $this->registerTelegramCommand($command, [$this, $config['handler']]);
    }

  }

  public function registerTelegramCommand(string $command, callable $handler): void
  {
    $this->commands['commands'][$command] = $handler;
  }

  public function registerReplyHandler(string $regex, callable $handler): void
  {
    $this->commands['replies'][$regex] = $handler;
  }

  /**
   * 发送消息给用户
   */
  protected function sendMessage(object $msg, string $message): void
  {
    $this->telegramService->sendMessage($msg->chat_id, $message, 'markdown');
  }

  /**
   * 检查是否为私聊
   */
  protected function checkPrivateChat(object $msg): bool
  {
    if (!$msg->is_private) {
      $this->sendMessage($msg, '请在私聊中使用此命令');
      return false;
    }
    return true;
  }

  /**
   * 获取绑定的用户
   */
  protected function getBoundUser(object $msg): ?User
  {
    $user = User::where('telegram_id', $msg->chat_id)->first();
    if (!$user) {
      $this->sendMessage($msg, '请先绑定账号');
      return null;
    }
    return $user;
  }

  public function handleStartCommand(object $msg): void
  {
    $welcomeTitle = $this->getConfig('start_welcome_title', '🎉 欢迎使用 Suzu Telegram Bot！');
    $botDescription = $this->getConfig('start_bot_description', '🤖 我是您的专属助手，可以帮助您：\\n• 绑定您的 Suzu 账号\\n• 查看流量使用情况\\n• 获取最新订阅链接\\n• 管理账号绑定状态');
    $footer = $this->getConfig('start_footer', '💡 提示：所有命令都需要在私聊中使用');

    $welcomeText = $welcomeTitle . "\n\n" . $botDescription . "\n\n";

    $user = User::where('telegram_id', $msg->chat_id)->first();
    if ($user) {
      $welcomeText .= "✅ 您已绑定账号：{$user->email}\n\n";
      $welcomeText .= $this->getConfig('start_unbind_guide', '📋 可用命令：\\n/traffic - 查看流量使用情况\\n/getlatesturl - 获取订阅链接\\n/unbind - 解绑账号');
    } else {
      $welcomeText .= $this->getConfig('start_bind_guide', '🔗 请先绑定您的 Suzu 账号：\\n1. 登录您的 Suzu 账户\\n2. 复制您的订阅链接\\n3. 发送 /bind + 订阅链接') . "\n\n";
      $welcomeText .= $this->getConfig('start_bind_commands', '📋 可用命令：\\n/bind [订阅链接] - 绑定账号');
    }

    $welcomeText .= "\n\n" . $footer;
    $welcomeText = str_replace('\\n', "\n", $welcomeText);

    $this->sendMessage($msg, $welcomeText);
  }

  public function handleMessage(bool $handled, array $data): bool
  {
    list($msg) = $data;
    if ($handled)
      return $handled;

    try {
      return match ($msg->message_type) {
        'message' => $this->handleCommandMessage($msg),
        'reply_message' => $this->handleReplyMessage($msg),
        default => false
      };
    } catch (\Throwable $e) {
      // F-G-01-46: \Error subclasses (e.g. TypeError from a malformed
      // message object) previously escaped this fallback entirely.
      Log::error('Telegram 命令处理意外错误', [
        'command' => $msg->command ?? 'unknown',
        'chat_id' => $msg->chat_id ?? 'unknown',
        'error' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine()
      ]);

      if (isset($msg->chat_id)) {
        $this->telegramService->sendMessage($msg->chat_id, '系统繁忙，请稍后重试');
      }

      return true;
    }
  }

  protected function handleCommandMessage(object $msg): bool
  {
    if (!isset($this->commands['commands'][$msg->command])) {
      return false;
    }

    call_user_func($this->commands['commands'][$msg->command], $msg);
    return true;
  }

  protected function handleReplyMessage(object $msg): bool
  {
    if (!isset($this->commands['replies'])) {
      return false;
    }

    foreach ($this->commands['replies'] as $regex => $handler) {
      if (preg_match($regex, $msg->reply_text, $matches)) {
        call_user_func($handler, $msg, $matches);
        return true;
      }
    }

    return false;
  }

  public function handleUnknownCommand(array $data): void
  {
    list($msg) = $data;
    if (!$msg->is_private || $msg->message_type !== 'message')
      return;

    $helpText = $this->getConfig('help_text', '未知命令，请查看帮助');
    $this->telegramService->sendMessage($msg->chat_id, $helpText);
  }

  public function handleError(array $data): void
  {
    list($msg, $e) = $data;
    Log::error('Telegram 消息处理错误', [
      'chat_id' => $msg->chat_id ?? 'unknown',
      'command' => $msg->command ?? 'unknown',
      'message_type' => $msg->message_type ?? 'unknown',
      'error' => $e->getMessage(),
      'file' => $e->getFile(),
      'line' => $e->getLine()
    ]);
  }

  // FIX-R2-P2-009 (F-G-01-44): every bind failure -- unknown token,
  // account already bound, telegram already bound elsewhere, rate
  // limit -- returns this one indistinguishable message. The previous
  // distinct replies ('用户不存在' vs '该账号已经绑定了Telegram账号')
  // were a token-validity / binding-state enumeration oracle, and
  // attempts were unlimited.
  private const BIND_FAILURE_MESSAGE = '绑定失败：订阅地址无效或无法完成绑定，请核对后重试';

  public function handleBindCommand(object $msg): void
  {
    if (!$this->checkPrivateChat($msg)) {
      return;
    }

    // FIX-R2-P2-009 (F-G-01-44): cap bind attempts per telegram chat
    // (10 per 10 minutes) so tokens cannot be brute-forced through the
    // bot; hitting the cap yields the same generic failure message.
    $attemptKey = 'telegram_bind_attempts_' . ($msg->chat_id ?? 'unknown');
    $attempts = (int) Cache::get($attemptKey, 0);
    if ($attempts >= 10) {
      $this->sendMessage($msg, self::BIND_FAILURE_MESSAGE);
      return;
    }
    Cache::put($attemptKey, $attempts + 1, now()->addMinutes(10));

    $subscribeUrl = $msg->args[0] ?? null;
    if (!$subscribeUrl) {
      $this->sendMessage($msg, '参数有误，请携带订阅地址发送');
      return;
    }

    $token = $this->extractTokenFromUrl($subscribeUrl);
    if (!$token) {
      $this->sendMessage($msg, '订阅地址无效');
      return;
    }

    $user = User::where('token', $token)->first();
    if (!$user) {
      $this->sendMessage($msg, self::BIND_FAILURE_MESSAGE);
      return;
    }

    if ($user->telegram_id) {
      $this->sendMessage($msg, self::BIND_FAILURE_MESSAGE);
      return;
    }

    // FIX-P8 (F-G-01-174): one Telegram account may bind at most one user
    // account. The symmetric check above covers one account binding a
    // second Telegram; this check covers the same Telegram (chat_id)
    // already bound to a different account.
    $conflict = User::where('telegram_id', $msg->chat_id)
      ->where('id', '!=', $user->id)
      ->first();
    if ($conflict) {
      $this->sendMessage($msg, self::BIND_FAILURE_MESSAGE);
      return;
    }

    // F-G-01-45 (wave7-t2a2-009, verdict 2026-12-25): the bot command no
    // longer completes the binding. It only creates a PENDING
    // confirmation record (10-minute expiry, superseding any earlier
    // pending record for this account); the binding takes effect
    // exclusively when the account owner approves it from an
    // authenticated on-site session (TelegramController::bindApprove).
    // A leaked subscribe token alone can therefore never complete a
    // binding. Approval and rejection are both notified back through
    // the bot by the confirmation endpoint.
    \App\Models\TelegramBindRequest::where('user_id', $user->id)
      ->where('status', \App\Models\TelegramBindRequest::STATUS_PENDING)
      ->update(['status' => \App\Models\TelegramBindRequest::STATUS_SUPERSEDED]);
    \App\Models\TelegramBindRequest::create([
      'user_id' => $user->id,
      'telegram_chat_id' => (string) $msg->chat_id,
      'status' => \App\Models\TelegramBindRequest::STATUS_PENDING,
      'expires_at' => time() + \App\Models\TelegramBindRequest::TTL_SECONDS,
    ]);

    $this->sendMessage($msg, '绑定待确认：请在10分钟内登录网站，在 Telegram 绑定确认中批准本次绑定；未批准前绑定不会生效');
  }

  protected function extractTokenFromUrl(string $url): ?string
  {
    $parsedUrl = parse_url($url);
    if ($parsedUrl === false) {
      return null;
    }

    if (isset($parsedUrl['query'])) {
      parse_str($parsedUrl['query'], $query);
      if (isset($query['token']) && is_string($query['token']) && $query['token'] !== '') {
        return $query['token'];
      }
    }

    $path = isset($parsedUrl['path']) ? trim($parsedUrl['path'], '/') : '';
    if ($path === '') {
      return null;
    }
    $pathParts = explode('/', $path);

    // F-G-01-48: previously the last path segment of ANY pasted link
    // was treated as a token and triggered a real account lookup and
    // bind attempt. Only three shapes are accepted now: an explicit
    // ?token= query (above), a bare token pasted on its own, and the
    // subscribe route's own /{subscribe_path}/{token} shape. Token
    // values themselves are NOT format-pinned here: live tokens come
    // in several generations of formats, and rejecting a legitimate
    // format would break binding for real users (the existing binding
    // tests use non-hex fixture tokens for the same reason).
    if (count($pathParts) === 1 && !isset($parsedUrl['scheme']) && !isset($parsedUrl['host'])) {
      return $pathParts[0];
    }

    if (count($pathParts) === 2 && $pathParts[1] !== ''
      && in_array($pathParts[0], [admin_setting('subscribe_path', 's'), 'subscribe'], true)) {
      return $pathParts[1];
    }

    return null;
  }

  public function handleTrafficCommand(object $msg): void
  {
    if (!$this->checkPrivateChat($msg)) {
      return;
    }

    $user = $this->getBoundUser($msg);
    if (!$user) {
      return;
    }

    $transferUsed = $user->u + $user->d;
    $transferTotal = $user->transfer_enable;
    $transferRemaining = $transferTotal - $transferUsed;
    $usagePercentage = $transferTotal > 0 ? ($transferUsed / $transferTotal) * 100 : 0;

    $text = sprintf(
      "📊 流量使用情况\n\n已用流量：%sG\n总流量：%sG\n剩余流量：%sG\n使用率：%.2f%%",
      $this->transferToGBString($transferUsed),
      $this->transferToGBString($transferTotal),
      $this->transferToGBString($transferRemaining),
      $usagePercentage
    );

    $this->sendMessage($msg, $text);
  }

  public function handleGetLatestUrlCommand(object $msg): void
  {
    if (!$this->checkPrivateChat($msg)) {
      return;
    }

    $user = $this->getBoundUser($msg);
    if (!$user) {
      return;
    }

    $subscribeUrl = Helper::getSubscribeUrl($user->token);
    $text = sprintf("🔗 您的订阅链接：\n\n%s", $subscribeUrl);

    $this->sendMessage($msg, $text);
  }

  public function handleUnbindCommand(object $msg): void
  {
    if (!$this->checkPrivateChat($msg)) {
      return;
    }

    $user = $this->getBoundUser($msg);
    if (!$user) {
      return;
    }

    // FIX-P8 (F-G-01-185): conditional update keyed on the binding that
    // was read, so a stale unbind can never clear a newer re-binding.
    $affected = User::where('id', $user->id)
      ->where('telegram_id', $msg->chat_id)
      ->update(['telegram_id' => null]);
    if ($affected !== 1) {
      $this->sendMessage($msg, '解绑失败');
      return;
    }

    $this->sendMessage($msg, '解绑成功');
  }

  /**
   * 添加 Bot 命令到命令列表
   */
  public function addBotCommands(array $commands): array
  {
    foreach ($this->commandConfigs as $command => $config) {
      $commands[] = [
        'command' => $command,
        'description' => $config['description']
      ];
    }

    return $commands;
  }

  private function transferToGBString(float $transfer_enable, int $decimals = 2): string
  {
    return number_format(Helper::transferToGB($transfer_enable), $decimals, '.', '');
  }

}