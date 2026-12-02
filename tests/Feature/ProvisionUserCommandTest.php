<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\Console\Command\Command;
use Tests\TestCase;

class ProvisionUserCommandTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_provision_command_creates_user_without_public_registration(): void
    {
        $this->artisan('aula:user:create')
            ->expectsQuestion('Nombre visible', 'Instructora de prueba')
            ->expectsQuestion('Correo electrónico', 'instructora@example.test')
            ->expectsQuestion('Contraseña (mínimo 12 caracteres)', 'una-clave-segura-982')
            ->expectsQuestion('Confirma la contraseña', 'una-clave-segura-982')
            ->expectsOutputToContain('No se generó token ni se asignó a una sala.')
            ->assertExitCode(Command::SUCCESS);

        $user = User::query()->where('email', 'instructora@example.test')->firstOrFail();
        $this->assertTrue(Hash::check('una-clave-segura-982', $user->password));
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->postJson('/api/v1/register')->assertNotFound();
    }

    public function test_provision_command_refuses_noninteractive_execution(): void
    {
        $this->artisan('aula:user:create', ['--no-interaction' => true])
            ->expectsOutputToContain('requiere una terminal interactiva')
            ->assertExitCode(Command::FAILURE);

        $this->assertDatabaseCount('users', 0);
    }
}
