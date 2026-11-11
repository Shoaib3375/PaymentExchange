<?php

namespace App\Notifications;

use App\Mail\PasswordResetMail;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Mail;

/**
 * Override Laravel's default password reset notification to use our
 * branded PasswordResetMail and point to the Next.js frontend URL.
 */
class ResetPasswordNotification extends ResetPassword
{
    /**
     * Send the notification. We bypass the default notification channel
     * entirely and dispatch our branded Mailable directly.
     */
    public function toMail($notifiable): void {}

    /**
     * Override the URL to point to the Next.js frontend reset page.
     */
    protected function resetUrl($notifiable): string
    {
        $frontend = rtrim(config('app.frontend_url', config('app.url')), '/');

        return $frontend . '/auth?view=forgot-reset&token=' . $this->token . '&email=' . urlencode($notifiable->email);
    }

    /**
     * Override the notification send to dispatch our branded email directly.
     */
    public function send($notifiable): void
    {
        $url = $this->resetUrl($notifiable);

        Mail::to($notifiable->email)->queue(
            new PasswordResetMail($notifiable, $url)
        );
    }
}
