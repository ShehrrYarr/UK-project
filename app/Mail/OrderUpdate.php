<?php

namespace App\Mail;

use App\Models\OnlineOrder;
use App\Models\Tenant;
use App\Support\TrackedOrder;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class OrderUpdate extends Mailable
{
    public TrackedOrder $order;

    public function __construct(public Tenant $tenant, public OnlineOrder $online)
    {
        $this->order = new TrackedOrder($online);
    }

    public function envelope(): Envelope
    {
        $number = $this->online->order ? " ({$this->online->order->order_no})" : '';

        return new Envelope(
            // The platform's address, because the brand's own domain is not set up to send from this server.
            from: new Address(config('mail.from.address'), $this->tenant->name),
            replyTo: $this->tenant->email ? [new Address($this->tenant->email, $this->tenant->name)] : [],
            subject: "{$this->order->headline()}{$number}",
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.order-update', text: 'emails.order-update-text', with: ['link' => $this->tenant->address("order/{$this->online->token}")]);
    }
}
