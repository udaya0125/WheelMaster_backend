<?php

namespace App\Http\Controllers;

use App\Exceptions\BookingConflictException;
use App\Exceptions\OnlinePayException;
use App\Models\PaymentIntent;
use App\Models\Price;
use App\Models\Voucher;
use App\Services\OnlinePayClient;
use App\Support\GiftVoucherCard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class VoucherController extends Controller
{
    /**
     * Vouchers issued from the dashboard do not have a payment intent. They are
     * intentional, admin-issued credits and are active immediately.
     */
    public function index()
    {
        return response()->json([
            'vouchers' => Voucher::with([
                'price:id,description,price',
                'reservations:id,voucher_id,reservation_date,status,discount_amount',
            ])
                ->latest()
                ->get(),
            'packageOptions' => $this->manualVoucherPackages(),
        ]);
    }

    public function store(Request $request)
    {
        // Keep manually-entered codes in the same uppercase format as the
        // model-generated codes before applying format/uniqueness validation.
        $request->merge([
            'code' => strtoupper((string) $request->input('code')),
        ]);

        $validated = $request->validate([
            'price_id'        => 'required|integer|exists:prices,id',
            'code'            => ['required', 'string', 'size:8', 'regex:/^[A-Z0-9]{8}$/', 'unique:vouchers,code'],
            'buyer_name'      => 'required|string|max:100',
            'buyer_email'     => 'required|email|max:255',
            'recipient_name'  => 'nullable|string|max:100',
            'recipient_email' => 'nullable|email|max:255',
            'message'         => 'nullable|string',
        ]);

        $price = Price::findOrFail($validated['price_id']);
        if (! $this->isManualVoucherPackage($price)) {
            throw ValidationException::withMessages([
                'price_id' => 'Choose a package that can be booked with a voucher.',
            ]);
        }

        $voucher = DB::transaction(function () use ($validated, $price) {
            return Voucher::create([
                'price_id'        => $price->id,
                'code'            => $validated['code'],
                'amount'          => $price->price,
                'balance'         => $price->price,
                'status'          => 'active',
                'buyer_name'      => $validated['buyer_name'],
                'buyer_email'     => $validated['buyer_email'],
                'recipient_name'  => $validated['recipient_name'] ?? null,
                'recipient_email' => $validated['recipient_email'] ?? $validated['buyer_email'],
                'message'         => $validated['message'] ?? null,
                'expires_at'      => now()->addYear(),
            ]);
        });

        return response()->json([
            'message' => 'Voucher created successfully without payment.',
            'voucher' => $voucher->load('price:id,description,price'),
        ], 201);
    }

    public function generateCode()
    {
        return response()->json([
            'code' => Voucher::generateCode(),
        ]);
    }

    public function salePackages()
    {
        $packages = Price::query()
            ->orderBy('category')->orderBy('description')->get()
            ->filter(fn (Price $price) => $this->voucherSaleBlocker($price) === null)
            ->values();

        return response()->json([
            'purchases_enabled' => config('services.onlinepay.voucher_purchase_enabled'),
            'packages' => $packages->map(fn (Price $price) => [
                'id' => $price->id,
                'description' => $price->description,
                'category' => $price->category,
                'price' => $price->price,
                'duration_minutes' => $price->lessonBundleTotalMinutes() ?? $price->durationMinutes(),
                'enabled' => $price->gift_voucher_enabled,
            ]),
        ]);
    }

    public function updateSalePackage(Request $request, Price $price)
    {
        $request->validate(['enabled' => 'required|boolean']);
        $enabled = $request->boolean('enabled');

        if ($enabled && ($blocker = $this->voucherSaleBlocker($price))) {
            throw ValidationException::withMessages(['enabled' => $blocker]);
        }

        $price->gift_voucher_enabled = $enabled;
        $price->save();

        return response()->json(['enabled' => $price->gift_voucher_enabled]);
    }

    public function update(Request $request, Voucher $voucher)
    {
        $validated = $request->validate([
            'buyer_name'      => 'required|string|max:100',
            'buyer_email'     => 'required|email|max:255',
            'recipient_name'  => 'nullable|string|max:100',
            'recipient_email' => 'nullable|email|max:255',
            'message'         => 'nullable|string',
            'status'          => 'required|in:active,used,expired,cancelled',
        ]);

        $voucher->update([
            ...$validated,
            'recipient_email' => $validated['recipient_email'] ?? $validated['buyer_email'],
        ]);

        return response()->json([
            'message' => 'Voucher updated successfully.',
            'voucher' => $voucher->fresh()->load('price:id,description,price'),
        ]);
    }

    public function download(Voucher $voucher, GiftVoucherCard $card)
    {
        $png = $card->png($card->details($voucher), $voucher->id, forEmail: false);
        abort_if($png === null, 503, 'Unable to render the voucher image. Please try again.');

        return response($png, 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'attachment; filename="wheelmaster-voucher-'.$voucher->id.'.png"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function destroy(Voucher $voucher)
    {
        $deleted = DB::transaction(function () use ($voucher) {
            $voucher = Voucher::whereKey($voucher->id)->lockForUpdate()->firstOrFail();
            if ($voucher->payment_intent_id || $voucher->redeemed_at || $voucher->reservations()->exists()) {
                return false;
            }

            return $voucher->delete();
        });

        if (! $deleted) {
            return response()->json([
                'message' => 'This voucher has a payment or redemption history. You can change its status in Edit Voucher.',
            ], 409);
        }

        return response()->json([
            'message' => 'Voucher deleted successfully.',
        ]);
    }

    public function create()
    {
        abort_unless(config('services.onlinepay.voucher_purchase_enabled'), 404);

        $packages = Price::where('gift_voucher_enabled', true)
            ->get(['id', 'description', 'price', 'duration', 'category', 'slug'])
            ->filter(fn (Price $price) => $this->voucherSaleBlocker($price) === null)
            ->values();

        return Inertia::render('Vouchers/Create', [
            'packageOptions' => $packages->map(fn (Price $price) => [
                ...$price->toArray(),
                'duration_minutes' => $price->lessonBundleTotalMinutes() ?? $price->durationMinutes(),
            ]),
        ]);
    }

    public function checkout(Request $request, OnlinePayClient $onlinePay)
    {
        if (! config('services.onlinepay.voucher_purchase_enabled')) {
            return response()->json([
                'success' => false,
                'message' => 'Online gift voucher purchases are currently unavailable.',
            ], 409);
        }

        $validated = $request->validate([
            'buyer_name'      => 'required|string|max:100',
            'buyer_email'     => 'required|email|max:255',
            'price_id'        => 'required|integer|exists:prices,id',
            'recipient_name'  => 'nullable|string|max:100',
            'recipient_email' => 'nullable|email|max:255',
            'message'         => 'nullable|string|max:2000',
        ]);

        $price = Price::findOrFail($validated['price_id']);
        $recipientEmail = $validated['recipient_email'] ?? $validated['buyer_email'];
        if (! $price->gift_voucher_enabled || $this->voucherSaleBlocker($price) !== null) {
            throw ValidationException::withMessages([
                'price_id' => 'This package is no longer available to buy as a gift voucher.',
            ]);
        }

        $intent = PaymentIntent::create([
            'uuid'               => (string) Str::uuid(),
            'status'             => 'pending',
            'amount_cents'       => Voucher::toCents($price->price),
            'currency'           => config('services.onlinepay.currency', 'AUD'),
            'merchant_reference' => 'VOUCHER-' . Str::upper(Str::random(10)),
            'customer_name'      => $validated['buyer_name'],
            'customer_email'     => $validated['buyer_email'],
            'booking_payload'    => [
                'type'    => 'voucher',
                'voucher' => [
                    'price_id'        => $price->id,
                    'buyer_name'      => $validated['buyer_name'],
                    'buyer_email'     => $validated['buyer_email'],
                    'recipient_name'  => $validated['recipient_name'] ?? null,
                    'recipient_email' => $recipientEmail,
                    'message'         => $validated['message'] ?? null,
                ],
            ],
            'expires_at' => now()->addMinutes((int) config('services.onlinepay.hold_minutes', 30)),
        ]);

        try {
            $checkout = $onlinePay->createCheckout($intent);
        } catch (OnlinePayException $exception) {
            $intent->update(['status' => 'failed', 'failed_at' => now()]);

            return response()->json([
                'success' => false,
                'message' => 'Secure payment could not be started. Please try again.',
            ], $exception->statusCode());
        }

        $intent->update([
            'status'               => 'redirected',
            'westpac_checkout_id'  => $checkout['id'],
            'westpac_checkout_url' => $checkout['url'],
        ]);

        return response()->json([
            'success'        => true,
            'payment_intent' => $intent->uuid,
            'checkout_url'   => $checkout['url'],
        ], 201);
    }

    public function validateCode(Request $request)
    {
        $validated = $request->validate([
            'code' => 'required|string|max:255',
            'price_id' => 'nullable|integer|exists:prices,id',
            'items' => 'sometimes|array|min:1|max:20',
            'items.*.price_id' => 'required|integer',
            'items.*.duration_minutes' => 'nullable|integer|in:60,120',
        ]);

        $price = isset($validated['price_id']) ? Price::findOrFail($validated['price_id']) : null;
        $items = collect($validated['items'] ?? []);
        $totalCents = Voucher::toCents($price?->price);

        try {
            if ($items->isNotEmpty()) {
                if (! $price || $items->contains(fn ($item) => (int) $item['price_id'] !== $price->id)) {
                    throw Voucher::bookingError('Choose one lesson or one complete bundle to use a gift voucher.');
                }

                if ($price->isLessonBundle()) {
                    $minutes = $items->sum(fn ($item) => $price->lessonBookingDurationMinutes($item['duration_minutes'] ?? null));
                    if ($minutes !== $price->lessonBundleTotalMinutes()) {
                        throw Voucher::bookingError('Select every session of the lesson bundle before applying the voucher.');
                    }
                } else {
                    $totalCents *= $items->count();
                }
            }

            $voucher = Voucher::forBooking($validated['code'], $price, $totalCents);
            if ($items->count() > 1 && $voucher->isUnusedPackageVoucher() && ! $price->isLessonBundle()) {
                throw Voucher::bookingError('This voucher covers one lesson of the selected package.');
            }
        } catch (BookingConflictException $exception) {
            return response()->json(['valid' => false, 'message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'valid' => true,
            'code' => $voucher->code,
            'balance' => $voucher->balance,
            'price_id' => $voucher->price_id,
        ]);
    }

    private function manualVoucherPackages()
    {
        return Price::query()->orderBy('category')->orderBy('description')
            ->get(['id', 'description', 'price', 'duration', 'category', 'slug', 'gift_voucher_enabled'])
            ->filter(fn (Price $price) => $this->isManualVoucherPackage($price))
            ->values()
            ->map(fn (Price $price) => [
                ...$price->toArray(),
                'duration_minutes' => $price->lessonBundleTotalMinutes() ?? $price->durationMinutes(),
            ]);
    }

    private function isManualVoucherPackage(Price $price): bool
    {
        $canIssueManually = ! $price->isTestPackage() && $price->isCartBookableLessonPackage()
            && Voucher::toCents($price->price) > 0;

        return $canIssueManually || ($price->gift_voucher_enabled && $this->voucherSaleBlocker($price) === null);
    }

    private function voucherSaleBlocker(Price $price): ?string
    {
        if (blank($price->category) || $price->homepage_booking_action !== 'book') {
            return 'Only packages with Book Now on the homepage can be sold as vouchers.';
        }

        if (Voucher::toCents($price->price) <= 0) {
            return 'A positive price is required.';
        }

        if ($price->category === 'test packages') {
            return $price->durationMinutes() >= 30 ? null : 'Online test bookings require at least 30 minutes.';
        }

        return $price->isCartBookableLessonPackage() ? null : 'Online booking is unavailable for this package.';
    }
}
