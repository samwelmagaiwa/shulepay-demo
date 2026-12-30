<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class UserAccountCreated extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $userName,
        public readonly string $schoolName,
        public readonly string $role,
        public readonly string $userEmail,
        public readonly string $tempPassword,
        public readonly string $loginUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'ShulePay – Your Account is Ready',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.user-account-created',
        );
    }
}
