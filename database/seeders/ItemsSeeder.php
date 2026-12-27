<?php

namespace Database\Seeders;

use App\Enums\MainStatusEnum;
use App\Models\Item;
use App\Support\Normalizer;

class ItemsSeeder extends BaseSeeder
{
    private string $itemsFile = 'database/seeders/data/items.csv';

    public function run(): void
    {
        $this->command->info('Импорт предметов ...');

        $rows = $this->readCsv($this->itemsFile);
        $imported = 0;
        $skipped  = 0;

        foreach ($rows as $row) {
            $id                 = (int) trim($row['id']);
            $title              = trim($row['title']);
            // normalized_title в CSV не хранится: считается из title тем же правилом, что и в боевом матчинге
            $normalizedTitle    = Normalizer::resource($title) ?: null;
            $type               = trim($row['type']) ?: null;
            $subtype            = trim($row['subtype']) ?: null;
            $grade              = trim($row['grade']) ?: null;
            $heroClass          = trim($row['hero_class'] ?? '') ?: null;
            $rarity             = trim($row['rarity']) ?: null;
            $durabilityMax      = (int) trim($row['durability_max']);
            $price              = (int) trim($row['price']);
            $isPersonal         = (bool) trim($row['is_personal']);
            $isEvent            = (bool) trim($row['is_event']);
            $isObsolete         = (bool) trim($row['is_obsolete'] ?? '');
            $status             = MainStatusEnum::OK;
            $extra              = trim($row['extra']) ?: null;
            $description        = trim($row['description']) ?: null;
            $rawResponse        = trim($row['raw_response']);

            if ($id) {
                // Только добавляем недостающее: существующие записи обновляет бот (fetch / --process-only),
                // а CSV может отставать от сервера
                $item = Item::firstOrCreate(['id' => $id], [
                    'title'             => $title,
                    'normalized_title'  => $normalizedTitle,
                    'type'              => $type,
                    'subtype'           => $subtype,
                    'grade'             => $grade,
                    'hero_class'        => $heroClass,
                    'rarity'            => $rarity,
                    'durability_max'    => $durabilityMax,
                    'price'             => $price,
                    'is_personal'       => $isPersonal,
                    'is_event'          => $isEvent,
                    'is_obsolete'       => $isObsolete,
                    'status'            => $status,
                    'extra'             => $extra,
                    'description'       => $description,
                    'raw_response'      => $rawResponse,
                ]);
                $item->wasRecentlyCreated ? $imported++ : $skipped++;
            }
        }

        $this->command->info("  Добавлено: {$imported}, уже было (не тронуто): {$skipped}");
    }
}
