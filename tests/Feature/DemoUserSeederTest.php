<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DemoUserSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_user_is_created_only_in_local(): void
    {
        $this->app['env'] = 'production';
        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();
        $this->assertDatabaseMissing('users', ['email' => 'demo@acr.test']);

        $this->app['env'] = 'local';
        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();
        $user = User::where('email', 'demo@acr.test')->firstOrFail();
        $this->assertTrue(Hash::check('demo12345', $user->password));
        $this->assertNotNull($user->email_verified_at);

        // Puede iniciar sesión (de vuelta al entorno de tests, que no exige CSRF).
        $this->app['env'] = 'testing';
        $this->post('/login', ['email' => 'demo@acr.test', 'password' => 'demo12345'])->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    public function test_seeding_again_does_not_reset_a_changed_password(): void
    {
        $this->app['env'] = 'local';
        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();
        User::where('email', 'demo@acr.test')->first()->update(['password' => 'otra-clave-123']);

        $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

        $this->assertTrue(Hash::check('otra-clave-123', User::where('email', 'demo@acr.test')->first()->password));
        $this->assertSame(1, User::where('email', 'demo@acr.test')->count());
    }
}
