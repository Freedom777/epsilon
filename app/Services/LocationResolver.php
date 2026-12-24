<?php

namespace App\Services;

use App\Models\City;
use App\Models\Location;
use App\Support\Normalizer;

/**
 * Находит locations.id по строкам из ответа бота: город + локация.
 * Поиск по паре (city_id, normalized_title): "Лагерь фанатиков" есть и в Грейт-Йелдеме, и в Цирте.
 */
class LocationResolver
{
    /**
     * @param array<string,int> $cities    normalized_title города => id
     * @param array<string,int> $locations "city_id|normalized_title" => id (city_id = 0, если города нет)
     */
    public function __construct(
        private readonly array $cities,
        private readonly array $locations,
    ) {}

    public static function fromDatabase(): self
    {
        $cities = City::query()->pluck('id', 'normalized_title')->all();

        $locations = [];
        foreach (Location::query()->get(['id', 'city_id', 'normalized_title']) as $location) {
            $locations[self::key($location->city_id, (string) $location->normalized_title)] = $location->id;
        }

        return new self($cities, $locations);
    }

    public function resolve(?string $city, ?string $location): ?int
    {
        if ($location === null || $location === '') {
            return null;
        }

        $cityId = null;
        if ($city !== null && $city !== '') {
            $cityId = $this->cities[Normalizer::normalize($city)] ?? null;
            if ($cityId === null) {
                return null; // город указан, но в БД его нет
            }
        }

        return $this->locations[self::key($cityId, Normalizer::normalize($location))] ?? null;
    }

    private static function key(?int $cityId, string $normalizedTitle): string
    {
        return ($cityId ?? 0) . '|' . $normalizedTitle;
    }
}
