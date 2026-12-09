# Recuperación de checkout: estado de la implementación

La recuperación lee el estado persistido y no consulta ni emite en el banco. La capacidad de checkout y el ámbito de empresa y sucursal siguen siendo necesarios. La versión comercial se comprueba antes de devolver el QR; la imagen y el importe se devuelven solo para un QR pendiente y vigente. La respuesta lleva `Cache-Control: no-store`.

En la continuacion se comprobo PHP 8.4.28 con `pdo_sqlite`, `pdo_mysql`, `openssl`, `curl`, `mbstring`, `xml` y `bcmath`; el autoload de Composer paso la comprobacion de plataforma. Las pruebas se ejecutan con una clave APP_KEY temporal y SQLite en memoria. No copiar ni utilizar secretos del sitio. La prueba POS de concurrencia se ejecuto con InnoDB en una instancia local nueva, separada de bases existentes. El arnes online no completo su primer caso: sus trabajadores de preparacion actuales omiten la identidad y el token de cotizacion, y el coordinador intenta leer `total` de una respuesta de rechazo. No atribuirle una carrera aprobada hasta actualizar el arnes y repetirlo.

La resolución de operaciones nuevas con orden POS y sin intención **no está implementada**. No debe aplicarse la resolución legacy ni liberarse inventario manualmente: antes se necesita probar una transacción que bloquee la preparación y la operación en el mismo orden que el emisor, compruebe la ausencia de intentos y pagos, cancele la orden mediante los servicios existentes y registre evidencia auditable. La carrera debe ensayarse en MySQL/InnoDB. Las emisiones inciertas requieren conciliación, no reemisión automática.

La implementacion de esa resolucion generica, su auditoria y la prueba de concurrencia entre cancelacion y emision en MySQL/InnoDB son obligatorias antes de produccion.

Una vigencia bancaria cercana a 45 horas retiene reservas y puede impedir la venta de esos productos durante ese periodo. Acordar con Banco Económico una vigencia más corta y garantías de pagos en tránsito antes de cambiar la configuración; no simular vencimientos ni liberar reservas mientras un QR pueda aceptar pagos.

Los limites por ruta son independientes y suman capacidad de solicitud por IP. Mantenerlos, observar tasas y aplicar en el borde una politica agregada compatible con clientes que comparten IP y con las consultas de estado. No usar ese control como sustituto de los limites individuales ni de la capacidad de checkout.

## Verificacion hibrida

Con la pagina abierta, el navegador consulta el estado local cada cinco segundos y solicita la verificacion activa en intervalos de al menos quince segundos. El servidor resuelve la intencion mediante la capacidad y los vinculos del checkout; el cliente no envia importes ni identificadores bancarios. La consulta activa usa `DynamicQrAction::check` y su mismo lock `baneco:intent`, con un minimo de quince segundos entre consultas activas por intencion, respaldado por `last_checked_at`. El endpoint tiene un limite de 12 peticiones por minuto por firma de cliente y un techo compartido de 120 verificaciones elegibles por minuto. El lock global protege la admision y se libera antes de contactar al banco; se adquiere despues del lock de la intencion. El reconciliador no consume ese limite global. El lock global tiene una concesion de 30 segundos y espera hasta 15 segundos. Con cache database, un bloqueo transaccional de fila protege tambien el contador si una pausa excede la concesion. No mezclar procesos de versiones que no usan el mismo mecanismo durante el cambio. El almacenamiento de cache debe compartir locks y contadores atomicos entre todos los servidores, scheduler y workers. Sin esa condicion no se garantiza coordinacion entre procesos o instancias.

La verificacion activa no reemplaza al scheduler ni al worker. Cuando la pagina se cierra, solo el scheduler, la cola y sus procesos operativos pueden conciliar independientemente. Ante errores temporales o HTTP 429, el navegador espera y aumenta el intervalo; el estado confirmado sigue proveniendo de los registros financieros existentes. No se incorporan webhooks nuevos.

## Scheduler y cola en SiteGround

