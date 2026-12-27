<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Пересобирает database/seeders/data/{assets,items}.csv из БД.
 *
 *  - набор колонок и порядок берутся из заголовка существующего CSV;
 *  - строки: все записи с title (то есть разобранные), по возрастанию id;
 *  - raw_response берётся из БД как есть;
 *  - формат (кавычки, NULL, перевод строки) повторяет существующий файл.
 *
 *   php artisan seeders:export-csv assets --dry-run
 *   php artisan seeders:export-csv assets
 */
class ExportSeederCsv extends Command
{
    protected $signature = 'seeders:export-csv {table : assets, items или mobs} {--dry-run : только отчёт, файл не менять}';
    protected $description = 'Собирает seeders/data/{assets,items,mobs}.csv из БД (raw_response из БД)';

    public function handle(): int
    {
        $table = (string) $this->argument('table');
        if (!in_array($table, ['assets', 'items', 'mobs'], true)) {
            $this->error('Допустимо: assets, items, mobs');
            return self::FAILURE;
        }

        $path = database_path("seeders/data/{$table}.csv");
        $csv  = $this->readCsv($path);

        // Проверка: текущий файл должен собираться обратно без изменений
        if (rtrim($this->build($csv), "\r\n") !== rtrim($csv['raw'], "\r\n")) {
            $this->warn('Формат текущего CSV не воспроизводится байт-в-байт — экспорт остановлен.');
            return self::FAILURE;
        }
        $this->line('Проверка формата: OK');

        $oldHeader = $csv['header'];
        $idIdx     = array_search('id', $oldHeader, true);

        $old = [];
        foreach ($csv['rows'] as $row) {
            $old[(int) $row[$idIdx]] = array_combine($oldHeader, $row);
        }

        // Производные колонки в CSV не хранятся: сидеры считают их сами (normalized_title у assets/items)
        $derived = in_array($table, ['assets', 'items'], true) ? ['normalized_title'] : [];
        if ($derived && array_intersect($derived, $oldHeader)) {
            $this->line('Колонки уберутся из CSV (считаются в сидере): ' . implode(', ', array_intersect($derived, $oldHeader)));
        }

        // Новые колонки таблицы, которых ещё нет в CSV, вставляем в заголовок на то же место, что и в БД
        $header  = array_values(array_diff($oldHeader, $derived));
        $newCols = [];
        $dbCols  = Schema::getColumnListing($table);
        foreach ($dbCols as $i => $col) {
            // status, created_at, updated_at в CSV не хранятся (сидеры ставят их сами)
            if (in_array($col, ['status', 'created_at', 'updated_at'], true) || in_array($col, $derived, true) || in_array($col, $header, true)) {
                continue;
            }
            $prev = $i > 0 ? array_search($dbCols[$i - 1], $header, true) : false;
            array_splice($header, $prev === false ? count($header) : $prev + 1, 0, [$col]);
            $newCols[] = $col;
        }
        if ($newCols) {
            $this->line('Новые колонки в CSV: ' . implode(', ', $newCols));
        }
        $csv['header'] = $header;

        $rows = [];
        $added = [];
        $diff = [];
        $examples = [];

        foreach (DB::table($table)->whereNotNull('title')->orderBy('id')->cursor() as $db) {
            $db = (array) $db;
            $line = [];

            foreach ($header as $col) {
                if ($col === 'raw_response') {
                    $value = $db['raw_response'] ?? null;
                } else {
                    if (!array_key_exists($col, $db)) {
                        $this->error("В таблице {$table} нет колонки {$col} из заголовка CSV");
                        return self::FAILURE;
                    }
                    $value = $db[$col];
                }

                $line[$col] = $value === null ? 'NULL' : (string) str_replace("\r\n", "\n", (string) $value);
            }

            $id = (int) $db['id'];
            if (!isset($old[$id])) {
                $added[] = $id;
            } else {
                foreach ($header as $col) {
                    if (!in_array($col, $newCols, true) && $old[$id][$col] !== $line[$col]) {
                        $diff[$col] = ($diff[$col] ?? 0) + 1;
                        if (count($examples[$col] ?? []) < 3) {
                            $examples[$col][] = sprintf('id %d: %s → %s', $id, $this->short($old[$id][$col]), $this->short($line[$col]));
                        }
                    }
                }
            }

            $rows[] = array_values($line);
        }

        $removed = array_diff(array_keys($old), array_map(fn ($r) => (int) $r[$idIdx], $rows));

        $this->table(['строк было', 'строк станет', 'добавлено', 'исчезнет'],
            [[count($old), count($rows), count($added), count($removed)]]);

        if ($removed) {
            $this->warn('Есть в CSV, но без title в БД (будут удалены из CSV): ' . implode(', ', array_slice($removed, 0, 30)));
        }
        if ($added) {
            $this->line('Новые id: ' . implode(', ', array_slice($added, 0, 40)) . (count($added) > 40 ? ' …' : ''));
        }
        if ($diff) {
            arsort($diff);
            $this->line('Изменения в существующих строках по колонкам:');
            foreach ($diff as $col => $n) {
                $this->line(sprintf('  %-18s %d', $col, $n));
                foreach ($examples[$col] as $e) {
                    $this->line('      ' . $e);
                }
            }
        }

        if ($this->option('dry-run')) {
            $this->comment('dry-run: файл не изменён.');
            return self::SUCCESS;
        }

        $bak = $path . '.bak';
        if (!file_exists($bak)) {
            copy($path, $bak);
        }

        $csv['rows'] = $rows;
        $out = $this->build($csv);
        if (!$csv['final_eol']) {
            $out = rtrim($out, "\r\n");
        }
        file_put_contents($path . '.tmp', $out);
        rename($path . '.tmp', $path);

        $this->info("Записано: {$table}.csv (резервная копия: {$table}.csv.bak)");
        return self::SUCCESS;
    }

