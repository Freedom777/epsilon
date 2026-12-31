<?php

namespace App\Console\Commands;

use App\Http\Controllers\MobController;
use App\Models\Mob;
use App\Models\MobDropIndex;
use Illuminate\Console\Command;

class GenerateMobsHtml extends Command
{
    protected $signature = 'mobs:generate
                            {--skip-index : Пропустить пересборку индекса дропа}';

    protected $description = 'Пересобирает индекс дропа и кэш бестиария и пишет страницу (mobs.html — оболочка без данных, мобы подгружаются через /api/mobs)';

    public function handle(MobController $controller): int
    {
        if (!$this->option('skip-index')) {
            $this->rebuildDropIndex();
        }

        // Снимок данных для /api/mobs пересобирается всегда (старый заменяется), даже с --skip-index
        $snapshot = $controller->refreshSnapshot();
        $this->info(sprintf('Кэш бестиария обновлён: %d мобов.', count($snapshot['mobs'])));

        $this->info('Генерация HTML...');

        $path = public_path('mobs.html');
        file_put_contents($path, $this->htmlTemplate());

        $this->info("Готово: {$path}");

        return self::SUCCESS;
    }

    private function rebuildDropIndex(): void
    {
        $this->info('Пересборка индекса дропа...');

        MobDropIndex::truncate();

        $mobs = Mob::where('status', 'ok')
            ->where(fn ($q) => $q->whereHas('dropAssets')->orWhereHas('dropItems'))
            ->with(['dropAssets', 'dropItems'])
            ->get();

        $bar = $this->output->createProgressBar($mobs->count());
        $bar->start();

        foreach ($mobs as $mob) {
            $this->indexMobDrop($mob);
            $bar->advance();
        }

        $bar->finish();
        $this->newLine();
    }

    private function indexMobDrop(Mob $mob): void
    {
        foreach ($mob->dropAssets as $asset) {
            MobDropIndex::create([
                'mob_id'     => $mob->id,
                'asset_id'   => $asset->id,
                'drop_text'  => $asset->title,
                'normalized' => MobDropIndex::keyFor($asset),
            ]);
        }

        // Экипировка: asset_id остаётся NULL, поиск идёт по drop_text / normalized
        foreach ($mob->dropItems as $item) {
            MobDropIndex::create([
                'mob_id'     => $mob->id,
                'asset_id'   => null,
                'drop_text'  => $item->title,
                'normalized' => MobDropIndex::keyFor($item),
            ]);
        }
    }

    /**
     * Оболочка без данных: список мобов, поиск и «Показать ещё» работают через /api/mobs.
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
    <title>Бестиарий — Epsilion War</title>
    <link rel="stylesheet" href="/css/epsilon.css">
    <style>
        /* Шапка (меню, заголовок, поиск) неподвижна, прокручивается только область таблицы,
           строка заголовков таблицы закреплена внутри неё. */
        html, body { height: 100%; }
        body {
            height: 100vh;
            height: 100dvh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .site-nav, .page-header, .search-wrap { flex: 0 0 auto; }
        #scroller {
            flex: 1 1 auto;
            min-height: 0;
            overflow-y: auto;
            overflow-x: auto;
            padding-bottom: 0;
        }
        #mobs-table thead th {
            position: sticky;
            top: 0;
            z-index: 2;
            box-shadow: 0 1px 0 var(--border);
        }
    </style>
</head>
<body>

<nav class="site-nav">
    <a href="/market.html">🏪 Рынок</a>
    <a href="/mobs.html" class="active">⚔ Бестиарий</a>
    <a href="/craft.html">🔨 Крафт</a>
</nav>

<div class="page-header">
    <h1>⚔ Бестиарий</h1>
    <div class="meta">Данные обновлены: <span id="updated">…</span> · найдено: <span id="count">…</span></div>
</div>

<div class="search-wrap">
    <input type="text" id="search" placeholder="Поиск по мобу или ресурсу (от 4 символов)..." autocomplete="off">
    <button id="clear-search" onclick="clearSearch()">✕ Сбросить</button>
    <div id="search-dropdown"></div>
</div>

<div class="table-wrap" id="scroller">
    <table id="mobs-table">
        <thead>
            <tr>
                <th style="text-align:center">Ур.</th>
                <th>Моб</th>
                <th>Локация</th>
                <th style="text-align:right">Опыт</th>
                <th style="text-align:right">Золото</th>
                <th>Дроп</th>
            </tr>
        </thead>
        <tbody id="mobs-tbody"></tbody>
    </table>
    <div id="no-results">Ничего не найдено</div>
    <div id="load-error" style="display:none;text-align:center;padding:16px"></div>
    <div id="sentinel" style="text-align:center;padding:16px">
        <button id="load-more" style="display:none" onclick="loadMore()">Показать ещё</button>
    </div>
</div>

