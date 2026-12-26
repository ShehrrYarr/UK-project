<!DOCTYPE html>
<html lang="en-GB">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Choose a new password</title></head>
<body style="margin:0;padding:24px 12px;background:#f3f3f4;color:#17171a;font:16px/1.5 Arial,Helvetica,sans-serif">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#ffffff;border-radius:8px"><tr><td style="padding:28px">
    <p style="margin:0 0 20px;font-weight:bold">{{ $tenant->name }}</p>
    <h1 style="margin:0 0 12px;font-size:26px;line-height:1.2">Choose a new password</h1>
    <p style="margin:0 0 24px">Hello {{ $name }}, someone asked to reset the password for your account. If it was you, use this button within an hour.</p>
    <p style="margin:0 0 24px"><a href="{{ $link }}" style="display:inline-block;padding:13px 22px;background:#17171a;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:bold">Choose a new password</a></p>
    <p style="margin:0;font-size:14px;color:#5c5c66">If it was not you, ignore this email. Your password stays the same.</p>
</td></tr></table>
</td></tr></table>
</body>
</html>
