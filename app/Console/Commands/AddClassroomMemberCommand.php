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

#[Signature('aula:classroom:add-member {classroom : Identificador de sala} {email : Correo de una cuenta existente} {role=participant : instructor o participant}')]
#[Description('Asigna o actualiza el rol de una cuenta en una sala.')]
class AddClassroomMemberCommand extends Command
{
    public function handle(): int
    {
        $classroomId = (string) $this->argument('classroom');
        $email = Str::lower(trim((string) $this->argument('email')));
        $role = (string) $this->argument('role');
        $validator = Validator::make(
            ['classroom' => $classroomId, 'email' => $email, 'role' => $role],
            [
                'classroom' => ['required', 'integer', 'min:1', Rule::exists('classrooms', 'id')],
                'email' => ['required', 'email', 'max:254', Rule::exists('users', 'email')],
                'role' => ['required', Rule::in(array_column(ClassroomRole::cases(), 'value'))],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $userId = User::query()->where('email', $email)->value('id');
        $result = DB::transaction(function () use ($classroomId, $role, $userId): string {
            DB::table('classrooms')->where('id', $classroomId)->lockForUpdate()->first();
            $membership = DB::table('classroom_memberships')
                ->where('classroom_id', $classroomId)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();

            if ($membership?->role === ClassroomRole::Instructor->value && $role !== ClassroomRole::Instructor->value) {
                $instructorCount = DB::table('classroom_memberships')
                    ->where('classroom_id', $classroomId)
                    ->where('role', ClassroomRole::Instructor->value)
                    ->count();
                if ($instructorCount <= 1) {
                    return 'last_instructor';
                }
            }

            $now = now();
            DB::table('classroom_memberships')->updateOrInsert(
                ['classroom_id' => $classroomId, 'user_id' => $userId],
                ['role' => $role, 'updated_at' => $now, 'created_at' => $membership?->created_at ?? $now],
            );

            return 'assigned';
        }, attempts: 3);

        if ($result === 'last_instructor') {
            $this->error('La sala necesita conservar al menos un instructor.');

            return self::FAILURE;
        }

        $this->info("Miembro asignado con el rol {$role}.");

        return self::SUCCESS;
    }
}
