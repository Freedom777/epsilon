<?php

namespace App\Console\Commands;

use App\Http\Controllers\MarketController;
use App\Models\Listing;
use App\Models\ProductPending;
use Illuminate\Console\Command;

class GenerateMarketHtml extends Command
{
    protected $signature   = 'market:generate
                                {--currency= : Фильтр по валюте (gold|cookie)}
                                {--days=     : За сколько дней}
                                {--force     : Если установлен - генерация будет вне зависимости, есть новые данные или нет}';

    protected $description = 'Пересчитывает снимок рынка (кэш для /api/market/rows) и пишет страницу market.html (оболочка без данных)';

    public function handle(MarketController $controller): int
    {
        $lastGenerated = cache('market_html_generated_at');

        $lastListing = Listing::max('updated_at');
        $lastPending = ProductPending::max('updated_at');
        $lastChange  = max($lastListing, $lastPending);

        if (!$this->option('force') && $lastGenerated && $lastChange <= $lastGenerated) {
            $this->info('Нет новых данных, генерация пропущена.');
            return self::SUCCESS;
        }

        $this->info('Генерация market.html...');

        $currency = $this->option('currency') ?: null;
        if ($currency !== null && !in_array($currency, ['gold', 'cookie'], true)) {
            $this->error('--currency: gold или cookie');
            return self::FAILURE;
        }

        $days = (int) ($this->option('days') ?: config('parser.output.days', 3));

        $snapshot = $controller->refreshSnapshot($currency, $days);
        $this->line(sprintf(
            '  ✓ снимок рынка: %d товаров, период %d дн., валюта: %s',
            count($snapshot['data']), $days, $currency ?? 'все'
        ));

        file_put_contents(public_path('market.html'), $this->htmlTemplate());
        $this->line('  ✓ market.html');

        // Снимок не по умолчанию открывается параметрами в адресе страницы
        $isDefault = $currency === null && $days === (int) config('parser.output.days', 3);
        if (!$isDefault) {
            $query = http_build_query(array_filter(['days' => $days, 'currency' => $currency]));
            $this->line("  → /market.html?{$query}");
        }

        $this->info('Готово.');

        cache(['market_html_generated_at' => now()], 60 * 60 * 24);

        return self::SUCCESS;
    }

    /**
     * Оболочка без данных: вкладки и таблица работают через /api/market/rows.
     * Nowdoc: переменные PHP не подставляются, JS пишется как есть.
     */
    private function htmlTemplate(): string
    {
        return <<<'HTML'
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Рынок — Epsilion War</title>
    <link rel="stylesheet" href="/css/epsilon.css">
    <style>
        /* Шапка (меню, заголовок, вкладки) неподвижна, прокручивается только область таблицы,
           строка заголовков таблицы закреплена внутри неё. */
        html, body { height: 100%; }
        body {
            height: 100vh;
            height: 100dvh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .site-nav, .page-header { flex: 0 0 auto; }
        /* вкладок много: если не помещаются, прокручиваются внутри своего блока, а не съедают весь экран */
        .tabs { flex: 0 0 auto; max-height: 30vh; overflow-y: auto; }
        #scroller {
            flex: 1 1 auto;
            min-height: 0;
            overflow-y: auto;
            overflow-x: auto;
            padding: 0 16px;
        }
        #market-table thead th {
            position: sticky;
            top: 0;
            z-index: 2;
            box-shadow: 0 1px 0 var(--border);
        }
    </style>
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
            Данные за последние <span id="days">…</span> дн. &nbsp;|&nbsp; <span id="currency">…</span> &nbsp;|&nbsp; Обновлено: <span id="updated">…</span>
            &nbsp;|&nbsp; во вкладке: <span id="count">…</span>
        </div>
    </div>

    <div class="tabs" id="tabs"></div>

    <div id="scroller">
        <table id="market-table">
            <thead>
                <tr>
                    <th id="th-name">Товар</th>
                    <th>📈 Макс. цена покупки</th>
                    <th>📉 Мин. цена продажи</th>
                </tr>
            </thead>
            <tbody id="market-body"></tbody>
        </table>
        <div id="no-results">Нет данных</div>
        <div id="load-error" style="display:none;text-align:center;padding:16px"></div>
        <div id="sentinel" style="text-align:center;padding:16px">
            <button id="load-more" style="display:none" onclick="loadMore()">Показать ещё</button>
        </div>
    </div>

