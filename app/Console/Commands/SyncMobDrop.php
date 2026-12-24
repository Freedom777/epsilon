<?php

namespace App\Console\Commands;

use App\Models\Mob;
use App\Services\DropResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Пересобирает связи mob_drop_assets / mob_drop_items из raw_response мобов.
 *
 *   php artisan mobs:sync-drop --dry-run         только отчёт
 *   php artisan mobs:sync-drop                   записать
 *   php artisan mobs:sync-drop --mob=142 --dry-run
 *
 * Правила безопасности:
 *  - связи добавляются всегда, когда строка дропа сопоставилась однозначно;
 *  - старые связи удаляются, только если у моба в этом блоке ВСЕ строки сопоставились
 *    (иначе мы не знаем, какие из «лишних» связей на самом деле настоящие);
 *  - ресурсы и предметы автоматически не создаются.
 */
class SyncMobDrop extends Command
{
    protected $signature = 'mobs:sync-drop
        {--from=1 : ID моба, с которого начинать}
        {--to=100000 : ID моба по который брать}
        {--mob= : только один моб}
        {--show=25 : сколько проблемных строк показывать в отчёте}
        {--dry-run : только отчёт, БД не менять}';

    protected $description = 'Пересобирает mob_drop_assets / mob_drop_items из raw_response мобов';

    private const PIVOTS = [
        DropResolver::ASSET => ['table' => 'mob_drop_assets', 'column' => 'asset_id', 'label' => 'ресурсы'],
        DropResolver::ITEM  => ['table' => 'mob_drop_items', 'column' => 'item_id', 'label' => 'экипировка'],
    ];

