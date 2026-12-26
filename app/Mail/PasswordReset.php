<?php

namespace App\Mail;

use App\Models\Tenant;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class PasswordReset extends Mailable
{
    public function __construct(public Tenant $tenant, public string $name, public string $link) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(config('mail.from.address'), $this->tenant->name),
            replyTo: $this->tenant->email ? [new Address($this->tenant->email, $this->tenant->name)] : [],
            subject: "Choose a new password for {$this->tenant->name}",
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.password-reset', text: 'emails.password-reset-text');
    }
}
