<?php

namespace Tests\Feature;

use App\Mail\GiftVoucherMail;
use App\Mail\VoucherPurchasedMail;
use App\Models\PaymentIntent;
use App\Models\Price;
use App\Models\SlotHold;
use App\Models\User;
use App\Models\UserReservation;
use App\Models\Voucher;
use App\Services\SlotHoldService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class GiftVoucherTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.onlinepay.payment_mode' => 'manual',
            'services.onlinepay.voucher_purchase_enabled' => true,
            'services.onlinepay.base_url' => 'https://onlinepay.example.test',
            'services.onlinepay.user_id' => 'test-user',
            'services.onlinepay.api_key' => 'test-key',
            'services.onlinepay.entity_id' => 'entity-123',
            'services.onlinepay.ppc_id' => 'ppc-123',
            'services.onlinepay.threeds_id' => '3ds-123',
        ]);

        Http::preventStrayRequests();
        Mail::fake();
    }

    public function test_voucher_purchase_switch_is_independent_of_lesson_payments(): void
    {
        config([
            'services.onlinepay.payment_mode' => 'onlinepay',
            'services.onlinepay.voucher_purchase_enabled' => false,
        ]);

        $this->get(route('vouchers.create'))->assertNotFound();
        $this->postJson(route('vouchers.checkout'), [])->assertConflict();
        $this->assertDatabaseCount('payment_intents', 0);
    }

    public function test_voucher_issues_once_after_capture_and_both_emails_render(): void
    {
        $price = $this->price('Standard lesson', listed: true);
        $intent = $this->startPurchase($price, ['recipient_name' => 'Sam Learner']);
        $this->assertSame('Sam Learner', data_get($intent->booking_payload, 'voucher.recipient_name'));

        $this->fakeVerification($intent, ['AUTHORISED', 'CAPTURED']);
        $this->postJson(route('webhooks.onlinepay'), $this->completion($intent))->assertServiceUnavailable();
        $this->assertDatabaseCount('vouchers', 0);

        $this->postJson(route('webhooks.onlinepay'), $this->completion($intent))->assertOk();
        $this->postJson(route('webhooks.onlinepay'), $this->completion($intent))->assertOk();

        $voucher = Voucher::sole();
        $this->assertSame('paid', $intent->fresh()->status);
        $this->assertEquals($price->id, $voucher->price_id);
        $this->assertSame('Sam Learner', $voucher->recipient_name);
        $this->assertSame(now()->addYearsWithOverflow(3)->toDateString(), $voucher->expires_at->toDateString());
        $this->assertDatabaseCount('user_reservations', 0);
        Mail::assertSent(VoucherPurchasedMail::class, 1);
        Mail::assertSent(GiftVoucherMail::class, 1);
        $this->assertStringContainsString($voucher->code, (new VoucherPurchasedMail($voucher))->render());
        $giftHtml = (new GiftVoucherMail($voucher))->render();
        $this->assertStringContainsString($voucher->code, $giftHtml);
        $this->assertStringContainsString('Sam Learner', $giftHtml);
        $this->getJson(route('payments.onlinepay.status', $intent->uuid))
            ->assertJsonPath('status', 'paid')
            ->assertJsonPath('clear_lesson_cart', false)
            ->assertDontSee($voucher->code);
    }

    public function test_voucher_recipient_name_is_optional_and_validated(): void
    {
        $price = $this->price('Standard lesson', listed: true);
        $this->postJson(route('vouchers.checkout'), [
            ...$this->purchaseDetails($price),
            'recipient_name' => str_repeat('A', 101),
        ])->assertUnprocessable()->assertJsonValidationErrors('recipient_name');

        $intent = $this->startPurchase($price, ['recipient_email' => null]);
        $this->fakeVerification($intent, ['CAPTURED']);
        $this->postJson(route('webhooks.onlinepay'), $this->completion($intent))->assertOk();

        $voucher = Voucher::sole();
        $this->assertNull($voucher->recipient_name);
        Mail::assertNotSent(GiftVoucherMail::class);
        Mail::assertSent(VoucherPurchasedMail::class, fn ($mail) => $mail->hasTo($voucher->buyer_email));
        $html = (new VoucherPurchasedMail($voucher))->render();
        $this->assertStringContainsString('For you', $html);
        $this->assertStringContainsString($voucher->code, $html);
    }

    public function test_delivered_voucher_embeds_the_personalised_png_and_readable_details(): void
    {
        if (! function_exists('imagettfbbox')) {
            $this->markTestSkipped('The voucher PNG requires GD with FreeType.');
        }

        $price = $this->price('10 Hour Lessons', 'Package Bundles', '10 hours');
        $voucher = $this->voucher($price);
        $voucher->update([
            'recipient_name' => 'Zoë Learner',
            'message' => "Enjoy your lessons!\nHave fun!\nSafe travels, <friend>.",
        ]);

        $mailer = (new MailManager($this->app))->mailer('array');
        $sent = $mailer->to($voucher->recipient_email)->send(new GiftVoucherMail($voucher))->getOriginalMessage();
        $html = $sent->getHtmlBody();
        $this->assertStringContainsString('Zoë Learner', $html);
        $this->assertStringContainsString('10 hours', $html);
        $this->assertStringContainsString('Safe travels, &lt;friend&gt;.', $html);
        $this->assertStringContainsString($voucher->code, $html);
        $this->assertStringContainsString($voucher->expires_at->format('d M Y'), $html);

        $this->assertCount(1, $sent->getAttachments());
        $image = $sent->getAttachments()[0];
        $this->assertSame('image', $image->getMediaType());
        $this->assertSame('png', $image->getMediaSubtype());
        $this->assertStringContainsString('cid:'.$image->getContentId(), $html);
        $size = getimagesizefromstring($image->getBody());
        $this->assertSame(1536, $size[0]);
        $this->assertGreaterThan(1024, $size[1]);

        $receipt = $mailer->to($voucher->buyer_email)->send(new VoucherPurchasedMail($voucher))->getOriginalMessage();
        $this->assertCount(0, $receipt->getAttachments());

        $voucher->recipient_email = $voucher->buyer_email;
        $selfDelivery = $mailer->to($voucher->buyer_email)->send(new VoucherPurchasedMail($voucher))->getOriginalMessage();
        $this->assertCount(1, $selfDelivery->getAttachments());
    }

    public function test_captured_amount_must_match_the_voucher_purchase(): void
    {
        $intent = $this->startPurchase($this->price('Standard lesson', listed: true));
        $this->fakeVerification($intent, ['CAPTURED'], '99.00');

        $this->postJson(route('webhooks.onlinepay'), $this->completion($intent))->assertUnprocessable();
        $this->assertDatabaseCount('vouchers', 0);
        Mail::assertNothingSent();
    }

    public function test_repriced_bundle_records_full_discount_and_redeems_once(): void
    {
        $bundle = $this->price('5-hour lesson bundle', 'Package Bundles');
        $voucher = $this->voucher($bundle);
        $bundle->update(['price' => '120.01']);

        $items = [
            $this->item($bundle, 2, 120),
            $this->item($bundle, 3, 120),
            $this->item($bundle, 4, 60),
        ];
        $this->postJson(route('vouchers.validate'), [
            'code' => ' gift1234 ',
            'price_id' => $bundle->id,
            'items' => array_slice($items, 0, 2),
        ])->assertUnprocessable();
        $this->postJson(route('vouchers.validate'), [
            'code' => ' gift1234 ',
            'price_id' => $bundle->id,
            'items' => $items,
        ])->assertOk()->assertJsonPath('code', $voucher->code);

        $this->postJson(route('ourreservations.cart'), [
            ...$this->customer(),
            'items' => $items,
            'voucher_code' => 'gift1234',
        ])->assertCreated()
            ->assertJsonPath('total_amount', 0)
            ->assertJsonPath('data.0.status', 'Accepted')
            ->assertJsonPath('data.1.status', 'Accepted')
            ->assertJsonPath('data.2.status', 'Accepted');

        $this->assertSame(3, UserReservation::where('voucher_id', $voucher->id)->count());
        $this->assertEquals(120.01, UserReservation::where('voucher_id', $voucher->id)->sum('discount_amount'));
        $this->assertSame('used', $voucher->fresh()->status);
        $this->assertSame('0.00', $voucher->fresh()->balance);

        $this->postJson(route('ourreservations.cart'), [
            ...$this->customer(),
            'items' => [$this->item($bundle, 5, 120), $this->item($bundle, 6, 120), $this->item($bundle, 7, 60)],
            'voucher_code' => $voucher->code,
        ])->assertUnprocessable()->assertJsonValidationErrors('voucher_code');
        $this->assertDatabaseCount('user_reservations', 3);

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $summaries = collect($this->getJson(route('ouruserreservations.index'))->assertOk()->json('data'))
            ->sortBy('reservation_date')
            ->pluck('payment_summary');
        $this->assertSame([4800, 4800, 2401], $summaries->pluck('amount_cents')->all());
        $this->assertSame([$voucher->code], $summaries->pluck('voucher_code')->unique()->all());
    }

    public function test_slot_conflict_preserves_voucher_and_single_lesson_uses_an_available_slot(): void
    {
        $price = $this->price('Standard lesson');
        $voucher = $this->voucher($price);
        $price->update(['price' => 80]);
        $item = $this->item($price, 2);
        $this->postJson(route('ourreservations.cart'), [
            ...$this->customer(),
            'items' => [$item],
        ])->assertCreated()->assertJsonPath('data.0.status', 'Pending');

        $this->postJson(route('ourreservations.cart'), [
            ...$this->customer(),
            'items' => [$item],
            'voucher_code' => $voucher->code,
        ])->assertConflict();
        $this->assertSame('100.00', $voucher->fresh()->balance);
        $this->assertDatabaseHas('user_reservations', ['voucher_id' => null, 'discount_amount' => 0]);

        $this->postJson(route('ourreservations.store'), [
            ...$this->customer(),
            ...$this->item($price, 3, 60),
            'end_time' => '09:00',
            'package_type' => 'Standard lesson',
            'package_price' => 80,
            'voucher_code' => $voucher->code,
        ])->assertOk()->assertJsonPath('data.status', 'Accepted');
        $this->assertDatabaseHas('user_reservations', ['voucher_id' => $voucher->id, 'discount_amount' => 80, 'status' => 'Accepted']);
        $this->assertSame('0.00', $voucher->fresh()->balance);
    }

    public function test_legacy_test_voucher_still_redeems_when_sales_are_disabled(): void
    {
        $price = $this->price('Driving test', 'Test Packages');
        $voucher = $this->voucher($price);

        $this->postJson(route('vouchers.checkout'), $this->purchaseDetails($price))
            ->assertUnprocessable()->assertJsonValidationErrors('price_id');
        $this->postJson(route('test-packages.store'), [
            ...$this->customer(),
            ...$this->item($price, 2, 60),
            'test_time' => '09:00',
            'test_location' => 'Mandurah',
            'voucher_code' => $voucher->code,
        ])->assertCreated();
        $this->assertDatabaseHas('user_reservations', ['voucher_id' => $voucher->id, 'discount_amount' => 100]);
        $this->assertSame('used', $voucher->fresh()->status);
    }

    public function test_admin_controls_which_packages_customers_can_buy(): void
    {
        $lesson = $this->price('Standard lesson', listed: true);
        $test = $this->price('Driving test with lesson', 'test packages');
        $bundle = $this->price('5 Hour Lessons', 'package bundles', duration: '1hr or 2hr');
        $phoneOnly = $this->price('Driving test only', 'test packages', duration: 'Test only', listed: true);
        $phoneBundle = $this->price('12 Hour Lessons', 'package bundles', listed: true);
        $learnMore = $this->price('Log Book Package', 'standard lessons', listed: true);
        $updateTest = route('ourvoucher.sale-packages.update', $test->id);

        $homepage = collect($this->getJson(route('ourprice.index'))->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('book', $homepage[$lesson->id]['homepage_booking_action']);
        $this->assertSame('book', $homepage[$test->id]['homepage_booking_action']);
        $this->assertSame('book', $homepage[$bundle->id]['homepage_booking_action']);
        $this->assertSame('call', $homepage[$phoneOnly->id]['homepage_booking_action']);
        $this->assertSame('call', $homepage[$phoneBundle->id]['homepage_booking_action']);
        $this->assertSame('learn_more', $homepage[$learnMore->id]['homepage_booking_action']);

        $this->getJson(route('ourvoucher.sale-packages.index'))->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'user']));
        $this->patchJson($updateTest, ['enabled' => true])->assertForbidden();

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $catalog = collect($this->getJson(route('ourvoucher.sale-packages.index'))
            ->assertOk()->json('packages'))->keyBy('id');
        $this->assertEqualsCanonicalizing([$lesson->id, $test->id, $bundle->id], $catalog->keys()->all());
        $this->assertTrue($catalog[$lesson->id]['enabled']);
        $this->assertFalse($catalog[$test->id]['enabled']);
        $this->assertFalse($catalog[$bundle->id]['enabled']);
        $this->get(route('vouchers.create'))->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Vouchers/Create', false)
            ->has('packageOptions', 1)
            ->where('packageOptions.0.id', $lesson->id));

        foreach ([$phoneOnly, $phoneBundle, $learnMore] as $unavailable) {
            $this->patchJson(route('ourvoucher.sale-packages.update', $unavailable->id), ['enabled' => true])
                ->assertUnprocessable()->assertJsonValidationErrors('enabled');
            $this->postJson(route('vouchers.checkout'), $this->purchaseDetails($unavailable))
                ->assertUnprocessable()->assertJsonValidationErrors('price_id');
        }
        $this->patchJson(route('ourvoucher.sale-packages.update', $lesson->id), ['enabled' => false])
            ->assertOk()->assertJsonPath('enabled', false);
        $this->patchJson($updateTest, ['enabled' => true])
            ->assertOk()->assertJsonPath('enabled', true);
        $this->assertTrue($test->fresh()->gift_voucher_enabled);

        $this->get(route('vouchers.create'))->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Vouchers/Create', false)
            ->has('packageOptions', 1)
            ->where('packageOptions.0.id', $test->id));
        $this->postJson(route('vouchers.checkout'), $this->purchaseDetails($lesson))
            ->assertUnprocessable()->assertJsonValidationErrors('price_id');

        $this->patchJson($updateTest, ['enabled' => false])->assertOk();
        $this->get(route('vouchers.create'))->assertInertia(fn (AssertableInertia $page) => $page->has('packageOptions', 0));
    }

    public function test_admin_can_issue_a_voucher_for_any_manual_or_customer_enabled_package(): void
    {
        config([
            'services.onlinepay.voucher_purchase_enabled' => false,
            'services.onlinepay.payment_mode' => 'onlinepay',
        ]);

        $bundle = $this->price('5 Hour Lessons', 'package bundles', duration: '1hr or 2hr');
        $test = $this->price('Driving test with lesson', 'test packages', duration: '90 minutes', listed: true);
        $disabledTest = $this->price('Another driving test', 'test packages');
        $phoneOnly = $this->price('Driving test only', 'test packages', duration: 'Test only', listed: true);
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $packages = collect($this->getJson(route('ourvoucher.index'))->assertOk()->json('packageOptions'))->keyBy('id');
        $this->assertEqualsCanonicalizing([$bundle->id, $test->id], $packages->keys()->all());
        $this->assertSame(300, $packages[$bundle->id]['duration_minutes']);
        $this->assertSame(90, $packages[$test->id]['duration_minutes']);

        foreach ([$disabledTest, $phoneOnly] as $unavailable) {
            $this->postJson(route('ourvoucher.store'), [
                ...$this->purchaseDetails($unavailable),
                'code' => 'MANUAL01',
            ])->assertUnprocessable()->assertJsonValidationErrors('price_id');
        }

        $id = $this->postJson(route('ourvoucher.store'), [
            ...$this->purchaseDetails($test),
            'code' => 'manual01',
            'recipient_name' => 'Sam Learner',
            'recipient_email' => '',
            'message' => 'Enjoy your driving test!',
        ])->assertCreated()
            ->assertJsonPath('voucher.code', 'MANUAL01')
            ->assertJsonPath('voucher.status', 'active')
            ->assertJsonPath('voucher.recipient_name', 'Sam Learner')
            ->assertJsonPath('voucher.recipient_email', 'buyer@example.test')
            ->json('voucher.id');

        $voucher = Voucher::findOrFail($id);
        $this->assertSame(now()->addYear()->toDateString(), $voucher->expires_at->toDateString());
        Mail::assertNothingSent();
        $this->getJson(route('ourvoucher.index'))->assertJsonPath('vouchers.0.recipient_name', 'Sam Learner');

        $this->patchJson(route('ourvoucher.sale-packages.update', $test), ['enabled' => false])->assertOk();
        $this->getJson(route('ourvoucher.index'))->assertJsonCount(1, 'packageOptions');
        $this->postJson(route('test-packages.store'), [
            ...$this->testBooking($test),
            'voucher_code' => $voucher->code,
        ])->assertCreated();

        $this->assertSame('used', $voucher->fresh()->status);
        $this->assertDatabaseHas('user_reservations', ['voucher_id' => $id, 'discount_amount' => 100]);
        $this->assertDatabaseCount('payment_intents', 0);
    }

    public function test_admin_can_update_the_recipient_name_and_download_a_saved_voucher(): void
    {
        $price = $this->price('Standard lesson');
        $voucher = $this->voucher($price);
        $download = route('ourvoucher.download', $voucher);

        $this->getJson($download)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'user']));
        $this->getJson($download)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $defaultImage = $this->get($download)->assertOk()->getContent();
        $update = route('ourvoucher.update', $voucher);
        $details = [...$this->purchaseDetails($price), 'status' => 'active'];
        $this->postJson(route('ourvoucher.store'), [
            ...$details,
            'code' => 'MANUAL02',
            'recipient_name' => str_repeat('A', 101),
        ])->assertUnprocessable()->assertJsonValidationErrors('recipient_name');
        $this->putJson($update, [...$details, 'recipient_name' => str_repeat('A', 101)])
            ->assertUnprocessable()->assertJsonValidationErrors('recipient_name');
        $this->putJson($update, [...$details, 'recipient_name' => 'Zoë Learner'])
            ->assertOk()->assertJsonPath('voucher.recipient_name', 'Zoë Learner');
        $this->putJson($update, $details)->assertOk()->assertJsonPath('voucher.recipient_name', 'Zoë Learner');

        $image = $this->get($download)->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertDownload("wheelmaster-voucher-{$voucher->id}.png")
            ->getContent();
        $this->assertSame(IMAGETYPE_PNG, getimagesizefromstring($image)[2]);
        $this->assertNotSame($defaultImage, $image);

        $this->putJson($update, [...$details, 'recipient_name' => ''])
            ->assertOk()->assertJsonPath('voucher.recipient_name', null);
        $this->assertSame($defaultImage, $this->get($download)->assertOk()->getContent());
        $this->getJson(route('ourvoucher.download', $voucher->id + 1))->assertNotFound();
    }

    public function test_guest_can_redeem_a_paid_driving_test_voucher_without_a_second_payment(): void
    {
        config(['services.onlinepay.payment_mode' => 'onlinepay']);
        $this->assertGuest();
        $test = $this->price('Driving test with lesson', 'test packages', listed: true);
        $otherTest = $this->price('Different driving test', 'test packages');
        $intent = $this->startPurchase($test);
        $this->fakeVerification($intent, ['CAPTURED']);
        $this->postJson(route('webhooks.onlinepay'), $this->completion($intent))->assertOk();
        $voucher = Voucher::sole();
        $this->assertSame('paid', $intent->fresh()->status);
        Mail::assertSent(GiftVoucherMail::class, fn ($mail) => $mail->hasTo('recipient@example.test'));

        $test->gift_voucher_enabled = false;
        $test->save();
        $this->postJson(route('vouchers.validate'), ['code' => $voucher->code, 'price_id' => $otherTest->id])
            ->assertUnprocessable()->assertJsonPath('valid', false);
        $this->postJson(route('vouchers.validate'), ['code' => $voucher->code, 'price_id' => $test->id])
            ->assertOk()->assertJsonPath('valid', true);

        $booking = [
            ...$this->testBooking($test),
            'voucher_code' => $voucher->code,
        ];
        $slotHolds = app(SlotHoldService::class);
        $hold = $slotHolds->acquire($booking['reservation_date'], Carbon::parse('08:00'), Carbon::parse('10:00'));
        $gatewayRequests = Http::recorded()->count();

        $this->postJson(route('test-packages.store'), $booking)->assertConflict();
        $this->assertSame('active', $voucher->fresh()->status);
        $this->assertDatabaseCount('user_reservations', 0);

        $slotHolds->releaseToken($hold);
        $this->postJson(route('test-packages.store'), $booking)->assertCreated()
            ->assertJsonPath('data.status', 'Accepted');
        $this->assertDatabaseHas('user_reservations', [
            'price_id' => $test->id,
            'voucher_id' => $voucher->id,
            'discount_amount' => 100,
        ]);
        $this->assertSame('used', $voucher->fresh()->status);
        $this->assertSame('0.00', $voucher->fresh()->balance);
        $this->assertCount($gatewayRequests, Http::recorded());
        $this->assertDatabaseCount('payment_intents', 1);
    }

    public function test_mock_test_vouchers_redeem_through_the_regular_lesson_calendar(): void
    {
        $price = $this->price('Mock Test', 'standard lessons');
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->patchJson(route('ourvoucher.sale-packages.update', $price->id), ['enabled' => true])->assertOk();
        $intent = $this->startPurchase($price);
        $this->fakeVerification($intent, ['CAPTURED']);
        $this->postJson(route('webhooks.onlinepay'), $this->completion($intent))->assertOk();
        $voucher = Voucher::sole();

        $this->postJson(route('test-packages.store'), [
            ...$this->testBooking($price),
            'voucher_code' => $voucher->code,
        ])->assertUnprocessable()->assertJsonValidationErrors('voucher_code');
        $this->postJson(route('ourreservations.store'), [
            ...$this->customer(),
            ...$this->item($price, 2, 60),
            'end_time' => '09:00',
            'package_type' => 'Mock Test',
            'package_price' => 100,
            'voucher_code' => $voucher->code,
        ])->assertOk();
        $this->assertDatabaseHas('user_reservations', ['voucher_id' => $voucher->id, 'discount_amount' => 100]);
    }

    public function test_a_test_booking_without_a_voucher_can_start_online_payment(): void
    {
        config(['services.onlinepay.payment_mode' => 'onlinepay']);
        Http::fake([
            'https://onlinepay.example.test/oidc/checkout-service/v2/checkout' => Http::response([
                'id' => 'checkout-test-booking',
                'url' => 'https://onlinepay.example.test/hosted-checkout',
            ]),
        ]);

        $test = $this->price('Driving test with lesson', 'test packages');
        $this->postJson(route('payments.onlinepay.checkout'), [
            ...$this->testBooking($test),
            'booking_type' => 'test',
        ])->assertCreated()->assertJsonPath('checkout_id', 'checkout-test-booking');

        $intent = PaymentIntent::sole();
        $this->assertSame('test', $intent->booking_payload['booking_type']);
        $this->assertEquals(10000, $intent->amount_cents);
        $this->assertTrue(SlotHold::where('hold_token', $intent->hold_token)->exists());
        $this->assertDatabaseCount('user_reservations', 0);
    }

    public function test_voucher_redemption_remains_visible_to_staff_after_cancellation(): void
    {
        $price = $this->price('Standard lesson');
        $voucher = $this->voucher($price);
        $this->postJson(route('ourreservations.cart'), [
            ...$this->customer(),
            'items' => [$this->item($price, 2)],
            'voucher_code' => $voucher->code,
        ])->assertCreated();

        $booking = UserReservation::sole();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->putJson(route('ouruserreservations.update', $booking->id), ['status' => 'Rejected'])->assertOk();
        $this->getJson(route('ouruserreservations.index'))
            ->assertOk()
            ->assertJsonPath('data.0.status', 'Rejected')
            ->assertJsonPath('data.0.payment_summary.status', 'redeemed')
            ->assertJsonPath('data.0.payment_summary.voucher_code', $voucher->code);
        $this->getJson(route('ourvoucher.index'))
            ->assertOk()
            ->assertJsonPath('vouchers.0.reservations.0.id', $booking->id)
            ->assertJsonPath('vouchers.0.reservations.0.status', 'Rejected')
            ->assertJsonPath('vouchers.0.status', 'used');
        $this->deleteJson(route('ourvoucher.destroy', $voucher->id))->assertConflict();
        $this->assertSame('0.00', $voucher->fresh()->balance);
    }

    public function test_voucher_reference_is_available_to_staff_and_booking_history_keeps_it_private(): void
    {
        $price = $this->price('Standard lesson');
        $voucher = $this->voucher($price);
        $this->postJson(route('ourreservations.cart'), [
            ...$this->customer(),
            'items' => [$this->item($price, 2)],
            'voucher_code' => $voucher->code,
        ])->assertCreated();

        $booking = UserReservation::sole();
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction('TIMESTAMP', fn ($date, $time) => "$date $time", 2);
        }

        $this->actingAs(User::factory()->create(['role' => 'user', 'email' => $booking->email]));
        $this->getJson(route('ouruserreservations.index'))->assertForbidden();
        $this->getJson(route('ourbookings.history'))
            ->assertOk()
            ->assertJsonPath('data.data.0.status', 'Accepted')
            ->assertJsonPath('data.data.0.paid_with_voucher', true)
            ->assertDontSee($voucher->code);

        $booking->update(['status' => 'Pending']);
        $voucher->update(['redeemed_at' => $booking->created_at->copy()->addHour()]);

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson(route('ouruserreservations.index'))
            ->assertOk()
            ->assertJsonPath('data.0.status', 'Pending')
            ->assertJsonPath('data.0.payment_summary', [
                'source' => 'Gift voucher',
                'status' => 'redeemed',
                'voucher_code' => $voucher->code,
                'amount_cents' => 10000,
                'currency' => 'AUD',
                'redeemed_at' => $booking->created_at->toISOString(),
            ])
            ->assertJsonMissingPath('data.0.voucher');
        $this->assertSame('Pending', $booking->fresh()->status);
    }

    private function startPurchase(Price $price, array $details = []): PaymentIntent
    {
        Http::fake([
            'https://onlinepay.example.test/oidc/checkout-service/v2/checkout' => Http::response([
                'id' => 'checkout-123',
                'url' => 'https://onlinepay.example.test/hosted-checkout',
            ]),
        ]);
        $this->postJson(route('vouchers.checkout'), [...$this->purchaseDetails($price), ...$details])->assertCreated();
        Http::assertSent(fn ($request) => $request['configurations']['card']['threed_secure']['total_items'] === '01');

        return PaymentIntent::sole();
    }

    private function fakeVerification(PaymentIntent $intent, array $statuses, string $amount = '100.00'): void
    {
        $transactions = Http::sequence();
        foreach ($statuses as $status) {
            $transactions->push([
                'id' => 'transaction-123',
                'merchant_reference' => $intent->merchant_reference,
                'currency_code' => 'AUD',
                'transaction_status' => $status,
                'payment_summary' => ['captured_amount' => $amount],
            ]);
        }

        Http::fake([
            'https://onlinepay.example.test/oidc/checkout-service/v2/checkout/checkout-123' => Http::response([
                'id' => 'checkout-123',
                'entity_id' => 'entity-123',
                'merchant_reference' => $intent->merchant_reference,
                'currency_code' => 'AUD',
                'amount' => 10000,
                'transaction_id' => 'transaction-123',
            ]),
            'https://onlinepay.example.test/oidc/api/v2/transaction/transaction-123' => $transactions,
        ]);
    }

    private function completion(PaymentIntent $intent): array
    {
        return [
            'eventId' => 'event-123',
            'eventType' => 'Checkout - Transaction succeeded',
            'recordId' => $intent->westpac_checkout_id,
        ];
    }

    private function purchaseDetails(Price $price): array
    {
        return [
            'price_id' => $price->id,
            'buyer_name' => 'Voucher Buyer',
            'buyer_email' => 'buyer@example.test',
            'recipient_email' => 'recipient@example.test',
        ];
    }

    private function voucher(Price $price): Voucher
    {
        return Voucher::create([
            ...$this->purchaseDetails($price),
            'code' => 'GIFT1234',
            'amount' => $price->price,
            'balance' => $price->price,
            'status' => 'active',
            'expires_at' => now()->addYear(),
        ]);
    }

    private function price(string $description, string $category = 'Driving Lessons', string $duration = '60 minutes', bool $listed = false): Price
    {
        $price = Price::create([
            'description' => $description,
            'price' => 100,
            'features' => 'Driving lesson',
            'duration' => $duration,
            'category' => $category,
        ]);

        if ($listed) {
            $price->gift_voucher_enabled = true;
            $price->save();
        }

        return $price;
    }

    private function testBooking(Price $price): array
    {
        return [
            ...$this->customer(),
            ...$this->item($price, 2, 60),
            'test_time' => '09:00',
            'test_location' => 'Mandurah',
        ];
    }

    private function customer(): array
    {
        return [
            'user_name' => 'Voucher Student',
            'email' => 'student@example.test',
            'phone' => '0400000000',
            'address' => 'Mandurah',
            'pickup_location' => 'Mandurah',
            'dropoff_location' => 'Mandurah',
            'accepted_terms' => true,
        ];
    }

    private function item(Price $price, int $days, ?int $minutes = null): array
    {
        return [
            'price_id' => $price->id,
            'reservation_date' => now()->addDays($days)->toDateString(),
            'start_time' => '08:00',
            'duration_minutes' => $minutes,
        ];
    }
}
