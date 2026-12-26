<?php

namespace App\Console\Commands;

use App\Support\Normalizer;
use App\Support\Utf8Helper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Пересчитывает сохранённые normalized_title через Normalizer::resource().
 * Меняется ТОЛЬКО это поле: id и связи (дроп, объявления) не затрагиваются.
 *
 *   php artisan normalized:fix --dry-run          только отчёт
 *   php artisan normalized:fix                    записать
 *   php artisan normalized:fix assets --dry-run
 *
 * Таблицы: assets, items (по title) и product_pendings (по raw_title; только pending/approved —
 * approvedMatch ищет одобренные записи именно по normalized_title).
 *
 * Перед записью проверяется, не появятся ли новые коллизии (normalized_title, grade) в assets/items.
 */
class FixNormalizedTitles extends Command
{
    protected $signature = 'normalized:fix
        {table? : assets, items или product_pendings (по умолчанию все)}
        {--show=10 : сколько примеров показывать}
        {--dry-run : только отчёт, БД не менять}';

    protected $description = 'Пересчитывает normalized_title через Normalizer::resource()';

    public function handle(): int
    {
        $only  = $this->argument('table');
        $dry   = (bool) $this->option('dry-run');
        $limit = (int) $this->option('show');

        $tables = ['assets', 'items', 'product_pendings'];
        if ($only !== null && !in_array($only, $tables, true)) {
            $this->error('Допустимо: ' . implode(', ', $tables));
            return self::FAILURE;
        }

        $this->info('Пересчёт normalized_title' . ($dry ? ' [dry-run, в БД ничего не пишется]' : ''));

        $rows = [];
        foreach ($tables as $table) {
            if ($only !== null && $only !== $table) {
                continue;
            }

            $rows[] = $table === 'product_pendings'
                ? $this->fixPendings($dry, $limit)
                : $this->fixProducts($table, $dry, $limit);
        }

        $this->newLine();
        $this->table(['таблица', 'строк', 'изменится', 'новых коллизий'], $rows);
        $this->info($dry ? 'dry-run: БД не изменена.' : 'Готово!');

        return self::SUCCESS;
    }

    /** @return array{0:string,1:int,2:int,3:int|string} */
    private function fixProducts(string $table, bool $dry, int $limit): array
    {
        $all     = DB::table($table)->whereNotNull('title')->orderBy('id')->get(['id', 'title', 'normalized_title', 'grade']);
        $changes = [];

        foreach ($all as $row) {
            $new = Normalizer::resource((string) $row->title);
            if ($new !== (string) $row->normalized_title) {
                $changes[$row->id] = $new;
            }
        }

        // Коллизии: сколько строк делят (normalized_title, grade) до и после
        $count = function (bool $after) use ($all, $changes): array {
            $map = [];
            foreach ($all as $row) {
                $norm = $after && isset($changes[$row->id]) ? $changes[$row->id] : (string) $row->normalized_title;
                $key  = $norm . '|' . ($row->grade ?? '');
                $map[$key] = ($map[$key] ?? 0) + 1;
            }
            return $map;
        };
        $before = $count(false);
        $after  = $count(true);

        $collisions = [];
        foreach ($changes as $id => $new) {
            $row = $all->firstWhere('id', $id);
            $key = $new . '|' . ($row->grade ?? '');
            if (($after[$key] ?? 0) > ($before[$key] ?? 0) && ($after[$key] ?? 0) > 1) {
                $collisions[$id] = $key;
            }
        }

        $this->newLine();
        $this->line(sprintf('%s: изменится %d из %d', $table, count($changes), $all->count()));
        foreach (array_slice($changes, 0, $limit, true) as $id => $new) {
            $row = $all->firstWhere('id', $id);
            $this->line(sprintf('  id %d  %s', $id, $row->title));
            $this->line(sprintf('      %s → %s', $row->normalized_title, $new));
        }
        if ($collisions !== []) {
            $this->warn(sprintf('%s: новые коллизии (normalized_title|grade): %d', $table, count($collisions)));
            foreach (array_slice($collisions, 0, $limit, true) as $id => $key) {
                $this->line(sprintf('  id %d → %s', $id, $key));
            }
        }

        if (!$dry && $changes !== []) {
            DB::transaction(function () use ($table, $changes) {
                foreach ($changes as $id => $new) {
                    DB::table($table)->where('id', $id)->update(['normalized_title' => $new]);
                }
            });
        }

        return [$table, $all->count(), count($changes), count($collisions)];
    }

    /** @return array{0:string,1:int,2:int,3:int|string} */
    private function fixPendings(bool $dry, int $limit): array
    {
        $total   = 0;
        $changes = [];

        $q = DB::table('product_pendings')->whereIn('status', ['pending', 'approved'])->orderBy('id');
        foreach ($q->cursor() as $row) {
            $total++;
            $clean = Utf8Helper::clean((string) $row->raw_title);
            $new   = $clean === '' ? '' : Normalizer::resource($clean);

            if ($new !== '' && $new !== (string) $row->normalized_title) {
                $changes[$row->id] = [$row->raw_title, $row->normalized_title, $new, $row->status];
            }
        }

        $this->newLine();
        $this->line(sprintf('product_pendings: изменится %d из %d (pending/approved)', count($changes), $total));
        foreach (array_slice($changes, 0, $limit, true) as $id => [$raw, $old, $new, $status]) {
            $this->line(sprintf('  id %d [%s]  %s', $id, $status, $raw));
            $this->line(sprintf('      %s → %s', $old, $new));
        }

        if (!$dry && $changes !== []) {
            DB::transaction(function () use ($changes) {
                foreach ($changes as $id => [, , $new]) {
                    DB::table('product_pendings')->where('id', $id)->update(['normalized_title' => $new]);
                }
            });
        }

        return ['product_pendings', $total, count($changes), '—'];
    }
}
