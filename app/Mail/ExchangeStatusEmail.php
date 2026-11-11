<?php

namespace App\Mail;

use App\Models\ExchangeRequest;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ExchangeStatusEmail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly User            $user,
        public readonly ExchangeRequest $exchange,
        public readonly string          $title,
        public readonly string          $body,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->title . ' — PaymentExchange');
    }

    public function content(): Content
    {
        $frontend = config('app.frontend_url', config('app.url'));

        return new Content(
            view: 'emails.exchange-status',
            with: [
                'name'         => $this->user->name,
                'title'        => $this->title,
                'body'         => $this->body,
                'reference'    => $this->exchange->reference,
                'amount'       => $this->exchange->amount,
                'fromCurrency' => optional($this->exchange->fromCurrency)->code,
                'toCurrency'   => optional($this->exchange->toCurrency)->code,
                'ordersUrl'    => $frontend . '/orders',
                'recipientEmail' => $this->user->email,
            ],
        );
    }
}