    public function handle(): int
    {
        $dry      = (bool) $this->option('dry-run');
        $resolver = DropResolver::fromDatabase();

        $query = Mob::query()
            ->whereNotNull('raw_response')
            ->where('raw_response', '<>', '')
            ->orderBy('id');

        if ($this->option('mob') !== null && $this->option('mob') !== '') {
            $query->where('id', (int) $this->option('mob'));
        } else {
            $query->whereBetween('id', [(int) $this->option('from'), (int) $this->option('to')]);
        }

        $stat = [];
        foreach (array_keys(self::PIVOTS) as $kind) {
            $stat[$kind] = [
                'lines' => 0, 'exact' => 0, 'norm' => 0, 'loose' => 0,
                'ambiguous' => 0, 'missing' => 0,
                'added' => 0, 'removed' => 0, 'kept' => 0, 'removal_skipped_mobs' => 0,
            ];
        }
        $missing   = []; // [kind][line] => [count, mobs[]]
        $ambiguous = [];
        $mobsDone  = 0;
        $mobsChanged = 0;
        $examples = [];

        $this->info('Синхронизация дропа мобов' . ($dry ? ' [dry-run, в БД ничего не пишется]' : ''));

        foreach ($query->cursor() as $mob) {
            $mobsDone++;
            $blocks = DropResolver::parseBlocks((string) $mob->raw_response);
            $changed = false;

            foreach (self::PIVOTS as $kind => $pivot) {
                $new      = [];
                $problems = 0;

                foreach ($blocks[$kind] as $line) {
                    $stat[$kind]['lines']++;
                    $r = $resolver->resolve($kind, $line);

                    if ($r['status'] === 'ok') {
                        $stat[$kind][$r['by'] === 'strict' ? 'exact' : $r['by']]++;
                        $new[$r['id']] = true;
                    } elseif ($r['status'] === 'ambiguous') {
                        $stat[$kind]['ambiguous']++;
                        $problems++;
                        $ambiguous[$kind][$line]['ids'] = $r['ids'];
                        $ambiguous[$kind][$line]['mobs'][] = $mob->id;
                    } else {
                        $stat[$kind]['missing']++;
                        $problems++;
                        $missing[$kind][$line][] = $mob->id;
                    }
                }

                $new     = array_keys($new);
                $current = DB::table($pivot['table'])->where('mob_id', $mob->id)->pluck($pivot['column'])->map(fn ($v) => (int) $v)->unique()->all();

                $toAdd    = array_values(array_diff($new, $current));
                $toRemove = array_values(array_diff($current, $new));

                if ($toRemove !== [] && $problems > 0) {
                    $stat[$kind]['removal_skipped_mobs']++;
                    $toRemove = [];
                }

                $stat[$kind]['added']   += count($toAdd);
                $stat[$kind]['removed'] += count($toRemove);
                $stat[$kind]['kept']    += count(array_intersect($new, $current));

                if ($toAdd !== [] || $toRemove !== []) {
                    $changed = true;
                    if (count($examples[$kind] ?? []) < 5) {
                        $examples[$kind][] = sprintf(
                            'моб %d %s: +%d (%s) −%d (%s)',
                            $mob->id,
                            $mob->title,
                            count($toAdd),
                            implode(', ', array_map(fn ($id) => $resolver->title($kind, $id), array_slice($toAdd, 0, 3))),
                            count($toRemove),
                            implode(', ', array_map(fn ($id) => $resolver->title($kind, $id), array_slice($toRemove, 0, 3)))
                        );
                    }
                }

                if (!$dry && ($toAdd !== [] || $toRemove !== [])) {
                    DB::transaction(function () use ($pivot, $mob, $toAdd, $toRemove) {
                        if ($toRemove !== []) {
                            DB::table($pivot['table'])
                                ->where('mob_id', $mob->id)
                                ->whereIn($pivot['column'], $toRemove)
                                ->delete();
                        }
                        if ($toAdd !== []) {
                            $now = now();
                            DB::table($pivot['table'])->insert(array_map(fn ($id) => [
                                'mob_id'          => $mob->id,
                                $pivot['column']  => $id,
                                'created_at'      => $now,
                                'updated_at'      => $now,
                            ], $toAdd));
                        }
                    });
                }
            }

            if ($changed) {
                $mobsChanged++;
            }
        }

        $this->newLine();
        $this->line(sprintf('Мобов разобрано: %d, с изменениями связей: %d', $mobsDone, $mobsChanged));

        $rows = [];
        foreach (self::PIVOTS as $kind => $pivot) {
            $s = $stat[$kind];
            $rows[] = [
                $pivot['label'], $s['lines'],
                $s['exact'], $s['norm'], $s['loose'], $s['ambiguous'], $s['missing'],
                $s['kept'], '+' . $s['added'], '−' . $s['removed'], $s['removal_skipped_mobs'],
            ];
        }
        $this->table(
            ['дроп', 'строк', 'exact', 'norm', 'loose', 'неоднозн.', 'не найдено', 'связей без изм.', 'добавить', 'удалить', 'мобов без удаления'],
            $rows
        );

        $limit = (int) $this->option('show');

        foreach (self::PIVOTS as $kind => $pivot) {
            if (!empty($examples[$kind])) {
                $this->line("Примеры изменений ({$pivot['label']}):");
                foreach ($examples[$kind] as $e) {
                    $this->line('  ' . $e);
                }
            }

            if (!empty($missing[$kind])) {
                uasort($missing[$kind], fn ($a, $b) => count($b) <=> count($a));
                $this->warn(sprintf('Не найдено в %s: %d разных строк', $pivot['label'], count($missing[$kind])));
                foreach (array_slice($missing[$kind], 0, $limit, true) as $line => $mobs) {
                    $this->line(sprintf('  %s  (мобов: %d, напр. %s)', $line, count($mobs), implode(',', array_slice($mobs, 0, 3))));
                }
            }

            if (!empty($ambiguous[$kind])) {
                $this->warn(sprintf('Неоднозначно в %s: %d разных строк', $pivot['label'], count($ambiguous[$kind])));
                foreach (array_slice($ambiguous[$kind], 0, $limit, true) as $line => $info) {
                    $titles = array_map(fn ($id) => $id . ' ' . $resolver->title($kind, $id), array_slice($info['ids'], 0, 4));
                    $this->line(sprintf('  %s  (мобов: %d) → %s', $line, count($info['mobs']), implode(' | ', $titles)));
                }
            }
        }

        $this->info($dry ? 'dry-run: БД не изменена.' : 'Готово!');

        return self::SUCCESS;
    }
}
