@php($rtl = app()->getLocale() === 'ar')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<body style="margin:0;padding:24px;background:#f8fafc;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">
    <div style="max-width:480px;margin:0 auto;background:#ffffff;border-radius:8px;padding:24px;text-align:{{ $rtl ? 'right' : 'left' }};">
        <p>{{ __('two_factor.mail.hello', ['name' => $name]) }}</p>
        <p>{{ __('two_factor.mail.code_intro') }}</p>
        <p dir="ltr" style="margin:24px 0;text-align:center;font-size:32px;font-weight:bold;letter-spacing:8px;">{{ $code }}</p>
        <p>{{ __('two_factor.mail.code_expires', ['minutes' => $minutes]) }}</p>
        <p style="color:#64748b;font-size:13px;">{{ __('two_factor.mail.code_ignore') }}</p>
    </div>
</body>
</html>
