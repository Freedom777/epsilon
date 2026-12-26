<?php

namespace App\Services;

use App\Support\Normalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Сопоставляет строки дропа из ответа бота («Дроп ресурсов:» / «Дроп экипировки:»)
 * с записями assets / items.
 *
 * normalized_title сам по себе не уникален: он схлопывает грейды и эмодзи-варианты
 * («Кольцо натиска 🛡 [IV]» и «Кольцо натиска 🗡 [IV]» дают одну строку). Поэтому
 * строка дропа ищется по ступеням, от точной к грубой, и принимается только
 * если кандидат ровно один:
 *
 *   0. strict — полное название включая пробелы («🦂 Хвост» ≠ «🦂Хвост»: это разные ресурсы);
 *   1. exact  — то же без учёта пробелов (регистр, эмодзи и грейд учитываются);
 *   2. norm   — normalized_title + грейд из [I..IV+];
 *   3. loose  — только normalized_title (если в строке нет грейда).
 *
 * Если кандидатов несколько — ambiguous, если нет — missing. Ничего не создаётся.
 */
class DropResolver
{
    public const ASSET = 'asset';
    public const ITEM  = 'item';

    /** @var array<string, array<string, array<string, array<int, true>>>> [kind][step][key][id] */
    private array $index = [];

    /** @var array<string, array<int, string>> [kind][id] => title */
    private array $titles = [];

    /** @var array<string, array<int, true>> [kind][id] — устаревшие версии предметов (items.is_obsolete) */
    private array $obsolete = [];

    public static function fromDatabase(): self
    {
        $self = new self();

        foreach ([self::ASSET => 'assets', self::ITEM => 'items'] as $kind => $table) {
            $columns = ['id', 'title', 'normalized_title', 'grade'];
            if ($kind === self::ITEM && Schema::hasColumn('items', 'is_obsolete')) {
                $columns[] = 'is_obsolete';
            }

            foreach (DB::table($table)->whereNotNull('title')->get($columns) as $row) {
                $self->add(
                    $kind,
                    (int) $row->id,
                    (string) $row->title,
                    $row->normalized_title,
                    $row->grade,
                    (bool) ($row->is_obsolete ?? false)
                );
            }
        }

        return $self;
    }

    public function add(string $kind, int $id, string $title, ?string $storedNormalized, ?string $storedGrade, bool $obsolete = false): void
    {
        $this->titles[$kind][$id] = $title;

        if ($obsolete) {
            $this->obsolete[$kind][$id] = true;
        }

        $grade = self::grade($title) ?? $storedGrade;

        $this->index[$kind]['strict'][self::strictKey($title)][$id] = true;
        $this->index[$kind]['exact'][self::exactKey($title)][$id] = true;

        foreach (array_unique(array_filter([Normalizer::resource($title), $storedNormalized])) as $norm) {
            $this->index[$kind]['norm'][$norm . '|' . ($grade ?? '')][$id] = true;
            $this->index[$kind]['loose'][$norm][$id] = true;
        }
    }

    /**
     * @return array{status: string, id?: int, by?: string, ids?: int[]}
     *   status: ok | ambiguous | missing
     */
    public function resolve(string $kind, string $line): array
    {
        $line  = trim($line);
        $grade = self::grade($line);

        $steps = [
            ['strict', self::strictKey($line)],
            ['exact', self::exactKey($line)],
            ['norm', Normalizer::resource($line) . '|' . ($grade ?? '')],
        ];
        if ($grade === null) {
            $steps[] = ['loose', Normalizer::resource($line)];
        }

        foreach ($steps as [$step, $key]) {
            $ids = array_keys($this->index[$kind][$step][$key] ?? []);

            // Старая и новая версии предмета дают одинаковое название: берём актуальные, если они есть
            if (count($ids) > 1 && !empty($this->obsolete[$kind])) {
                $current = array_values(array_filter($ids, fn ($id) => empty($this->obsolete[$kind][$id])));
                if ($current !== []) {
                    $ids = $current;
                }
            }

            if (count($ids) === 1) {
                return ['status' => 'ok', 'id' => $ids[0], 'by' => $step];
            }
            if (count($ids) > 1) {
                return ['status' => 'ambiguous', 'ids' => $ids];
            }
        }

        return ['status' => 'missing'];
    }

    public function title(string $kind, int $id): string
    {
        return $this->titles[$kind][$id] ?? ('#' . $id);
    }

    /**
     * Строки дропа из сырого ответа моба.
     *
     * @return array{asset: string[], item: string[]}  без повторов, в порядке ответа
     */
    public static function parseBlocks(string $raw): array
    {
        $out  = [self::ASSET => [], self::ITEM => []];
        $kind = null;

        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $raw)) as $line) {
            $t = trim($line);

            if ($t === 'Дроп ресурсов:') {
                $kind = self::ASSET;
                continue;
            }
            if ($t === 'Дроп экипировки:') {
                $kind = self::ITEM;
                continue;
            }
            if ($t === '') {
                continue;
            }
            if (str_ends_with($t, ':')) {
                $kind = null; // любой другой заголовок блока
                continue;
            }
            if ($kind !== null && !in_array($t, $out[$kind], true)) {
                $out[$kind][] = $t;
            }
        }

        return $out;
    }

    /**
     * Строки блока «Дроп c монстров:» со страницы ресурса/предмета
     * («🐀 Речная крыса🔸1 🏞 Устье реки»), без повторов. Блок заканчивается пустой строкой.
     *
     * @return string[]
     */
    public static function parseMobBlock(string $raw): array
    {
        $lines = [];
        $in    = false;

        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $raw)) as $line) {
            $t = trim($line);

            if (!$in) {
                $in = (bool) preg_match('/^Дроп\s+\S{1,2}\s+монстров:$/u', $t);
                continue;
            }

            if ($t === '' || str_ends_with($t, ':')) {
                break;
            }

            // без удаления повторов: число строк нужно, чтобы заметить обрезку ботом на 25 строках
            $lines[] = $t;
        }

        return $lines;
    }

    /** Ключ моба: название (с пробелами) + уровень. */
    public static function mobKey(string $title, int $level): string
    {
        return self::strictKey($title) . '|' . $level;
    }

    /** То же без учёта пробелов. */
    public static function mobLooseKey(string $title, int $level): string
    {
        return self::exactKey($title) . '|' . $level;
    }

    private static function grade(string $title): ?string
    {
        return preg_match('/\[(I{1,3}\+?|IV\+?)]/u', $title, $m) ? $m[1] : null;
    }

    /** Название с сохранёнными (схлопнутыми) пробелами, без невидимых символов эмодзи, в нижнем регистре. */
    private static function strictKey(string $title): string
    {
        $title = preg_replace('/[\x{FE0F}\x{200D}]+/u', '', $title);

        return mb_strtolower(trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $title)));
    }

    /** Название без пробелов и невидимых символов эмодзи, в нижнем регистре. */
    private static function exactKey(string $title): string
    {
        return mb_strtolower(preg_replace('/[\s\x{00A0}\x{FE0F}\x{200D}]+/u', '', $title));
    }
}
