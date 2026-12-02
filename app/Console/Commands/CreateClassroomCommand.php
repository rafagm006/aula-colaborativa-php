<?php

namespace App\Console\Commands;

use App\ClassroomRole;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Signature('aula:classroom:create {name : Nombre de la sala} {instructor_email : Correo de una cuenta existente}')]
#[Description('Crea una sala y asigna a su instructor sin abrir una sesión.')]
class CreateClassroomCommand extends Command
{
    public function handle(): int
    {
        $name = trim((string) $this->argument('name'));
        $email = Str::lower(trim((string) $this->argument('instructor_email')));
        $validator = Validator::make(
            ['name' => $name, 'email' => $email],
            [
                'name' => ['required', 'string', 'min:2', 'max:255'],
                'email' => ['required', 'email', 'max:254', Rule::exists('users', 'email')],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $userId = User::query()->where('email', $email)->value('id');
        $classroomId = DB::transaction(function () use ($name, $userId): int {
            $now = now();
            $classroomId = DB::table('classrooms')->insertGetId([
                'name' => $name,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('classroom_memberships')->insert([
                'classroom_id' => $classroomId,
                'user_id' => $userId,
                'role' => ClassroomRole::Instructor->value,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return $classroomId;
        }, attempts: 3);

        $this->info("Sala creada con identificador {$classroomId}; el instructor quedó asignado.");

        return self::SUCCESS;
    }
}
