# Variantes de fotografías de productos

Las variantes WebP se guardan en el disco existente `product_images`, bajo `storefront-v1`, sin modificar el archivo original. La carga administrativa intenta generarlas después de guardar el producto; si la generación falla, el producto conserva su original. Se necesitan GD con soporte de decodificación de la imagen y codificación WebP. Si no está disponible, la tienda utiliza la imagen original.

Para una empresa identificada por ID o ULID:

```sh
php artisan products:optimize-images --company=ULID_EMPRESA --dry-run
php artisan products:optimize-images --company=ULID_EMPRESA
```

La simulación codifica en memoria y no escribe archivos. El informe muestra tamaño original, tamaño de cada variante, porcentaje de ahorro y estado; el comando continúa ante errores individuales y termina con código 1 si alguno falló. No se guarda ni se sirve una nueva variante si no reduce el tamaño. La orientación EXIF de JPEG se aplica al generar; las imágenes animadas, con perfil de color incrustado y con dimensiones superiores a 8000 px por lado o 16 millones de píxeles se dejan sin optimizar para conservar el original y limitar memoria. No se eliminan variantes antiguas: puede ser necesaria una limpieza posterior, tras comprobar que no estén referenciadas.

Los nombres incorporan ruta, tamaño y fecha de modificación del original; la carga normal genera una ruta nueva al reemplazarlo. Si un archivo se sobrescribe externamente manteniendo exactamente su ruta, fecha y tamaño, esa modificación no puede distinguirse mediante esa versión. Las variantes existentes permanecen en caché del servidor hasta que se cambie la versión o se retiren de forma controlada.

El comando no elimina originales. El flujo de productos ya existente elimina la fotografía anterior cuando el usuario la reemplaza o retira; esta tarea no altera ese comportamiento.
