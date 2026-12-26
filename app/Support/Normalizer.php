<?php

namespace App\Support;

class Normalizer
{
    /**
     * Нормализация названий городов, локаций и NPC.
     *
     * 1. Убирает эмодзи и служебные символы (ZWJ, variation selectors, skin tones).
     * 2. "[IV]" -> " IV ": скобки убираются, содержимое остаётся через пробел
     *    (эмодзи внутри скобок, например [🔨], исчезают на шаге 1).
     * 3. Схлопывает пробелы, приводит к нижнему регистру.
     */
    public static function normalize(string $name): string
    {
        $name = preg_replace(
            '/[\x{200D}\x{20E3}\x{1F000}-\x{1FFFF}\x{2600}-\x{27FF}\x{2300}-\x{23FF}\x{FE00}-\x{FEFF}]+/u',
            '',
            $name
        );

        $name = preg_replace('/\[([^\]]*)\]/u', ' $1 ', $name);

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
    }

    /**
     * Нормализация названий ресурсов и предметов.
     *
     * Здесь скобки работают иначе, чем у мест:
     *  - метки грейда [I] [II] [III] [III+] [IV] [IV+] [V] и [Ивент] вырезаются целиком (на их месте — пробел);
     *  - остальное в [] и () остаётся словом без самих скобок
     *    ("[Квест]" -> "квест", "(100)" -> "100", "I(🛡1)" -> "i1");
     *  - эмодзи и знаки препинания (. : , ' " ! ?) удаляются, "+", "%" и "-" остаются.
     */
    public static function resource(string $title): string
    {
        $s = preg_replace('/[^\p{L}\p{N}\s\[\]()+%\-]/u', '', $title);

        // У книг римская метка — это уровень навыка, а не грейд: остаётся в названии.
        $tags = self::isLevelBook($title) ? 'Ивент' : '(?:I{1,3}\+?|IV\+?|V\+?|Ивент)';
        $s = preg_replace('/\s*\[' . $tags . '\]\s*/iu', ' ', $s);
        $s = str_replace(['[', ']', '(', ')'], '', $s);

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)));
    }

    /**
     * «Книга ...» (например «📓 Книга расового навыка [VIII]»): метка в скобках — уровень, не грейд.
     */
    public static function isLevelBook(string $title): bool
    {
        return (bool) preg_match('/^[^\p{L}\p{N}]*книга\s/iu', $title);
    }
}
