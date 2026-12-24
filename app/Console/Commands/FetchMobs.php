<?php

namespace App\Console\Commands;

use App\Models\Mob;
use App\Services\LocationResolver;

class FetchMobs extends BaseFetchCommand
{
    /** Колонки таблицы mobs, которые parseResponse() отдаёт в update(). */
    private const MOB_COLUMNS = ['title', 'level', 'exp', 'gold', 'location_id'];

    private ?LocationResolver $locationResolver = null;

    protected function commandName(): string { return 'mobs:fetch'; }
    protected function modelClass(): string { return Mob::class; }
    protected function botCommand(): string { return '/getmob'; }
    protected function notFoundText(): string { return '❗️ Монстр не найден'; }

    protected function extraSignatureOptions(): string
    {
        return "\n        {--sync-drop : После разбора пересобрать связи дропа (mobs:sync-drop для того же диапазона ID)}";
    }

    public function handle(): int
    {
        $code = $this->handleFetch();

        // Дроп берётся из raw_response, поэтому синк имеет смысл только после успешного запуска
        // и не в режиме --download-only (колонки не разбирались, но raw_response уже обновлён — синк всё равно уместен).
        if ($code === self::SUCCESS && $this->option('sync-drop')) {
            $this->newLine();
            $code = $this->call('mobs:sync-drop', array_filter([
                '--from'    => $this->option('from'),
                '--to'      => $this->option('to'),
                '--dry-run' => (bool) $this->option('dry-run'),
            ]));
        }

        return $code;
    }

    /**
     * Только поля таблицы mobs. Дроп (drop_asset / drop_item) в mobs не хранится —
     * он разбирается в parse() и будет синкаться в пивоты отдельным шагом (TODO).
     */
    protected function parseResponse(string $text): array
    {
        $data = $this->parse($text);

        if ($data['extra'] !== null) {
            $this->newLine();
            $this->warn('Нераспознанные строки: ' . str_replace("\n", ' | ', $data['extra']));
        }

        $data['location_id'] = $this->resolveLocationId($data);

        $columns = array_intersect_key($data, array_flip(self::MOB_COLUMNS));

        // Локация не определилась — не затираем уже сохранённую
        if ($columns['location_id'] === null) {
            unset($columns['location_id']);
        }

        return $columns;
    }

    /**
     * Полный разбор ответа бота. Без обращений к БД.
     */
    public function parse(string $text): array
    {
        $data = [
            'title'      => null,
            'level'      => null,
            'city'       => null,
            'location'   => null,
            'npc'        => null,   // NPC, который пускает в подземелье
            'exp'        => null,
            'gold'       => null,
            'drop_asset' => null,
            'drop_item'  => null,
            'extra'      => null,
        ];

        $lines = array_values(array_filter(
            explode("\n", trim($text)),
            fn(string $line) => trim($line) !== ''
        ));

        // Первую строку (📋 Страница монстра) пропускаем
        array_shift($lines);

        if (empty($lines)) {
            return $data;
        }

        // Вторая строка — title
        $data['title'] = trim(array_shift($lines));

        $dropAssetLines = [];
        $dropItemLines  = [];
        $extraLines     = [];

        $parsingAssetDrop = false;
        $parsingItemDrop  = false;

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === 'Дроп ресурсов:') {
                $parsingAssetDrop = true;
                $parsingItemDrop  = false;
                continue;
            }

            if ($line === 'Дроп экипировки:') {
                $parsingItemDrop  = true;
                $parsingAssetDrop = false;
                continue;
            }

            if ($this->isKnownBlockHeader($line)) {
                $parsingAssetDrop = false;
                $parsingItemDrop  = false;
                continue;
            }

            if ($parsingAssetDrop) {
                $dropAssetLines[] = $line;
                continue;
            }

            if ($parsingItemDrop) {
                $dropItemLines[] = $line;
                continue;
            }

            if (str_starts_with($line, '🔸')) {
                $data['level'] = (int) trim(substr($line, strpos($line, ':') + 1));
            } elseif (str_starts_with($line, '🗺')) {
                $this->parseZone($line, $data);
            } elseif (str_starts_with($line, '🏰 Подземелье:')) {
                $this->parseDungeon($line, $data);
            } elseif (str_starts_with($line, '✨')) {
                $data['exp'] = (int) trim(substr($line, strpos($line, ':') + 1));
            } elseif (str_starts_with($line, '💰')) {
                $data['gold'] = (int) trim(substr($line, strpos($line, ':') + 1));
            } elseif ($line !== 'Награда за убийство:') {
                $extraLines[] = $line;
            }
        }

        if (!empty($dropAssetLines)) {
            $data['drop_asset'] = $dropAssetLines;
        }

        if (!empty($dropItemLines)) {
            $data['drop_item'] = $dropItemLines;
        }

        if (!empty($extraLines)) {
            $data['extra'] = implode("\n", $extraLines);
        }

        return $data;
    }

    private function resolveLocationId(array $data): ?int
    {
        if ($data['location'] === null) {
            return null;
        }

        $this->locationResolver ??= LocationResolver::fromDatabase();

        $id = $this->locationResolver->resolve($data['city'], $data['location']);

        if ($id === null) {
            $this->newLine();
            $this->warn(sprintf(
                'Локация не найдена в БД: "%s" (город: "%s")',
                $data['location'],
                $data['city'] ?? '—'
            ));
        }

        return $id;
    }

    /** 🗺 Зона охоты: 🏞 Устье реки (🏛 Аквелия) */
    private function parseZone(string $line, array &$data): void
    {
        $value = trim(substr($line, strpos($line, ':') + 1));

        if (preg_match('/^(.+?)\s*\((.+?)\)$/u', $value, $m)) {
            $data['location'] = trim($m[1]);
            $data['city']     = trim($m[2]);
        } else {
            $data['location'] = $value;
        }
    }

    /** 🏰 Подземелье: Подвалы Миледона (👑🏛 Миледон, 🏰🧙‍♂️ Сумасшедший Жак) */
    private function parseDungeon(string $line, array &$data): void
    {
        $value = trim(substr($line, strpos($line, ':') + 1));

        if (preg_match('/^(.+?)\s*\(([^,()]+),\s*([^()]+)\)$/u', $value, $m)) {
            $data['location'] = trim($m[1]);
            $data['city']     = trim($m[2]);
            $data['npc']      = trim($m[3]);
        } else {
            $data['location'] = $value;
        }
    }

    private function isKnownBlockHeader(string $line): bool
    {
        return in_array($line, [
            'Награда за убийство:',
            'Дроп ресурсов:',
            'Дроп экипировки:',
        ], true);
    }
}
