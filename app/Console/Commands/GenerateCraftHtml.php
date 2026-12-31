<?php

namespace App\Console\Commands;

use App\Http\Controllers\CraftController;
use App\Models\CraftRecipe;
use Illuminate\Console\Command;

class GenerateCraftHtml extends Command
{
    protected $signature = 'craft:generate';
    protected $description = 'Пересобирает кэш рецептов и пишет страницу крафта (craft.html — оболочка без данных, рецепты подгружаются через /api/craft)';

    public function handle(CraftController $controller): int
    {
        $this->info('Генерация HTML крафта...');

        // Снимок данных для /api/craft пересобирается (старый заменяется)
        $snapshot = $controller->refreshSnapshot();
        $this->info(sprintf('Кэш рецептов обновлён: %d.', count($snapshot['recipes'])));

        $path = public_path('craft.html');
        file_put_contents($path, $this->htmlTemplate());

        $this->info('Готово: ' . $path . ' (рецептов в БД: ' . CraftRecipe::count() . ')');

        return self::SUCCESS;
    }

    /**
     * Оболочка без данных: вкладки, поиск и список рецептов работают через /api/craft.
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
    <title>Крафт — Epsilion War</title>
    <link rel="stylesheet" href="/css/epsilon.css">
    <style>
        /* Шапка (меню, заголовок, поиск, вкладки) неподвижна, прокручивается только область таблицы,
           строка заголовков таблицы закреплена внутри неё. */
        html, body { height: 100%; }
        body {
            height: 100vh;
            height: 100dvh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .site-nav, .page-header, .search-wrap, .tabs { flex: 0 0 auto; }
        #scroller {
            flex: 1 1 auto;
            min-height: 0;
            overflow-y: auto;
            overflow-x: auto;
            padding: 0 16px;
        }
        .craft-table thead th {
            position: sticky;
            top: 0;
            z-index: 2;
            box-shadow: 0 1px 0 var(--border);
        }
        .craft-table td { vertical-align: top; }
        .craft-table tbody.recipe { border-top: 2px solid rgba(128, 128, 128, .35); }
    </style>
</head>
<body>

<nav class="site-nav">
    <a href="/market.html">🏪 Рынок</a>
    <a href="/mobs.html">⚔ Бестиарий</a>
    <a href="/craft.html" class="active">🔨 Крафт</a>
</nav>

<div class="page-header">
    <h1>🔨 Рецепты крафта</h1>
    <div class="meta">Данные обновлены: <span id="updated">…</span> · во вкладке: <span id="count">…</span></div>
</div>

<div class="search-wrap">
    <input type="text" id="search" placeholder="Поиск по предмету, NPC, городу или компоненту (от 3 символов)..." autocomplete="off">
    <button id="clear-search" onclick="clearSearch()">✕ Сбросить</button>
</div>

<div class="tabs" id="tabs"></div>

<div id="scroller">
    <table class="craft-table" id="craft-table">
        <thead>
            <tr>
                <th id="th-item">Предмет</th>
                <th>🏛 Город</th>
                <th>⚒ NPC</th>
                <th>📊 Уровень</th>
                <th>🔋</th>
                <th>📦 Компоненты</th>
            </tr>
        </thead>
        <!-- <tbody class="recipe"> на каждый рецепт добавляется скриптом -->
    </table>
    <div id="no-results">Ничего не найдено</div>
    <div id="load-error" style="display:none;text-align:center;padding:16px"></div>
    <div id="sentinel" style="text-align:center;padding:16px">
        <button id="load-more" style="display:none" onclick="loadMore()">Показать ещё</button>
    </div>
</div>

<script>
    const table      = document.getElementById('craft-table');
    const input      = document.getElementById('search');
    const clearBtn   = document.getElementById('clear-search');
    const tabsEl     = document.getElementById('tabs');
    const noResults  = document.getElementById('no-results');
    const loadError  = document.getElementById('load-error');
    const moreBtn    = document.getElementById('load-more');
    const sentinel   = document.getElementById('sentinel');
    const scroller   = document.getElementById('scroller');
    const thead      = table.querySelector('thead');
    const thItem     = document.getElementById('th-item');
    const countEl    = document.getElementById('count');
    const updatedEl  = document.getElementById('updated');
    const autoLoad   = 'IntersectionObserver' in window;

    function storeGet(k) { try { return localStorage.getItem(k) || ''; } catch (e) { return ''; } }
    function storeSet(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }

    // tab — ключ вкладки (грейд), q — поиск, loaded — сколько рецептов уже в таблице (= offset следующего запроса)
    const state = { tab: storeGet('craft_tab'), q: '', loaded: 0, hasMore: false, seq: 0 };
    let searchTimer = null;

    // Размер порции подбирается под экран: (высота прокручиваемой области − высота заголовка таблицы) / высота рецепта + запас.
    // Шапка страницы уже вычтена: scroller занимает только оставшееся место.
    // Высота рецепта — средняя по уже загруженным (до первой загрузки — оценка). Сервер отдаёт не больше 50 за раз.
    const MIN_LIMIT = 15;
    const MAX_LIMIT = 50;
    let recipeHeight = 70;

    function pageSize() {
        const area = Math.max(scroller.clientHeight - thead.offsetHeight, 0);
        const rows = Math.ceil(area / recipeHeight) + 4;
        return Math.min(MAX_LIMIT, Math.max(MIN_LIMIT, rows));
    }

