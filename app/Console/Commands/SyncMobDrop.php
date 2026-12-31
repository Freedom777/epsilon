<?php

namespace App\Console\Commands;

use App\Services\DropResolver;
use App\Support\ApiCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Двусторонняя синхронизация mob_drop_assets / mob_drop_items.
 *
 *  Сторона моба:     блоки «Дроп ресурсов:» / «Дроп экипировки:» в mobs.raw_response
 *  Сторона предмета: блок «Дроп c монстров:» в assets.raw_response / items.raw_response
 *
 *   php artisan mobs:sync-drop --dry-run         только отчёт
 *   php artisan mobs:sync-drop                   записать
 *   php artisan mobs:sync-drop --mob=142 --dry-run
 *
 * Правила:
 *  - связь добавляется, если её утверждает ХОТЯ БЫ одна сторона (объединение) и строка сопоставилась однозначно;
 *  - связь удаляется, только если её НЕ утверждает ни одна сторона И обе стороны полностью разобраны
 *    (у моба все строки блока сопоставились, у ресурса/предмета есть блок и все его строки сопоставились);
 *  - расхождения (одна сторона говорит «да», вторая — «нет») выводятся в отчёте;
 *  - ресурсы, предметы и мобы автоматически не создаются.
 */
class SyncMobDrop extends Command
{
    protected $signature = 'mobs:sync-drop
        {--from=1 : ID моба, с которого начинать}
        {--to=100000 : ID моба по который брать}
        {--mob= : только один моб (сторона предметов тогда тоже сужается до его связей)}
        {--show=25 : сколько проблемных строк показывать в отчёте}
        {--dry-run : только отчёт, БД не менять}';

    protected $description = 'Двусторонняя синхронизация дропа мобов (страница моба + страницы ресурсов/предметов)';

    private const PIVOTS = [
        DropResolver::ASSET => ['table' => 'mob_drop_assets', 'column' => 'asset_id', 'source' => 'assets', 'label' => 'ресурсы'],
        DropResolver::ITEM  => ['table' => 'mob_drop_items', 'column' => 'item_id', 'source' => 'items', 'label' => 'экипировка'],
    ];

    private const PAGE_LIMIT = 25;

    /** @var array<string, array<int, array{id:int,title:string,level:int,loc:string}>> */
    private array $mobIndex = [];

    /** @var array<string, array<int, array{id:int,title:string,level:int,loc:string}>> */
    private array $mobLooseIndex = [];

    /** @var array<int, string> */
    private array $mobTitles = [];

