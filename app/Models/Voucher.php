<?php

namespace App\Models;

use App\Exceptions\BookingConflictException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Voucher extends Model
{
    //
    // protected $fillable = [
    //     'payment_intent_id', 'code', 'amount', 'balance', 'status', 'recipient_name', 'recipient_email', 'message', 'purchased_by', 'redeemed_by', 'redeemed_at', 'expires_at',
    // ];

    protected $fillable = [
        'payment_intent_id', 'price_id', 'code', 'amount', 'balance', 'status',
        'buyer_name', 'buyer_email', 'recipient_name', 'recipient_email', 'message',
        'redeemed_by', 'redeemed_at', 'expires_at',
    ];


    // ADD THIS — without it, expires_at/redeemed_at come back as plain strings,
    // and Carbon methods like isFuture() will fail.
    protected $casts = [
        'expires_at'  => 'datetime',
        'redeemed_at' => 'datetime',
        'amount'      => 'decimal:2',
        'balance'     => 'decimal:2',
    ];

    // The payment that funded this voucher
    public function paymentIntent()
    {
        return $this->belongsTo(PaymentIntent::class);
    }

    // The price package this voucher was purchased for
    public function price()
    {
        return $this->belongsTo(Price::class);
    }

    public function reservations()
    {
        return $this->hasMany(UserReservation::class);
    }

    // Who bought this voucher
    public function purchaser()
    {
        return $this->belongsTo(User::class, 'purchased_by');
    }

    // Who redeemed this voucher
    public function redeemer()
    {
        return $this->belongsTo(User::class, 'redeemed_by');
    }

    // // Generate a unique voucher code

    // Generate a unique voucher code
    public static function generateCode(): string
    {
        do {
            $code = strtoupper(Str::random(8));
        } while (self::where('code', $code)->exists());

        return $code;
    }
    // public static function generateCode(): string
    // {
    //     do {
    //         $code = 'GIFT-' . strtoupper(Str::random(8));
    //     } while (self::where('code', $code)->exists());

    //     return $code;
    // }

    // Check if this voucher can still be used
    public function isValid(): bool
    {
        return $this->status === 'active'
            && $this->balance > 0
            && (! $this->expires_at || $this->expires_at->isFuture());
    }

    public static function forBooking(string $code, ?Price $price, int $totalCents, bool $lock = false): self
    {
        $query = self::where('code', strtoupper(trim($code)));
        $voucher = ($lock ? $query->lockForUpdate() : $query)->first();

        if (! $voucher || ! $voucher->isValid()) {
            throw self::bookingError('Invalid or expired voucher code.');
        }

        if ($price) {
            $voucherPriceId = $voucher->price_id ?? data_get($voucher->paymentIntent?->booking_payload, 'voucher.price_id');

            if ($voucherPriceId !== null && (int) $voucherPriceId !== $price->id) {
                throw self::bookingError('This voucher was issued for a different package.');
            }

            if ($totalCents <= 0 || (! $voucher->isUnusedPackageVoucher()
                && self::toCents($voucher->balance) < $totalCents)) {
                throw self::bookingError("This voucher's remaining balance does not cover this booking.");
            }
        }

        return $voucher;
    }

    public static function bookingError(string $message): BookingConflictException
    {
        return new BookingConflictException($message, ['voucher_code' => [$message]], 422);
    }

    public static function toCents(string|int|float|null $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    public function isUnusedPackageVoucher(): bool
    {
        return $this->price_id !== null && $this->redeemed_at === null
            && $this->balance === $this->amount;
    }

    public function redeem(int $amountCents, ?string $redeemedByEmail = null): void
    {
        $balanceCents = $this->isUnusedPackageVoucher() ? 0 : self::toCents($this->balance) - $amountCents;
        $this->balance = $balanceCents / 100;
        $this->status = $balanceCents === 0 ? 'used' : 'active';
        $this->redeemed_by = $redeemedByEmail;
        $this->redeemed_at = now();
        $this->save();
    }
}
