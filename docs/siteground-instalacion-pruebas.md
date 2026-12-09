# Instalación aislada en SiteGround

Este documento prepara una instalación manual. No autoriza el despliegue ni la conexión a Banco Económico. Los comandos siguientes se ejecutan exclusivamente en el entorno de pruebas, nunca en el de la pizzería.

## Antes de instalar

- Crear un subdominio de pruebas con raíz web propia apuntando a `APP_DIR/public`, una base MySQL vacía y usuario propio, y directorios independientes para aplicación, sesiones, caché, cola y almacenamiento. Verificar que ninguno apunte al entorno operativo.
- No copiar la base, credenciales bancarias, sesión, cola, archivos privados, ajustes de impresoras ni agente de impresión de producción. No configurar ningún agente ni impresora física en pruebas. Proteger el acceso al subdominio mientras se prepara.
- Comprobar que PHP CLI y web cumplen `composer.json` (PHP 8.3 o superior y las extensiones exigidas por Composer), Composer 2 y permisos de escritura para `storage` y `bootstrap/cache`. Confirmar que el hosting permite el scheduler y un worker; si no, QR online no estará listo para uso real.
- La base vacía requiere usuarios, empresa, productos y caja de prueba creados mediante un procedimiento autorizado. El paquete no incluye un sembrador ficticio ni credenciales. Las fotografías externas deben copiarse o configurarse por separado en un destino aislado; no sobrescribir ni borrar las existentes.
- El QR simulado solo existe en el laboratorio local, que queda fuera del paquete. En SiteGround con el banco desactivado se puede probar el catálogo y las solicitudes habilitadas, pero no completar un pago QR simulado ni certificar la integración bancaria.

## Respaldo

Antes de sustituir una instalación de pruebas existente, guardar fuera del directorio web un respaldo consistente de su base, archivos y configuración, y comprobar que puede restaurarse. Conservar la clave de aplicación de esa instalación: las credenciales cifradas dependen de ella. Registrar la versión anterior y las migraciones aplicadas. No restaurar una copia sobre pedidos o pagos posteriores sin conciliarlos.

## Instalación inicial en un directorio nuevo

1. Subir y descomprimir el paquete en el directorio privado de la aplicación, por ejemplo `/home/USUARIO/masa-pruebas`; configurar el document root del subdominio a `/home/USUARIO/masa-pruebas/public`. Sustituir `USUARIO` por el usuario real de hosting y mantener el archivo `.env` fuera de `public`.
2. Desde SSH, en el directorio de la aplicación:

```sh
cd /home/USUARIO/masa-pruebas
cp .env.example .env
composer install --no-dev --prefer-dist --no-interaction --no-scripts
```

3. Editar `.env` con la base exclusiva de pruebas y un `APP_URL` HTTPS del subdominio. Usar `APP_ENV=production`, `APP_DEBUG=false`, `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` y `DB_PASSWORD` propios. Mantener `BANECO_ENABLED=false`, `BANECO_WEBHOOK_ENABLED=false`, `STOREFRONT_ONLINE_DYNAMIC_QR_ENABLED=false` y `STOREFRONT_ONLINE_REAL_BANK_ENABLED=false`. Mantener `STOREFRONT_DEMO_MODE=true` hasta configurar y verificar el entorno. No configurar credenciales bancarias ni agente de impresión.
4. Solo para una instalación nueva con base nueva, generar una clave independiente y preparar Laravel:

```sh
php artisan key:generate --force
php artisan package:discover --ansi
php artisan migrate:status
php artisan migrate --pretend --force
php artisan migrate --force
php artisan storage:link
php artisan config:clear
php artisan view:clear
```

La migración completa se aplica en el orden cronológico de `database/migrations`. En una actualización, comparar primero `migrate:status` con el manifiesto del paquete y ensayar **solo las pendientes** en otra copia aislada; no ejecutar `migrate:fresh`, no regenerar la clave ni usar `composer setup`. Confirmar la salida de `--pretend` y el motor MySQL antes de migrar. Si `storage:link` ya existe, verificar su destino aislado en vez de reemplazarlo.

Las migraciones de la integración reciente, en orden, son:

