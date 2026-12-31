<?php

namespace App\Http\Controllers;

use App\Models\CraftRecipe;
use App\Support\ApiCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Рецепты крафта порциями: craft.html не содержит данных, а подгружает их отсюда.
 *
 * GET /api/craft
 *   tab=IV        вкладка (грейд результата крафта); пусто или неизвестная — первая подходящая
 *   q=текст       поиск (от 3 символов): предмет, NPC, город, компонент
 *   offset=0      сколько записей пропустить
 *   limit=30      размер порции (максимум 50)
 *
 * Полный снимок всех рецептов лежит в кэше (ApiCache::CRAFT), запрос только фильтрует и режет его,
 * в БД не ходит. Снимок сбрасывают и пересобирают команды, меняющие данные (craft:sync, craft:generate и др.).
 * Порядок стабильный (название, id), размер порции можно менять между запросами.
 * В ответе есть список вкладок со счётчиками: total — всего, matches — совпавших с q.
 */
class CraftController extends Controller
{
    private const MAX_LIMIT = 50;
    private const MIN_QUERY = 3;

    private const TAB_CONFIG = [
        'I'    => ['label' => 'Грейд I',    'icon' => '🟢'],
        'II'   => ['label' => 'Грейд II',   'icon' => '🔵'],
        'III'  => ['label' => 'Грейд III',  'icon' => '🟣'],
        'III+' => ['label' => 'Грейд III+', 'icon' => '🟡'],
        'IV'   => ['label' => 'Грейд IV',   'icon' => '🔴'],
        'IV+'  => ['label' => 'Грейд IV+',  'icon' => '🟠'],
    ];

    public function index(Request $request): JsonResponse
    {
        $limit  = min(max($request->integer('limit', self::MAX_LIMIT), 1), self::MAX_LIMIT);
        $offset = max($request->integer('offset', 0), 0);
        $q      = mb_strtolower(trim((string) $request->query('q', '')));

        if ($q !== '' && mb_strlen($q) < self::MIN_QUERY) {
            $q = ''; // короткий запрос игнорируем, как раньше в JS
        }

        $snapshot = ApiCache::remember(ApiCache::CRAFT, fn () => $this->build());
        $all      = $snapshot['recipes'];

        $matched = $q === ''
            ? $all
            : array_values(array_filter($all, fn (array $r) => str_contains($r['_s'], $q)));

        $totals  = $this->countByTab($all);
        $matches = $q === '' ? $totals : $this->countByTab($matched);

        $tabs = [];
        foreach (self::TAB_CONFIG as $key => $cfg) {
            if (($totals[$key] ?? 0) === 0) {
                continue;
            }
            $tabs[] = [
                'key'     => $key,
                'label'   => $cfg['label'],
                'icon'    => $cfg['icon'],
                'total'   => $totals[$key],
                'matches' => $matches[$key] ?? 0,
            ];
        }

        $tab = $this->resolveTab((string) $request->query('tab', ''), $tabs);

        $list  = array_values(array_filter($matched, fn (array $r) => $r['_tab'] === $tab));
        $total = count($list);
        $slice = array_slice($list, $offset, $limit);

        return response()->json([
            'data'     => array_map(fn (array $r) => $this->publicFields($r), $slice),
            'tab'      => $tab,
            'tabs'     => $tabs,
            'offset'   => $offset,
            'total'    => $total,
            'has_more' => $slice !== [] && $offset + count($slice) < $total,
            'updated'  => $snapshot['updated'],
        ]);
    }

    /** Пересобрать снимок и положить в кэш (вызывает craft:generate). */
    public function refreshSnapshot(): array
    {
        return ApiCache::put(ApiCache::CRAFT, $this->build());
    }

    // =========================================================================

    /**
     * Полный снимок: все рецепты, отсортированные по названию результата, и служебные поля для фильтра
     * (_tab — вкладка, _sort — ключ сортировки, _s — строка поиска в нижнем регистре). Клиенту они не отдаются.
     */
    private function build(): array
    {
        $recipes = CraftRecipe::with(['item', 'asset', 'npcs.city', 'components.asset'])->get();

        $rows = $recipes->map(fn (CraftRecipe $r) => $this->present($r))->all();

        usort($rows, fn (array $a, array $b) => strcmp($a['_sort'], $b['_sort']) ?: $a['id'] <=> $b['id']);

        return [
            'recipes' => $rows,
            'updated' => $recipes->max('updated_at')?->format('Y-m-d H:i:s'),
        ];
    }

    private function present(CraftRecipe $recipe): array
    {
        $product = $recipe->item ?? $recipe->asset;

        // без грейда (или неизвестный) показываем на вкладке I, как раньше
        $grade = (string) $product?->grade;
        $tab   = isset(self::TAB_CONFIG[$grade]) ? $grade : 'I';

        $npcs = $recipe->npcs->sortBy('normalized_title')->values()->map(fn ($n) => [
            'title' => $n->title,
            'city'  => $n->city?->title,
            'event' => (bool) $n->is_event,
        ])->all();

        $components = $recipe->components->map(fn ($c) => [
            'title' => $c->asset?->title,
            'qty'   => $c->quantity,
        ])->values()->all();

        $search = [$product?->title];
        foreach ($npcs as $n) {
            $search[] = $n['title'];
            $search[] = $n['city'];
        }
        foreach ($components as $c) {
            $search[] = $c['title'];
        }

        return [
            'id'         => $recipe->id,
            'title'      => $product?->title,
            'level'      => $recipe->skillLabel(),
            'energy'     => $recipe->energy_cost,
            'gold'       => $recipe->gold_cost,
            'npcs'       => $npcs,
            'components' => $components,
            '_tab'       => $tab,
            '_sort'      => (string) ($product?->normalized_title ?? ''),
            '_s'         => mb_strtolower(implode(' ', array_filter($search, fn ($s) => $s !== null && $s !== ''))),
        ];
    }

    /** @return array<string,int> вкладка => число рецептов */
    private function countByTab(array $rows): array
    {
        $counts = [];
        foreach ($rows as $r) {
            $counts[$r['_tab']] = ($counts[$r['_tab']] ?? 0) + 1;
        }

        return $counts;
    }

    private function resolveTab(string $requested, array $tabs): string
    {
        $keys = array_column($tabs, 'key');

        if (in_array($requested, $keys, true)) {
            return $requested;
        }

        return $keys[0] ?? 'I';
    }

    private function publicFields(array $recipe): array
    {
        unset($recipe['_tab'], $recipe['_sort'], $recipe['_s']);

        return $recipe;
    }
}
