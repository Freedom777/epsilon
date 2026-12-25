<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\ProductPending;
use App\Services\MatchingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MatchingVariantTest extends TestCase
{
    use RefreshDatabase;

    private int $nextId = 1000;

    private function item(array $attrs): Item
    {
        return Item::create($attrs + [
            'id'     => ++$this->nextId,
            'status' => 'ok',
            'grade'  => 'IV+',
        ]);
    }

    private function service(): MatchingService
    {
        return new MatchingService();
    }

    public function test_class_selects_the_right_variant(): void
    {
        $this->item(['title' => 'Кираса 🛡', 'normalized_title' => 'кираса горной стражи', 'hero_class' => 'страж']);
        $glad = $this->item(['title' => 'Кираса ⚔️', 'normalized_title' => 'кираса горной стражи', 'hero_class' => 'гладиатор']);
        $this->item(['title' => 'Кираса 🌟', 'normalized_title' => 'кираса горной стражи', 'hero_class' => 'инквизитор']);

        $match = $this->service()->match('Кираса горной стражи', 'IV+', 'гладиатор');

        $this->assertNotNull($match);
        $this->assertSame($glad->id, $match->id);
    }

    public function test_variants_without_class_go_to_pending_instead_of_guessing(): void
    {
        $this->item(['title' => 'Кираса 🛡', 'normalized_title' => 'кираса горной стражи', 'hero_class' => 'страж']);
        $this->item(['title' => 'Кираса ⚔️', 'normalized_title' => 'кираса горной стражи', 'hero_class' => 'гладиатор']);

        $this->assertNull($this->service()->match('Кираса горной стражи', 'IV+'));

        $pending = ProductPending::where('normalized_title', 'кираса горной стражи')->first();
        $this->assertNotNull($pending);
        $this->assertSame('ambiguous_variant', $pending->match_reason);
    }

    public function test_obsolete_version_is_ignored_when_current_exists(): void
    {
        $this->item(['title' => 'Стальной меч [I]', 'normalized_title' => 'стальной меч', 'grade' => 'I', 'is_obsolete' => true]);
        $current = $this->item(['title' => 'Стальной меч [I]', 'normalized_title' => 'стальной меч', 'grade' => 'I']);

        $match = $this->service()->match('Стальной меч', 'I');

        $this->assertSame($current->id, $match->id);
    }

    public function test_obsolete_version_still_matches_when_it_is_the_only_one(): void
    {
        $only = $this->item(['title' => 'Роба [I]', 'normalized_title' => 'роба', 'grade' => 'I', 'is_obsolete' => true]);

        $this->assertSame($only->id, $this->service()->match('Роба', 'I')->id);
    }

    public function test_event_flag_selects_event_version(): void
    {
        $plain = $this->item(['title' => 'Куртка шута [III]', 'normalized_title' => 'куртка шута', 'grade' => 'III']);
        $event = $this->item(['title' => 'Куртка шута [Ивент] [III]', 'normalized_title' => 'куртка шута', 'grade' => 'III', 'is_event' => true]);

        $this->assertSame($plain->id, $this->service()->match('Куртка шута', 'III', null, false)->id);
        $this->assertSame($event->id, $this->service()->match('Куртка шута [Ивент]', 'III', null, true)->id);
    }
}
