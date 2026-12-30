<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>ShulePay Account Created</title>
</head>
<body style="margin:0;padding:0;background:#eef2f7;font-family:'Segoe UI',Arial,sans-serif;">

  <table width="100%" cellpadding="0" cellspacing="0" style="background:#eef2f7;padding:32px 16px;">
    <tr>
      <td align="center">
        <table width="680" cellpadding="0" cellspacing="0" style="max-width:680px;width:100%;">

          <!-- Header -->
          <tr>
            <td style="background:linear-gradient(120deg,#0f2d6b 0%,#1565c0 60%,#0288d1 100%);border-radius:14px 14px 0 0;padding:32px 48px;text-align:center;">
              <div style="font-size:24px;font-weight:900;color:#ffffff;letter-spacing:1px;">
                🎓 ShulePay
              </div>
              <div style="color:rgba(255,255,255,0.65);font-size:12px;letter-spacing:2px;text-transform:uppercase;margin-top:4px;">School Financial Management System</div>
              <div style="margin-top:20px;color:#ffffff;font-size:20px;font-weight:700;">Your Admin Account is Ready ✅</div>
              <div style="color:rgba(255,255,255,0.8);font-size:13px;margin-top:4px;">{{ $schoolName }}</div>
            </td>
          </tr>

          <!-- Body -->
          <tr>
            <td style="background:#ffffff;padding:32px 48px;">

              <p style="color:#374151;font-size:14px;line-height:1.7;margin:0 0 24px;">
                Hello, your administrator account has been created on <strong>ShulePay</strong>. Use the credentials below to log in.
              </p>

              <!-- Credentials -->
              <table width="100%" cellpadding="0" cellspacing="0" style="background:#f0f6ff;border:1.5px solid #bdd0f5;border-radius:10px;margin-bottom:24px;">
                <tr>
                  <td style="padding:20px 28px;">
                    @if($tempPassword)
                    <table width="100%" cellpadding="0" cellspacing="0">
                      <tr>
                        <td width="50%" style="padding-right:16px;vertical-align:top;border-right:1px solid #d0dff5;">
                          <div style="font-size:10px;font-weight:700;color:#6b7280;letter-spacing:1.2px;text-transform:uppercase;margin-bottom:6px;">✉️ &nbsp;Email</div>
                          <div style="font-size:13px;font-weight:700;color:#0f2d6b;word-break:break-all;">{{ $adminEmail }}</div>
                        </td>
                        <td width="50%" style="padding-left:16px;vertical-align:top;">
                          <div style="font-size:10px;font-weight:700;color:#6b7280;letter-spacing:1.2px;text-transform:uppercase;margin-bottom:6px;">🔑 &nbsp;Temp Password</div>
                          <div style="font-size:20px;font-weight:900;color:#0f2d6b;letter-spacing:4px;font-family:monospace;">{{ $tempPassword }}</div>
                        </td>
                      </tr>
                    </table>
                    @else
                    <table width="100%" cellpadding="0" cellspacing="0">
                      <tr>
                        <td style="vertical-align:top;">
                          <div style="font-size:10px;font-weight:700;color:#6b7280;letter-spacing:1.2px;text-transform:uppercase;margin-bottom:6px;">✉️ &nbsp;Login Email</div>
                          <div style="font-size:13px;font-weight:700;color:#0f2d6b;word-break:break-all;">{{ $adminEmail }}</div>
                          <div style="font-size:12px;color:#6b7280;margin-top:8px;">Use your existing password. If you forgot it, use the "Forgot password" link on the login page.</div>
                        </td>
                      </tr>
                    </table>
                    @endif
                  </td>
                </tr>
              </table>

              <!-- CTA -->
              <table width="100%" cellpadding="0" cellspacing="0" style="margin-bottom:24px;">
                <tr>
                  <td align="center">
                    <a href="{{ $loginUrl }}" style="display:inline-block;background:linear-gradient(120deg,#0f2d6b,#1565c0);color:#ffffff;text-decoration:none;font-size:14px;font-weight:700;padding:13px 48px;border-radius:50px;letter-spacing:.5px;">
                      Log in to ShulePay →
                    </a>
                  </td>
                </tr>
              </table>

              @if($tempPassword)
              <!-- Warning -->
              <table width="100%" cellpadding="0" cellspacing="0" style="margin-bottom:20px;">
                <tr>
                  <td style="background:#fff8e1;border-left:4px solid #f59e0b;border-radius:6px;padding:12px 16px;font-size:13px;color:#92400e;">
                    ⚠️ &nbsp;<strong>Change your password immediately after first login.</strong>
                  </td>
                </tr>
              </table>
              @endif

              <p style="color:#9ca3af;font-size:12px;margin:0;">
                Need help? Email us at <a href="mailto:info@nexoryatech.com" style="color:#1565c0;">info@nexoryatech.com</a>
              </p>

            </td>
          </tr>

          <!-- Footer -->
          <tr>
            <td style="background:#0f2d6b;border-radius:0 0 14px 14px;padding:16px 48px;text-align:center;">
              <p style="color:rgba(255,255,255,0.8);font-size:13px;font-weight:600;margin:0 0 2px;">The ShulePay Team</p>
              <p style="color:rgba(255,255,255,0.4);font-size:11px;margin:0;">This email was sent automatically. Please do not reply.</p>
            </td>
          </tr>

        </table>
      </td>
    </tr>
  </table>

</body>
</html>