    <script>
        const body      = document.getElementById('market-body');
        const tabsEl    = document.getElementById('tabs');
        const noResults = document.getElementById('no-results');
        const loadError = document.getElementById('load-error');
        const moreBtn   = document.getElementById('load-more');
        const sentinel  = document.getElementById('sentinel');
        const scroller  = document.getElementById('scroller');
        const thead     = document.querySelector('#market-table thead');
        const thName    = document.getElementById('th-name');
        const countEl   = document.getElementById('count');
        const updatedEl = document.getElementById('updated');
        const daysEl    = document.getElementById('days');
        const currencyEl = document.getElementById('currency');
        const CURRENCY_LABELS = { all: 'Все валюты', gold: '💰 Золото', cookie: '🍪 Печеньки' };

        // market.html?days=7&currency=gold — передаём в API (сработает, если такой снимок прогрет market:generate --days=7 --currency=gold)
        const pageParams = new URLSearchParams(location.search);
        const autoLoad  = 'IntersectionObserver' in window;

        function storeGet(k) { try { return localStorage.getItem(k) || ''; } catch (e) { return ''; } }
        function storeSet(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }

        // tab — ключ вкладки (тип товара), loaded — сколько строк уже в таблице (= offset следующего запроса)
        const state = { tab: storeGet('market_tab'), loaded: 0, hasMore: false, seq: 0 };

        // Размер порции подбирается под экран: (высота прокручиваемой области − высота заголовка таблицы) / высота строки + запас.
        // Шапка страницы уже вычтена: scroller занимает только оставшееся место.
        // Высота строки — средняя по загруженным (до первой загрузки — оценка). Сервер отдаёт не больше 50 за раз.
        const MIN_LIMIT = 20;
        const MAX_LIMIT = 50;
        let rowHeight = 70;

        function pageSize() {
            const area = Math.max(scroller.clientHeight - thead.offsetHeight, 0);
            const rows = Math.ceil(area / rowHeight) + 5;
            return Math.min(MAX_LIMIT, Math.max(MIN_LIMIT, rows));
        }

