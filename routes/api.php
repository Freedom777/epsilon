<?php

use App\Http\Controllers\CraftController;
use App\Http\Controllers\MarketController;
use App\Http\Controllers\MobController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Доступные эндпоинты:
|
| GET /api/market
|   Параметры:
|     format=json|html      Формат ответа (по умолчанию: json)
|     currency=gold|cookie  Фильтр по валюте (по умолчанию: все)
|     product_id=1,2,3      Фильтр по ID товаров через запятую
|     days=30               За сколько дней (по умолчанию: 30)
|     limit=50&offset=0     Постраничная выдача (максимум 50 за запрос);
|                           meta.total — всего по запросу, meta.has_more — есть ли следующая порция
|
| Примеры:
|   /api/market
|   /api/market?currency=gold&format=html
|   /api/market?product_id=5,12,33&currency=cookie
|   /api/market?format=html&days=7
|
*/

// Полный JSON рынка (публичное API): тяжёлый запрос, поэтому лимит жёстче
Route::middleware('throttle:20,1')->get('/market', [MarketController::class, 'index']);

// Рынок порциями (market.html без данных): вкладки по типу, offset/limit, готовые строки таблицы
Route::middleware('throttle:60,1')->get('/market/rows', [MarketController::class, 'rows']);

Route::withoutMiddleware(ValidateCsrfToken::class)
    ->post('/market/ping', function () {
        Log::channel('market')->info('view', [
            'ip'    => request()->ip(),
            'agent' => request()->userAgent(),
        ]);
        return response()->noContent();
    });

Route::withoutMiddleware(ValidateCsrfToken::class)
    ->post('/mobs/ping', function () {
        Log::channel('mobs')->info('view', [
            'ip'    => request()->ip(),
            'agent' => request()->userAgent(),
        ]);
        return response()->noContent();
    });

Route::withoutMiddleware(ValidateCsrfToken::class)
    ->post('/craft/ping', function () {
        Log::channel('craft')->info('view', [
            'ip'    => request()->ip(),
            'agent' => request()->userAgent(),
        ]);
        return response()->noContent();
    });


// Бестиарий порциями (mobs.html без данных, всё подгружается отсюда); лимит — 60 запросов в минуту с IP
Route::middleware('throttle:60,1')->get('/mobs', [MobController::class, 'index']);

// Крафт порциями (craft.html без данных): вкладки по грейду, поиск, offset/limit
Route::middleware('throttle:60,1')->get('/craft', [CraftController::class, 'index']);

Route::middleware('throttle:60,1')->get('/mobs/search', function () {
    $q = request()->string('q')->trim()->lower()->toString();

    if (mb_strlen($q) < 4) {
        return response()->json([]);
    }

    $results = \App\Models\MobDropIndex::whereRaw('LOWER(normalized) LIKE ?', ["%{$q}%"])
        ->selectRaw('drop_text, normalized, COUNT(DISTINCT mob_id) as mob_count')
        ->groupBy('drop_text', 'normalized')
        ->orderByDesc('mob_count')
        ->limit(20)
        ->get();

    return response()->json($results);
});

// Выдача N лучших предложений на странице рынка
Route::middleware('throttle:60,1')->get('market/offers', [MarketController::class, 'offers']);
