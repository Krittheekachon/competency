<?php

namespace App\Providers;

use App\Services\SupportUnitResolver;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One lookup cache per request for support unit paths.
        $this->app->scoped(SupportUnitResolver::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        VerifyEmail::toMailUsing(fn (object $notifiable, string $url) => (new MailMessage)
            ->subject('ยืนยันอีเมลสำหรับ ENIDP')
            ->view('emails.verify-email', [
                'name' => $notifiable->name,
                'actionUrl' => $url,
            ]));

        if ($this->app->environment('local') && config('mail.dev_to')) {
            Mail::alwaysTo(config('mail.dev_to'));
        }

        Vite::prefetch(concurrency: 3);
    }
}