Identificar en Site Tools la ruta absoluta del proyecto y del PHP CLI compatible, sin consultar ni modificar credenciales. En **Site Tools > Devs > Cron Jobs**, crear el cron autorizado para el plan con la frecuencia admitida y este comando, sustituyendo ambas rutas:

```sh
cd /RUTA/ABSOLUTA/PROYECTO && /RUTA/ABSOLUTA/PHP artisan schedule:run >> /dev/null 2>&1
```

El scheduler declara `baneco:reconcile` y `kitchen:enqueue-paid` cada minuto. Eso no garantiza ejecución cada minuto si el cron del plan es más espaciado. Confirmar con soporte la frecuencia y los límites permitidos; si solo admite 30 minutos, la conciliación y comanda pueden tardar más de 30 minutos. No prometer confirmación inmediata.

Con una cola database duradera, si el plan permite un worker supervisado, configurarlo con el mecanismo de supervisión permitido:

```sh
cd /RUTA/ABSOLUTA/PROYECTO && /RUTA/ABSOLUTA/PHP artisan queue:work database --sleep=3 --tries=3 --timeout=90
```

Verificar que `retry_after` sea mayor que 90 segundos y que el almacenamiento de caché proporcione bloqueos compartidos. Sin supervisor, consultar con soporte por un mecanismo de worker acotado con exclusión antes de programarlo; no crear procesos solapados. Verificar ejecuciones, retraso de trabajos, fallos y avisos de conciliación e impresión mediante Site Tools y registros sanitizados. No dependen de `ps` ni `crontab`. Probar con banco simulado en un entorno aislado antes de activar el flujo real.

### Comprobacion segura del entorno de pruebas

Antes de arrancar cron o worker, identificar y verificar de forma independiente el directorio, la base y la cola de pruebas; usar una base aislada y un banco simulado, sin datos financieros reales ni jobs heredados. `schedule:run` procesa todos los pendientes elegibles del entorno, no solamente el pedido de una prueba. El worker procesa los trabajos disponibles de la cola configurada; no debe apuntar a la cola de produccion. No lanzar simultaneamente otra programacion de `baneco:reconcile --inline`.

En Site Tools, verificar el historial del cron y registrar su salida en un archivo privado permitido por el hosting. La siguiente consulta enumera lo programado, pero por si sola no demuestra que haya ejecuciones ni que el worker procese trabajos:

```sh
cd /RUTA/ABSOLUTA/PROYECTO && /RUTA/ABSOLUTA/PHP artisan schedule:list
cd /RUTA/ABSOLUTA/PROYECTO && /RUTA/ABSOLUTA/PHP artisan queue:failed
```

Inspeccionar los fallos con acceso restringido, pues pueden contener informacion sensible. En pruebas aisladas, observar el registro de ejecucion del cron, la entrada y salida de un job simulado, la actualizacion del estado persistido, el registro de pago y el encolado de comanda; repetir con el navegador cerrado. `withoutOverlapping` y los jobs unicos necesitan una cache compartida con locks atomicos entre todos los procesos. El valor predeterminado de `DB_QUEUE_RETRY_AFTER` es 90 segundos, igual al timeout del job: configurarlo por encima del timeout y del lock de 120 segundos antes de operar, conforme a las capacidades del hosting. Supervisar tambien retrasos, trabajos fallidos y alertas de conciliacion.

## Despliegue y verificación

Esta entrega necesita PHP 8.4.1 o superior y pruebas completas aprobadas antes de desplegar. Seguir `storefront-siteground-deployment.md`: respaldar código y ambos directorios de build, copiar assets con hash primero y publicar el manifiesto completo al final, sin borrar assets anteriores; regenerar cachés y comprobar POS, caja y tienda. No se incluyen migraciones. En SiteGround verificar con una prueba autorizada la recuperación del QR existente, el total con envío, la identidad revocada y la conciliación con navegador cerrado, además de scheduler y worker. No se accedió a SiteGround desde este entorno.
