<?php

declare(strict_types=1);

/** Experimento aislado: el token es una capacidad, no una identidad autenticada. */
final class Turno
{
    public function __construct(private PDO $db)
    {
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA busy_timeout = 5000');
        $db->exec('CREATE TABLE IF NOT EXISTS turnos (sala TEXT PRIMARY KEY, token_hash TEXT NOT NULL, generacion INTEGER NOT NULL, expira INTEGER NOT NULL)');
    }

    public function adquirir(string $sala, string $token, int $ahora, int $duracion): ?int
    {
        if ($sala === '' || $token === '' || $duracion <= 0) {
            throw new InvalidArgumentException('Datos inválidos');
        }
        $q = $this->db->prepare('INSERT INTO turnos (sala, token_hash, generacion, expira) VALUES (:sala, :hash, 1, :expira) ON CONFLICT(sala) DO UPDATE SET token_hash = excluded.token_hash, generacion = turnos.generacion + 1, expira = excluded.expira WHERE turnos.expira <= :ahora RETURNING generacion');
        $q->execute(['sala' => $sala, 'hash' => hash('sha256', $token), 'expira' => $ahora + $duracion, 'ahora' => $ahora]);
        $generacion = $q->fetchColumn();

        return $generacion === false ? null : (int) $generacion;
    }

    public function renovar(string $sala, string $token, int $generacion, int $ahora, int $duracion): bool
    {
        if ($duracion <= 0) {
            throw new InvalidArgumentException('Duración inválida');
        }
        $q = $this->db->prepare('UPDATE turnos SET expira = max(expira, :expira) WHERE sala = :sala AND token_hash = :hash AND generacion = :generacion AND expira > :ahora');
        $q->execute(['sala' => $sala, 'hash' => hash('sha256', $token), 'generacion' => $generacion, 'ahora' => $ahora, 'expira' => $ahora + $duracion]);

        return $q->rowCount() === 1;
    }

    public function liberar(string $sala, string $token, int $generacion, int $ahora): bool
    {
        $q = $this->db->prepare('UPDATE turnos SET expira = :ahora WHERE sala = :sala AND token_hash = :hash AND generacion = :generacion AND expira > :ahora');
        $q->execute(['sala' => $sala, 'hash' => hash('sha256', $token), 'generacion' => $generacion, 'ahora' => $ahora]);

        return $q->rowCount() === 1;
    }
}
