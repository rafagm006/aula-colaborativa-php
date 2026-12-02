# Aula colaborativa · backend Laravel PHP

API del aula y la pizarra colaborativa implementada con Laravel 13 y PHP. Este repositorio es la referencia del esquema MySQL compartido con [aula-colaborativa-rust](../aula-colaborativa-rust). Los dos backends leen y escriben las mismas cuentas, aulas, sesiones, participantes y pizarrones.

Laravel PHP administra las migraciones. Prepara la base desde este repositorio una sola vez; Rust se conecta a ella y no ejecuta migraciones propias.

## Qué instalar

Necesitas:

- Git, para descargar los repositorios.
- [OrbStack](https://orbstack.dev/) o [Docker Desktop](https://www.docker.com/products/docker-desktop/), con Docker Compose habilitado y la aplicación abierta.
- Internet durante la primera instalación para descargar las imágenes y dependencias.

No hace falta instalar PHP, Composer, MySQL ni Node.js en tu computadora: PHP, Composer y MySQL corren dentro de contenedores. El cliente web o móvil se instala por separado.

En Mac, descarga e instala OrbStack o Docker Desktop y ábrelo antes de continuar. Si ya tienes OrbStack instalado, no necesitas instalar nada más para el backend PHP.

El proyecto usa Laravel 13 y fija PHP 8.5.13 en Docker. Composer se ejecuta dentro de ese contenedor; MySQL usa la imagen 8.4.13.1.

## Primera instalación

Clona este repo y el repo Rust en carpetas hermanas. En una instalación nueva, desde la carpeta de este proyecto, ejecuta estos comandos. Si ya tienes un .env, conserva ese archivo y omite la primera línea:

~~~sh
cp .env.example .env
chmod 600 .env
docker compose build backend
docker compose run --rm --no-deps backend composer install
docker compose run --rm --no-deps backend php artisan key:generate
docker compose run --rm --no-deps backend php artisan reverb:install
docker compose up -d --wait mysql
docker compose run --rm backend php artisan migrate --force
docker compose up -d backend reverb queue scheduler
docker compose ps
curl --fail http://127.0.0.1:18080/up
~~~

La API queda en http://127.0.0.1:18080. Reverb, para eventos en tiempo real, queda en http://127.0.0.1:18081. MySQL queda accesible solo desde esta computadora en el puerto 13306.

Las credenciales locales de .env.example son para desarrollo. Si cambias DB_DATABASE, DB_USERNAME o DB_PASSWORD en .env, actualiza también DATABASE_URL en el .env del repo Rust. No uses estas credenciales locales en un servidor público.

## Crear usuarios y un aula

Crea cada cuenta con contraseña propia. El comando pregunta el nombre, correo y contraseña; no imprime ni genera tokens:

~~~sh
docker compose exec backend php artisan aula:user:create
~~~

Crea un aula y asigna al instructor. La terminal muestra el identificador que luego usarás para asignar participantes:

~~~sh
docker compose exec backend php artisan aula:classroom:create "Aula de comparación" instructor@ejemplo.test
docker compose exec backend php artisan aula:classroom:add-member 1 alumno@ejemplo.test participant
~~~

Sustituye el correo del instructor y el identificador 1 por los valores de tu instalación. Crea primero la cuenta del alumno con aula:user:create.

Para crear las cuentas de demostración, sigue el paso de semillas del [README Rust](../aula-colaborativa-rust/README.md); se guardan en esta misma base y también sirven para PHP.

## Levantar y detener el proyecto

Para iniciar todos los servicios PHP después de la instalación:

~~~sh
docker compose up -d
~~~

Para revisar su estado y logs:

~~~sh
docker compose ps
docker compose logs --tail=80 backend reverb queue scheduler mysql
~~~

Para detener los contenedores y conservar los datos:

~~~sh
docker compose down
~~~

MySQL guarda los datos en un volumen local. No uses docker compose down --volumes salvo que quieras borrar deliberadamente la base y todos sus datos.

## Comparar PHP y Rust

La [guía comparativa](COMPARATIVA_PHP_RUST.md) muestra variables, tipos, funciones, colecciones, ciclos, clases/structs, errores y el endpoint GET /api/v1/classrooms en ambos lenguajes.

## Conectar el cliente

Configura el cliente web o móvil para usar la API de PHP en http://localhost:18080 y Reverb en ws://localhost:18081. La clave de Reverb se encuentra en REVERB_APP_KEY dentro de .env. Para probar Rust, cambia esas direcciones por las que indica el README del repo Rust; ambos backends mostrarán los datos de esta misma base.

## Servicios y puertos

| Servicio | Dirección local | Uso |
|---|---|---|
| API Laravel PHP | http://127.0.0.1:18080 | Autenticación y API de aulas/pizarrones |
| Reverb PHP | http://127.0.0.1:18081 | WebSocket y eventos |
| MySQL | 127.0.0.1:13306 | Base compartida con Rust |

La cola PHP usa el nombre php dentro de la tabla jobs. Rust usa rust para que cada worker procese solo los trabajos de su implementación.

## Si algo no arranca

- Confirma que Docker Desktop u OrbStack está abierto.
- Revisa el estado con docker compose ps y los detalles con docker compose logs.
- Si el puerto 13306 ya está ocupado, cambia el puerto publicado en compose.yaml y usa ese mismo puerto en DATABASE_URL del repo Rust.
- Si modificaste las credenciales después de crear el volumen de MySQL, el usuario y contraseña guardados en el volumen no cambian automáticamente. Para una práctica nueva, solo si no necesitas conservar los datos, docker compose down --volumes y luego repite la instalación.