    function esc(str) {
        return String(str === null || str === undefined ? '' : str).replace(/[&<>"']/g, function (c) {
            return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c];
        });
    }

    const DASH = '<span class="text-muted">—</span>';

    function renderRecipe(r) {
        const q = state.q;
        const npcs = r.npcs.length ? r.npcs : [null];
        const span = npcs.length;

        // компоненты (+ золото как отдельный пункт)
        let compHtml = '';
        const hasGold = r.gold !== null && r.gold !== undefined && r.gold > 0;
        if (r.components.length || hasGold) {
            let matchedInComponent = false;
            let items = r.components.map(function (c) {
                const hit = q && String(c.title || '').toLowerCase().includes(q);
                if (hit) matchedInComponent = true;
                return '<li' + (hit ? ' class="highlight"' : '') + '>' + esc(c.title || '—')
                    + ' <span class="comp-qty">×' + esc(c.qty) + '</span></li>';
            }).join('');
            if (hasGold) {
                items += '<li>💰 Золото <span class="comp-qty">×' + esc(r.gold) + '</span></li>';
            }
            const count = r.components.length + (hasGold ? 1 : 0);
            // раскрываем список, если нашли по компоненту, а не по названию предмета
            const open = matchedInComponent && !String(r.title || '').toLowerCase().includes(q) ? ' open' : '';
            compHtml = '<details class="drop-details"' + open + '><summary>' + count + ' компонентов</summary>'
                + '<ul class="comp-list">' + items + '</ul></details>';
        }

        const level  = r.level ? esc(r.level) : '—';
        const energy = r.energy ? esc(r.energy) + ' 🔋' : '—';

        let html = '<tbody class="recipe">';
        npcs.forEach(function (n, i) {
            html += '<tr>';
            if (i === 0) {
                html += '<td class="td-title" rowspan="' + span + '">' + esc(r.title || '—') + '</td>';
            }
            if (n) {
                const mark = n.event ? ' <span title="Ивентовый NPC">🎠</span>' : '';
                html += '<td class="td-city">' + (n.city ? esc(n.city) : DASH) + '</td>'
                    + '<td class="td-npc">' + esc(n.title) + mark + '</td>';
            } else {
                html += '<td class="td-city">' + DASH + '</td><td class="td-npc">' + DASH + '</td>';
            }
            if (i === 0) {
                html += '<td class="td-craft-level" rowspan="' + span + '">' + level + '</td>'
                    + '<td class="td-energy" rowspan="' + span + '">' + energy + '</td>'
                    + '<td class="td-components" rowspan="' + span + '">' + compHtml + '</td>';
            }
            html += '</tr>';
        });
        return html + '</tbody>';
    }

    function renderTabs(tabs) {
        tabsEl.innerHTML = tabs.map(function (t) {
            const active = t.key === state.tab ? ' active' : '';
            const hasRes = state.q && t.matches > 0 ? ' tab-has-results' : '';
            const n = state.q ? t.matches : t.total;
            return '<button class="tab' + active + hasRes + '" data-tab="' + esc(t.key) + '">'
                + esc(t.icon) + ' ' + esc(t.label) + ' <span class="count">' + n + '</span></button>';
        }).join('');
    }

    tabsEl.addEventListener('click', function (e) {
        const btn = e.target.closest('.tab');
        if (!btn || btn.dataset.tab === state.tab) return;
        state.tab = btn.dataset.tab;
        storeSet('craft_tab', state.tab);
        scroller.scrollTop = 0;
        load(true);
    });

    function buildUrl(offset, limit) {
        const p = new URLSearchParams({ offset: offset, limit: limit });
        if (state.tab) p.set('tab', state.tab);
        if (state.q) p.set('q', state.q);
        return '/api/craft?' + p.toString();
    }

    function removeRecipes() {
        table.querySelectorAll('tbody.recipe').forEach(function (el) { el.remove(); });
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

                // сервер мог выбрать другую вкладку (сохранённой уже нет или в ней пусто)
                state.tab = d.tab;

                if (reset) removeRecipes();
                table.insertAdjacentHTML('beforeend', d.data.map(renderRecipe).join(''));

                state.loaded  = offset + d.data.length;
                state.hasMore = d.has_more;

                // средняя высота рецепта по реальным данным (для следующих порций)
                const recipes = table.querySelectorAll('tbody.recipe');
                if (recipes.length) {
                    let sum = 0;
                    recipes.forEach(function (el) { sum += el.offsetHeight; });
                    if (sum / recipes.length > 20) recipeHeight = sum / recipes.length;
                }

                renderTabs(d.tabs);
                const cur = d.tabs.find(function (t) { return t.key === d.tab; });
                thItem.textContent = (cur ? cur.icon + ' ' : '') + 'Предмет';

                countEl.textContent = d.total;
                if (d.updated) updatedEl.textContent = d.updated.slice(0, 16).replace('T', ' ');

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

    input.addEventListener('input', function () {
        const q = this.value.trim().toLowerCase();
        clearTimeout(searchTimer);

        if (q.length === 0) {
            clearSearch();
            return;
        }

        clearBtn.style.display = 'inline-block';

        if (q.length < 3) return;

        searchTimer = setTimeout(function () {
            state.q = q;
            scroller.scrollTop = 0;
            load(true);
        }, 250);
    });

    function clearSearch() {
        input.value = '';
        clearBtn.style.display = 'none';
        clearTimeout(searchTimer);
        state.q = '';
        scroller.scrollTop = 0;
        load(true);
    }

    load(true);
    fetch('/api/craft/ping', { method: 'POST' });
</script>

</body>
</html>
HTML;
    }
}
