<?php

namespace App;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class WhiteboardSnapshotter
{
    private const MAX_OPERATIONS_PER_COMPACTION = 1000;

    /** @return array{state: string, version?: int, has_more?: bool} */
    public function compact(int $whiteboardId): array
    {
        return DB::transaction(function () use ($whiteboardId): array {
            $board = DB::table('whiteboards')
                ->where('id', $whiteboardId)
                ->lockForUpdate()
                ->first();

            if (! $board) {
                return ['state' => 'missing'];
            }

            $current = DB::table('whiteboard_snapshots')
                ->where('whiteboard_id', $whiteboardId)
                ->where('slot', 'current')
                ->lockForUpdate()
                ->first();
            $base = $current;
            if (! $base) {
                $base = DB::table('whiteboard_snapshots')
                    ->where('whiteboard_id', $whiteboardId)
                    ->where('slot', 'previous')
                    ->lockForUpdate()
                    ->first();
            }
            $cursor = (int) ($base->version ?? 0);
            $boardVersion = (int) $board->version;

            if ($boardVersion <= $cursor) {
                if (! $current && $base) {
                    DB::table('whiteboard_snapshots')->insert([
                        'whiteboard_id' => $whiteboardId,
                        'slot' => 'current',
                        'version' => $cursor,
                        'content' => $base->content,
                        'created_at' => $base->created_at,
                        'updated_at' => now(),
                    ]);
                }

                return ['state' => 'current', 'version' => $cursor, 'has_more' => false];
            }

            $operations = DB::table('whiteboard_strokes')
                ->where('whiteboard_id', $whiteboardId)
                ->where('version', '>', $cursor)
                ->where('version', '<=', $boardVersion)
                ->orderBy('version')
                ->limit(self::MAX_OPERATIONS_PER_COMPACTION + 1)
                ->get();
            $hasMore = $operations->count() > self::MAX_OPERATIONS_PER_COMPACTION;
            $operations = $operations->take(self::MAX_OPERATIONS_PER_COMPACTION);

            if ($operations->isEmpty()) {
                throw new RuntimeException('El log no contiene las operaciones necesarias para avanzar el snapshot.');
            }

            $content = $this->decodeContent($base->content ?? null);
            $expectedVersion = $cursor + 1;
            $snapshotVersion = $cursor;

            foreach ($operations as $operation) {
                $version = (int) $operation->version;
                if ($version !== $expectedVersion) {
                    throw new RuntimeException("El log del pizarrón {$whiteboardId} tiene un hueco en la versión {$expectedVersion}.");
                }

                if ($operation->operation_type === 'clear') {
                    $content = ['last_clear_version' => $version, 'strokes' => []];
                } elseif ($operation->operation_type === 'stroke') {
                    $points = is_string($operation->points)
                        ? json_decode($operation->points, true, flags: JSON_THROW_ON_ERROR)
                        : $operation->points;

                    if (! is_array($points)) {
                        throw new RuntimeException("La operación {$version} del pizarrón {$whiteboardId} no contiene puntos válidos.");
                    }

                    $content['strokes'][] = [
                        'client_stroke_id' => $operation->client_stroke_id,
                        'version' => $version,
                        'points' => $points,
                    ];
                } else {
                    throw new RuntimeException("Tipo de operación desconocido para el pizarrón {$whiteboardId}.");
                }

                $snapshotVersion = $version;
                $expectedVersion++;
            }

            $timestamp = now();
            if ($current) {
                DB::table('whiteboard_snapshots')->updateOrInsert(
                    ['whiteboard_id' => $whiteboardId, 'slot' => 'previous'],
                    [
                        'version' => $cursor,
                        'content' => $current->content,
                        'created_at' => $current->created_at,
                        'updated_at' => $timestamp,
                    ],
                );
            }

            DB::table('whiteboard_snapshots')->updateOrInsert(
                ['whiteboard_id' => $whiteboardId, 'slot' => 'current'],
                [
                    'version' => $snapshotVersion,
                    'content' => json_encode($content, JSON_THROW_ON_ERROR),
                    'created_at' => $base->created_at ?? $timestamp,
                    'updated_at' => $timestamp,
                ],
            );

            return ['state' => 'snapshotted', 'version' => $snapshotVersion, 'has_more' => $hasMore];
        }, attempts: 5);
    }

    /** @return array{last_clear_version: int|null, strokes: array<int, array<string, mixed>>} */
    private function decodeContent(?string $content): array
    {
        if ($content === null) {
            return ['last_clear_version' => null, 'strokes' => []];
        }

        $decoded = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)
            || ! array_key_exists('last_clear_version', $decoded)
            || ! isset($decoded['strokes'])
            || ! is_array($decoded['strokes'])) {
            throw new RuntimeException('El contenido del snapshot no tiene la estructura esperada.');
        }

        return $decoded;
    }
}
