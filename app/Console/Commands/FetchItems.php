<?php

namespace App\Console\Commands;

use App\Enums\HeroClass;
use App\Enums\ItemTypeEnum;
use App\Models\Item;
use Illuminate\Database\Eloquent\Model;

class FetchItems extends BaseFetchCommand
{
    protected function commandName(): string { return 'items:fetch'; }
    protected function modelClass(): string { return Item::class; }
    protected function botCommand(): string { return '/getequip'; }
    protected function notFoundText(): string { return '❗️ Экипировка не найдена'; }

    public function handle(): int
    {
        return $this->handleFetch();
    }

    protected function beforeSave(Model $row, array $data): array
    {
        return $this->withResourceNormalizedTitle($row, $data);
    }

    /**
     * 📋 Страница экипировки
     *
     * 🔪 Название [I] :
     * Описание
     * ❇️ Тип предмета: 🔪 Оружие
     * 🔪 Тип оружия: Одноручный меч        (подтип; «Тип инструмента» и т.п. — так же)
     * ☢️ Грейд: [I]
     * 💎 Редкость: Обычная
     * Бонусы предмета: ...
     * ⚙️ Максимальная прочность: 25
     * 📌 Персональный предмет
     * 💰 Цена продажи: 1
     */
    protected function parseResponse(string $text): array
    {
        $data = [
            'title'          => null,
            'description'    => null,
            'type'           => null,
            'subtype'        => null,
            'grade'          => null,
            'hero_class'     => null,
            'rarity'         => null,
            'extra'          => null,
            'durability_max' => null,
            'is_personal'    => false,
            'is_event'       => false,
            'is_obsolete'    => false,
            'price'          => null,
        ];

        $lines = array_values(array_filter(
            explode("\n", str_replace(["\r\n", "\r"], "\n", trim($text))),
            fn (string $line) => trim($line) !== ''
        ));

        // Первую строку (📋 Страница экипировки) пропускаем
        if ($lines !== [] && str_starts_with(trim($lines[0]), '📋')) {
            array_shift($lines);
        }

        if ($lines === []) {
            return $data;
        }

        // Название, без финального " :"
        $title = preg_replace('/\s*:\s*$/u', '', trim(array_shift($lines)));
        if ($title === '') {
            return $data;
        }
        $data['title']    = $title;
        $data['is_event'] = (bool) preg_match('/\[Ивент]/iu', $title);
        $data['hero_class'] = HeroClass::fromItemTitle($title)?->value;

        // Грейд на случай, если отдельной строки «Грейд:» нет
        if (preg_match('/\[(I{1,3}\+?|IV\+?)]/u', $title, $m)) {
            $data['grade'] = $m[1];
        }

        $description = [];
        $extra       = [];
        $inDescription = true;

        foreach ($lines as $line) {
            $line = trim($line);

            if ($inDescription && !$this->isFieldLine($line)) {
                $description[] = $line;
                continue;
            }
            $inDescription = false;

            if (preg_match('/Тип предмета:\s*(.+)$/u', $line, $m)) {
                $data['type'] = $this->cleanType($m[1]);
            } elseif (preg_match('/^[^\p{L}\p{N}]*Тип\s+(?!предмета)[^:]{1,30}:\s*(.+)$/u', $line, $m)) {
                $data['subtype'] = $this->cleanValue($m[1]);
            } elseif (str_contains($line, 'Грейд:')) {
                if (preg_match('/\[(.+?)]/u', $line, $m)) {
                    $data['grade'] = $m[1];
                }
            } elseif (str_contains($line, 'Редкость:')) {
                $data['rarity'] = $this->cleanValue(substr($line, strpos($line, ':') + 1));
            } elseif (str_contains($line, 'Максимальная прочность:')) {
                $data['durability_max'] = (int) preg_replace('/\D/', '', substr($line, strpos($line, ':') + 1));
            } elseif (str_contains($line, 'Цена продажи:')) {
                $data['price'] = (int) preg_replace('/\D/', '', substr($line, strpos($line, ':') + 1));
            } elseif (str_starts_with($line, '📌')) {
                $data['is_personal'] = true;
            } else {
                $extra[] = $line;
            }
        }

        $data['description'] = $description !== [] ? implode("\n", $description) : null;
        // Бот помечает старые версии предметов вместо описания строкой «Устаревшее»
        $data['is_obsolete'] = $data['description'] !== null
            && mb_strtolower(trim($data['description'])) === 'устаревшее';
        $data['extra']       = $extra !== [] ? implode("\n", $extra) : null;

        return $data;
    }

    private function isFieldLine(string $line): bool
    {
        if (preg_match('/^[^\p{L}\p{N}]*Тип\s+[^:]{1,30}:/u', $line)) {
            return true;
        }

        foreach (['Грейд:', 'Редкость:', 'Максимальная прочность:', 'Цена продажи:', 'Бонусы', 'Требования', '☢️', '📌', '·'] as $marker) {
            if (str_contains($line, $marker)) {
                return true;
            }
        }

        return false;
    }

    /** "🥾 Сапоги" -> "сапоги" */
    private function cleanValue(string $value): string
    {
        $value = preg_replace('/[^\p{L}\p{N}\s\-]/u', '', $value);

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value)));
    }

    /** "🌂⚒ Ремесленный аксессуар" -> "аксессуар" (значения enum ItemTypeEnum) */
    private function cleanType(string $raw): string
    {
        $value = $this->cleanValue($raw);

        foreach (ItemTypeEnum::cases() as $case) {
            if ($value === $case->value) {
                return $value;
            }
        }

        foreach (ItemTypeEnum::cases() as $case) {
            if (str_ends_with($value, ' ' . $case->value)) {
                return $case->value;
            }
        }

        return $value;
    }
}
