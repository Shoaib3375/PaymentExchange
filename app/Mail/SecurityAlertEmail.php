<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class SecurityAlertEmail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly User    $user,
        public readonly string  $eventLabel,
        public readonly string  $description,
        public readonly ?string $ipAddress = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Security alert: ' . $this->eventLabel . ' — PaymentExchange');
    }

    public function content(): Content
    {
        $frontend = config('app.frontend_url', config('app.url'));

        return new Content(
            view: 'emails.security-alert',
            with: [
                'name'           => $this->user->name,
                'eventLabel'     => $this->eventLabel,
                'description'    => $this->description,
                'occurredAt'     => now()->format('d M Y, H:i T'),
                'ipAddress'      => $this->ipAddress,
                'securityUrl'    => $frontend . '/settings/security',
                'recipientEmail' => $this->user->email,
            ],
        );
    }
}
