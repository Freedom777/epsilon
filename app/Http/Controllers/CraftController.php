<?php

namespace App\Http\Controllers;

use App\Models\CraftRecipe;
use Illuminate\Database\Eloquent\Builder;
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

    /** Грейд результата крафта (предмет, иначе ресурс). */
    private const GRADE_SQL = 'COALESCE(pi.grade, pa.grade)';

    public function index(Request $request): JsonResponse
    {
        $limit  = min(max($request->integer('limit', self::MAX_LIMIT), 1), self::MAX_LIMIT);
        $offset = max($request->integer('offset', 0), 0);
        $q      = mb_strtolower(trim((string) $request->query('q', '')));

        if ($q !== '' && mb_strlen($q) < self::MIN_QUERY) {
            $q = ''; // короткий запрос игнорируем, как раньше в JS
        }

        $totals  = $this->tabCounts('');
        $matches = $q === '' ? $totals : $this->tabCounts($q);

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

        $filtered = $this->filtered($q);
        $this->applyTab($filtered, $tab);

        $total = (clone $filtered)->count();

        $recipes = $filtered
            ->select('craft_recipes.*')
            ->selectRaw("COALESCE(pi.normalized_title, pa.normalized_title, '') as product_sort")
            ->with(['item', 'asset', 'npcs.city', 'components.asset'])
            ->orderBy('product_sort')
            ->orderBy('craft_recipes.id')
            ->offset($offset)
            ->limit($limit)
            ->get();

        return response()->json([
            'data'     => $recipes->map(fn (CraftRecipe $r) => $this->present($r))->values(),
            'tab'      => $tab,
            'tabs'     => $tabs,
            'offset'   => $offset,
            'total'    => $total,
            'has_more' => $recipes->isNotEmpty() && $offset + $recipes->count() < $total,
            'updated'  => CraftRecipe::max('updated_at'),
        ]);
    }

    // =========================================================================

    /** Запрос с присоединённым результатом крафта (pi — предмет, pa — ресурс) и поиском. */
    private function filtered(string $q): Builder
    {
        $query = CraftRecipe::query()
            ->leftJoin('items as pi', 'pi.id', '=', 'craft_recipes.item_id')
            ->leftJoin('assets as pa', 'pa.id', '=', 'craft_recipes.asset_id');

        if ($q === '') {
            return $query;
        }

        $like  = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $title = fn (Builder $w) => $w->whereRaw('LOWER(title) LIKE ?', [$like]);

        return $query->where(function (Builder $w) use ($like, $title) {
            $w->whereRaw('LOWER(pi.title) LIKE ?', [$like])
                ->orWhereRaw('LOWER(pa.title) LIKE ?', [$like])
                ->orWhereHas('npcs', fn (Builder $n) => $n
                    ->whereRaw('LOWER(title) LIKE ?', [$like])
                    ->orWhereHas('city', $title))
                ->orWhereHas('components.asset', $title);
        });
    }

    private function applyTab(Builder $query, string $tab): void
    {
        $grade = self::GRADE_SQL;

        if ($tab === 'I') {
            // без грейда (или неизвестный) показываем на вкладке I, как раньше
            $query->where(fn (Builder $w) => $w->whereRaw("{$grade} = 'I'")->orWhereRaw("{$grade} IS NULL"));
            return;
        }

        $query->whereRaw("{$grade} = ?", [$tab]);
    }

    /** @return array<string,int> вкладка => число рецептов (с учётом поиска q) */
    private function tabCounts(string $q): array
    {
        $rows = $this->filtered($q)
            ->selectRaw(self::GRADE_SQL . ' as g, COUNT(*) as c')
            ->groupBy('g')
            ->pluck('c', 'g');

        $counts = [];
        foreach ($rows as $grade => $count) {
            $key = isset(self::TAB_CONFIG[$grade]) ? $grade : 'I';
            $counts[$key] = ($counts[$key] ?? 0) + (int) $count;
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

    private function present(CraftRecipe $recipe): array
    {
        $product = $recipe->item ?? $recipe->asset;

        return [
            'id'         => $recipe->id,
            'title'      => $product?->title,
            'level'      => $recipe->skillLabel(),
            'energy'     => $recipe->energy_cost,
            'gold'       => $recipe->gold_cost,
            'npcs'       => $recipe->npcs->sortBy('normalized_title')->values()->map(fn ($n) => [
                'title' => $n->title,
                'city'  => $n->city?->title,
                'event' => (bool) $n->is_event,
            ]),
            'components' => $recipe->components->map(fn ($c) => [
                'title' => $c->asset?->title,
                'qty'   => $c->quantity,
            ])->values(),
        ];
    }
}
