<?php

namespace App\Services;

use App\Exceptions\OnlinePayException;
use App\Models\PaymentIntent;
use App\Models\Voucher;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class OnlinePayClient
{
    private const BILLING_ADDRESS_MAX_LENGTH = 40;

    public function createCheckout(PaymentIntent $intent): array
    {
        $request = $this->request()->asJson();
        if (! $intent->isVoucherPurchase()) {
            $request->retry(2, 250, throw: false);
        }

        try {
            $response = $request->post('oidc/checkout-service/v2/checkout', $this->checkoutPayload($intent));
        } catch (ConnectionException $exception) {
            if (! $intent->isVoucherPurchase()) {
                throw $exception;
            }

            throw new OnlinePayException('OnlinePay checkout was unreachable.', 502);
        }

        if (! $response->successful()) {
            throw new OnlinePayException('OnlinePay checkout could not be created.', 502, [
                'status' => $response->status(),
                'body' => $response->json() ?: $response->body(),
            ]);
        }

        $data = $response->json();

        if (! is_array($data) || empty($data['id']) || empty($data['url'])) {
            throw new OnlinePayException('OnlinePay returned an invalid checkout response.', 502, [
                'body' => $data,
            ]);
        }

        return $data;
    }

    public function voucherPaymentStatus(PaymentIntent $intent): string
    {
        if (! $intent->westpac_checkout_id) {
            return 'pending';
        }

        $checkout = $this->read('oidc/checkout-service/v2/checkout/'.rawurlencode($intent->westpac_checkout_id));
        $entity = (string) config('services.onlinepay.entity_id');

        if (($checkout['id'] ?? null) !== $intent->westpac_checkout_id
            || ($checkout['merchant_reference'] ?? null) !== $intent->merchant_reference
            || $entity === '' || ($checkout['entity_id'] ?? null) !== $entity
            || ($checkout['currency_code'] ?? null) !== $intent->currency
            || filter_var($checkout['amount'] ?? null, FILTER_VALIDATE_INT) !== (int) $intent->amount_cents) {
            throw new OnlinePayException('OnlinePay checkout details did not match the voucher purchase.', 422);
        }

        $transactionId = $checkout['transaction_id'] ?? null;
        if (! is_string($transactionId) || $transactionId === '') {
            return match (strtoupper($checkout['status'] ?? '')) {
                'CANCELLED', 'CANCELED' => 'cancelled',
                'EXPIRED' => 'expired',
                default => 'pending',
            };
        }

        $transaction = $this->read('oidc/api/v2/transaction/'.rawurlencode($transactionId));
        if (($transaction['id'] ?? null) !== $transactionId
            || ($transaction['currency_code'] ?? null) !== $intent->currency
            || (isset($transaction['merchant_reference']) && $transaction['merchant_reference'] !== $intent->merchant_reference)) {
            throw new OnlinePayException('OnlinePay transaction details did not match the voucher purchase.', 422);
        }

        $status = strtoupper((string) ($transaction['transaction_status'] ?? ''));
        if (! in_array($status, ['CAPTURED', 'SETTLED'], true)) {
            return in_array($status, ['FAILED', 'DECLINED', 'CANCELLED', 'CANCELED', 'VOIDED'], true) ? 'failed' : 'pending';
        }

        $captured = data_get($transaction, 'payment_summary.captured_amount', $transaction['amount'] ?? null);
        if (! is_numeric($captured) || Voucher::toCents($captured) !== (int) $intent->amount_cents) {
            throw new OnlinePayException('OnlinePay captured amount did not match the voucher purchase.', 422);
        }

        return 'paid';
    }

    private function read(string $path): array
    {
        try {
            $response = $this->request()->get($path);
        } catch (ConnectionException) {
            throw new OnlinePayException('OnlinePay verification was unreachable.', 503);
        }

        $data = $response->json();
        if (! $response->successful() || ! is_array($data)) {
            throw new OnlinePayException('OnlinePay verification is temporarily unavailable.', 503);
        }

        return $data;
    }

    private function request(): PendingRequest
    {
        $config = config('services.onlinepay');
        $baseUrl = rtrim((string) ($config['base_url'] ?? ''), '/');
        $userId = (string) ($config['user_id'] ?? '');
        $apiKey = (string) ($config['api_key'] ?? '');

        if ($baseUrl === '' || $userId === '' || $apiKey === '') {
            throw new OnlinePayException('OnlinePay credentials are not configured.', 500);
        }

        return Http::baseUrl($baseUrl)->acceptJson()
            ->timeout((int) ($config['timeout'] ?? 15))
            ->withBasicAuth($userId, $apiKey);
    }

    private function checkoutPayload(PaymentIntent $intent): array
    {
        $config = config('services.onlinepay');
        $customer = $intent->customer_snapshot ?? [];
        $nameParts = $this->splitName($intent->customer_name);

        $payload = [
            'entity_id' => $config['entity_id'],
            'currency_code' => $intent->currency,
            'amount' => $intent->amount_cents,
            'merchant_reference' => $intent->merchant_reference,
            'interaction_type' => $config['interaction_type'] ?? 'HPP',
            'return_url' => route('payments.onlinepay.return', ['paymentIntent' => $intent->uuid]),
            'customer_details' => [
                'entity_id' => $config['entity_id'],
                'email_address' => $intent->customer_email,
                'billing' => [
                    'first_name' => $nameParts['first_name'],
                    'last_name' => $nameParts['last_name'],
                    'address_1' => $this->billingAddress($customer),
                    'city' => $customer['billing_city'] ?? 'Mandurah',
                    'country_code' => $customer['billing_country_code'] ?? 'AU',
                    'postal_code' => $customer['billing_postal_code'] ?? $this->extractPostcode($customer),
                    'state' => $customer['billing_state'] ?? 'WA',
                ],
            ],
            'configurations' => [
                'card' => [
                    'shopper_interaction' => 'ECOMMERCE',
                    'payment_contract_id' => $config['ppc_id'],
                ],
            ],
        ];

        if ($intent->isVoucherPurchase()) {
            $payload['configurations']['card']['capture_now'] = true;
        }

        if (! empty($config['threeds_id'])) {
            $itemCount = $intent->isVoucherPurchase() ? 1 : $intent->items()->count();
            $payload['configurations']['card']['threed_secure'] = [
                'threeds_contract_id' => $config['threeds_id'],
                'enabled' => true,
                'total_items' => str_pad((string) $itemCount, 2, '0', STR_PAD_LEFT),
            ];
        }

        return $payload;
    }

    private function billingAddress(array $customer): string
    {
        $address = trim((string) ($customer['pickup_location'] ?? $customer['address'] ?? 'Mandurah'));

        if ($address === '') {
            return 'Mandurah';
        }

        return Str::limit($address, self::BILLING_ADDRESS_MAX_LENGTH, '');
    }

    private function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $firstName = $parts[0] ?? 'Customer';
        $lastName = trim(Str::after($name, $firstName)) ?: $firstName;

        return [
            'first_name' => $firstName,
            'last_name' => $lastName,
        ];
    }

    private function extractPostcode(array $customer): string
    {
        foreach (['pickup_location', 'dropoff_location', 'address'] as $field) {
            if (preg_match('/\b(\d{4})\b/', (string) ($customer[$field] ?? ''), $matches)) {
                return $matches[1];
            }
        }

        return '6210';
    }
}