    private function short(?string $v): string
    {
        return mb_strimwidth(str_replace("\n", '⏎', (string) $v), 0, 45, '…');
    }

    private function readCsv(string $path): array
    {
        $raw  = file_get_contents($path);
        $bom  = str_starts_with($raw, "\xEF\xBB\xBF") ? "\xEF\xBB\xBF" : '';
        $body = substr($raw, strlen($bom));

        $nl = strpos($body, "\n");
        $firstLine = $nl === false ? $body : substr($body, 0, $nl);
        $eol = ($nl !== false && $nl > 0 && $body[$nl - 1] === "\r") ? "\r\n" : "\n";

        $fh = fopen('php://memory', 'w+');
        fwrite($fh, $body);
        rewind($fh);

        $header = fgetcsv($fh, 0, ',', '"', '');
        $rows = [];
        while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if ($r !== [null]) {
                $rows[] = $r;
            }
        }
        fclose($fh);

        return [
            'raw' => $raw, 'bom' => $bom, 'eol' => $eol,
            'quote_all' => str_starts_with($firstLine, '"'),
            'final_eol' => str_ends_with($raw, "\n"),
            'header' => $header, 'rows' => $rows,
        ];
    }

    private function build(array $csv): string
    {
        $out = $csv['bom'] . $this->csvLine($csv['header'], $csv['quote_all'], $csv['eol']);
        foreach ($csv['rows'] as $row) {
            $out .= $this->csvLine($row, $csv['quote_all'], $csv['eol']);
        }
        return $out;
    }

    private function csvLine(array $row, bool $all, string $eol): string
    {
        $cells = [];
        foreach ($row as $v) {
            $v = (string) $v;
            if ($all && $v === 'NULL') {
                $cells[] = 'NULL';
                continue;
            }
            $cells[] = ($all || preg_match('/[",\r\n]/', $v))
                ? '"' . str_replace('"', '""', $v) . '"'
                : $v;
        }
        return implode(',', $cells) . $eol;
    }
}
