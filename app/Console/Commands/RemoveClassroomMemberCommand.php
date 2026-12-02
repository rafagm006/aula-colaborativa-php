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

#[Signature('aula:classroom:remove-member {classroom : Identificador de sala} {email : Correo de la cuenta}')]
#[Description('Retira una cuenta de una sala y cierra su presencia actual.')]
class RemoveClassroomMemberCommand extends Command
{
    public function handle(): int
    {
        $classroomId = (string) $this->argument('classroom');
        $email = Str::lower(trim((string) $this->argument('email')));
        $validator = Validator::make(
            ['classroom' => $classroomId, 'email' => $email],
            [
                'classroom' => ['required', 'integer', 'min:1', Rule::exists('classrooms', 'id')],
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
        $result = DB::transaction(function () use ($classroomId, $userId): string {
            $room = DB::table('classrooms')->where('id', $classroomId)->lockForUpdate()->first();
            if (! $room) {
                return 'not_found';
            }

            $membership = DB::table('classroom_memberships')
                ->where('classroom_id', $classroomId)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->first();

            if (! $membership) {
                return 'not_member';
            }

            if ($membership->role === ClassroomRole::Instructor->value) {
                $instructorCount = DB::table('classroom_memberships')
                    ->where('classroom_id', $classroomId)
                    ->where('role', ClassroomRole::Instructor->value)
                    ->count();
                if ($instructorCount <= 1) {
                    return 'last_instructor';
                }
            }

            $activeSessionIds = DB::table('classroom_sessions')
                ->where('classroom_id', $classroomId)
                ->where('status', 'open')
                ->pluck('id');
            $whiteboardIds = DB::table('whiteboards')
                ->whereIn('classroom_session_id', $activeSessionIds)
                ->pluck('id');
            DB::table('whiteboard_lease_queue')
                ->whereIn('whiteboard_id', $whiteboardIds)
                ->where('user_id', $userId)
                ->delete();
            DB::table('whiteboard_leases')
                ->whereIn('whiteboard_id', $whiteboardIds)
                ->where('user_id', $userId)
                ->update([
                    'user_id' => null,
                    'token_hash' => null,
                    'token_ciphertext' => null,
                    'generation' => DB::raw('generation + 1'),
                    'expires_at' => now()->timestamp,
                ]);
            $leftAt = now();
            DB::table('session_participations')
                ->whereIn('classroom_session_id', $activeSessionIds)
                ->where('user_id', $userId)
                ->whereNull('left_at')
                ->update(['left_at' => $leftAt, 'updated_at' => $leftAt]);
            DB::table('classroom_memberships')
                ->where('classroom_id', $classroomId)
                ->where('user_id', $userId)
                ->delete();

            return 'removed';
        }, attempts: 3);

        if ($result === 'last_instructor') {
            $this->error('La sala necesita conservar al menos un instructor.');

            return self::FAILURE;
        }

        if ($result === 'not_found') {
            $this->error('Sala no disponible.');

            return self::FAILURE;
        }

        $this->info($result === 'removed' ? 'Membresía retirada.' : 'La cuenta ya no era miembro de la sala.');

        return self::SUCCESS;
    }
}
