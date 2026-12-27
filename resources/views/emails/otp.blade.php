<!DOCTYPE html>
<html>
<body style="font-family: Arial, sans-serif; color: #222;">
    <h2>Pawzo</h2>

    @if ($type === 'password_reset')
        <p>{{ __('mail.password_reset_instruction') }}</p>
    @else
        <p>{{ __('mail.verify_instruction') }}</p>
    @endif

    <p style="font-size: 32px; font-weight: bold; letter-spacing: 6px;">{{ $code }}</p>

    <p>{{ __('mail.expiry_notice', ['minutes' => $expiryMinutes]) }}</p>
</body>
</html>
