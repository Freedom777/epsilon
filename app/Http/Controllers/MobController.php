<?php

namespace App\Http\Controllers;

use App\Models\Mob;
use App\Models\MobDropIndex;
use App\Support\ApiCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Данные бестиария порциями: страница mobs.html не содержит данных, а подгружает их отсюда.
 *
 * GET /api/mobs
 *   offset=0      сколько записей пропустить (клиент передаёт число уже загруженных)
 *   limit=30      размер порции (максимум 50; клиент подбирает под высоту экрана)
 *   q=текст       поиск по названию моба (от 4 символов)
 *   drop=ключ     только мобы с этим дропом (значение normalized из /api/mobs/search)
 *
 * Полный снимок всех мобов лежит в кэше (ApiCache::MOBS), запрос только фильтрует и режет его,
 * в БД не ходит. Снимок сбрасывают и пересобирают команды, меняющие данные (mobs:generate и др.).
 * Порядок стабильный (уровень, id), поэтому размер порции можно менять между запросами.
 */
class MobController extends Controller
{
    private const MAX_LIMIT = 50;
    private const MIN_QUERY = 4;

    public function index(Request $request): JsonResponse
    {
        $limit  = min(max((int) $request->query('limit', self::MAX_LIMIT), 1), self::MAX_LIMIT);
        $offset = max((int) $request->query('offset', 0), 0);
        $q      = mb_strtolower(trim((string) $request->query('q', '')));
        $drop   = trim((string) $request->query('drop', ''));

        $snapshot = ApiCache::remember(ApiCache::MOBS, fn () => $this->build());
        $rows     = $snapshot['mobs'];

        if ($q !== '') {
            $rows = mb_strlen($q) < self::MIN_QUERY
                ? []
                : array_filter($rows, fn (array $m) => str_contains($m['_t'], $q));
        }

        if ($drop !== '') {
            $rows = array_filter($rows, fn (array $m) => in_array($drop, $m['_drops'], true));
        }

        $rows  = array_values($rows);
        $total = count($rows);
        $slice = array_slice($rows, $offset, $limit);

        return response()->json([
            'data'     => array_map(fn (array $m) => $this->publicFields($m), $slice),
            'offset'   => $offset,
            'total'    => $total,
            'has_more' => $slice !== [] && $offset + count($slice) < $total,
            'updated'  => $snapshot['updated'],
        ]);
    }

    /** Пересобрать снимок и положить в кэш (вызывает mobs:generate). */
    public function refreshSnapshot(): array
    {
        return ApiCache::put(ApiCache::MOBS, $this->build());
    }

    /**
     * Полный снимок: все мобы со статусом ok, дроп и служебные поля для фильтра
     * (_t — название в нижнем регистре, _drops — ключи дропа). Служебные поля клиенту не отдаются.
     */
    private function build(): array
    {
        $mobs = Mob::where('status', 'ok')
            ->with(['locationRef.city', 'dropAssets', 'dropItems'])
            ->orderBy('level')
            ->orderBy('id')
            ->get();

        return [
            'mobs'    => $mobs->map(fn (Mob $mob) => $this->present($mob))->all(),
            'updated' => $mobs->max('updated_at')?->format('Y-m-d H:i:s'),
        ];
    }

    private function present(Mob $mob): array
    {
        $drop = fn ($d) => [
            'title' => $d->title,
            'norm'  => MobDropIndex::keyFor($d),
        ];

        $assets = $mob->dropAssets->map($drop)->values()->all();
        $items  = $mob->dropItems->map($drop)->values()->all();

        return [
            'id'       => $mob->id,
            'level'    => $mob->level,
            'title'    => $mob->title,
            'city'     => $mob->city_name,
            'location' => $mob->location_name,
            'exp'      => $mob->exp,
            'gold'     => $mob->gold,
            'assets'   => $assets,
            'items'    => $items,
            '_t'       => mb_strtolower((string) $mob->title),
            '_drops'   => array_column(array_merge($assets, $items), 'norm'),
        ];
    }

    private function publicFields(array $mob): array
    {
        unset($mob['_t'], $mob['_drops']);

        return $mob;
    }
}