        function esc(s) {
            return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
                return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
            });
        }

        function renderTabs(tabs) {
            tabsEl.innerHTML = tabs.map(function (t) {
                const active = t.key === state.tab ? ' active' : '';
                return '<button class="tab' + active + '" data-tab="' + esc(t.key) + '">'
                    + esc(t.icon) + ' ' + esc(t.label) + ' <span class="count">' + t.total + '</span></button>';
            }).join('');
        }

        tabsEl.addEventListener('click', function (e) {
            const btn = e.target.closest('.tab');
            if (!btn || btn.dataset.tab === state.tab) return;
            closeDropdown();
            state.tab = btn.dataset.tab;
            storeSet('market_tab', state.tab);
            scroller.scrollTop = 0;
            load(true);
        });

        function buildUrl(offset, limit) {
            const p = new URLSearchParams({ offset: offset, limit: limit });
            if (state.tab) p.set('tab', state.tab);
            if (pageParams.get('days')) p.set('days', pageParams.get('days'));
            if (pageParams.get('currency')) p.set('currency', pageParams.get('currency'));
            return '/api/market/rows?' + p.toString();
        }

        // reset=true — новый запрос (таблица очищается, смещение 0), false — добавляем следующую порцию
        function load(reset) {
            // Последний запрос побеждает: ответы устаревших запросов игнорируем
            const seq = ++state.seq;
            loadError.style.display = 'none';
            moreBtn.disabled = true;

            const offset = reset ? 0 : state.loaded;

            // Пока идёт новый запрос, подгрузка «хвоста» старого списка заблокирована (иначе она отменит этот запрос)
            if (reset) state.hasMore = false;

            return fetch(buildUrl(offset, pageSize()))
                .then(function (r) {
                    if (r.status === 429) throw new Error('Слишком много запросов, подождите минуту.');
                    if (!r.ok) throw new Error('Не удалось загрузить данные.');
                    return r.json();
                })
                .then(function (d) {
                    if (seq !== state.seq) return null;

                    // сервер мог выбрать другую вкладку (сохранённой уже нет)
                    state.tab = d.tab;

                    if (reset) body.innerHTML = '';
                    body.insertAdjacentHTML('beforeend', d.data.join('\n'));

                    state.loaded  = offset + d.data.length;
                    state.hasMore = d.has_more;

                    // средняя высота строки по реальным данным (для следующих порций)
                    const rows = body.querySelectorAll('tr');
                    if (rows.length) {
                        let sum = 0;
                        rows.forEach(function (el) { sum += el.offsetHeight; });
                        if (sum / rows.length > 20) rowHeight = sum / rows.length;
                    }

                    renderTabs(d.tabs);
                    const cur = d.tabs.find(function (t) { return t.key === d.tab; });
                    thName.textContent = cur ? cur.icon + ' ' + cur.label : 'Товар';

                    countEl.textContent = d.total;
                    daysEl.textContent = d.meta.days;
                    currencyEl.textContent = CURRENCY_LABELS[d.meta.currency] || d.meta.currency;
                    updatedEl.textContent = d.meta.generated;

                    noResults.style.display = d.total === 0 ? 'block' : 'none';
                    // Кнопка нужна только без автоподгрузки (при ошибке она появляется ниже как «Повторить»)
                    moreBtn.textContent = 'Показать ещё';
                    moreBtn.style.display = !autoLoad && state.hasMore ? 'inline-block' : 'none';

                    // Если низ списка всё ещё рядом с экраном, наблюдение сработает снова и подгрузит следующую порцию.
                    // При ошибке автоповтора нет (см. catch): иначе при лимите запросов была бы цепочка ошибок.
                    rewatch();
                    return d.total;
                })
                .catch(function (e) {
                    if (seq === state.seq) {
                        loadError.textContent = e.message;
                        loadError.style.display = 'block';
                        if (!reset) {
                            moreBtn.textContent = 'Повторить';
                            moreBtn.style.display = 'inline-block';
                        }
                    }
                    return null;
                })
                .finally(function () {
                    if (seq === state.seq) moreBtn.disabled = false;
                });
        }

        let moreBusy = false;

        function loadMore() {
            if (moreBusy || !state.hasMore) return;
            moreBusy = true;
            moreBtn.style.display = 'none';

            load(false).finally(function () {
                moreBusy = false;
            });
        }

        let observer = null;

        function rewatch() {
            if (!observer) return;
            observer.unobserve(sentinel);
            observer.observe(sentinel);
        }

        if (autoLoad) {
            // Запас 400px: следующая порция грузится, пока пользователь ещё дочитывает предыдущую
            observer = new IntersectionObserver(function (entries) {
                if (entries[0].isIntersecting) loadMore();
            }, { root: scroller, rootMargin: '400px' });
            observer.observe(sentinel);
        }

        // --- Offers dropdown ---
        let activeDropdown = null;

        function closeDropdown() {
            if (activeDropdown) {
                activeDropdown.remove();
                activeDropdown = null;
            }
        }

        document.addEventListener('click', function (e) {
            const cell = e.target.closest('.price-cell');

            // Клик по ссылке внутри — не перехватываем
            if (e.target.closest('a')) return;

            // Закрываем текущий dropdown
            if (activeDropdown) {
                const wasCell = activeDropdown._parentCell;
                closeDropdown();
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
                .then(function (r) { return r.json(); })
                .then(function (json) {
                    if (dd !== activeDropdown) return;

                    const offers = json.data || [];
                    const rest = offers.slice(1);

                    if (!rest.length) {
                        dd.innerHTML = '<div class="offers-empty">Других предложений нет</div>';
                        setTimeout(function () {
                            if (dd === activeDropdown) {
                                dd.remove();
                                activeDropdown = null;
                            }
                        }, 1500);
                        return;
                    }

                    dd.innerHTML = rest.map(function (o) {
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
                .catch(function () {
                    if (dd === activeDropdown) {
                        dd.innerHTML = '<div class="offers-empty">Ошибка загрузки</div>';
                    }
                });
        });

        load(true);
        fetch('/api/market/ping', { method: 'POST', headers: { 'X-CSRF-TOKEN': '' } });
    </script>
</body>
</html>
HTML;
    }
}