1. `2026_11_23_230000_add_delivery_quote_to_online_order_requests.php`
2. `2026_11_24_120000_create_online_checkout_guards.php`
3. `2026_11_30_120000_add_recoverable_checkout_identity.php`
4. `2026_12_01_120000_create_online_commercial_versions.php`
5. `2026_12_01_130000_create_online_legacy_classifications.php`
6. `2026_12_01_140000_protect_online_qr_resolutions.php`
7. `2026_12_01_150000_create_online_unissued_resolutions.php`
8. `2026_12_03_120000_add_configuration_to_online_order_request_items.php`

La lista no sustituye la comprobación de las migraciones anteriores que pueda necesitar una base existente. El paquete contiene el conjunto completo para una base vacía; el estado real del destino no se ha consultado.
5. Comprobar la página, imágenes, permisos, sesión, caja y catálogo con datos propios de pruebas. Después, para ensayar solicitudes sin QR, ajustar explícitamente `STOREFRONT_DEMO_MODE=false` y las banderas comerciales pertinentes; el banco y el QR online permanecen desactivados. Las pruebas visuales de pago simulado se hacen en el laboratorio local.

## Scheduler y recuperación

SiteGround [recomienda dejar al menos 30 minutos entre ejecuciones programadas](https://www.siteground.com/kb/fair-use-siteground-hosting), mientras esta aplicación necesita comprobar su scheduler cada minuto. No configurar el cron de un minuto en hosting compartido hasta confirmar que el plan o una infraestructura independiente autorizada lo permiten y que el worker puede mantenerse activo. Esta diferencia bloquea la activación real hasta contar con una solución verificada. Para catálogo y pruebas sin banco, el cron no es necesario.

Únicamente después de resolver esa limitación y confirmar el aislamiento, la expresión requerida por la aplicación para un único cron del usuario de pruebas es:

```cron
* * * * * cd /home/USUARIO/masa-pruebas && /RUTA/PHP artisan schedule:run >> /dev/null 2>&1
```

Sustituir `/RUTA/PHP` por el ejecutable PHP CLI compatible. Con `QUEUE_CONNECTION=database`, ejecutar y supervisar un worker independiente de producción, por ejemplo `php artisan queue:work --sleep=3 --tries=3`, mediante el mecanismo persistente permitido por el plan. Asegurar tablas de jobs y locks compartidos entre procesos. Verificar que no exista otro scheduler o worker para la misma base. No iniciar reconciliación sobre una base con intenciones bancarias reales copiadas. Si el plan no permite frecuencia o worker suficientes, mantener QR real desactivado y resolver la limitación antes de su prueba.

## Prueba bancaria posterior, sujeta a autorización

Revisar con el banco y el responsable financiero un entorno bancario de pruebas o un procedimiento de importe acotado, credenciales y cuenta de prueba, comprobante de abono, cancelaciones, caducidad y confirmaciones tardías. Ensayar recuperación tras cerrar el navegador, repetición y fallo de respuesta, supervisión de conciliación, unicidad de pagos y reservas, y emisión de comanda/ticket con impresoras de prueba. Solo en un entorno aprobado, y tras verificar `BANECO_ENABLED`, `BANECO_QR_OBSERVATIONS_ENABLED`, `STOREFRONT_DELIVERY_PAYMENT_PREPARATION_ENABLED`, `STOREFRONT_ONLINE_DYNAMIC_QR_ENABLED` y `STOREFRONT_ONLINE_REAL_BANK_ENABLED`, se podría activar la emisión online de manera controlada. Las observaciones son obligatorias para emitir un QR online real; las banderas están desactivadas por defecto. No interpretar una respuesta bancaria como comprobante independiente de abono. Los pagos tardíos o ambiguos deben revisarse y conciliarse; no volver a cobrar automáticamente.

## Reversión

Desactivar nuevas emisiones online, sin desactivar la consulta y conciliación de obligaciones ya creadas. Preservar los datos nuevos y registrar las operaciones posteriores al respaldo. Restaurar código y assets anteriores solo después de verificar su compatibilidad con el esquema actual; conservar los assets anteriores para páginas abiertas. No ejecutar automáticamente `migrate:rollback`, no borrar intenciones ni restaurar una base antigua encima de pagos o pedidos posteriores. Conciliar y aprobar cualquier recuperación de datos antes de ejecutarla.
