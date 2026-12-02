<?php

namespace App\Services\Prescription;

use App\Models\Brand;
use App\Models\Laboratory;
use App\Models\Medicament;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use XMLReader;
use ZipArchive;

class VademecumImporterService
{
    private const W_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /**
     * Pharmaceutical form keywords normalized cleanly into repository `type` strings.
     *
     * @var array<string, string>
     */
    private const FORM_MAP = [
        'TABLETA' => 'Tabletas',
        'COMPRIMIDO' => 'Comprimidos',
        'CAPSULA' => 'Cápsulas',
        'SOLUCION' => 'Solución',
        'SUSPENSION' => 'Suspensión',
        'JARABE' => 'Jarabe',
        'GOTAS' => 'Gotas',
        'CREMA' => 'Crema',
        'UNGUENTO' => 'Ungüento',
        'POMADA' => 'Pomada',
        'GEL' => 'Gel',
        'INYECTABLE' => 'Inyectable',
        'AMPOLLA' => 'Ampollas',
        'POLVO' => 'Polvo',
        'AEROSOL' => 'Aerosol',
        'INHALADOR' => 'Inhalador',
        'OVULO' => 'Óvulos',
        'SUPOSITORIO' => 'Supositorios',
        'COLIRIO' => 'Colirio',
    ];

