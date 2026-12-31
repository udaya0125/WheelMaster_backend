<!DOCTYPE html>
<html lang="en-AU">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Wheelmaster gift voucher</title>
</head>
<body style="margin: 0; padding: 24px 12px; background-color: #f1f7fd; font-family: Arial, sans-serif; color: #08113e;">
    @inject('voucherCard', 'App\Support\GiftVoucherCard')
    @php
        $details = $voucherCard->details($voucher);
        $artwork = isset($message) ? $voucherCard->png($details, $voucher->id) : null;
    @endphp

    <div style="max-width: 720px; margin: 0 auto;">
        @if($purchaseConfirmation ?? false)
            <p style="margin: 0 0 16px; font-size: 15px; line-height: 1.5;">Thanks, {{ $voucher->buyer_name }}! Your gift voucher purchase has been confirmed.</p>
        @endif

        @if($artwork !== null)
            <img src="{{ $message->embedData($artwork, 'wheelmaster-gift-voucher.png', 'image/png') }}"
                 alt="Wheelmaster Driving Academy gift voucher"
                 width="720" style="display: block; width: 100%; max-width: 720px; height: auto;">
        @endif

        <div style="margin-top: 16px; padding: 20px; border: 1px solid #d5e6f6; border-radius: 14px; background-color: #ffffff; line-height: 1.5; overflow-wrap: anywhere;">
            <h1 style="margin: 0 0 4px; font-size: 22px;">{{ $details['title'] }}</h1>
            @if($details['duration'] !== '')
                <p style="margin: 0 0 12px; color: #134dae;">{{ $details['duration'] }}</p>
            @endif
            <p style="margin: 0 0 12px;"><strong>{{ $details['recipient'] }}</strong><br>With love, from {{ $details['sender'] }}</p>

            @if($details['message'] !== '')
                <p style="margin: 0 0 12px;">{!! nl2br(e($details['message'])) !!}</p>
            @endif

            <p style="margin: 0 0 4px;">Voucher code <strong style="font-size: 18px;">{{ $details['code'] }}</strong></p>
            <p style="margin: 0 0 12px;">Valid until {{ $details['expiry'] }}</p>

            <p style="margin: 0;">
                @if($voucher->price)
                    Select the listed package and enter your voucher code at checkout.
                @else
                    Enter your voucher code at checkout.
                @endif
                <a href="{{ $voucherCard::BOOKING_URL }}" style="color: #0341dd;">Book online</a>
            </p>
        </div>
    </div>
</body>
</html>
