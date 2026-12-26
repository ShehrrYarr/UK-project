<?php

namespace App\Couriers;

use App\Models\OnlineOrder;
use App\Support\Decimal;
use App\Support\Phone;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/** Uber Direct on the brand's own account. https://developer.uber.com/docs/deliveries */
class UberDirect implements Courier
{
    /** @param  array{customer_id: string, client_id: string, client_secret: string}  $keys */
    public function __construct(private array $keys) {}

    public function key(): string
    {
        return 'uber';
    }

    public function name(): string
    {
        return 'Uber Direct';
    }

    public function quote(OnlineOrder $online): array
    {
        $quote = $this->call('post', 'delivery_quotes', $this->places($online));

        return ['id' => $quote['id'], 'fee' => (int) $quote['fee'], 'minutes' => $quote['duration'] ?? null];
    }

    public function book(OnlineOrder $online, string $quoteId, string $attempt): array
    {
        $shop = $online->shop;
        $delivery = $this->call('post', 'deliveries', $this->places($online) + array_filter([
            'quote_id' => $quoteId, 'idempotency_key' => $attempt, 'external_id' => $online->order->order_no,
            'pickup_name' => $shop->name, 'pickup_phone_number' => Phone::international($shop->phone), 'pickup_notes' => "Order {$online->order->order_no}",
            'dropoff_name' => $online->customer_name, 'dropoff_phone_number' => Phone::international($online->customer_phone),
            'dropoff_notes' => $online->delivery_notes ? mb_substr($online->delivery_notes, 0, 280) : null,
            'manifest_items' => array_map(fn (array $line) => ['name' => $line['name'], 'quantity' => $line['quantity'], 'size' => 'small'], $online->priced['lines']),
            'manifest_total_value' => Decimal::toPence($online->total_amount),
            'tip' => Decimal::toPence($online->tip_amount),
        ]));

        return self::read($delivery);
    }

    public function find(string $ref): array
    {
        return self::read($this->call('get', 'deliveries/'.rawurlencode($ref)));
    }

    public function cancel(string $ref): void
    {
        $this->call('post', 'deliveries/'.rawurlencode($ref).'/cancel');
    }

    /** Checks the account by asking for a token and looking up deliveries. */
    public function check(): void
    {
        $this->token(fresh: true);
        $this->call('get', 'deliveries', ['limit' => 1]);
    }

    /**
     * @param  array<string, mixed>  $delivery  from the API or from a webhook's "data"
     * @return array{ref: string, status: string, url: ?string, fee: ?int, name: ?string, phone: ?string}
     */
    public static function read(array $delivery): array
    {
        return [
            'ref' => (string) $delivery['id'], 'status' => (string) $delivery['status'], 'url' => $delivery['tracking_url'] ?? null, 'fee' => $delivery['fee'] ?? null,
            'name' => $delivery['courier']['name'] ?? null, 'phone' => $delivery['courier']['phone_number'] ?? null,
        ];
    }

    public static function signatureIsValid(string $body, string $signature, string $key): bool
    {
        return $key !== '' && hash_equals(hash_hmac('sha256', $body, $key), strtolower($signature));
    }

    /** Written the same way in the quote and the booking, or Uber says the location changed. */
    private function places(OnlineOrder $online): array
    {
        $shop = $online->shop;
        $oneLine = fn (string $address) => preg_replace('/\s*[\r\n]+\s*/', ', ', trim($address));

        return array_filter([
            'pickup_address' => $oneLine("{$shop->address}, {$shop->postcode}, United Kingdom"), 'pickup_latitude' => $shop->latitude, 'pickup_longitude' => $shop->longitude,
            'dropoff_address' => $oneLine($online->address().', United Kingdom'), 'dropoff_latitude' => $online->latitude, 'dropoff_longitude' => $online->longitude,
        ], fn ($value) => $value !== null);
    }

    /** @return array<string, mixed> */
    private function call(string $method, string $path, array $data = [], bool $retry = true): array
    {
        $response = $this->send(fn () => Http::withToken($this->token())->acceptJson()->asJson()->timeout(20)->connectTimeout(5)
            ->$method('https://api.uber.com/v1/customers/'.rawurlencode($this->keys['customer_id']).'/'.$path, $data));
        if ($response->status() === 401 && $retry) {
            $this->token(fresh: true);

            return $this->call($method, $path, $data, retry: false);
        }
        if (! $response->successful()) {
            throw new CourierFailed('Uber Direct: '.mb_substr((string) ($response->json('message') ?? "error {$response->status()}"), 0, 180), unsure: $response->serverError());
        }

        return $response->json() ?? [];
    }

    /** Tokens last 30 days and Uber limits how many can be asked for, so one is kept. */
    private function token(bool $fresh = false): string
    {
        $key = 'uber-token:'.hash('sha256', $this->keys['client_id'].$this->keys['client_secret']);
        if (! $fresh && $saved = Cache::get($key)) {
            return Crypt::decryptString($saved);
        }
        $response = $this->send(fn () => Http::asForm()->acceptJson()->timeout(15)->connectTimeout(5)->post('https://auth.uber.com/oauth/v2/token', [
            'client_id' => $this->keys['client_id'], 'client_secret' => $this->keys['client_secret'], 'grant_type' => 'client_credentials', 'scope' => 'eats.deliveries',
        ]));
        if (! $response->successful() || ! $response->json('access_token')) {
            throw new CourierFailed('Uber Direct did not accept the client ID and secret.');
        }
        Cache::put($key, Crypt::encryptString($response->json('access_token')), max(60, (int) $response->json('expires_in', 3600) - 3600));

        return $response->json('access_token');
    }

    private function send(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException $e) {
            throw new CourierFailed('Uber Direct could not be reached.', unsure: true, previous: $e);
        }
    }
}
