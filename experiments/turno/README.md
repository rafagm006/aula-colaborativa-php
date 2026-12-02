# Experimento local: turno de lápiz

Prueba técnica aislada con SQLite; no forma parte de la API ni autentica personas. La adquisición es un `INSERT ... ON CONFLICT ... UPDATE` condicional atómico por sala, con vencimiento. La renovación y liberación exigen el mismo token, generación y turno vigente. La generación aumenta en cada adquisición, incluso tras liberar o si se reutiliza el token; la fila se conserva para evitar reiniciarla. El token se almacena como hash. El reloj se inyecta en la prueba: una integración futura debe obtenerlo del servidor y limitar la duración, nunca aceptarlo del cliente.

Desde `backend`:

```sh
docker compose run --rm backend experiments/turno/test.php
```

El test inicia ocho procesos que compiten por la misma base local y comprueba un ganador, además de renovación, vencimiento y liberación. Una segunda prueba compite renovación y adquisición exactamente en el vencimiento: falla la primera y gana la segunda. No prueba varios servidores, identidad, permisos, renovación en red real, desconexión en una red real, sincronización de trazos, ni persistencia de salas. No usar como mecanismo de producción; antes se debe acordar e implementar autenticación, autorización, reloj, recuperación y base compartida.
