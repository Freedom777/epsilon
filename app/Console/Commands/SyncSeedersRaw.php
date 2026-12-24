<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Одноразовая команда: переносит raw_response (из БД) в колонку raw_response
 * сидерных CSV (assets, items, mobs), а для mobs ещё и обновляет title/level/exp/gold
 * и пустой location_id по новому ответу.
 *
 * Запуск:
 *   php artisan seeders:sync-raw --dry-run   (только отчёт)
 *   php artisan seeders:sync-raw             (запись; рядом создаётся *.csv.bak)
 *
 * После использования команду можно удалить.
 */
class SyncSeedersRaw extends Command
{
    protected $signature = 'seeders:sync-raw {--dry-run : только показать, что изменится} {--force : писать, даже если проверка формата не совпала}';
    protected $description = 'raw_response (БД) -> raw_response в seeders/data/{assets,items,mobs}.csv';

    private array $cityMap = [];
    private array $locMap = [];

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');

        $this->loadLocations();

        foreach (['assets', 'items', 'mobs'] as $table) {
            $this->line('');
            $this->info("=== {$table}.csv ===");
            $this->syncFile($table, $dry);
        }

        return self::SUCCESS;
    }

    private function syncFile(string $table, bool $dry): void
    {
        $path = database_path("seeders/data/{$table}.csv");
        $csv = $this->readCsv($path);

        // Проверка: разбор + обратная сборка должны дать исходный файл
        $rebuilt = $this->build($csv);
        if (rtrim($rebuilt, "\r\n") !== rtrim($csv['raw'], "\r\n")) {
            $pos = 0;
            $max = min(strlen($rebuilt), strlen($csv['raw']));
            while ($pos < $max && $rebuilt[$pos] === $csv['raw'][$pos]) {
                $pos++;
            }
            $this->warn("Формат не воспроизводится байт-в-байт (первое отличие на байте {$pos}).");
            if (!$this->option('force')) {
                $this->warn('Файл пропущен. Запустите с --force, если расхождение допустимо.');
                return;
            }
        } else {
            $this->line('Проверка формата: OK (файл собирается обратно без изменений)');
        }

        $header = $csv['header'];
        $idIdx = array_search('id', $header, true);
        $rawIdx = array_search('raw_response', $header, true);
        if ($idIdx === false || $rawIdx === false) {
            $this->error('Нет колонки id или raw_response — пропуск.');
            return;
        }

        $new = DB::table($table)->whereNotNull('raw_response')->pluck('raw_response', 'id')->all();

        $col = array_flip($header);
        $stat = ['rows' => count($csv['rows']), 'raw_changed' => 0, 'raw_same' => 0, 'no_new' => 0];
        $seen = [];
        $fieldChanges = [];

        foreach ($csv['rows'] as &$row) {
            $id = (int) $row[$idIdx];
            if (!isset($new[$id])) {
                $stat['no_new']++;
                continue;
            }
            $seen[$id] = true;
            $text = str_replace("\r\n", "\n", $new[$id]);

            if ($row[$rawIdx] === $text) {
                $stat['raw_same']++;
            } else {
                $row[$rawIdx] = $text;
                $stat['raw_changed']++;
            }

            if ($table === 'mobs') {
                foreach ($this->mobFields($text) as $field => $value) {
                    if ($value === null || !isset($col[$field])) {
                        continue;
                    }
                    $old = $row[$col[$field]];
                    if ($field === 'location_id') {
                        if (!$this->isEmpty($old)) {
                            continue; // существующую локацию не трогаем
                        }
                    } elseif ((string) $old === (string) $value) {
                        continue;
                    }
                    $row[$col[$field]] = (string) $value;
                    $fieldChanges[] = "id {$id}: {$field} " . ($this->isEmpty($old) ? '∅' : $old) . ' → ' . $value;
                }
            }
        }
        unset($row);

        $missing = array_diff(array_keys($new), array_keys($seen));

        // mobs: добавляем строки, которых нет в CSV (например, id 340)
        if ($table === 'mobs' && $missing) {
            foreach ($missing as $id) {
                $text = str_replace("\r\n", "\n", $new[$id]);
                $f = $this->mobFields($text);
                $row = array_fill(0, count($header), 'NULL');
                $row[$idIdx] = (string) $id;
                $row[$rawIdx] = $text;
                foreach (['title', 'level', 'exp', 'gold', 'location_id'] as $field) {
                    if (isset($col[$field]) && $f[$field] !== null) {
                        $row[$col[$field]] = (string) $f[$field];
                    }
                }
                $csv['rows'][] = $row;
                $fieldChanges[] = "id {$id}: СТРОКА ДОБАВЛЕНА (" . ($f['title'] ?? '?') . ", lvl {$f['level']}, exp {$f['exp']}, gold {$f['gold']}, location_id " . ($f['location_id'] ?? 'NULL') . ')';
            }
            usort($csv['rows'], fn ($a, $b) => (int) $a[$idIdx] <=> (int) $b[$idIdx]);
            $missing = [];
        }

        $this->table(['rows', 'raw обновлено', 'raw без изменений', 'нет нового ответа (оставлен старый)'],
            [[$stat['rows'], $stat['raw_changed'], $stat['raw_same'], $stat['no_new']]]);

        if ($missing) {
            $this->warn('Есть в БД, но нет в CSV (id): ' . implode(', ', array_slice($missing, 0, 30)) . (count($missing) > 30 ? ' …' : ''));
        }
        if ($fieldChanges) {
            $this->line('Изменения полей (' . count($fieldChanges) . '):');
            foreach ($fieldChanges as $c) {
                $this->line('  ' . $c);
            }
        }

        if ($dry) {
            $this->comment('dry-run: файл не изменён.');
            return;
        }

        $bak = $path . '.bak';
        if (!file_exists($bak)) {
            copy($path, $bak);
        }

        $out = $this->build(['header' => $header, 'rows' => $csv['rows']] + $csv);
        if (!$csv['final_eol']) {
            $out = rtrim($out, "\r\n");
        }
        $tmp = $path . '.tmp';
        file_put_contents($tmp, $out);
        rename($tmp, $path);
        $this->info("Записано. Резервная копия: {$table}.csv.bak");
    }

    /** title/level/exp/gold/location_id из нового ответа монстра */
    private function mobFields(string $text): array
    {
        $lines = explode("\n", $text);
        $title = trim($lines[2] ?? '');

        $level = preg_match('/Уровень:\s*(\d+)/u', $text, $m) ? (int) $m[1] : null;
        $exp = preg_match('/Опыт:\s*(\d+)/u', $text, $m) ? (int) $m[1] : null;
        $gold = preg_match('/Золото:\s*(\d+)/u', $text, $m) ? (int) $m[1] : null;

        $loc = null;
        if (preg_match('/Зона охоты:\s*(.+?)\s*\(([^()]+)\)\s*$/mu', $text, $m)) {
            $cityId = $this->cityMap[$this->norm($m[2])] ?? null;
            if ($cityId) {
                $loc = $this->locMap[$cityId . '|' . $this->norm($m[1])] ?? null;
            }
        }

        return [
            'title' => $title !== '' ? $title : null,
            'level' => $level,
            'exp' => $exp,
            'gold' => $gold,
            'location_id' => $loc,
        ];
    }

    private function loadLocations(): void
    {
        $cities = $this->readCsv(database_path('seeders/data/cities.csv'));
        foreach ($cities['rows'] as $r) {
            $this->cityMap[$r[array_search('normalized_title', $cities['header'], true)]] = (int) $r[0];
        }
        $locs = $this->readCsv(database_path('seeders/data/locations.csv'));
        $h = array_flip($locs['header']);
        foreach ($locs['rows'] as $r) {
            $this->locMap[$r[$h['city_id']] . '|' . $r[$h['normalized_title']]] = (int) $r[$h['id']];
        }
    }

    private function norm(string $s): string
    {
        $s = preg_replace('/\[([^\]]*)\]/u', ' $1 ', $s);
        $s = preg_replace('/[^\p{L}\p{N}\s\-]/u', '', $s);
        $s = preg_replace('/\s+/u', ' ', $s);
        return mb_strtolower(trim($s));
    }

    private function isEmpty(?string $v): bool
    {
        return $v === null || $v === '' || strcasecmp($v, 'NULL') === 0;
    }

    private function readCsv(string $path): array
    {
        $raw = file_get_contents($path);
        $bom = str_starts_with($raw, "\xEF\xBB\xBF") ? "\xEF\xBB\xBF" : '';
        $body = substr($raw, strlen($bom));

        $nl = strpos($body, "\n");
        $firstLine = $nl === false ? $body : substr($body, 0, $nl);
        $eol = ($nl !== false && $nl > 0 && $body[$nl - 1] === "\r") ? "\r\n" : "\n";
        $quoteAll = str_starts_with($firstLine, '"');

        $fh = fopen('php://memory', 'w+');
        fwrite($fh, $body);
        rewind($fh);

        $header = fgetcsv($fh, 0, ',', '"', '');
        $rows = [];
        while (($r = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if ($r === [null]) {
                continue; // пустая строка
            }
            $rows[] = $r;
        }
        fclose($fh);

        return [
            'raw' => $raw,
            'bom' => $bom,
            'eol' => $eol,
            'quote_all' => $quoteAll,
            'final_eol' => str_ends_with($raw, "\n"),
            'header' => $header,
            'rows' => $rows,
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
                $cells[] = 'NULL'; // в items/mobs NULL стоит без кавычек
                continue;
            }
            $cells[] = ($all || preg_match('/[",\r\n]/', $v))
                ? '"' . str_replace('"', '""', $v) . '"'
                : $v;
        }
        return implode(',', $cells) . $eol;
    }
}
