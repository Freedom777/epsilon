<?php

namespace App\Services;

/**
 * Разбор раздела крафта со страницы ресурса (/getasset) или предмета (/getequip).
 *
 *   🧪 Алхимия:                          <- заголовок раздела («Крафт:» у предметов) = craft_skill
 *   👨‍🔬 Алхимик Джабир (🏛 Дранг Гар)     <- NPC (город может отсутствовать)
 *   ⛑ Лекарь Райан (🏛 Кавелла)
 *   Ресурсы для крафта:                  <- начало блока = рецепт
 *   📄Рецепт [I]: 🧪 Эликсир +25% хп: (0/1)   <- компонент: (есть/нужно), берётся «нужно»
 *   ⏺ Хитин: (641/3)
 *   💰 Золото: (126793/999)               <- деньги, не ресурс: уходит в gold, а не в components
 *   🧪 Требуемый навык алхимии: Мастер 1 <- craft_level
 *   🔋 Энергия: 3
 *
 * NPC перечисляются либо все сразу перед единственным блоком, либо перед каждым блоком свои.
 * Правило: NPC, перечисленные с момента прошлого блока, относятся к следующему блоку.
 * Раздел заканчивается пустой строкой.
 *
 * Класс не обращается к БД и фреймворку.
 */
class CraftBlockParser
{
    public const MARKER = 'Ресурсы для крафта:';

    public static function hasBlock(string $raw): bool
    {
        return str_contains($raw, self::MARKER);
    }

    /**
     * @return array{
     *   skill: ?string,
     *   blocks: array<int, array{
     *     npcs: array<int, array{name: string, city: ?string}>,
     *     components: array<int, array{title: string, qty: int}>,
     *     gold: ?int,
     *     level: ?string,
     *     energy: ?int
     *   }>
     * }
     */
    public static function parse(string $raw): array
    {
        $lines = array_map('trim', explode("\n", str_replace(["\r\n", "\r"], "\n", $raw)));

        $first = null;
        foreach ($lines as $i => $line) {
            if ($line === self::MARKER) {
                $first = $i;
                break;
            }
        }

        if ($first === null) {
            return ['skill' => null, 'blocks' => []];
        }

        // NPC до первого блока: идём назад до заголовка раздела (строка на «:») или пустой строки
        $pending = [];
        $skill   = null;
        for ($i = $first - 1; $i >= 0; $i--) {
            $line = $lines[$i];
            if ($line === '') {
                break;
            }
            if (str_ends_with($line, ':')) {
                $skill = self::skillName($line);
                break;
            }
            array_unshift($pending, $line);
        }

        $blocks = [];
        $cur    = null;

        for ($i = $first, $n = count($lines); $i < $n; $i++) {
            $line = $lines[$i];

            if ($line === '') {
                break; // конец раздела крафта
            }

            if ($line === self::MARKER) {
                if ($cur !== null) {
                    $blocks[] = $cur;
                }
                $cur     = ['npcs' => self::parseNpcs($pending), 'components' => [], 'gold' => null, 'level' => null, 'energy' => null];
                $pending = [];
                continue;
            }

            if ($cur !== null) {
                if (preg_match('/^(.+):\s*\((\d+)\s*\/\s*(\d+)\)$/u', $line, $m)) {
                    $title = trim($m[1]);

                    // «💰 Золото: (есть/нужно)» — деньги, ассета у него нет
                    if (preg_match('/^[^\p{L}\p{N}]*Золото$/u', $title)) {
                        $cur['gold'] = (int) $m[3];
                        continue;
                    }

                    $cur['components'][] = ['title' => $title, 'qty' => (int) $m[3]];
                    continue;
                }
                if (preg_match('/^[^:]*Требуемый навык[^:]*:\s*(.+)$/u', $line, $m)) {
                    $cur['level'] = trim($m[1]);
                    continue;
                }
                if (preg_match('/Энергия:\s*(\d+)/u', $line, $m)) {
                    $cur['energy'] = (int) $m[1];
                    continue;
                }

                // что-то другое: блок закончился, это строка NPC следующего блока
                $blocks[] = $cur;
                $cur      = null;
            }

            $pending[] = $line;
        }

        if ($cur !== null) {
            $blocks[] = $cur;
        }

        return ['skill' => $skill, 'blocks' => $blocks];
    }

    /** «🧪 Алхимия:» -> «Алхимия» */
    public static function skillName(string $headerLine): ?string
    {
        $name = trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N}\s\-]/u', '', rtrim($headerLine, ':'))));

        return $name === '' ? null : $name;
    }

    /**
     * «👨‍🔬 Алхимик Анаак (🗿🏛 Древние руины)» -> name «👨‍🔬 Алхимик Анаак», city «🗿🏛 Древние руины».
     *
     * @param  string[] $lines
     * @return array<int, array{name: string, city: ?string}>  без повторов
     */
    private static function parseNpcs(array $lines): array
    {
        $out = [];

        foreach ($lines as $line) {
            $name = $line;
            $city = null;

            if (preg_match('/^(.*?)\s*\(([^()]*)\)\s*$/u', $line, $m) && trim($m[1]) !== '') {
                $name = trim($m[1]);
                $city = trim($m[2]) ?: null;
            }

            $out[$name . '|' . $city] = ['name' => $name, 'city' => $city];
        }

        return array_values($out);
    }
}
