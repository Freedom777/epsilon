<?php

namespace Tests\Unit;

use App\Services\CraftBlockParser;
use PHPUnit\Framework\TestCase;

class CraftBlockParserTest extends TestCase
{
    public function test_no_block(): void
    {
        $r = CraftBlockParser::parse("📋 Страница ресурса\n\n🥕 Морковь\nОписание");

        $this->assertSame(['skill' => null, 'blocks' => []], $r);
        $this->assertFalse(CraftBlockParser::hasBlock('🥕 Морковь'));
    }

    public function test_several_npcs_one_block(): void
    {
        $raw = "Категория ресурса: 🧪 Зелья\n\n🧪 Алхимия:\n"
            . "👨‍🔬 Алхимик Джабир (🏛 Дранг Гар)\n"
            . "👨‍🔬 Алхимик Мазерс\n"
            . "⛑ Лекарь Райан (🏛 Кавелла)\n"
            . "Ресурсы для крафта:\n"
            . "📄Рецепт [I]: 🧪 Эликсир +50% хп: (0/1)";

        $r = CraftBlockParser::parse($raw);

        $this->assertSame('Алхимия', $r['skill']);
        $this->assertCount(1, $r['blocks']);

        $npcs = $r['blocks'][0]['npcs'];
        $this->assertCount(3, $npcs);
        $this->assertSame('👨‍🔬 Алхимик Мазерс', $npcs[1]['name']);
        $this->assertNull($npcs[1]['city']);
        $this->assertSame('🏛 Кавелла', $npcs[2]['city']);

        $this->assertSame(
            [['title' => '📄Рецепт [I]: 🧪 Эликсир +50% хп', 'qty' => 1]],
            $r['blocks'][0]['components']
        );
    }

    public function test_npcs_repeat_before_each_block(): void
    {
        $raw = "\n🧪 Алхимия:\n"
            . "👨‍🔬 Алхимик Джабир (🏛 Дранг Гар)\n"
            . "Ресурсы для крафта:\n"
            . "📄Рецепт [I]: 🧪 Эликсир +25% хп: (0/1)\n"
            . "👨‍🔬 Алхимик Мазерс\n"
            . "⛑ Лекарь Райан (🏛 Кавелла)\n"
            . "Ресурсы для крафта:\n"
            . "📄Рецепт [I]: 🧪 Эликсир +25% хп: (0/1)\n"
            . "👨‍🔬 Алхимик Зефельд (🏛 Аквелия)\n"
            . "Ресурсы для крафта:\n"
            . "📄Рецепт [I]: 🧪 Эликсир +25% хп: (0/1)";

        $r = CraftBlockParser::parse($raw);

        $this->assertCount(3, $r['blocks']);
        $this->assertSame([1, 2, 1], array_map(fn ($b) => count($b['npcs']), $r['blocks']));
        $this->assertSame('Алхимик Зефельд', preg_replace('/^\S+\s+/u', '', $r['blocks'][2]['npcs'][0]['name']));
    }

    public function test_item_with_energy_and_no_skill(): void
    {
        $raw = "💰 Цена продажи: 1\n\nКрафт:\n⚒ Кузнец Хэнк (🏛 Цирта)\nРесурсы для крафта:\n"
            . "📄 Рецепт [II]: Улучшенный акинак: (0/1)\n⏺ Кованая сталь: (556/15)\n⏺ Хитин: (641/3)\n"
            . "✴️ Медь: (578/10)\n❇️ Олово: (774/8)\n🔋 Энергия: 2";

        $r = CraftBlockParser::parse($raw);

        $this->assertSame('Крафт', $r['skill']);
        $b = $r['blocks'][0];
        $this->assertSame(2, $b['energy']);
        $this->assertNull($b['level']);
        $this->assertCount(5, $b['components']);
        $this->assertSame(['title' => '⏺ Кованая сталь', 'qty' => 15], $b['components'][1]);
        $this->assertSame('📄 Рецепт [II]: Улучшенный акинак', $b['components'][0]['title']);
        $this->assertSame('⚒ Кузнец Хэнк', $b['npcs'][0]['name']);
        $this->assertSame('🏛 Цирта', $b['npcs'][0]['city']);
    }

    public function test_required_skill_level_and_energy(): void
    {
        $raw = "\n🧪 Алхимия:\n👨‍🔬 Алхимик Анаак (🗿🏛 Древние руины)\nРесурсы для крафта:\n"
            . "🛑🔥 Обожженный философский камень: (69/5)\n⚛️ Титан: (8/5)\n"
            . "🧪 Требуемый навык алхимии: Мастер 1\n🔋 Энергия: 3";

        $b = CraftBlockParser::parse($raw)['blocks'][0];

        $this->assertSame('Мастер 1', $b['level']);
        $this->assertSame(3, $b['energy']);
        $this->assertSame(
            [['title' => '🛑🔥 Обожженный философский камень', 'qty' => 5], ['title' => '⚛️ Титан', 'qty' => 5]],
            $b['components']
        );
    }

    public function test_duplicate_npc_lines_and_no_city(): void
    {
        $raw = "\n🥨 Кулинария:\n🐪 Караванщик\n🐪 Караванщик\nРесурсы для крафта:\n🐟 Карбарась: (81/10)";

        $r = CraftBlockParser::parse($raw);

        $this->assertSame('Кулинария', $r['skill']);
        $this->assertCount(1, $r['blocks'][0]['npcs']);
        $this->assertNull($r['blocks'][0]['npcs'][0]['city']);
    }

    public function test_city_without_castle_icon(): void
    {
        $raw = "\n🥨 Кулинария:\n🧙 Хранитель ивентов (Тайный город)\nРесурсы для крафта:\n🧂 Соль: (3/1)";

        $npc = CraftBlockParser::parse($raw)['blocks'][0]['npcs'][0];

        $this->assertSame('🧙 Хранитель ивентов', $npc['name']);
        $this->assertSame('Тайный город', $npc['city']);
    }

    public function test_gold_is_money_not_a_component(): void
    {
        $raw = "\n🥨 Кулинария:\n👨🏽‍🍳 Повар Николя (🏡🏛 Грейт-Йелдем)\nРесурсы для крафта:\n🍌 Банан: (145/1)\n💰 Золото: (126793/100)";

        $b = CraftBlockParser::parse($raw)['blocks'][0];

        $this->assertSame(100, $b['gold']);
        $this->assertSame([['title' => '🍌 Банан', 'qty' => 1]], $b['components']);
    }

    public function test_gold_only_block_and_no_gold(): void
    {
        $gold = CraftBlockParser::parse("\n🧪 Алхимия:\n👨‍🔬 Алхимик Анаак (🗿🏛 Древние руины)\nРесурсы для крафта:\n🔖 Свиток заточки [I]: (1/1)\n💰 Золото: (126793/999)\n🔋 Энергия: 3")['blocks'][0];

        $this->assertSame(999, $gold['gold']);
        $this->assertSame(3, $gold['energy']);
        $this->assertCount(1, $gold['components']);

        $none = CraftBlockParser::parse("\n🥨 Кулинария:\n🧙 Хранитель ивентов (Тайный город)\nРесурсы для крафта:\n🧂 Соль: (3/1)")['blocks'][0];

        $this->assertNull($none['gold']);
    }
}
