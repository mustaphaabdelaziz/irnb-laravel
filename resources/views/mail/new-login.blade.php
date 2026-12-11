@php($rtl = app()->getLocale() === 'ar')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<body style="margin:0;padding:24px;background:#f8fafc;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">
    <div style="max-width:480px;margin:0 auto;background:#ffffff;border-radius:8px;padding:24px;text-align:{{ $rtl ? 'right' : 'left' }};">
        <p>{{ __('two_factor.mail.hello', ['name' => $name]) }}</p>
        <p>{{ __('two_factor.mail.login_intro') }}</p>
        <ul>
            <li>{{ __('two_factor.mail.login_device') }}: <span dir="ltr">{{ $device }}</span></li>
            <li>{{ __('two_factor.mail.login_ip') }}: <span dir="ltr">{{ $ip }}</span></li>
            <li>{{ __('two_factor.mail.login_time') }}: <span dir="ltr">{{ $when }}</span></li>
        </ul>
        <p style="color:#b91c1c;">{{ __('two_factor.mail.login_not_you') }}</p>
    </div>
</body>
</html>
