<?php

namespace App\Enums;

/**
 * Класс героя. Из него определяется «вариант» экипировки (🛡 Страж, ⚔️ Гладиатор, …),
 * книги навыков (по цвету обложки) и рецептов.
 *
 * Значения совпадают с колонкой hero_class (enum) в таблицах items и assets.
 */
enum HeroClass: string
{
    case Guardian   = 'страж';
    case Gladiator  = 'гладиатор';
    case Assassin   = 'убийца';
    case Ranger     = 'следопыт';
    case Healer     = 'целитель';
    case Inquisitor = 'инквизитор';

    private const VS16 = "\u{FE0F}";

    /** Эмодзи класса в названиях экипировки. */
    public function emoji(): string
    {
        return match ($this) {
            self::Guardian   => '🛡',
            self::Gladiator  => '⚔️',
            self::Assassin   => '🗡',
            self::Ranger     => '🏹',
            self::Healer     => '💓',
            self::Inquisitor => '🌟',
        };
    }

    /** Обложка книг навыков этого класса. */
    public function cover(): string
    {
        return match ($this) {
            self::Guardian   => '📙',
            self::Gladiator  => '📘',
            self::Assassin   => '📗',
            self::Ranger     => '📔',
            self::Healer     => '📕',
            self::Inquisitor => '📒',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Guardian   => 'Страж',
            self::Gladiator  => 'Гладиатор',
            self::Assassin   => 'Убийца',
            self::Ranger     => 'Следопыт',
            self::Healer     => 'Целитель',
            self::Inquisitor => 'Инквизитор',
        };
    }

    /**
     * Для Filament (Select, SelectFilter): значение => «🛡 Страж».
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->emoji() . ' ' . $case->label();
        }

        return $options;
    }

    /** Подпись для таблицы по значению из БД (без класса — «—»). */
    public static function displayFor(?string $value): string
    {
        $case = $value === null ? null : self::tryFrom($value);

        return $case ? $case->emoji() . ' ' . $case->label() : '—';
    }

    public static function fromEmoji(string $emoji): ?self
    {
        $emoji = self::bare($emoji);

        foreach (self::cases() as $case) {
            if (self::bare($case->emoji()) === $emoji) {
                return $case;
            }
        }

        return null;
    }

    /**
     * Экипировка: класс — эмодзи в конце названия, перед тегами [грейд]/[Ивент].
     * «🛡 Щит горной стражи 💓 [IV+]» -> Целитель (стартовая иконка типа не считается).
     * Эмодзи в середине имени («Аришка защитник ⚔️ NoMercy [II]») классом не считается.
     */
    public static function fromItemTitle(string $title): ?self
    {
        $rest = preg_replace('/^[^\p{L}\p{N}]+/u', '', $title) ?? $title;

        // После эмодзи допускаются теги […] и хвостовой мусор из строки чата («-», «:», «=»)
        if (preg_match('/([\x{1F000}-\x{1FFFF}\x{2600}-\x{27FF}]\x{FE0F}?)\s*(?:\[[^\]]*]\s*)*[\s\-–—:=,.|+]*$/u', $rest, $m)) {
            return self::fromEmoji($m[1]);
        }

        return null;
    }

    /**
     * Ресурсы:
     *  - книга навыков: обложка в начале («📒 Мощь ветра I»);
     *  - рецепт: эмодзи сразу после двоеточия («📄 Рецепт[IV]:🛡 Кольцо натиска»).
     *    Эмодзи в конце названия рецепта — это тип предмета, а не класс, его не берём.
     * Остальные ресурсы класса не имеют.
     */
    public static function fromAssetTitle(string $title): ?self
    {
        $title = ltrim($title);

        // Обложка — только у книг навыков: не «📙 Рецепт особого шлема», не квестовые [Квест]
        foreach (self::cases() as $case) {
            if (str_starts_with($title, $case->cover())) {
                $rest = substr($title, strlen($case->cover()));

                return preg_match('/\[|^\s*Рецепт/u', $rest) ? null : $case;
            }
        }

        if (preg_match('/^[^\p{L}]*Рецепт\s*(?:\[[^\]]*\])?\s*:\s*([\x{1F000}-\x{1FFFF}\x{2600}-\x{27FF}]\x{FE0F}?)/u', $title, $m)) {
            return self::fromEmoji($m[1]);
        }

        return null;
    }

    /**
     * Строка товара из чата (включая иконку в начале): сначала правила ресурсов
     * (книга навыков по обложке, рецепт по эмодзи после «:»), затем экипировка
     * (эмодзи в конце названия). У рецептов эмодзи в конце — это тип предмета, классом не считается.
     */
    public static function fromMarketLine(string $text): ?self
    {
        $asset = self::fromAssetTitle($text);
        if ($asset !== null) {
            return $asset;
        }

        $stripped = preg_replace('/^[^\p{L}]+/u', '', ltrim($text)) ?? $text;
        if (preg_match('/^Рецепт/ui', $stripped)) {
            return null;
        }

        return self::fromItemTitle($text);
    }

    private static function bare(string $text): string
    {
        return str_replace(self::VS16, '', $text);
    }
}
