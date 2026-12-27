<?php

namespace Database\Seeders;

use App\Models\Npc;

class NpcsSeeder extends BaseSeeder
{
    private string $npcsFile = 'database/seeders/data/npcs.csv';

    public function run(): void
    {
        $this->command->info('Импорт NPC ...');

        // is_event добавлена в конец заголовка, старые строки без неё: дополняем пустым значением (= не ивентовый)
        $rows = $this->readCsv($this->npcsFile, padShortRows: true);
        $imported = 0;

        foreach ($rows as $row) {
            $id                 = (int) trim($row['id']);
            $cityId             = (int) trim($row['city_id']) ?: null; // ивентовые NPC без города
            $title              = trim($row['title']);
            $normalizedTitle    = trim($row['normalized_title']);
            $description        = trim($row['description'] ?? '') ?: null;
            $isEvent            = (bool) trim($row['is_event'] ?? '');

            if ($id) {
                Npc::updateOrCreate(['id' => $id], [
                    'city_id'           => $cityId,
                    'title'             => $title,
                    'normalized_title'  => $normalizedTitle,
                    'is_event'          => $isEvent,
                    'description'       => $description,
                ]);
                $imported++;
            }
        }

        $this->command->info("  Добавлено или обновлено: {$imported}");
    }
}
