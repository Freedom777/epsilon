<?php

namespace App\Console\Commands;

use App\Enums\HeroClass;
use App\Models\Asset;
use App\Support\Normalizer;
use Illuminate\Database\Eloquent\Model;

class FetchAssets extends BaseFetchCommand
{
    protected function commandName(): string { return 'assets:fetch'; }
    protected function modelClass(): string { return Asset::class; }
    protected function botCommand(): string { return '/getasset'; }
    protected function notFoundText(): string { return '❗️ Ресурс не найден'; }

    public function handle(): int
    {
        return $this->handleFetch();
    }

    protected function beforeSave(Model $row, array $data): array
    {
        // Ивентовый тип (type задаётся при сидировании, из ответа бота не выводится) => ресурс ивентовый
        if ($row->type === 'ивент') {
            $data['is_event'] = true;
        }

        return $this->withResourceNormalizedTitle($row, $data);
    }

    /**
     * 📋 Страница ресурса
     *
     * 🧪 Название [III]
     * Описание (может быть в несколько абзацев)
     *
     * * Предмет нельзя передать
     * Для использования: /use_xxx
     *
     * Категория ресурса: ⚒ Крафтовые
     *
     * Дроп c монстров:
     * ...
     *
     * type и subtype не трогаем: они не выводятся из "Категории ресурса".
     */
    protected function parseResponse(string $text): array
    {
        $text  = str_replace(["\r\n", "\r"], "\n", trim($text));
        $lines = explode("\n", $text);

        if (isset($lines[0]) && str_starts_with(trim($lines[0]), '📋')) {
            array_shift($lines);
        }
        while ($lines !== [] && trim($lines[0]) === '') {
            array_shift($lines);
        }

        $title = trim((string) array_shift($lines));
        if ($title === '') {
            return ['title' => null];
        }

        $body = [];
        foreach ($lines as $line) {
            $t = trim($line);
            if ($this->isFooterStart($t)) {
                break;
            }
            if (str_starts_with($t, '* Предмет нельзя передать')) {
                continue; // выражено флагом is_personal
            }
            $body[] = rtrim($line);
        }

        // «Для использования: /use_xxx [аргументы]» -> отдельное поле use_command.
        // Только если такая строка ровно одна; иначе (несколько команд, свободный текст,
        // список команд под заголовком) всё остаётся в описании как есть.
        $useLines = [];
        foreach ($body as $i => $line) {
            if (preg_match('/^\s*Для использования:\s*(\/use_\S.*)$/u', $line, $m)) {
                $useLines[$i] = trim($m[1]);
            }
        }
        $useCommand = null;
        if (count($useLines) === 1) {
            $useCommand = reset($useLines);
            unset($body[array_key_first($useLines)]);
        }

        $description = trim(implode("\n", $body));

        return [
            'title'       => $title,
            'description' => $description !== '' ? $description : null,
            'use_command' => $useCommand,
            // у книг метка — уровень (остаётся в названии), грейда нет
            'grade'       => !Normalizer::isLevelBook($title) && preg_match('/\[(I{1,3}\+?|IV\+?)]/u', $title, $m) ? $m[1] : null,
            'hero_class'  => HeroClass::fromAssetTitle($title)?->value,
            'is_personal' => str_contains($text, 'Предмет нельзя передать'),
            'is_event'    => $this->isEvent($text),
        ];
    }

    /**
     * Ивентовый ресурс, если в ответе бота:
     *  - есть тег [Ивент] (в названии или в содержимом сундука — сундуки с ивентовыми наградами тоже ивентовые);
     *  - категория ресурса «Ивентовые» (строго в строке «Категория ресурса:», а не в описании «не действует на ивентовых монстров»);
     *  - крафтится у NPC «Хранитель ивентов».
     */
    private function isEvent(string $text): bool
    {
        return (bool) preg_match('/\[Ивент]/iu', $text)
            || (bool) preg_match('/^Категория ресурса:[^\n]*Ивентовые/mu', $text)
            || str_contains($text, 'Хранитель ивентов');
    }

    private function isFooterStart(string $line): bool
    {
        return str_starts_with($line, 'Категория ресурса:')
            || (bool) preg_match('/^Дроп\s+\S{1,2}\s+монстров:/u', $line);
    }
}