    /**
     * Import pharmaceutical specialties from an INHRR Vademecum DOCX file.
     *
     * @return array{rows_read: int, medicaments_created: int, brands_created: int, laboratories_created: int}
     */
    public function importFromDocx(string $filePath, int $limit = 0): array
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new RuntimeException("El archivo Vademécum no existe o no es legible: {$filePath}");
        }

        $zip = new ZipArchive;
        if ($zip->open($filePath) !== true) {
            throw new RuntimeException("No se pudo abrir el archivo DOCX: {$filePath}");
        }

        $stream = $zip->getStream('word/document.xml');
        if ($stream === false) {
            $zip->close();
            throw new RuntimeException('El documento DOCX no contiene word/document.xml válido.');
        }

        $tempXml = tempnam(sys_get_temp_dir(), 'rangel_');
        if ($tempXml === false) {
            fclose($stream);
            $zip->close();
            throw new RuntimeException('No se pudo crear archivo temporal para leer el Vademécum.');
        }

        $out = fopen($tempXml, 'wb');
        if ($out === false) {
            fclose($stream);
            $zip->close();
            @unlink($tempXml);
            throw new RuntimeException('No se pudo escribir archivo temporal del Vademécum.');
        }

        stream_copy_to_stream($stream, $out);
        fclose($out);
        fclose($stream);
        $zip->close();

        $stats = [
            'rows_read' => 0,
            'medicaments_created' => 0,
            'brands_created' => 0,
            'laboratories_created' => 0,
        ];

        $labCache = Laboratory::pluck('id', 'name')->mapWithKeys(fn ($id, $name) => [mb_strtolower(trim($name)) => $id])->all();
        $medCache = Medicament::all()->keyBy(fn (Medicament $m) => $this->medicamentKey($m->active_ingredient, $m->concentration, $m->type))->all();
        $brandCache = Brand::pluck('id', 'sanitary_registration')->filter()->all();

        $reader = new XMLReader;
        if (! $reader->open($tempXml, null, LIBXML_NONET)) {
            @unlink($tempXml);
            throw new RuntimeException('No se pudo abrir el stream XML del Vademécum.');
        }

        try {
            DB::transaction(function () use ($reader, $limit, &$stats, &$labCache, &$medCache, &$brandCache): void {
                while ($reader->read()) {
                    if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'tr') {
                        continue;
                    }

                    $rowXml = $reader->readOuterXml();
                    if ($rowXml === '') {
                        continue;
                    }

                    $dom = new DOMDocument;
                    libxml_use_internal_errors(true);
                    $dom->loadXML($rowXml);
                    libxml_clear_errors();

                    $xpath = new DOMXPath($dom);
                    $xpath->registerNamespace('w', self::W_NS);
                    $cellNodes = $xpath->query('/w:tr/w:tc');
                    if (! $cellNodes || $cellNodes->length < 4) {
                        continue;
                    }

                    $cells = [];
                    foreach ($cellNodes as $cellNode) {
                        $cells[] = $this->extractCellText($xpath, $cellNode);
                    }

                    $genericRaw = $cells[0];
                    $productRaw = $cells[1];
                    $regRaw = $cells[2];
                    $labRaw = $cells[3];

                    if ($this->isHeaderRow($genericRaw, $regRaw) || $genericRaw === '' || $productRaw === '') {
                        continue;
                    }

                    if ($limit > 0 && $stats['rows_read'] >= $limit) {
                        break;
                    }

                    $stats['rows_read']++;

                    $activeIngredient = $this->normalizeActiveIngredient($genericRaw);
                    $concentration = $this->extractConcentration($productRaw);
                    $type = $this->extractForm($productRaw);
                    $profile = $this->inferClinicalProfile($activeIngredient);

                    $labName = $labRaw !== '' ? Str::limit(trim($labRaw), 255, '') : 'Laboratorio No Especificado';
                    $labKey = mb_strtolower($labName);
                    if (! isset($labCache[$labKey])) {
                        $lab = Laboratory::firstOrCreate(
                            ['name' => $labName],
                            ['country' => 'Venezuela', 'is_active' => true]
                        );
                        $labCache[$labKey] = $lab->id;
                        if ($lab->wasRecentlyCreated) {
                            $stats['laboratories_created']++;
                        }
                    }
                    $labId = $labCache[$labKey];

                    $medKey = $this->medicamentKey($activeIngredient, $concentration, $type);
                    if (! isset($medCache[$medKey])) {
                        $medicament = Medicament::updateOrCreate(
                            [
                                'active_ingredient' => $activeIngredient,
                                'concentration' => $concentration,
                                'type' => $type,
                            ],
                            [
                                'group' => $profile['group'],
                                'sanitary_registration' => $regRaw !== '' ? $regRaw : null,
                                'presentation' => Str::limit($productRaw, 255, ''),
                                'allergy_keywords' => $profile['allergy_keywords'],
                                'interactions' => $profile['interactions'],
                                'is_controlled_substance' => $profile['is_controlled_substance'],
                            ]
                        );
                        $medCache[$medKey] = $medicament;
                        if ($medicament->wasRecentlyCreated) {
                            $stats['medicaments_created']++;
                        }
                    } else {
                        $medicament = $medCache[$medKey];
                    }

                    $brandName = $this->extractBrandName($productRaw, $activeIngredient);
                    if ($regRaw !== '' && ! isset($brandCache[$regRaw])) {
                        $brand = Brand::firstOrCreate(
                            [
                                'name' => Str::limit($brandName, 255, ''),
                                'laboratory_id' => $labId,
                            ],
                            [
                                'medicament_id' => $medicament->id,
                                'sanitary_registration' => $regRaw,
                                'presentation' => Str::limit($productRaw, 255, ''),
                                'is_active' => true,
                            ]
                        );
                        $brandCache[$regRaw] = $brand->id;
                        if ($brand->wasRecentlyCreated) {
                            $stats['brands_created']++;
                        }
                    }
                }
            });
        } finally {
            $reader->close();
            @unlink($tempXml);
        }

        Cache::forget('catalog_laboratories');
        Cache::forget('catalog_brands');

        return $stats;
    }

    /**
     * Return canonical pharmacological metadata for clinical safety & Vademecum seeding.
     *
     * @return array{group: string, is_controlled_substance: bool, allergy_keywords: list<string>, interactions: list<string>}
     */
    public function inferClinicalProfile(string $activeIngredient): array
    {
        $norm = mb_strtolower(Str::ascii($activeIngredient));

        if (preg_match('/(alprazolam|clonazepam|diazepam|lorazepam|bromazepam|midazolam|zolpidem)/', $norm)) {
            return [
                'group' => 'Ansiolitico',
                'is_controlled_substance' => true,
                'allergy_keywords' => ['benzodiacepina', 'ansiolitico'],
                'interactions' => ['tramadol', 'morfina', 'codeina', 'alcohol'],
            ];
        }

        if (preg_match('/(tramadol|morfina|codeina|oxicodona|fentanilo)/', $norm)) {
            return [
                'group' => 'Analgesico Opioide',
                'is_controlled_substance' => true,
                'allergy_keywords' => ['opioide', 'morfina'],
                'interactions' => ['alprazolam', 'clonazepam', 'diazepam', 'sertralina', 'fluoxetina'],
            ];
        }

        if (preg_match('/(amoxicilina|ampicilina|penicilina|sultamicilina|piperacilina|oxacilina)/', $norm)) {
            return [
                'group' => 'Antibiotico Betalactamico',
                'is_controlled_substance' => false,
                'allergy_keywords' => ['penicilina', 'betalactamico', 'amoxicilina'],
                'interactions' => ['metotrexato', 'warfarina'],
            ];
        }

        if (preg_match('/(ibuprofeno|diclofenac|ketoprofeno|ketorolac|naproxeno|meloxicam|celecoxib|aspirina|acetilsalicilico)/', $norm)) {
            return [
                'group' => 'AINE',
                'is_controlled_substance' => false,
                'allergy_keywords' => ['aine', 'aspirina', 'ibuprofeno', 'salicilato'],
                'interactions' => ['warfarina', 'rivaroxaban', 'clopidogrel', 'enalapril', 'losartan'],
            ];
        }

        if (preg_match('/(warfarina|rivaroxaban|apixaban|dabigatran|clopidogrel|enoxaparina)/', $norm)) {
            return [
                'group' => 'Anticoagulante / Antiagregante',
                'is_controlled_substance' => false,
                'allergy_keywords' => ['anticoagulante'],
                'interactions' => ['ibuprofeno', 'diclofenac', 'naproxeno', 'aspirina', 'ketoprofeno'],
            ];
        }

        if (preg_match('/(enalapril|captopril|lisinopril|ramipril|losartan|valsartan|candesartan|telmisartan)/', $norm)) {
            return [
                'group' => 'Antihipertensivo',
                'is_controlled_substance' => false,
                'allergy_keywords' => [],
                'interactions' => ['espironolactona', 'ibuprofeno', 'diclofenac'],
            ];
        }

        if (preg_match('/(azitromicina|claritromicina|eritromicina)/', $norm)) {
            return [
                'group' => 'Macrolido',
                'is_controlled_substance' => false,
                'allergy_keywords' => ['macrolido'],
                'interactions' => ['atorvastatina', 'simvastatina', 'warfarina'],
            ];
        }

        return [
            'group' => 'Especialidad Farmacéutica',
            'is_controlled_substance' => false,
            'allergy_keywords' => [],
            'interactions' => [],
        ];
    }

    protected function extractCellText(DOMXPath $xpath, \DOMNode $cellNode): string
    {
        $textNodes = $xpath->query('.//w:t', $cellNode);
        if (! $textNodes) {
            return '';
        }

        $chunks = [];
        foreach ($textNodes as $tNode) {
            $chunks[] = $tNode->textContent;
        }

        return trim((string) preg_replace('/\s+/', ' ', implode('', $chunks)));
    }

    protected function isHeaderRow(string $genericRaw, string $regRaw): bool
    {
        $upper = mb_strtoupper(Str::ascii($genericRaw));

        return str_contains($upper, 'LISTADO DE ESPECIALIDADES')
            || str_contains($upper, 'GERENCIA SECTORIAL')
            || str_contains($upper, 'NOMBRE GENERICO')
            || mb_strtoupper($regRaw) === 'REGISTROSANITARIO';
    }

    protected function normalizeActiveIngredient(string $raw): string
    {
        return Str::title(mb_strtolower(Str::limit($raw, 255, '')));
    }

    protected function extractConcentration(string $productRaw): string
    {
        if (preg_match('/\b(\d+(?:[.,]\d+)?\s*(?:mg|g|mcg|ui|ml|%|mg\s*\/\s*ml)(?:\s*[-+]\s*\d+(?:[.,]\d+)?\s*(?:mg|g|mcg|ui|ml|%))?)/iu', $productRaw, $matches)) {
            return trim($matches[1]);
        }

        return 'Estándar';
    }

    protected function extractForm(string $productRaw): string
    {
        $upper = mb_strtoupper(Str::ascii($productRaw));
        foreach (self::FORM_MAP as $needle => $label) {
            if (str_contains($upper, $needle)) {
                return $label;
            }
        }

        return 'Oral / Tópica';
    }

    protected function extractBrandName(string $productRaw, string $fallbackIngredient): string
    {
        $parts = preg_split('/\s+\d/', $productRaw);
        $candidate = trim((string) ($parts[0] ?? ''));

        return $candidate !== '' ? Str::title(mb_strtolower($candidate)) : $fallbackIngredient;
    }

    protected function medicamentKey(string $ingredient, string $concentration, string $type): string
    {
        return mb_strtolower(trim($ingredient).'|'.trim($concentration).'|'.trim($type));
    }
}
