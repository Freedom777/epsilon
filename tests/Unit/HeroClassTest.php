<?php

namespace Tests\Unit;

use App\Enums\HeroClass;
use App\Services\MessageParser;
use Tests\TestCase;

class HeroClassTest extends TestCase
{
    // ---- экипировка: эмодзи в конце названия ----

    public function test_item_class_from_trailing_emoji(): void
    {
        $this->assertSame(HeroClass::Guardian,   HeroClass::fromItemTitle('🎽 Кираса горной стражи 🛡 [IV+]'));
        $this->assertSame(HeroClass::Gladiator,  HeroClass::fromItemTitle('🎽 Кираса горной стражи ⚔️ [IV+]'));
        $this->assertSame(HeroClass::Assassin,   HeroClass::fromItemTitle('🎽 Кираса горной стражи 🗡 [IV+]'));
        $this->assertSame(HeroClass::Ranger,     HeroClass::fromItemTitle('🎽 Кираса горной стражи 🏹 [IV+]'));
        $this->assertSame(HeroClass::Healer,     HeroClass::fromItemTitle('🎽 Кираса горной стражи 💓 [IV+]'));
        $this->assertSame(HeroClass::Inquisitor, HeroClass::fromItemTitle('🎽 Кираса горной стражи 🌟 [IV+]'));
    }

    public function test_item_class_without_space_before_emoji(): void
    {
        $this->assertSame(HeroClass::Gladiator, HeroClass::fromItemTitle('🔪 Фламберг войны⚔️ [IV]'));
    }

    public function test_item_leading_type_icon_is_not_a_class(): void
    {
        // 🛡 в начале — иконка типа «щит», класса нет
        $this->assertNull(HeroClass::fromItemTitle('🛡 Щит рекрута [I]'));
        $this->assertSame(HeroClass::Healer, HeroClass::fromItemTitle('🛡 Щит горной стражи 💓 [IV+]'));
    }

    public function test_item_emoji_in_the_middle_is_not_a_class(): void
    {
        $this->assertNull(HeroClass::fromItemTitle('🛡 Аришка защитник ⚔️ NoMercy [II]'));
    }

    // ---- ресурсы ----

    public function test_book_class_from_cover(): void
    {
        $this->assertSame(HeroClass::Inquisitor, HeroClass::fromAssetTitle('📒 Мощь ветра I'));
        $this->assertSame(HeroClass::Guardian,   HeroClass::fromAssetTitle('📙 Активная защита I'));
        $this->assertSame(HeroClass::Gladiator,  HeroClass::fromAssetTitle('📘 Вампиризм II'));
    }

    public function test_non_skill_books_have_no_class(): void
    {
        $this->assertNull(HeroClass::fromAssetTitle('📙 Рецепт особого шлема'));
        $this->assertNull(HeroClass::fromAssetTitle('📕 Дневник Аркадиуса (неполный) [Квест]'));
        $this->assertNull(HeroClass::fromAssetTitle('📓 Книга расового навыка [II]'));
    }

    public function test_recipe_class_is_emoji_after_colon_only(): void
    {
        $this->assertSame(HeroClass::Guardian, HeroClass::fromAssetTitle('📄 Рецепт[IV]:🛡 Кольцо натиска'));
        // эмодзи в конце названия рецепта — тип предмета
        $this->assertNull(HeroClass::fromAssetTitle('📄 Рецепт[IV]: Меч защитника🛡'));
    }

    // ---- строки из чата ----

    public function test_market_line_item_variant(): void
    {
        $this->assertSame(HeroClass::Ranger, HeroClass::fromMarketLine('🎽 Кираса горной стражи 🏹'));
        $this->assertNull(HeroClass::fromMarketLine('🎽 Кираса горной стражи'));
    }

    public function test_market_line_recipe_trailing_emoji_is_not_a_class(): void
    {
        $this->assertNull(HeroClass::fromMarketLine('📄 Рецепт: Меч защитника🛡'));
        $this->assertSame(HeroClass::Healer, HeroClass::fromMarketLine('📄 Рецепт:💓 Кольцо натиска'));
    }

    // ---- парсер ----

    public function test_parser_extracts_class_and_event(): void
    {
        $parser = new MessageParser();

        $row = $parser->parseProductLine('🎽 Кираса горной стражи 🛡 [IV+] - 7200💰');
        $this->assertSame('IV+', $row['grade']);
        $this->assertSame('страж', $row['hero_class']);
        $this->assertFalse($row['is_event']);

        $row = $parser->parseProductLine('🎽 Куртка шута [Ивент] [III] - 500💰');
        $this->assertSame('III', $row['grade']);
        $this->assertTrue($row['is_event']);
        $this->assertNull($row['hero_class']);

        $row = $parser->parseProductLine('📒 Мощь ветра II - 3000з');
        $this->assertSame('инквизитор', $row['hero_class']);
    }
}
