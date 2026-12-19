<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>到期提醒 / Expiry Reminder</title>
</head>
<body style="margin:0;padding:0;background-color:#f4f4f5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0" style="background-color:#f4f4f5;padding:40px 20px;">
<tr><td align="center">
<table width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;">
    <tr><td style="padding-bottom:24px;text-align:center;">
        <span style="font-size:20px;font-weight:700;color:#18181b;">{{$name}}</span>
    </td></tr>
    <tr><td style="background:#ffffff;border-radius:12px;border:1px solid #e4e4e7;padding:40px;">
        <table width="100%" cellpadding="0" cellspacing="0">
            <tr><td style="font-size:22px;font-weight:700;color:#18181b;padding-bottom:4px;">订阅即将到期</td></tr>
            <tr><td style="font-size:14px;font-weight:600;color:#71717a;padding-bottom:8px;">Subscription Expiring Soon</td></tr>
            <tr><td style="font-size:15px;color:#52525b;line-height:1.7;padding-bottom:12px;">您的订阅服务将在 <strong style="color:#18181b;">24 小时</strong>内到期@isset($expired_at)（到期时间：<strong style="color:#18181b;">{{$expired_at}}</strong>）@endisset。<br><span style="font-size:13px;color:#71717a;">Your subscription will expire within <strong>24 hours</strong>@isset($expired_at) (expiry time: <strong>{{$expired_at}}</strong>)@endisset.</span></td></tr>
            <tr><td style="font-size:15px;color:#52525b;line-height:1.7;padding-bottom:28px;">为避免服务中断，请及时续费。如您已完成续费，请忽略此提醒。<br><span style="font-size:13px;color:#71717a;">To avoid interruption, please renew in time. If you have already renewed, please ignore this reminder.</span></td></tr>
            <tr><td align="center" style="padding-bottom:8px;">
                <a href="{{$url}}" style="display:inline-block;background:#18181b;color:#ffffff;font-size:14px;font-weight:600;text-decoration:none;padding:12px 28px;border-radius:8px;">立即续费 / Renew Now</a>
            </td></tr>

        </table>
    </td></tr>
    <tr><td style="padding-top:24px;text-align:center;">
        <a href="{{$url}}" style="font-size:13px;color:#a1a1aa;text-decoration:none;">{{$url}}</a>
        <p style="font-size:12px;color:#d4d4d8;margin:8px 0 0;">此邮件由系统自动发送，请勿直接回复。 / This is an automated email, please do not reply.</p>
    </td></tr>
</table>
</td></tr>
</table>
</body>
</html>
