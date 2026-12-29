<?php

namespace App\Payments;

use App\Models\OnlineOrder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Stripe PaymentIntents with manual capture, on one of the brand's own accounts. */
class StripeGateway implements PaymentGateway
{
    private const VERSION = '2024-06-20';

    public function __construct(private string $public, private string $secret) {}

    public function name(): string
    {
        return 'stripe';
    }

    public function publicKey(): string
    {
        return $this->public;
    }

    public function start(OnlineOrder $order): array
    {
        $intent = $this->call('post', 'payment_intents', [
            'amount' => $order->chargePence(), 'currency' => 'gbp', 'capture_method' => 'manual',
            // Cards, which includes Apple Pay and Google Pay.
            'payment_method_types' => ['card'],
            'description' => "Online order, {$order->shop->name}", 'metadata' => ['online_order' => $order->id],
        ], "start-{$order->token}");

        return ['ref' => $intent['id'], 'secret' => $intent['client_secret']];
    }

    public function find(string $ref): array
    {
        $intent = $this->call('get', "payment_intents/{$ref}");

        return ['amount' => $intent['amount'], 'secret' => $intent['client_secret'], 'state' => match ($intent['status']) {
            'requires_capture' => 'authorised',
            'succeeded' => 'captured',
            'canceled' => 'released',
            default => 'pending',
        }];
    }

    public function capture(string $ref): void
    {
        try {
            $this->call('post', "payment_intents/{$ref}/capture", [], "capture-{$ref}");
        } catch (PaymentFailed $e) {
            // An earlier try may have worked although its answer never arrived.
            if ($this->find($ref)['state'] !== 'captured') {
                throw $e;
            }
        }
    }

    public function release(string $ref): void
    {
        try {
            $this->call('post', "payment_intents/{$ref}/cancel");
        } catch (PaymentFailed $e) {
            if ($this->find($ref)['state'] !== 'released') {
                throw $e;
            }
        }
    }

    public function refund(string $ref, int $pence, string $key): void
    {
        $this->call('post', 'refunds', ['payment_intent' => $ref, 'amount' => $pence], $key);
    }

    /** Test keys never move real money. */
    public static function isTestKey(string $key): bool
    {
        return str_contains($key, '_test_');
    }

    /** Checks that the secret key works. */
    public function check(): void
    {
        $this->call('get', 'payment_intents', ['limit' => 1]);
    }

    /** Stripe signs the raw body; anything older than five minutes could be a replay. */
    public static function signatureIsValid(string $body, string $header, string $secret): bool
    {
        $time = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = explode('=', trim($part), 2) + [1 => ''];
            if ($key === 't') {
                $time = $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }
        if ($secret === '' || $time === null || ! ctype_digit($time) || abs(now()->getTimestamp() - (int) $time) > 300) {
            return false;
        }
        $expected = hash_hmac('sha256', "{$time}.{$body}", $secret);

        return array_filter($signatures, fn (string $signature) => hash_equals($expected, $signature)) !== [];
    }

    /** @return array<string, mixed> */
    private function call(string $method, string $path, array $data = [], ?string $key = null): array
    {
        try {
            $response = Http::withToken($this->secret)->asForm()->acceptJson()->timeout(20)->connectTimeout(5)
                ->withHeaders(['Stripe-Version' => self::VERSION] + ($key ? ['Idempotency-Key' => $key] : []))
                ->$method('https://api.stripe.com/v1/'.$path, $data);
        } catch (ConnectionException $e) {
            throw new PaymentFailed('Stripe could not be reached.', previous: $e);
        }
        if (! $response->successful()) {
            throw new PaymentFailed('Stripe: '.mb_substr($response->json('error.message') ?? "error {$response->status()}", 0, 200));
        }

        return $response->json();
    }
}
