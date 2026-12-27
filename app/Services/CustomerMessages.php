<?php

namespace App\Services;

use App\Mail\OrderUpdate;
use App\Models\Integration;
use App\Models\OnlineOrder;
use App\Models\Tenant;
use App\Support\Phone;
use App\Support\TrackedOrder;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

/** Emails and texts a customer when their order reaches a new stage, once per stage. */
class CustomerMessages
{
    private const EMAIL = ['placed', 'accepted', 'ready', 'out', 'cancelled'];

    /** Texts cost the brand money, so only the ones that matter on the move. */
    private const TEXT = ['accepted', 'ready', 'out', 'cancelled'];

    public function __construct(private TenantContext $context) {}

    /** Runs after the page has been sent, so nobody waits for the mail server and no queue worker is needed. */
    public function later(int $onlineOrderId): void
    {
        $tenant = $this->context->tenant();
        // Setting up the demo tells nobody, and a visitor to it could type in a stranger's address.
        if ($this->context->isBypassed() || $tenant->is_demo) {
            return;
        }
        defer(fn () => $this->context->runAs($tenant, fn () => $this->send($tenant, $onlineOrderId)), "tell-{$onlineOrderId}")->always();
    }

    private function send(Tenant $tenant, int $id): void
    {
        [$online, $stage] = DB::transaction(function () use ($id) {
            $online = OnlineOrder::with(['shop', 'order', 'driver'])->lockForUpdate()->findOrFail($id);
            $stage = (new TrackedOrder($online))->stage();
            // A checkout that was never paid was never an order.
            $skip = in_array($stage, $online->told ?? [], true) || $online->placed_at === null || ($stage === 'ready' && $online->isDelivery());
            if (! $skip) {
                $online->update(['told' => [...$online->told ?? [], $stage]]);
            }

            return [$online, $skip ? null : $stage];
        });

        if (in_array($stage, self::EMAIL, true)) {
            $this->attempt(fn () => Mail::to($online->customer_email)->send(new OrderUpdate($tenant, $online)));
        }
        if (in_array($stage, self::TEXT, true)) {
            $this->attempt(fn () => $this->text($tenant, $online));
        }
    }

    private function text(Tenant $tenant, OnlineOrder $online): void
    {
        $twilio = Integration::active('twilio');
        $to = Phone::mobile($online->customer_phone);
        if (! $twilio || ! $to) {
            return;
        }
        $order = new TrackedOrder($online);
        $keys = $twilio->credentials;
        $response = Http::withBasicAuth($keys['account_sid'], $keys['auth_token'])->asForm()->timeout(15)->connectTimeout(5)
            ->post("https://api.twilio.com/2010-04-01/Accounts/{$keys['account_sid']}/Messages.json", [
                'To' => $to, 'From' => $keys['from'], 'Body' => "{$tenant->name}: {$order->headline()}. {$tenant->address("order/{$online->token}")}",
            ]);
        if (! $response->successful()) {
            throw new RuntimeException('Twilio refused a text: '.mb_substr((string) $response->json('message'), 0, 200));
        }
    }

    /** A message that fails must never stop the order or the other message. */
    private function attempt(callable $send): void
    {
        try {
            $send();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
