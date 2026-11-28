<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Usuario de demostración para probar ACR Audio recién instalado:
 *   demo@acr.test / demo12345
 *
 * Solo se crea con APP_ENV=local; en cualquier otro entorno no hace nada.
 * Si ya existe, no se toca (ni su contraseña).
 */
class DemoUserSeeder extends Seeder
{
    public const EMAIL = 'demo@acr.test';

    public const PASSWORD = 'demo12345';

    public function run(): void
    {
        if (! app()->environment('local')) {
            $this->command?->warn('Usuario demo omitido: solo se crea con APP_ENV=local.');

            return;
        }

        $user = User::firstOrCreate(
            ['email' => self::EMAIL],
            ['name' => 'Demo', 'password' => self::PASSWORD],
        );

        if ($user->wasRecentlyCreated) {
            $user->forceFill(['email_verified_at' => now()])->save();
            $user->preferences();
            $this->command?->info('Usuario demo creado: '.self::EMAIL.' / '.self::PASSWORD);
        } else {
            $this->command?->line('El usuario demo ya existía; no se cambió.');
        }
    }
}
