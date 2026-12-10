<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Product;
use App\Services\ProductImageOptimizer;
use Illuminate\Console\Command;
use Throwable;

class OptimizeProductImagesCommand extends Command
{
    protected $signature = 'products:optimize-images {--company= : ID o ULID de la empresa} {--dry-run : Calcula los resultados sin guardar archivos}';

    protected $description = 'Genera variantes WebP de fotografias de productos sin modificar los originales';

    public function handle(ProductImageOptimizer $optimizer): int
    {
        $reference = $this->option('company');
        if (! is_string($reference) || trim($reference) === '') {
            $this->error('Indica --company con el ID o ULID de la empresa.');

            return self::FAILURE;
        }
        $company = Company::query()->where('ulid', $reference)->when(ctype_digit($reference), fn ($q) => $q->orWhere('id', (int) $reference))->first();
        if (! $company) {
            $this->error('Empresa no encontrada.');

            return self::FAILURE;
        }
        if (! $optimizer->supported()) {
            $this->error('GD con soporte WebP no disponible; se conservan los originales.');

            return self::FAILURE;
        }
        $dryRun = (bool) $this->option('dry-run');
        $this->info($dryRun ? 'Simulacion: no se guardaran archivos.' : 'Generando variantes WebP.');
        $seen = [];
        $processed = 0;
        $failed = 0;
        Product::query()->forCompany($company)->whereNotNull('image_path')->where('image_path', '!=', '')->orderBy('id')->chunkById(100, function ($products) use ($optimizer, $dryRun, &$seen, &$processed, &$failed): void {
            foreach ($products as $product) {
                $path = $product->image_path;
                if (isset($seen[$path])) {
                    continue;
                }
                $seen[$path] = true;
                try {
                    $result = $optimizer->optimize($path, $dryRun);
                    $processed++;
                    foreach ($result['variants'] as $width => $variant) {
                        $saving = $result['original'] > 0 ? (1 - $variant['bytes'] / $result['original']) * 100 : 0;
                        $this->line(sprintf('%s | %dw | original %d B | WebP %d B | ahorro %.1f%% | %s', $product->ulid, $width, $result['original'], $variant['bytes'], $saving, $variant['existed'] ? 'existente' : ($variant['skipped'] ? 'sin ahorro' : ($dryRun ? 'simulado' : 'generado'))));
                    }
                } catch (Throwable $e) {
                    $failed++;
                    $this->warn($product->ulid.' | '.$e->getMessage());
                }
            }
        });
        $this->info("Imagenes procesadas: {$processed}; errores: {$failed}.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
