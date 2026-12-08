<?php

namespace App\Providers;

use App\Services\QueueWatchdog;
use App\Services\WorkerCodeVersion;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Cada worker, en cada vuelta (como mucho cada 10 s), revisa si algún
        // trabajo se quedó con el worker muerto y lo libera (ver QueueWatchdog).
        Queue::looping(function () {
            try {
                QueueWatchdog::checkThrottled(10);
            } catch (\Throwable $e) {
                report($e);
            }
            // Si el código PHP cambió, todos los workers se reinician con el nuevo.
            try {
                WorkerCodeVersion::check(10);
            } catch (\Throwable $e) {
                report($e);
            }
        });

        // Correo de "recuperar contraseña" en español.
        ResetPassword::toMailUsing(function ($notifiable, string $token) {
            $url = url(route('password.reset', [
                'token' => $token,
                'email' => $notifiable->getEmailForPasswordReset(),
            ], false));

            $minutes = config('auth.passwords.'.config('auth.defaults.passwords').'.expire');

            return (new MailMessage)
                ->subject('Restablecer tu contraseña - '.config('app.name'))
                ->greeting('¡Hola!')
                ->line('Recibimos una solicitud para restablecer la contraseña de tu cuenta.')
                ->action('Restablecer contraseña', $url)
                ->line("Este enlace expirará en {$minutes} minutos.")
                ->line('Si no solicitaste este cambio, puedes ignorar este mensaje.')
                ->salutation('Saludos, '.config('app.name'));
        });
    }
}
