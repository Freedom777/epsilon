<?php

namespace Database\Seeders;

use App\Enums\MainStatusEnum;
use App\Models\Asset;
use App\Support\Normalizer;

class AssetsSeeder extends BaseSeeder
{
    private string $assetsFile = 'database/seeders/data/assets.csv';

    public function run(): void
    {
        $this->command->info('Импорт ресурсов ...');

        $rows = $this->readCsv($this->assetsFile);
        $imported = 0;
        $skipped  = 0;
        foreach ($rows as $row) {
            $id                 = (int) trim($row['id']);
            $title              = trim($row['title']);
            // normalized_title в CSV не хранится: считается из title тем же правилом, что и в боевом матчинге
            $normalizedTitle    = Normalizer::resource($title) ?: null;
            $type               = trim($row['type']) ?: null;
            $subtype            = trim($row['subtype']) ?: null;
            $useCommand         = trim($row['use_command'] ?? '') ?: null;
            $grade              = trim($row['grade']) ?: null;
            $heroClass          = trim($row['hero_class'] ?? '') ?: null;
            $isPersonal         = (bool) trim($row['is_personal']);
            $isEvent            = (bool) trim($row['is_event']);
            $status             = MainStatusEnum::OK;
            $description        = trim($row['description']) ?: null;
            $rawResponse        = trim($row['raw_response']);

            if ($id) {
                // Только добавляем недостающее: существующие записи обновляет бот (fetch / --process-only),
                // а CSV может отставать от сервера
                $asset = Asset::firstOrCreate(['id' => $id], [
                    'title'             => $title,
                    'normalized_title'  => $normalizedTitle,
                    'type'              => $type,
                    'subtype'           => $subtype,
                    'use_command'       => $useCommand,
                    'grade'             => $grade,
                    'hero_class'        => $heroClass,
                    'is_personal'       => $isPersonal,
                    'is_event'          => $isEvent,
                    'status'            => $status,
                    'description'       => $description,
                    'raw_response'      => $rawResponse,
                ]);
                $asset->wasRecentlyCreated ? $imported++ : $skipped++;
            }
        }

        $this->command->info("  Добавлено: {$imported}, уже было (не тронуто): {$skipped}");
    }
}
