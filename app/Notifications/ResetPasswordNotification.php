<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * Override Laravel's default password reset notification to:
 *  1. Use our branded email view (emails.password-reset)
 *  2. Point the reset link to the Next.js frontend, not the API
 */
class ResetPasswordNotification extends ResetPassword
{
    /**
     * Build the reset URL pointing to the Next.js frontend reset page.
     */
    protected function resetUrl($notifiable): string
    {
        $frontend = rtrim(config('app.frontend_url', config('app.url')), '/');

        return $frontend
            . '/auth?view=forgot-reset'
            . '&token=' . $this->token
            . '&email=' . urlencode($notifiable->getEmailForPasswordReset());
    }

    /**
     * Return a MailMessage that renders our branded Blade view.
     * Laravel's MailChannel reads ->view / ->viewData from this object.
     */
    public function toMail($notifiable): MailMessage
    {
        $url = $this->resetUrl($notifiable);

        return (new MailMessage)
            ->subject('Reset your password — PaymentExchange')
            ->view('emails.password-reset', [
                'name'           => $notifiable->name ?? 'User',
                'resetUrl'       => $url,
                'recipientEmail' => $notifiable->email,
            ]);
    }
}
