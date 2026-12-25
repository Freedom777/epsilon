<?php

namespace App\Console\Commands;

use App\Support\Normalizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Сравнивает сохранённый normalized_title с тем, что даёт Normalizer сейчас.
 * Ничего не пишет: нужна, чтобы решить, можно ли не хранить normalized_title в CSV
 * и считать его при сидировании.
 *
 *   php artisan normalized:check               все таблицы
 *   php artisan normalized:check assets --show=50
 */
class CheckNormalizedTitles extends Command
{
    protected $signature = 'normalized:check
        {table? : cities, locations, npcs, assets или items (по умолчанию все)}
        {--show=15 : сколько расхождений показывать по каждой таблице}';

    protected $description = 'Сравнивает сохранённый normalized_title с пересчитанным через Normalizer (ничего не пишет)';

    /** таблица => функция нормализации */
    private const TABLES = [
        'cities'    => 'normalize',
        'locations' => 'normalize',
        'npcs'      => 'normalize',
        'assets'    => 'resource',
        'items'     => 'resource',
    ];

    public function handle(): int
    {
        $only  = $this->argument('table');
        $limit = (int) $this->option('show');

        if ($only !== null && !isset(self::TABLES[$only])) {
            $this->error('Допустимо: ' . implode(', ', array_keys(self::TABLES)));
            return self::FAILURE;
        }

        $summary = [];

        foreach (self::TABLES as $table => $method) {
            if ($only !== null && $only !== $table) {
                continue;
            }

            $total = 0;
            $same  = 0;
            $diffs = [];
            $noStored = 0;

            foreach (DB::table($table)->whereNotNull('title')->orderBy('id')->cursor() as $row) {
                $total++;
                $computed = Normalizer::$method((string) $row->title);
                $stored   = $row->normalized_title;

                if ($stored === null || $stored === '') {
                    $noStored++;
                    continue;
                }

                if ($stored === $computed) {
                    $same++;
                } else {
                    $diffs[] = [$row->id, $row->title, $stored, $computed];
                }
            }

            $summary[] = [$table, $total, $same, count($diffs), $noStored];

            if ($diffs !== []) {
                $this->newLine();
                $this->warn(sprintf('%s: расхождений %d (показано %d)', $table, count($diffs), min($limit, count($diffs))));
                foreach (array_slice($diffs, 0, $limit) as [$id, $title, $stored, $computed]) {
                    $this->line(sprintf('  id %d  %s', $id, $title));
                    $this->line(sprintf('      хранится:    %s', $stored));
                    $this->line(sprintf('      пересчитано: %s', $computed));
                }
            }
        }

        $this->newLine();
        $this->table(['таблица', 'с названием', 'совпадает', 'расходится', 'без normalized_title'], $summary);

        return self::SUCCESS;
    }
}
