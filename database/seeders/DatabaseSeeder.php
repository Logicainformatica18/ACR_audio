<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Solo el usuario demo, y solo en entorno local (lo comprueba DemoUserSeeder).
     * Los usuarios de verdad se crean con: php artisan usuario:crear
     */
    public function run(): void
    {
        $this->call(DemoUserSeeder::class);
    }
}
