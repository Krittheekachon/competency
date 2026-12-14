@php
    // Inline the shared styles so mail clients do not need to support class selectors.
    ob_start();
@endphp
<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="x-ua-compatible" content="ie=edge">
    <title>{{ $title ?? 'ENIDP' }}</title>
    <style>
        body { margin: 0; padding: 0; width: 100% !important; background: #ece9e3; color: #15191c; font-family: Tahoma, Arial, sans-serif; -webkit-text-size-adjust: 100%; }
        table { border-collapse: collapse; }
        td { vertical-align: top; }
        a { color: #a22c36; }
        .email-shell { width: 100%; background: #ece9e3; }
        .email-outer { padding: 36px 12px 0; }
        .email-container { width: 100%; max-width: 660px; margin: 0 auto; }
        .email-card { background: #ffffff; border-top: 3px solid #a22c36; border-radius: 9px; overflow: hidden; box-shadow: 0 3px 14px #26221d15; }
        .email-header { padding: 16px 36px; border-bottom: 1px solid #e8e4df; background: #ffffff; }
        .email-header-table { width: 100%; }
        .email-logo-cell { width: 115px; vertical-align: middle; }
        .email-logo { display: block; width: 105px; height: 47px; border: 0; }
        .email-faculty { vertical-align: middle; text-align: right; color: #7c8794; font-family: 'Courier New', monospace; font-size: 8px; line-height: 1.8; letter-spacing: 1px; }
        .email-body { padding: 36px 46px 34px; overflow-wrap: anywhere; word-wrap: break-word; }
        .mail-eyebrow { margin: 0 0 18px; color: #a22c36; font-family: 'Courier New', monospace; font-size: 10px; line-height: 1.5; letter-spacing: 2.7px; text-transform: uppercase; }
        h1 { margin: 0 0 24px; color: #15191c; font-size: 24px; line-height: 1.6; font-weight: 700; }
        p, .mail-lead { margin: 0 0 16px; color: #344455; font-size: 14px; line-height: 1.9; }
        .summary-grid { margin: 24px 0; }
        .summary-card { margin: 26px 0; padding: 21px 24px; border: 1px solid #e4e0d9; border-radius: 8px; background: #f8f7f4; }
        .summary-heading { width: 100%; }
        .summary-title { margin: 0; color: #15191c; font-size: 14px; line-height: 1.7; font-weight: 700; }
        .summary-dot { color: #77818a; padding-right: 8px; }
        .is-primary .summary-dot, .is-danger .summary-dot { color: #a22c36; }
        .is-success .summary-dot { color: #2b8254; }
        .is-warning .summary-dot { color: #9b681e; }
        .summary-badge-cell { text-align: right; vertical-align: middle; padding-left: 10px; }
        .summary-badge { display: inline-block; padding: 2px 9px; border: 1px solid #d8dce0; border-radius: 20px; color: #5d6b77; background: #f0f2f4; font-family: 'Courier New', monospace; font-size: 9px; line-height: 1.7; letter-spacing: 1px; }
        .is-success .summary-badge { color: #3b7a68; border-color: #c6ddcf; background: #eef7f1; }
        .is-danger .summary-badge { color: #a22c36; border-color: #e5c9cd; background: #fbf0f1; }
        .is-warning .summary-badge { color: #8a5f20; border-color: #e6d6b8; background: #fbf5e9; }
        .summary-detail { margin-top: 16px; padding-top: 15px; border-top: 1px solid #e7e3dd; }
        .summary-count { margin: 0 0 8px; color: #15191c; font-size: 26px; font-weight: 700; line-height: 1.3; }
        .summary-description { margin: 0; color: #344455; font-size: 14px; line-height: 1.85; }
        .summary-label { margin: 0 0 4px; color: #7c8794; font-size: 11px; line-height: 1.8; }
        .summary-value { margin: 0; color: #15191c; font-size: 16px; font-weight: 700; line-height: 1.8; }
        .summary-list { margin: 14px 0 0; padding-top: 12px; border-top: 1px solid #e7e3dd; }
        .summary-list p, .muted-note { margin: 0 0 8px; color: #677481; font-size: 12px; line-height: 1.8; }
        .email-alert { margin: 20px 0; padding: 16px 18px; border: 1px solid #e6d6b8; border-radius: 6px; background: #fbf5e9; color: #78531e; font-size: 14px; line-height: 1.85; }
        .email-button-wrap { margin: 26px 0 0; }
        .email-login-hint { margin: 0 0 10px; color: #7c8794; font-size: 11px; line-height: 1.8; }
        .email-button { display: inline-block; padding: 12px 28px; border: 1px solid #a22c36; border-radius: 4px; background: #a22c36; color: #ffffff !important; font-size: 14px; font-weight: 700; line-height: 1.6; text-align: center; text-decoration: none; }
        .email-footer { padding: 23px 46px 26px; border-top: 1px solid #e8e4de; background: #fbfaf8; }
        .email-footer p { margin: 0; color: #7c8794; font-size: 11px; line-height: 1.95; }
        .email-footer .email-footer-brand { margin: 0 0 8px; color: #171b1e; font-family: Arial, sans-serif; font-size: 14px; font-weight: 700; }
        .email-automatic { padding: 20px 12px 30px; color: #7c8794; font-size: 11px; line-height: 1.8; text-align: center; }
        .email-progress { width: 100%; margin: 26px 0 32px; }
        .email-progress td { vertical-align: middle; }
        .progress-icon { width: 25px; height: 25px; border-radius: 50%; background: #a22c36; color: #ffffff; font-size: 16px; line-height: 25px; text-align: center; }
        .progress-copy { padding-left: 9px; width: 100px; }
        .progress-copy strong { color: #263747; font-size: 11px; line-height: 1.6; }
        .progress-copy small { color: #7c8794; font-size: 10px; line-height: 1.6; }
        .progress-connector { padding: 0 12px; }
        .progress-line { height: 1px; background: #dfd9d0; font-size: 1px; line-height: 1px; }
        @media only screen and (max-width: 600px) {
            .email-outer { padding: 12px 8px 0 !important; }
            .email-header, .email-body, .email-footer { padding-left: 24px !important; padding-right: 24px !important; }
            .email-body { padding-top: 28px !important; }
            .email-logo { width: 88px !important; height: auto !important; }
            .email-logo-cell { width: 98px !important; }
            .email-faculty { font-size: 7px !important; letter-spacing: 0 !important; }
            h1 { font-size: 21px !important; }
            .summary-card { padding: 18px !important; }
            .summary-heading td { display: block !important; width: auto !important; }
            .summary-badge-cell { padding: 8px 0 0 !important; text-align: left !important; }
            .email-button { display: block !important; }
            .progress-copy { width: 80px !important; padding-left: 6px !important; }
            .progress-connector { padding: 0 6px !important; }
        }
    </style>
</head>
<body>
    <table role="presentation" class="email-shell" width="100%" cellpadding="0" cellspacing="0">
        <tr><td class="email-outer" align="center">
            <!--[if mso]><table role="presentation" width="660"><tr><td><![endif]-->
            <table role="presentation" class="email-container" width="100%" cellpadding="0" cellspacing="0">
                <tr><td><div class="email-card">
                    @include('emails.components.header')
                    <div class="email-body">@yield('content')</div>
                    @include('emails.components.footer')
                </div></td></tr>
                <tr><td class="email-automatic">อีเมลแจ้งเตือนอัตโนมัติจาก ENIDP กรุณาอย่าตอบกลับอีเมลฉบับนี้</td></tr>
            </table>
            <!--[if mso]></td></tr></table><![endif]-->
        </td></tr>
    </table>
</body>
</html>
@php
    $emailDocument = ob_get_clean();
    echo (new \TijsVerkoyen\CssToInlineStyles\CssToInlineStyles())->convert($emailDocument);
@endphp
