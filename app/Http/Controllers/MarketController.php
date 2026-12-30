<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\Item;
use App\Models\Listing;
use App\Models\PriceReference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class MarketController extends Controller
{
    // Порядок и иконки вкладок
    private const TAB_CONFIG = [
        // Экипировка
        'оружие'      => ['label' => 'Оружие',      'icon' => '⚔️'],
        'доспех'      => ['label' => 'Доспехи',     'icon' => '🛡'],
        'шлем'        => ['label' => 'Шлемы',       'icon' => '⛑'],
        'перчатки'    => ['label' => 'Перчатки',    'icon' => '🥊'],
        'сапоги'      => ['label' => 'Сапоги',      'icon' => '🥾'],
        'кольцо'      => ['label' => 'Кольца',      'icon' => '💍'],
        'колье'       => ['label' => 'Колье',       'icon' => '📿'],
        'аксессуар'   => ['label' => 'Аксессуары',  'icon' => '🌂'],
        'талисман'    => ['label' => 'Талисманы',   'icon' => '🔮'],
        'реликвия'    => ['label' => 'Реликвии',    'icon' => '🏺'],
        'инструмент'  => ['label' => 'Инструменты', 'icon' => '🔧'],
        'щит'         => ['label' => 'Щиты',        'icon' => '🛡'],
        // Расходники
        'зелье'       => ['label' => 'Зелья',       'icon' => '🧪'],
        'свиток'      => ['label' => 'Свитки',      'icon' => '📜'],
        'еда'         => ['label' => 'Еда',         'icon' => '🍖'],
        'талант'      => ['label' => 'Таланты',     'icon' => '✨'],
        'книга'       => ['label' => 'Книги',       'icon' => '📗'],
        'рецепт'      => ['label' => 'Рецепты',     'icon' => '📄'],
        'чертеж'      => ['label' => 'Чертежи',     'icon' => '📐'],
        'материал'    => ['label' => 'Материалы',   'icon' => '🪨'],
        'контейнер'   => ['label' => 'Контейнеры',  'icon' => '📦'],
        'внешний вид' => ['label' => 'Внешний вид', 'icon' => '🎨'],
        'валюта'      => ['label' => 'Валюта',      'icon' => '💰'],
        'премиум'     => ['label' => 'Премиум',     'icon' => '👑'],
        'документ'    => ['label' => 'Документы',   'icon' => '📋'],
        'ивент'       => ['label' => 'Ивент',       'icon' => '🎉'],
        'квест'       => ['label' => 'Квест',       'icon' => '📍'],
        'прочее'      => ['label' => 'Прочее',      'icon' => '🔹'],
    ];

    /**
     * GET /api/market
     *
     * Параметры:
     *   ?format=json|html          — формат ответа (default: json)
     *   ?currency=gold|cookie      — фильтр по валюте (default: все)
     *   ?asset_id=1,2,3            — фильтр по ID расходников
     *   ?item_id=1,2,3             — фильтр по ID экипировки
     *   ?type=зелье                — фильтр по типу (для json)
     *   ?tab=зелье                 — активная вкладка (для html)
     *   ?days=30                   — за сколько дней (default: 30)
     *   ?limit=50&offset=0         — постраничная выдача (максимум 50 за запрос)
     *
     * meta.total — всего товаров по запросу (не в текущей порции), meta.has_more — есть ли следующая.
     * Данные без фильтров asset_id/item_id берутся из кэша снимка рынка (обновляет market:generate, не дольше 10 минут при пересчёте по запросу).
     */
    public function index(Request $request): JsonResponse|Response
    {
        $format     = $request->string('format', 'json')->value();
        $currency   = $request->string('currency')->value() ?: null;
        $days       = $request->integer('days', config('parser.output.days', 3));
        $typeFilter = $request->string('type')->value() ?: null;

        $assetIds = $this->parseIdList($request->string('asset_id')->value());
        $itemIds  = $this->parseIdList($request->string('item_id')->value());

        $limit  = min(max($request->integer('limit', self::ROWS_MAX_LIMIT), 1), self::ROWS_MAX_LIMIT);
        $offset = max($request->integer('offset', 0), 0);

        // Расчёт цен дорогой, а постраничные запросы идут подряд, поэтому результат кэшируется.
        $data = ($assetIds === null && $itemIds === null)
            ? $this->cachedSnapshot($currency, $days)['data']
            : Cache::remember(
                $this->queryKey($currency, $assetIds, $itemIds, $days),
                self::CACHE_QUERY_SECONDS,
                fn () => $this->buildMarketData($currency, $assetIds, $itemIds, $days)
            );

        if ($format === 'html') {
            $activeTab = $request->string('tab')->value() ?: null;
            return response($this->renderHtml(array_slice($data, $offset, $limit), $currency, $days, $activeTab))
                ->header('Content-Type', 'text/html; charset=utf-8');
        }

        if ($typeFilter) {
            $data = array_values(array_filter($data, fn($row) => $row['type'] === $typeFilter));
        }

        $total = count($data);
        $slice = array_slice($data, $offset, $limit);

        return response()->json([
            'meta' => [
                'days'      => $days,
                'currency'  => $currency ?? 'all',
                'total'     => $total,
                'offset'    => $offset,
                'limit'     => $limit,
                'has_more'  => $slice !== [] && $offset + count($slice) < $total,
                'generated' => now()->toIso8601String(),
            ],
            'data' => $slice,
        ]);
    }

    // =========================================================================
    // Построение данных
    // =========================================================================

    private function buildMarketData(
        ?string $currency,
        ?array  $assetIds,
        ?array  $itemIds,
        int     $days
    ): array {
        $since = now()->subDays($days);

        // Если задан фильтр только по одному типу (asset_id без item_id или наоборот),
        // второй тип в ответ не входит
        $skipAssets = $itemIds !== null && $assetIds === null;
        $skipItems  = $assetIds !== null && $itemIds === null;

        $none = fn () => collect();

        $buyPricesAsset  = $skipAssets ? $none() : $this->getAggregatePrices('buy',  'asset_id', $currency, $assetIds, $since);
        $sellPricesAsset = $skipAssets ? $none() : $this->getAggregatePrices('sell', 'asset_id', $currency, $assetIds, $since);
        $buyPricesItem   = $skipItems  ? $none() : $this->getAggregatePrices('buy',  'item_id',  $currency, $itemIds,  $since);
        $sellPricesItem  = $skipItems  ? $none() : $this->getAggregatePrices('sell', 'item_id',  $currency, $itemIds,  $since);

        $allAssetIds = $buyPricesAsset->keys()->merge($sellPricesAsset->keys())->unique()->values();
        $allItemIds  = $buyPricesItem->keys()->merge($sellPricesItem->keys())->unique()->values();

        // Справочные цены
        // config: 'manual_only' — только подтверждённые админом, 'all' — все
        $refMode = config('parser.price_ref.display_mode', 'manual_only');

        $refQueryAsset = PriceReference::whereIn('asset_id', $allAssetIds);
        $refQueryItem  = PriceReference::whereIn('item_id', $allItemIds);

        if ($refMode === 'manual_only') {
            $refQueryAsset->where('is_manual', true);
            $refQueryItem->where('is_manual', true);
        }

        $refsByAsset = $refQueryAsset->get()->keyBy('asset_id');
        $refsByItem  = $refQueryItem->get()->keyBy('item_id');

        $result = [];

        foreach ($allAssetIds as $assetId) {
            $asset = Asset::find($assetId);
            if (!$asset) continue;

            $ref = $refsByAsset->get($assetId);

            $row = [
                'asset_id'     => $asset->id,
                'item_id'      => null,
                'product_name' => $asset->title,
                'description'  => $asset->description,
                'grade'        => $asset->grade,
                'type'         => $asset->type,
                'currency'     => $currency ?? 'gold',
                'buy'          => null,
                'sell'         => null,
                'ref_buy_avg'  => $ref?->buy_avg,
                'ref_sell_avg' => $ref?->sell_avg,
            ];

            if ($buyPricesAsset->has($assetId)) {
                $row['buy'] = $this->getBestListing('asset_id', $assetId, 'buy', $currency, $buyPricesAsset[$assetId], $since);
            }
            if ($sellPricesAsset->has($assetId)) {
                $row['sell'] = $this->getBestListing('asset_id', $assetId, 'sell', $currency, $sellPricesAsset[$assetId], $since);
            }

            $result[] = $row;
        }

        foreach ($allItemIds as $itemId) {
            $item = Item::find($itemId);
            if (!$item) continue;

            $ref = $refsByItem->get($itemId);

            $row = [
                'asset_id'     => null,
                'item_id'      => $item->id,
                'product_name' => $item->title,
                'description'  => $item->description,
                'grade'        => $item->grade,
                'type'         => $item->type,
                'currency'     => $currency ?? 'gold',
                'buy'          => null,
                'sell'         => null,
                'ref_buy_avg'  => $ref?->buy_avg,
                'ref_sell_avg' => $ref?->sell_avg,
            ];

            if ($buyPricesItem->has($itemId)) {
                $row['buy'] = $this->getBestListing('item_id', $itemId, 'buy', $currency, $buyPricesItem[$itemId], $since);
            }
            if ($sellPricesItem->has($itemId)) {
                $row['sell'] = $this->getBestListing('item_id', $itemId, 'sell', $currency, $sellPricesItem[$itemId], $since);
            }

            $result[] = $row;
        }

        usort($result, fn($a, $b) => strcmp($a['product_name'] ?? '', $b['product_name'] ?? ''));

        return $result;
    }

    private function getAggregatePrices(
        string  $type,
        string  $column,
        ?string $currency,
        ?array  $ids,
        \Carbon\CarbonInterface $since
    ): \Illuminate\Support\Collection {
        $aggregate = $type === 'buy' ? 'MAX' : 'MIN';

        $query = DB::table('listings')
            ->whereNotNull($column)
            ->where('type', $type)
            ->where('status', '!=', 'invalid')
            ->whereNotNull('price')
            ->where('posted_at', '>=', $since)
            ->select([$column, DB::raw("{$aggregate}(price) as best_price")])
            ->groupBy($column);

        if ($currency) $query->where('currency', $currency);
        if ($ids)      $query->whereIn($column, $ids);

        return $query->pluck('best_price', $column);
    }

    private function getBestListing(
        string  $column,
        int     $id,
        string  $type,
        ?string $currency,
        int     $price,
        \Carbon\Carbon $since
    ): ?array {
        $query = Listing::with(['tgUser', 'tgMessage'])
            ->where($column, $id)
            ->where('type', $type)
            ->where('price', $price)
            ->where('status', '!=', 'invalid')
            ->where('posted_at', '>=', $since);

        if ($currency) $query->where('currency', $currency);

        $listing = $query->orderByDesc('posted_at')->first();
        if (!$listing) return null;

        $user        = $listing->tgUser;
        $message     = $listing->tgMessage;
        $userDisplay = $user?->display_name ?? $user?->username ?? 'Неизвестен';
        $userLink    = $user?->username ? 'https://t.me/' . $user->username : null;

        return [
            'price'        => $price,
            'currency'     => $listing->currency,
            'posted_at'    => $listing->posted_at?->toIso8601String(),
            'tg_link'      => $message?->tg_link,
            'user_display' => $userDisplay,
            'user_tg_link' => $userLink,
            'status'       => $listing->status,
        ];
    }

    // =========================================================================
    // HTML рендер с вкладками
    // =========================================================================

    private function renderHtml(array $data, ?string $currency, int $days, ?string $activeTab): string
    {
        $grouped = [];
        foreach ($data as $row) {
            $type = $row['type'] ?? 'прочее';
            $grouped[$type][] = $row;
        }

        if (empty($grouped)) {
            return $this->renderEmpty($days);
        }

        $availableTabs = array_keys($grouped);

        // Первая вкладка по порядку TAB_CONFIG
        $defaultTab = null;
        foreach (self::TAB_CONFIG as $type => $_) {
            if (in_array($type, $availableTabs)) {
                $defaultTab = $type;
                break;
            }
        }
        $defaultTab ??= $availableTabs[0];

        // Строим кнопки вкладок
        $tabsHtml = '';
        foreach (self::TAB_CONFIG as $type => $config) {
            if (!in_array($type, $availableTabs)) continue;

            $count    = count($grouped[$type]);
            $tabId = 'tab-' . md5($type);
            $tabsHtml .= "<button class=\"tab\" data-tab=\"{$tabId}\" onclick=\"switchTab('{$tabId}')\">"
                . "{$config['icon']} {$config['label']}"
                . " <span class=\"count\">{$count}</span>"
                . "</button>";
        }

        // Строим таблицы для каждой вкладки
        $tablesHtml = '';
        foreach (self::TAB_CONFIG as $type => $config) {
            if (!in_array($type, $availableTabs)) continue;

            $tabId = 'tab-' . md5($type);
            $rows  = '';

            foreach ($grouped[$type] as $item) {
                $desc     = !empty($item['description']) ? ' title="' . e(strip_tags($item['description'])) . '"' : '';
                $name     = "<span{$desc}>" . e($item['product_name']) . "</span>";
                $idAttr   = $item['asset_id'] ? 'asset_id' : 'item_id';
                $idVal    = $item['asset_id'] ?: $item['item_id'];
                $buyCell  = $this->formatPriceCell($item['buy'],  $idAttr, $idVal, 'buy',  $item['ref_buy_avg'] ?? null);
                $sellCell = $this->formatPriceCell($item['sell'], $idAttr, $idVal, 'sell', $item['ref_sell_avg'] ?? null);
                $rows    .= "<tr><td>{$name}</td>{$buyCell}{$sellCell}</tr>\n";
            }

            $tablesHtml .= "<div class=\"tab-content\" id=\"{$tabId}\">"
                . "<table><thead><tr>"
                . "<th>{$config['icon']} {$config['label']}</th>"
                . "<th>📈 Макс. цена покупки</th>"
                . "<th>📉 Мин. цена продажи</th>"
                . "</tr></thead><tbody>{$rows}</tbody></table>"
                . "</div>";
        }

        $defaultTabId   = 'tab-' . md5($defaultTab);
        $currencyLabel  = match ($currency) {
            'gold'   => '💰 Золото',
            'cookie' => '🍪 Печеньки',
            default  => 'Все валюты',
        };
        $now = now()->format('d.m.Y H:i');

        return <<<HTML
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Рынок — Epsilion War</title>
    <link rel="stylesheet" href="/css/epsilon.css">
</head>
<body>
    <nav class="site-nav">
        <a href="/market.html" class="active">🏪 Рынок</a>
        <a href="/mobs.html">⚔ Бестиарий</a>
        <a href="/craft.html">🔨 Крафт</a>
    </nav>

    <div class="page-header">
        <h1>🏪 Рынок Epsilion War</h1>
        <div class="meta">
            Данные за последние {$days} дней &nbsp;|&nbsp; {$currencyLabel} &nbsp;|&nbsp; Обновлено: {$now}
        </div>
    </div>

    <div class="tabs">{$tabsHtml}</div>

    {$tablesHtml}

    <script>
        function switchTab(tabId) {
            document.querySelectorAll('.tab-content').forEach(el => el.classList.remove('active'));
            document.querySelectorAll('.tab').forEach(el => el.classList.remove('active'));
            document.getElementById(tabId).classList.add('active');
            document.querySelector('[data-tab="' + tabId + '"]').classList.add('active');
            localStorage.setItem('market_tab', tabId);
        }

        const saved = localStorage.getItem('market_tab');
        const target = saved && document.getElementById(saved) ? saved : '{$defaultTabId}';
        switchTab(target);

        // --- Offers dropdown ---
        let activeDropdown = null;

        document.addEventListener('click', function(e) {
            const cell = e.target.closest('.price-cell');

            // Клик по ссылке внутри — не перехватываем
            if (e.target.closest('a')) return;

            // Закрываем текущий dropdown
            if (activeDropdown) {
                activeDropdown.remove();
                const wasCell = activeDropdown._parentCell;
                activeDropdown = null;
                // Повторный клик на ту же ячейку — просто закрыть
                if (wasCell === cell) return;
            }

            if (!cell) return;

            const idAttr = cell.dataset.idAttr;
            const idVal  = cell.dataset.idVal;
            const type   = cell.dataset.type;
            if (!idAttr || !idVal) return;

            // Показываем лоадер
            const dd = document.createElement('div');
            dd.className = 'offers-dropdown';
            dd.innerHTML = '<div class="offers-loading">Загрузка...</div>';
            dd._parentCell = cell;
            cell.style.position = 'relative';
            cell.appendChild(dd);
            activeDropdown = dd;

            const params = new URLSearchParams({ [idAttr]: idVal, type: type });
            fetch('/api/market/offers?' + params)
                .then(r => r.json())
                .then(json => {
                    if (dd !== activeDropdown) return;

                    const offers = json.data || [];
                    const rest = offers.slice(1);

                    if (!rest.length) {
                        dd.innerHTML = '<div class="offers-empty">Других предложений нет</div>';
                        setTimeout(() => {
                            if (dd === activeDropdown) {
                                dd.remove();
                                activeDropdown = null;
                            }
                        }, 1500);
                        return;
                    }

                    dd.innerHTML = rest.map(o => {
                        const sym   = o.currency === 'cookie' ? '🍪' : '💰';
                        const price = Number(o.price).toLocaleString('ru-RU');
                        const cls   = o.status === 'suspicious' ? ' suspicious' : '';
                        const user  = o.user_tg_link
                            ? '<a href="' + esc(o.user_tg_link) + '" target="_blank">' + esc(o.user_display) + '</a>'
                            : esc(o.user_display);
                        const date  = o.tg_link
                            ? '<a href="' + esc(o.tg_link) + '" target="_blank">' + esc(o.posted_at) + '</a>'
                            : esc(o.posted_at || '');
                        return '<div class="offer-row">'
                            + '<span class="price' + cls + '">' + price + ' ' + sym + '</span> '
                            + '<span class="user">' + user + '</span> '
                            + '<span class="date">' + date + '</span>'
                            + '</div>';
                    }).join('');
                })
                .catch(() => {
                    if (dd === activeDropdown) {
                        dd.innerHTML = '<div class="offers-empty">Ошибка загрузки</div>';
                    }
                });
        });

        function esc(s) {
            return String(s||'').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
        }

        fetch('/api/market/ping', { method: 'POST', headers: { 'X-CSRF-TOKEN': '' } });
    </script>
</body>
</html>
HTML;
    }

    private function renderEmpty(int $days): string
    {
        return <<<HTML
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Рынок — Epsilion War</title>
    <link rel="stylesheet" href="/css/epsilon.css">
</head>
<body>
    <nav class="site-nav">
        <a href="/market.html" class="active">🏪 Рынок</a>
        <a href="/mobs.html">⚔ Бестиарий</a>
        <a href="/craft.html">🔨 Крафт</a>
    </nav>
    <div class="page-header">
        <h1>🏪 Рынок Epsilion War</h1>
        <p class="meta" style="margin-top:16px">Нет данных за последние {$days} дней.</p>
    </div>
</body>
</html>
HTML;
    }

    private function formatPriceCell(?array $data, string $idAttr = '', int $idVal = 0, string $listingType = '', ?int $refAvg = null): string
    {
        if (!$data) {
            // Даже без актуального листинга показываем ref-цену
            if ($refAvg) {
                $refFormatted = number_format($refAvg, 0, '.', ' ');
                return "<td class=\"no-data\"><span class=\"ref-price\" title=\"Средняя по рынку\">~{$refFormatted} 💰</span></td>";
            }
            return '<td class="no-data">—</td>';
        }

        $currencySymbol = $data['currency'] === 'cookie' ? '🍪' : '💰';
        $price          = number_format($data['price'], 0, '.', ' ');
        $statusAttr     = $data['status'] === 'suspicious'
            ? ' class="suspicious" title="Подозрительная цена"'
            : '';

        $userHtml = $data['user_tg_link']
            ? '<a href="' . e($data['user_tg_link']) . '" target="_blank">' . e($data['user_display']) . '</a>'
            : '<span>' . e($data['user_display'] ?? '') . '</span>';

        $dateFormatted = $data['posted_at']
            ? date('d.m.Y H:i', strtotime($data['posted_at']))
            : '';

        $dateHtml = $data['tg_link']
            ? '<a href="' . e($data['tg_link']) . '" target="_blank">' . $dateFormatted . '</a>'
            : '<span>' . $dateFormatted . '</span>';

        $dataAttrs = "data-id-attr=\"{$idAttr}\" data-id-val=\"{$idVal}\" data-type=\"{$listingType}\"";

        $refHtml = '';
        if ($refAvg) {
            $refFormatted = number_format($refAvg, 0, '.', ' ');
            $refHtml = "<br><span class=\"ref-price\" title=\"Средняя по рынку\">~{$refFormatted} 💰</span>";
        }

        return "<td class=\"price-cell\" {$dataAttrs}>
            <span class=\"price\"{$statusAttr}>{$price} {$currencySymbol}</span>{$refHtml}<br>
            <span class=\"user\">{$userHtml}</span><br>
            <span class=\"date\">{$dateHtml}</span>
        </td>";
    }

    /**
     * GET /api/market/offers
     *
     * Параметры:
     *   ?asset_id=5 или ?item_id=5   — ID товара
     *   ?type=sell|buy                — тип (sell/buy)
     *   ?currency=gold|cookie         — валюта (опционально)
     *   ?days=30                      — за сколько дней
     */
    public function offers(Request $request): JsonResponse
    {
        $assetId  = $request->integer('asset_id') ?: null;
        $itemId   = $request->integer('item_id') ?: null;
        $type     = $request->string('type', 'sell')->value();
        $currency = $request->string('currency')->value() ?: null;
        $days     = $request->integer('days', config('parser.output.days', 3));
        $limit    = (int) config('parser.output.offers_limit', 5);

        if (!$assetId && !$itemId) {
            return response()->json(['data' => []]);
        }

        $column = $assetId ? 'asset_id' : 'item_id';
        $id     = $assetId ?: $itemId;
        $since  = now()->subDays($days);
        $order  = $type === 'buy' ? 'desc' : 'asc';

        $query = Listing::with(['tgUser', 'tgMessage'])
            ->where($column, $id)
            ->where('type', $type)
            ->where('status', '!=', 'invalid')
            ->whereNotNull('price')
            ->where('posted_at', '>=', $since);

        if ($currency) {
            $query->where('currency', $currency);
        }

        // Берём с запасом, потом дедуплицируем по юзеру
        $listings = $query->orderBy('price', $order)
            ->orderByDesc('posted_at')
            ->limit($limit * 3)
            ->get();

        // Оставляем лучшее предложение от каждого уникального юзера
        $seenUsers = [];
        $unique    = $listings->filter(function (Listing $listing) use (&$seenUsers) {
            $userId = $listing->tg_user_id ?? spl_object_id($listing);
            if (in_array($userId, $seenUsers)) {
                return false;
            }
            $seenUsers[] = $userId;
            return true;
        })->take($limit);

        $data = $unique->values()->map(function (Listing $listing) {
            $user    = $listing->tgUser;
            $message = $listing->tgMessage;

            return [
                'price'        => $listing->price,
                'currency'     => $listing->currency,
                'posted_at'    => $listing->posted_at?->format('d.m H:i'),
                'tg_link'      => $message?->tg_link,
                'user_display' => $user?->display_name ?? $user?->username ?? '—',
                'user_tg_link' => $user?->username ? 'https://t.me/' . $user->username : null,
                'status'       => $listing->status,
            ];
        });

        return response()->json(['data' => $data]);
    }

    // =========================================================================
    // Порционная выдача для market.html (страница без данных)
    // =========================================================================

    private const ROWS_MAX_LIMIT = 50;
    private const CACHE_ON_DEMAND_SECONDS = 600;
    private const CACHE_QUERY_SECONDS = 120;

    /**
     * GET /api/market/rows
     *
     * Параметры:
     *   ?tab=зелье       — вкладка (тип товара); пусто или неизвестная — первая доступная
     *   ?offset=0         — сколько строк пропустить
     *   ?limit=30         — размер порции (максимум 50)
     *
     *   ?currency=gold|cookie, ?days=7 — только для уже прогретых снимков: php artisan market:generate --days=7 --currency=gold.
     *                     Если такого снимка нет, выдаётся снимок по умолчанию (config parser.output.days, все валюты);
     *                     точные значения видны в meta. Так произвольные параметры не заставят сервер считать цены.
     *
     * В ответе data — готовые строки <tr> (экранированные на сервере).
     */
    public function rows(Request $request): JsonResponse
    {
        [$currency, $days] = $this->resolveWarmedParams($request);
        $limit  = min(max($request->integer('limit', self::ROWS_MAX_LIMIT), 1), self::ROWS_MAX_LIMIT);
        $offset = max($request->integer('offset', 0), 0);

        $snapshot = $this->cachedSnapshot($currency, $days);

        $grouped = [];
        foreach ($snapshot['data'] as $row) {
            $type = $row['type'] ?? 'прочее';
            if (!isset(self::TAB_CONFIG[$type])) {
                $type = 'прочее';
            }
            $grouped[$type][] = $row;
        }

        $tabs = [];
        foreach (self::TAB_CONFIG as $type => $cfg) {
            if (isset($grouped[$type])) {
                $tabs[] = ['key' => $type, 'label' => $cfg['label'], 'icon' => $cfg['icon'], 'total' => count($grouped[$type])];
            }
        }

        $keys = array_column($tabs, 'key');
        $tab  = (string) $request->query('tab', '');
        if (!in_array($tab, $keys, true)) {
            $tab = $keys[0] ?? '';
        }

        $list  = $grouped[$tab] ?? [];
        $slice = array_slice($list, $offset, $limit);

        return response()->json([
            'data'     => array_map(fn (array $item) => $this->renderRowHtml($item), $slice),
            'tab'      => $tab,
            'tabs'     => $tabs,
            'offset'   => $offset,
            'total'    => count($list),
            'has_more' => $slice !== [] && $offset + count($slice) < count($list),
            'meta'     => ['days' => $days, 'currency' => $currency ?? 'all', 'generated' => $snapshot['generated_at']],
        ]);
    }

    /**
     * Параметры снимка для /api/market/rows: запрошенные currency/days — только если такой снимок уже в кэше
     * (прогрет market:generate --days=... --currency=...), иначе значения по умолчанию.
     *
     * @return array{0: ?string, 1: int}
     */
    private function resolveWarmedParams(Request $request): array
    {
        $defaultDays = (int) config('parser.output.days', 3);

        $currency = $request->string('currency')->value();
        $currency = in_array($currency, ['gold', 'cookie'], true) ? $currency : null;
        $days     = $request->integer('days', $defaultDays);

        $isDefault = $currency === null && $days === $defaultDays;

        if (!$isDefault && Cache::has($this->snapshotKey($currency, $days))) {
            return [$currency, $days];
        }

        return [null, $defaultDays];
    }

    /** Пересчитать снимок рынка и положить в кэш на сутки (вызывает market:generate). */
    public function refreshSnapshot(?string $currency, int $days): array
    {
        $snapshot = $this->makeSnapshot($currency, $days);
        Cache::put($this->snapshotKey($currency, $days), $snapshot, now()->addDay());

        return $snapshot;
    }

    private function cachedSnapshot(?string $currency, int $days): array
    {
        return Cache::remember(
            $this->snapshotKey($currency, $days),
            self::CACHE_ON_DEMAND_SECONDS,
            fn () => $this->makeSnapshot($currency, $days)
        );
    }

    private function queryKey(?string $currency, ?array $assetIds, ?array $itemIds, int $days): string
    {
        return 'market_query:' . md5(json_encode([$currency, $assetIds, $itemIds, $days]));
    }

    private function snapshotKey(?string $currency, int $days): string
    {
        return 'market_snapshot:' . ($currency ?? 'all') . ':' . $days;
    }

    private function makeSnapshot(?string $currency, int $days): array
    {
        return [
            'data'         => $this->buildMarketData($currency, null, null, $days),
            'generated_at' => now()->format('d.m.Y H:i'),
        ];
    }

    private function renderRowHtml(array $item): string
    {
        $desc     = !empty($item['description']) ? ' title="' . e(strip_tags($item['description'])) . '"' : '';
        $name     = "<span{$desc}>" . e($item['product_name']) . '</span>';
        $idAttr   = $item['asset_id'] ? 'asset_id' : 'item_id';
        $idVal    = $item['asset_id'] ?: $item['item_id'];
        $buyCell  = $this->formatPriceCell($item['buy'],  $idAttr, $idVal, 'buy',  $item['ref_buy_avg'] ?? null);
        $sellCell = $this->formatPriceCell($item['sell'], $idAttr, $idVal, 'sell', $item['ref_sell_avg'] ?? null);

        return "<tr><td>{$name}</td>{$buyCell}{$sellCell}</tr>";
    }

    // =========================================================================
    // Хелперы
    // =========================================================================

    private function parseIdList(string $value): ?array
    {
        if (blank($value)) return null;

        $ids = array_filter(array_map('intval', explode(',', $value)));

        return empty($ids) ? null : array_values($ids);
    }
}
