<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** All billing emails: a few paragraphs, an optional button and an optional access code. Sent synchronously. */
class BillingMail extends Mailable
{
    public function __construct(
        public string $title,
        public array $lines,
        public ?array $action,
        public ?string $code,
        public string $businessName,
        public string $supportEmail,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->title);
    }

    public function content(): Content
    {
        return new Content(html: 'mail.billing', text: 'mail.billing-text');
    }
}
