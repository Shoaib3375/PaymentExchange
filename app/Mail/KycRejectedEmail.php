<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class KycRejectedEmail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly User   $user,
        public readonly string $reason,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Action required: KYC verification — PaymentExchange');
    }

    public function content(): Content
    {
        $frontend = config('app.frontend_url', config('app.url'));

        return new Content(
            view: 'emails.kyc-rejected',
            with: [
                'name'           => $this->user->name,
                'reason'         => $this->reason,
                'kycUrl'         => $frontend . '/kyc',
                'supportUrl'     => $frontend . '/support',
                'recipientEmail' => $this->user->email,
            ],
        );
    }
}
