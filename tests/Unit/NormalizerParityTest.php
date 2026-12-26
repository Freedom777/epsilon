<?php

namespace Tests\Unit;

use App\Services\MatchingService;
use App\Support\Normalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * MatchingService::normalize() и Normalizer::resource() — один и тот же результат:
 * normalized_title в базе считается вторым, поиск товара из сообщения — первым.
 */
class NormalizerParityTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function titles(): array
    {
        return [
            'зелье с характеристикой' => ['🌡Зелье [I] +1 сил. (1 ч)', 'зелье +1 сил 1 ч'],
            'хлеб с длительностью'    => ['🍞 Корка хлеба [II] - 24ч', 'корка хлеба - 24ч'],
            'рецепт'                  => ['📄Рецепт [II]: 🧪 Эликсир +50% хп', 'рецепт эликсир +50% хп'],
            'набор заточек'           => ['📦 Набор безопасных заточек [II] 10 шт.', 'набор безопасных заточек 10 шт'],
            'латиница с диакритикой'  => ['🔪 Yatağan of Skeleton [II]', 'yatağan of skeleton'],
            'метка ивента'            => ['⚔️ Меч героя [Ивент]', 'меч героя'],
            'квест'                   => ['🪵 Смоляная кора с террас [Квест]', 'смоляная кора с террас квест'],
            'книга: уровень остаётся' => ['📓 Книга расового навыка [VIII]', 'книга расового навыка viii'],
            'без меток'               => ['🍏 Зеленое яблоко', 'зеленое яблоко'],
        ];
    }

    #[DataProvider('titles')]
    public function test_matching_service_equals_normalizer(string $title, string $expected): void
    {
        $this->assertSame($expected, Normalizer::resource($title));
        $this->assertSame($expected, (new MatchingService())->normalize($title));
    }
}
