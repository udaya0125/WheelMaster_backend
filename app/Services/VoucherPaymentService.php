<?php

namespace App\Services;

use App\Mail\GiftVoucherMail;
use App\Mail\VoucherPurchasedMail;
use App\Models\PaymentIntent;
use App\Models\Voucher;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class VoucherPaymentService
{
    public function __construct(private OnlinePayClient $onlinePay) {}

    public function reconcile(PaymentIntent $intent): string
    {
        if ($intent->status === 'paid') {
            return 'paid';
        }

        $status = $this->onlinePay->voucherPaymentStatus($intent);
        if ($status === 'paid') {
            $this->finalize($intent);
        } elseif ($status !== 'pending') {
            PaymentIntent::whereKey($intent->id)
                ->whereNotIn('status', ['paid', $status])
                ->update(['status' => $status, 'failed_at' => now()]);
        }

        return $status;
    }

    private function finalize(PaymentIntent $intent): void
    {
        $voucher = DB::transaction(function () use ($intent) {
            $intent = PaymentIntent::whereKey($intent->id)->lockForUpdate()->firstOrFail();

            if ($intent->status === 'paid' || Voucher::where('payment_intent_id', $intent->id)->exists()) {
                return null;
            }

            $details = data_get($intent->booking_payload, 'voucher', []);
            $voucher = Voucher::create([
                'payment_intent_id' => $intent->id,
                'price_id'          => $details['price_id'] ?? null,
                'code'              => Voucher::generateCode(),
                'amount'            => $intent->amount_cents / 100,
                'balance'           => $intent->amount_cents / 100,
                'status'            => 'active',
                'buyer_name'        => $details['buyer_name'] ?? $intent->customer_name,
                'buyer_email'       => $details['buyer_email'] ?? $intent->customer_email,
                'recipient_name'   => $details['recipient_name'] ?? null,
                'recipient_email'   => $details['recipient_email'] ?? $intent->customer_email,
                'message'           => $details['message'] ?? null,
                'expires_at'        => now()->addYearsWithOverflow(3)->endOfDay(),
            ]);

            $intent->update([
                'status'  => 'paid',
                'paid_at' => now(),
                'failed_at' => null,
            ]);

            return $voucher;
        }, 3);

        if ($voucher) {
            $this->sendConfirmationEmails($voucher);
        }
    }

    private function sendConfirmationEmails(Voucher $voucher): void
    {
        $this->sendEmail($voucher, 'buyer', $voucher->buyer_email, new VoucherPurchasedMail($voucher));

        if ($voucher->recipient_email && strcasecmp($voucher->recipient_email, $voucher->buyer_email) !== 0) {
            $this->sendEmail($voucher, 'recipient', $voucher->recipient_email, new GiftVoucherMail($voucher));
        }
    }

    private function sendEmail(Voucher $voucher, string $recipient, string $email, Mailable $mail): void
    {
        try {
            Mail::to($email)->send($mail);
        } catch (\Throwable $e) {
            Log::error('Voucher confirmation email failed to send.', [
                'voucher_id' => $voucher->id,
                'recipient' => $recipient,
                'exception' => $e::class,
            ]);
        }
    }
}
