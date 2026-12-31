<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Полные снимки данных для публичных страниц (бестиарий, крафт).
 *
 * API отдаёт клиенту только часть снимка (фильтр + offset/limit в PHP), поэтому запросы страниц не ходят в БД.
 * Снимок живёт сутки как страховка; в остальном его сбрасывают команды, которые меняют данные
 * (см. forgetMobs / forgetCraft / forgetAll), а generate-команды сразу пересобирают.
 *
 * Рынок устроен так же, но его снимок живёт в MarketController (зависит от days/currency).
 */
final class ApiCache
{
    public const MOBS  = 'api_snapshot:mobs';
    public const CRAFT = 'api_snapshot:craft';

    /** Страховочный срок жизни снимка: основной сброс делают команды. */
    private const TTL_HOURS = 24;

    public static function remember(string $key, callable $build): array
    {
        return Cache::remember($key, now()->addHours(self::TTL_HOURS), $build);
    }

    public static function put(string $key, array $snapshot): array
    {
        Cache::put($key, $snapshot, now()->addHours(self::TTL_HOURS));

        return $snapshot;
    }

    public static function forgetMobs(): void
    {
        Cache::forget(self::MOBS);
    }

    public static function forgetCraft(): void
    {
        Cache::forget(self::CRAFT);
    }

    /** Данные ресурсов, предметов и мобов влияют на оба снимка (названия, дроп, компоненты). */
    public static function forgetAll(): void
    {
        self::forgetMobs();
        self::forgetCraft();
    }
}
