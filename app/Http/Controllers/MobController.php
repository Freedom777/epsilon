<?php

namespace App\Http\Controllers;

use App\Models\Mob;
use App\Models\MobDropIndex;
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

        $query = Mob::where('status', 'ok');

        if ($q !== '') {
            if (mb_strlen($q) < self::MIN_QUERY) {
                return $this->response(collect(), $offset, 0);
            }

            $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
            $query->whereRaw('LOWER(title) LIKE ?', ["%{$like}%"]);
        }

        if ($drop !== '') {
            $query->whereIn('id', MobDropIndex::where('normalized', $drop)->select('mob_id'));
        }

        $total = (clone $query)->count();

        $mobs = $query
            ->with(['locationRef.city', 'dropAssets', 'dropItems'])
            ->orderBy('level')
            ->orderBy('id')
            ->offset($offset)
            ->limit($limit)
            ->get();

        return $this->response($mobs->map(fn (Mob $mob) => $this->present($mob)), $offset, $total);
    }

    private function present(Mob $mob): array
    {
        $drop = fn ($d) => [
            'title' => $d->title,
            'norm'  => MobDropIndex::keyFor($d),
        ];

        return [
            'id'       => $mob->id,
            'level'    => $mob->level,
            'title'    => $mob->title,
            'city'     => $mob->city_name,
            'location' => $mob->location_name,
            'exp'      => $mob->exp,
            'gold'     => $mob->gold,
            'assets'   => $mob->dropAssets->map($drop)->values(),
            'items'    => $mob->dropItems->map($drop)->values(),
        ];
    }

    private function response($data, int $offset, int $total): JsonResponse
    {
        $data = $data->values();

        return response()->json([
            'data'     => $data,
            'offset'   => $offset,
            'total'    => $total,
            'has_more' => $data->isNotEmpty() && $offset + $data->count() < $total,
            'updated'  => Mob::where('status', 'ok')->max('updated_at'),
        ]);
    }
}
