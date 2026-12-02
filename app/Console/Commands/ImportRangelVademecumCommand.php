<?php

namespace App\Console\Commands;

use App\Services\Prescription\VademecumImporterService;
use Illuminate\Console\Command;

class ImportRangelVademecumCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'vademecum:import-rangel
                            {--file= : Ruta al archivo DOCX del Vademécum Institucional Rangel}
                            {--limit=0 : Límite máximo de filas clínicas a importar (0 = todas)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Importa especialidades farmacéuticas, registros sanitarios y laboratorios desde el Vademécum Rangel (DOCX).';

    public function handle(VademecumImporterService $importer): int
    {
        $filePath = $this->option('file') ?: base_path('../Vademécum INST RANGEL.docx');
        $limit = max(0, (int) $this->option('limit'));

        $this->info("Procesando Vademécum Rangel desde: {$filePath}");

        $stats = $importer->importFromDocx($filePath, $limit);

        $this->info(sprintf(
            'Importación completada. Filas leídas: %d | Medicamentos nuevos: %d | Marcas nuevas: %d | Laboratorios nuevos: %d',
            $stats['rows_read'],
            $stats['medicaments_created'],
            $stats['brands_created'],
            $stats['laboratories_created'],
        ));

        return self::SUCCESS;
    }
}