    public function handle(): int
    {
        $dry      = (bool) $this->option('dry-run');
        $resolver = DropResolver::fromDatabase();
        $onlyMob  = ($this->option('mob') !== null && $this->option('mob') !== '') ? (int) $this->option('mob') : null;
        $from     = $onlyMob ?? (int) $this->option('from');
        $to       = $onlyMob ?? (int) $this->option('to');
        $limit    = (int) $this->option('show');

        $this->info('Синхронизация дропа мобов' . ($dry ? ' [dry-run, в БД ничего не пишется]' : ''));
        $this->loadMobs();

        // ── 1. Сторона моба ───────────────────────────────────────────────
        $fwd        = [DropResolver::ASSET => [], DropResolver::ITEM => []]; // [kind]["mob|target"] => [mob,target]
        $mobDone    = [DropResolver::ASSET => [], DropResolver::ITEM => []]; // [kind][mob] => true, если блок разобран полностью
        $missing    = [];
        $ambiguous  = [];
        $lineStat   = [];
        $mobsParsed = 0;

        $mobQuery = DB::table('mobs')->whereNotNull('raw_response')->where('raw_response', '<>', '')
            ->whereBetween('id', [$from, $to])->orderBy('id');

        foreach ($mobQuery->select('id', 'raw_response')->cursor() as $mob) {
            $mobsParsed++;
            $blocks = DropResolver::parseBlocks((string) $mob->raw_response);

            foreach (self::PIVOTS as $kind => $pivot) {
                $problems = 0;
                foreach ($blocks[$kind] as $line) {
                    $lineStat[$kind]['mob_lines'] = ($lineStat[$kind]['mob_lines'] ?? 0) + 1;
                    $r = $resolver->resolve($kind, $line);
                    if ($r['status'] === 'ok') {
                        $fwd[$kind][$mob->id . '|' . $r['id']] = [(int) $mob->id, $r['id']];
                    } elseif ($r['status'] === 'ambiguous') {
                        $problems++;
                        $ambiguous[$kind]['мобы: ' . $line]['ids']    = $r['ids'];
                        $ambiguous[$kind]['мобы: ' . $line]['count']  = ($ambiguous[$kind]['мобы: ' . $line]['count'] ?? 0) + 1;
                    } else {
                        $problems++;
                        $missing[$kind]['мобы: ' . $line] = ($missing[$kind]['мобы: ' . $line] ?? 0) + 1;
                    }
                }
                if ($problems === 0) {
                    $mobDone[$kind][(int) $mob->id] = true;
                }
            }
        }

        // ── 2. Сторона ресурса / предмета ─────────────────────────────────
        $revMobs    = []; // мобы, которых вообще показывают страницы ресурсов/предметов (ивентовых мобов там нет)
        $rev        = [DropResolver::ASSET => [], DropResolver::ITEM => []];
        $targetDone = [DropResolver::ASSET => [], DropResolver::ITEM => []];
        $badMobs    = []; // [kind][line] => count

        foreach (self::PIVOTS as $kind => $pivot) {
            $q = DB::table($pivot['source'])->where('raw_response', 'like', '%монстров:%')->orderBy('id');

            foreach ($q->select('id', 'raw_response')->cursor() as $row) {
                $lines   = DropResolver::parseMobBlock((string) $row->raw_response);
                // Бот обрезает список на странице ресурса/предмета до 25 строк: такой блок неполный,
                // по нему нельзя ни удалять связи, ни искать расхождения (добавлять можно).
                $problem = count($lines) >= self::PAGE_LIMIT;

                foreach ($lines as $line) {
                    $lineStat[$kind]['target_lines'] = ($lineStat[$kind]['target_lines'] ?? 0) + 1;
                    $m = $this->resolveMobLine($line);

                    if ($m['status'] === 'ok') {
                        $mobId = $m['id'];
                        if ($mobId >= $from && $mobId <= $to) {
                            $rev[$kind][$mobId . '|' . $row->id] = [$mobId, (int) $row->id];
                            $revMobs[$mobId] = true;
                        }
                    } elseif ($m['status'] === 'ambiguous' && $this->claimedTwins($m['ids'] ?? [], (int) $row->id, $fwd[$kind]) !== []) {
                        // Мобы-«близнецы» (одинаковые название, уровень, локация, напр. Русалка 165/167):
                        // страница ресурса не различает их, поэтому относим строку к тем, у кого страница моба этот дроп называет
                        foreach ($this->claimedTwins($m['ids'], (int) $row->id, $fwd[$kind]) as $mobId) {
                            $rev[$kind][$mobId . '|' . $row->id] = [$mobId, (int) $row->id];
                            $revMobs[$mobId] = true;
                        }
                    } else {
                        $problem = true;
                        $key = ($m['status'] === 'ambiguous' ? 'неоднозначный моб: ' : 'моб не найден: ') . $line;
                        $badMobs[$kind][$key] = ($badMobs[$kind][$key] ?? 0) + 1;
                    }
                }

                if (!$problem) {
                    $targetDone[$kind][(int) $row->id] = true;
                }
            }
        }

        // ── 3. Сведение ───────────────────────────────────────────────────
        $stat = [];
        $examples = [];
        $conflicts = [];

        foreach (self::PIVOTS as $kind => $pivot) {
            $current = [];
            $cq = DB::table($pivot['table'])->whereBetween('mob_id', [$from, $to]);
            foreach ($cq->get(['mob_id', $pivot['column']]) as $r) {
                $current[$r->mob_id . '|' . $r->{$pivot['column']}] = [(int) $r->mob_id, (int) $r->{$pivot['column']}];
            }

            $union   = $fwd[$kind] + $rev[$kind];
            $toAdd   = array_diff_key($union, $current);
            $stale   = array_diff_key($current, $union);
            $toRemove = [];
            $skipped = 0;

            foreach ($stale as $key => [$mobId, $tid]) {
                if (!empty($mobDone[$kind][$mobId]) && !empty($targetDone[$kind][$tid])) {
                    $toRemove[$key] = [$mobId, $tid];
                } else {
                    $skipped++;
                }
            }

            // расхождения между сторонами
            $onlyMob    = [];
            $onlyTarget = [];
            foreach ($union as $key => [$mobId, $tid]) {
                $inF = isset($fwd[$kind][$key]);
                $inR = isset($rev[$kind][$key]);
                if ($inF && !$inR && !empty($targetDone[$kind][$tid]) && isset($revMobs[$mobId])) {
                    $onlyMob[] = [$mobId, $tid];
                }
                if ($inR && !$inF && !empty($mobDone[$kind][$mobId])) {
                    $onlyTarget[] = [$mobId, $tid];
                }
            }
            $conflicts[$kind] = ['mob_only' => $onlyMob, 'target_only' => $onlyTarget];

            $stat[$kind] = [
                'fwd' => count($fwd[$kind]), 'rev' => count($rev[$kind]), 'union' => count($union),
                'kept' => count(array_intersect_key($union, $current)),
                'add' => count($toAdd), 'remove' => count($toRemove), 'skipped' => $skipped,
            ];

            foreach (['+' => $toAdd, '−' => $toRemove] as $sign => $set) {
                foreach (array_slice($set, 0, 5, true) as [$mobId, $tid]) {
                    $examples[$kind][] = sprintf('%s моб %d %s ↔ %s %d %s', $sign, $mobId, $this->mobTitles[$mobId] ?? '?', $pivot['label'], $tid, $resolver->title($kind, $tid));
                }
            }

            if (!$dry) {
                $now = now();
                DB::transaction(function () use ($pivot, $toAdd, $toRemove, $now) {
                    foreach (array_chunk(array_values($toRemove), 500) as $chunk) {
                        foreach ($chunk as [$mobId, $tid]) {
                            DB::table($pivot['table'])->where('mob_id', $mobId)->where($pivot['column'], $tid)->delete();
                        }
                    }
                    foreach (array_chunk(array_values($toAdd), 500) as $chunk) {
                        DB::table($pivot['table'])->insert(array_map(fn ($p) => [
                            'mob_id'         => $p[0],
                            $pivot['column'] => $p[1],
                            'created_at'     => $now,
                            'updated_at'     => $now,
                        ], $chunk));
                    }
                });
            }
        }

        // ── 4. Отчёт ──────────────────────────────────────────────────────
        $this->newLine();
        $this->line(sprintf('Мобов разобрано: %d', $mobsParsed));

        $rows = [];
        foreach (self::PIVOTS as $kind => $pivot) {
            $s = $stat[$kind];
            $rows[] = [
                $pivot['label'],
                $lineStat[$kind]['mob_lines'] ?? 0, $lineStat[$kind]['target_lines'] ?? 0,
                $s['fwd'], $s['rev'], $s['union'],
                $s['kept'], '+' . $s['add'], '−' . $s['remove'], $s['skipped'],
                count($conflicts[$kind]['mob_only']), count($conflicts[$kind]['target_only']),
            ];
        }
        $this->table(
            ['дроп', 'строк у мобов', 'строк у предметов', 'связей от мобов', 'связей от предметов', 'объединение',
                'без изм.', 'добавить', 'удалить', 'не удалено (неполные данные)', 'только у моба', 'только у предмета'],
            $rows
        );

        foreach (self::PIVOTS as $kind => $pivot) {
            if (!empty($examples[$kind])) {
                $this->line("Примеры изменений ({$pivot['label']}):");
                foreach ($examples[$kind] as $e) {
                    $this->line('  ' . $e);
                }
            }

            foreach (['mob_only' => 'моб указывает, а страница предмета — нет', 'target_only' => 'страница предмета указывает, а у моба — нет'] as $k => $text) {
                $list = $conflicts[$kind][$k];
                if ($list !== []) {
                    $this->warn(sprintf('Расхождения (%s): %s — %d', $pivot['label'], $text, count($list)));
                    foreach (array_slice($list, 0, $limit) as [$mobId, $tid]) {
                        $this->line(sprintf('  моб %d %s ↔ %d %s', $mobId, $this->mobTitles[$mobId] ?? '?', $tid, $resolver->title($kind, $tid)));
                    }
                }
            }

            foreach ([['Не найдено у мобов', $missing[$kind] ?? []], ['Проблемы на страницах (' . $pivot['label'] . ')', $badMobs[$kind] ?? []]] as [$caption, $list]) {
                if ($list !== []) {
                    arsort($list);
                    $this->warn(sprintf('%s (%s): %d разных строк', $caption, $pivot['label'], count($list)));
                    foreach (array_slice($list, 0, $limit, true) as $line => $cnt) {
                        $this->line(sprintf('  %s  (×%d)', $line, $cnt));
                    }
                }
            }

            if (!empty($ambiguous[$kind])) {
                $this->warn(sprintf('Неоднозначно у мобов (%s): %d разных строк', $pivot['label'], count($ambiguous[$kind])));
                foreach (array_slice($ambiguous[$kind], 0, $limit, true) as $line => $info) {
                    $titles = array_map(fn ($id) => $id . ' ' . $resolver->title($kind, $id), array_slice($info['ids'], 0, 4));
                    $this->line(sprintf('  %s  → %s', $line, implode(' | ', $titles)));
                }
            }
        }

        if (!$dry) {
            // дроп изменился: снимок бестиария устарел (индекс поиска пересобирает mobs:generate)
            ApiCache::forgetMobs();
        }

        $this->info($dry ? 'dry-run: БД не изменена.' : 'Готово!');

        return self::SUCCESS;
    }