<script>
    const tbody      = document.getElementById('mobs-tbody');
    const input      = document.getElementById('search');
    const dropdown   = document.getElementById('search-dropdown');
    const clearBtn   = document.getElementById('clear-search');
    const noResults  = document.getElementById('no-results');
    const loadError  = document.getElementById('load-error');
    const moreBtn    = document.getElementById('load-more');
    const sentinel   = document.getElementById('sentinel');
    const scroller   = document.getElementById('scroller');
    const thead      = document.querySelector('#mobs-table thead');
    const autoLoad   = 'IntersectionObserver' in window;
    const countEl    = document.getElementById('count');
    const updatedEl  = document.getElementById('updated');

    // Текущий запрос: q — поиск по названию моба, drop — ключ дропа (выбран из выпадающего списка)
    // loaded — сколько записей уже в таблице (это и есть offset следующего запроса)
    const state = { q: '', drop: '', loaded: 0, hasMore: false, seq: 0 };

    // Размер порции подбирается под экран: (высота прокручиваемой области − высота заголовка таблицы) / высота строки + небольшой запас.
    // Шапка страницы (меню, заголовок, поиск) уже вычтена: scroller занимает только оставшееся место.
    // Высота строки до первой загрузки неизвестна (оценка), после — берётся из реальной строки.
    // Сервер в любом случае отдаёт не больше 50 записей за раз.
    const MIN_LIMIT = 20;
    const MAX_LIMIT = 50;
    let rowHeight = 56;

    function pageSize() {
        const area = Math.max(scroller.clientHeight - thead.offsetHeight, 0);
        const rows = Math.ceil(area / rowHeight) + 5;
        return Math.min(MAX_LIMIT, Math.max(MIN_LIMIT, rows));
    }
    let searchTimer = null;

    function esc(str) {
        return String(str).replace(/[&<>"']/g, function (c) {
            return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
        });
    }

    function fmt(n) {
        return n === null || n === undefined ? '—' : Number(n).toLocaleString('ru-RU');
    }

    function dropGroup(title, list) {
        if (!list.length) return '';
        const lis = list.map(function (d) {
            const hl = state.drop && d.norm === state.drop ? ' class="highlight"' : '';
            return '<li data-norm="' + esc(d.norm) + '"' + hl + '>' + esc(d.title) + '</li>';
        }).join('');
        return '<div class="drop-group"><div class="drop-group-title">' + title + '</div>'
            + '<ul class="drop-list">' + lis + '</ul></div>';
    }

    function renderRow(m) {
        const groups = dropGroup('Дроп ресурсов', m.assets) + dropGroup('Дроп экипировки', m.items);
        const open   = state.drop ? ' open' : '';
        const drop   = groups
            ? '<details class="drop-details"' + open + '><summary>Показать дроп</summary>' + groups + '</details>'
            : '';

        return '<tr>'
            + '<td class="td-level">' + esc(m.level) + '</td>'
            + '<td class="td-title">' + esc(m.title) + '</td>'
            + '<td class="td-location">' + esc(m.city || '') + '<span class="location-sep">›</span>' + esc(m.location || '') + '</td>'
            + '<td class="td-exp">' + fmt(m.exp) + '</td>'
            + '<td class="td-gold">' + fmt(m.gold) + ' 💰</td>'
            + '<td class="td-drop">' + drop + '</td>'
            + '</tr>';
    }

    function buildUrl(offset, limit) {
        const p = new URLSearchParams({ offset: offset, limit: limit });
        if (state.q) p.set('q', state.q);
        if (state.drop) p.set('drop', state.drop);
        return '/api/mobs?' + p.toString();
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
                if (reset) tbody.innerHTML = '';
                tbody.insertAdjacentHTML('beforeend', d.data.map(renderRow).join(''));

                state.loaded  = offset + d.data.length;
                state.hasMore = d.has_more;

                // уточняем высоту строки по реальной (для следующих порций)
                const firstRow = tbody.querySelector('tr');
                if (firstRow && firstRow.offsetHeight > 20) rowHeight = firstRow.offsetHeight;

                countEl.textContent = d.total;
                if (d.updated) updatedEl.textContent = d.updated.slice(0, 16).replace('T', ' ');

                noResults.style.display = d.total === 0 ? 'block' : 'none';
                // Кнопка нужна только без автоподгрузки (при ошибке она появляется ниже как «Повторить»)
                moreBtn.textContent = 'Показать ещё';
                moreBtn.style.display = !autoLoad && state.hasMore ? 'inline-block' : 'none';

                // Если низ списка всё ещё рядом с экраном, наблюдение сработает снова и подгрузит следующую страницу.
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

    input.addEventListener('input', function () {
        const q = this.value.trim();
        clearTimeout(searchTimer);
        dropdown.style.display = 'none';

        if (q.length === 0) {
            clearSearch();
            return;
        }

        clearBtn.style.display = 'inline-block';

        if (q.length < 4) return;

        searchTimer = setTimeout(function () { handleSearch(q); }, 300);
    });

    function handleSearch(q) {
        state.q = q;
        state.drop = '';

        load(true).then(function (total) {
            // по названию мобов ничего нет — предлагаем варианты дропа
            if (total === 0) {
                fetch('/api/mobs/search?q=' + encodeURIComponent(q))
                    .then(function (r) { return r.ok ? r.json() : []; })
                    .then(showDropdown)
                    .catch(function () {});
            }
        });
    }

    function showDropdown(items) {
        if (!items.length) {
            dropdown.style.display = 'none';
            return;
        }

        dropdown.innerHTML = items.map(function (item) {
            return '<div class="drop-item" data-norm="' + esc(item.normalized) + '" data-text="' + esc(item.drop_text) + '">'
                + esc(item.drop_text)
                + '<span class="drop-label">' + esc(item.mob_count) + ' мобов</span></div>';
        }).join('');

        dropdown.style.display = 'block';
    }

    dropdown.addEventListener('click', function (e) {
        const el = e.target.closest('.drop-item');
        if (!el) return;

        dropdown.style.display = 'none';
        input.value = el.dataset.text;
        state.q = '';
        state.drop = el.dataset.norm;
        clearBtn.style.display = 'inline-block';
        load(true);
    });

    function clearSearch() {
        input.value = '';
        dropdown.style.display = 'none';
        clearBtn.style.display = 'none';
        state.q = '';
        state.drop = '';
        load(true);
    }

    document.addEventListener('click', function (e) {
        if (!e.target.closest('.search-wrap')) {
            dropdown.style.display = 'none';
        }
    });

    load(true);
    fetch('/api/mobs/ping', { method: 'POST' });
</script>

</body>
</html>
HTML;
    }
}
