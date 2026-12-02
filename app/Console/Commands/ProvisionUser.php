<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Signature('aula:user:create')]
#[Description('Crea una cuenta autorizada sin habilitar registro público.')]
class ProvisionUser extends Command
{
    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('La provisión de cuentas requiere una terminal interactiva.');

            return self::FAILURE;
        }

        $name = trim((string) $this->ask('Nombre visible'));
        $email = Str::lower(trim((string) $this->ask('Correo electrónico')));

        $validator = Validator::make(
            ['name' => $name, 'email' => $email],
            [
                'name' => ['required', 'string', 'min:2', 'max:120'],
                'email' => ['required', 'email', 'max:254', Rule::unique('users', 'email')],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $password = $this->secret('Contraseña (mínimo 12 caracteres)');
        $confirmation = $this->secret('Confirma la contraseña');

        $passwordValidator = Validator::make(
            ['password' => $password],
            ['password' => ['required', 'string', 'min:12']],
        );

        if ($passwordValidator->fails() || ! is_string($confirmation) || ! hash_equals((string) $password, $confirmation)) {
            $this->error('La contraseña no cumple el mínimo o las confirmaciones no coinciden.');

            return self::FAILURE;
        }

        User::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => $password,
        ]);

        $this->info('Cuenta creada. No se generó token ni se asignó a una sala.');

        return self::SUCCESS;
    }
}
