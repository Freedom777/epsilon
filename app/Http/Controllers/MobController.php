<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\Item;
use App\Models\Mob;
use App\Models\MobDropIndex;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Данные бестиария порциями: страница mobs.html не содержит данных, а подгружает их отсюда.
 *
 * GET /api/mobs
 *   page=1        номер страницы
 *   per_page=50   размер страницы (максимум 50)
 *   q=текст       поиск по названию моба (от 4 символов)
 *   drop=ключ     только мобы с этим дропом (значение normalized из /api/mobs/search)
 */
class MobController extends Controller
{
    private const PER_PAGE = 50;
    private const MIN_QUERY = 4;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->query('per_page', self::PER_PAGE), 1), self::PER_PAGE);
        $q       = mb_strtolower(trim((string) $request->query('q', '')));
        $drop    = trim((string) $request->query('drop', ''));

        $query = Mob::where('status', 'ok')
            ->with(['locationRef.city', 'dropAssets', 'dropItems'])
            ->orderBy('level')
            ->orderBy('id');

        if ($q !== '') {
            if (mb_strlen($q) < self::MIN_QUERY) {
                return $this->response(collect(), 1, 1, 0);
            }

            $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
            $query->whereRaw('LOWER(title) LIKE ?', ["%{$like}%"]);
        }

        if ($drop !== '') {
            $query->whereIn('id', MobDropIndex::where('normalized', $drop)->select('mob_id'));
        }

        $page = $query->paginate($perPage);

        return $this->response(
            $page->getCollection()->map(fn (Mob $mob) => $this->present($mob)),
            $page->currentPage(),
            $page->lastPage(),
            $page->total()
        );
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

    private function response($data, int $page, int $lastPage, int $total): JsonResponse
    {
        return response()->json([
            'data'      => $data->values(),
            'page'      => $page,
            'last_page' => $lastPage,
            'total'     => $total,
            'updated'   => Mob::where('status', 'ok')->max('updated_at'),
        ]);
    }
}
