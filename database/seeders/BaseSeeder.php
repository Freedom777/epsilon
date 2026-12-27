<?php

namespace Database\Seeders;

use App\Support\Normalizer;
use Illuminate\Database\Seeder;

abstract class BaseSeeder extends Seeder
{
    // -------------------------------------------------------------------------
    // Хелперы
    // -------------------------------------------------------------------------

    /**
     * @param bool $padShortRows дополнить короткие строки пустыми значениями (для CSV, где в конец заголовка
     *                      добавлена новая необязательная колонка, а старые строки не переписывались).
     *                      По умолчанию строки с неверным числом полей пропускаются.
     */
    protected function readCsv(string $relativePath, bool $padShortRows = false): array
    {
        $path = base_path($relativePath);

        if (!file_exists($path)) {
            $this->command->error("Файл не найден: {$path}");
            return [];
        }

        $rows = [];
        $handle = fopen($path, 'r');
        $headers = null;

        while (($line = fgetcsv($handle)) !== false) {
            if ($headers === null) {
                $headers = array_map('trim', $line);
                continue;
            }
            if ($padShortRows && count($line) < count($headers)) {
                $line = array_pad($line, count($headers), '');
            }
            if (count($line) === count($headers)) {
                $line = array_map(
                    fn($value) => $value === 'NULL' ? null : $value,
                    $line
                );
                $rows[] = array_combine($headers, $line);
            }
        }

        fclose($handle);
        return $rows;
    }

    /** Нормализация городов, локаций и NPC — одна реализация для всего проекта. */
    protected function normalize(string $name): string
    {
        return Normalizer::normalize($name);
    }

    /** Нормализация названий ресурсов и предметов. */
    protected function normalizeResource(string $title): string
    {
        return Normalizer::resource($title);
    }
}
