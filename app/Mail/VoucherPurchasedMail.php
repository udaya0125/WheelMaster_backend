<?php

namespace App\Mail;

use App\Models\Voucher;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class VoucherPurchasedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Voucher $voucher) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "Your gift voucher purchase is confirmed");
    }

    public function content(): Content
    {
        if ($this->voucher->recipient_email && strcasecmp($this->voucher->recipient_email, $this->voucher->buyer_email) !== 0) {
            return new Content(view: 'voucher-purchased');
        }

        return new Content(view: 'gift-voucher', with: ['purchaseConfirmation' => true]);
    }
}