    private function loadMobs(): void
    {
        $rows = DB::table('mobs')
            ->leftJoin('locations', 'locations.id', '=', 'mobs.location_id')
            ->whereNotNull('mobs.title')
            ->get(['mobs.id', 'mobs.title', 'mobs.level', 'locations.title as loc']);

        foreach ($rows as $r) {
            $m = ['id' => (int) $r->id, 'title' => (string) $r->title, 'level' => (int) $r->level, 'loc' => (string) ($r->loc ?? '')];
            $this->mobTitles[$m['id']] = $m['title'];
            $this->mobIndex[DropResolver::mobKey($m['title'], $m['level'])][]       = $m;
            $this->mobLooseIndex[DropResolver::mobLooseKey($m['title'], $m['level'])][] = $m;
        }
    }

    /**
     * Строка со страницы ресурса/предмета → моб.
     * «🐀 Речная крыса🔸1 🏞 Устье реки» или «🦖 T.Rex🔸22(💦 Сквозь водопад)».
     *
     * @return array{status:string,id?:int}
     */
    private function resolveMobLine(string $line): array
    {
        if (!preg_match('/^(.*?)\s*\x{1F538}\s*(\d+)\s*\(?\s*(.*?)\s*\)?$/u', $line, $m)) {
            return ['status' => 'missing'];
        }

        [$title, $level, $loc] = [trim($m[1]), (int) $m[2], trim($m[3])];

        foreach ([$this->mobIndex[DropResolver::mobKey($title, $level)] ?? [], $this->mobLooseIndex[DropResolver::mobLooseKey($title, $level)] ?? []] as $cands) {
            if ($cands === []) {
                continue;
            }
            if (count($cands) > 1 && $loc !== '') {
                $byLoc = array_values(array_filter($cands, fn ($c) => $this->sameText($c['loc'], $loc)));
                if ($byLoc !== []) {
                    $cands = $byLoc;
                }
            }
            if (count($cands) === 1) {
                return ['status' => 'ok', 'id' => $cands[0]['id']];
            }

            return ['status' => 'ambiguous', 'ids' => array_column($cands, 'id')];
        }

        return ['status' => 'missing'];
    }

    /**
     * Из мобов-близнецов оставляет тех, у кого на странице моба есть этот ресурс/предмет.
     *
     * @param int[]                          $mobIds
     * @param array<string, array{int,int}>  $fwd    связи, найденные на страницах мобов
     * @return int[]
     */
    private function claimedTwins(array $mobIds, int $targetId, array $fwd): array
    {
        return array_values(array_filter($mobIds, fn ($id) => isset($fwd[$id . '|' . $targetId])));
    }

    private function sameText(string $a, string $b): bool
    {
        $n = fn (string $s) => preg_replace('/\s+/u', '', $s);

        return $n($a) === $n($b);
    }

    private function targetHasBlock(string $kind, int $tid, array $targetDone): bool
    {
        // targetDone заполняется только для записей, у которых блок есть и полностью разобран
        return !empty($targetDone[$kind][$tid]);
    }
}
