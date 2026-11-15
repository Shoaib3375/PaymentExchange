<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class KycApprovedEmail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public readonly User $user) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your identity has been verified — PaymentExchange');
    }

    public function content(): Content
    {
        $frontend = config('app.frontend_url', config('app.url'));

        return new Content(
            view: 'emails.kyc-approved',
            with: [
                'name'           => $this->user->name,
                'approvedAt'     => now()->format('d M Y, H:i T'),
                'dashboardUrl'   => $frontend . '/dashboard',
                'recipientEmail' => $this->user->email,
            ],
        );
    }
}
