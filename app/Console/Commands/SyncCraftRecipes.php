<?php

namespace App\Console\Commands;

use App\Services\CraftBlockParser;
use App\Services\DropResolver;
use App\Support\ApiCache;
use App\Support\Normalizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Строит craft_recipes / craft_recipe_item_components / craft_recipe_npc из raw_response
 * ресурсов и предметов (раздел «Ресурсы для крафта»). Telegram не нужен.
 *
 *   php artisan craft:sync --dry-run          только отчёт
 *   php artisan craft:sync                    записать
 *   php artisan craft:sync --prune            ещё и удалить рецепты продуктов, у которых на странице нет блока крафта
 *   php artisan craft:sync --asset=214        один ресурс (или --item=183), для отладки
 *
 * Рецепт = блок «Ресурсы для крафта». Блоки одного продукта с одинаковыми компонентами, навыком, уровнем
 * и энергией сливаются в один рецепт, а NPC объединяются.
 *
 * Блок пропускается целиком, если хотя бы один компонент не сопоставился с ресурсом (missing / ambiguous):
 * неполный рецепт хуже отсутствующего. Неизвестный NPC рецепт не блокирует, но попадает в отчёт.
 */
class SyncCraftRecipes extends Command
{
    protected $signature = 'craft:sync
        {--dry-run : только отчёт, БД не менять}
        {--prune : удалять рецепты продуктов, у которых на странице нет блока крафта}
        {--show=8 : сколько примеров показывать в каждом разделе отчёта}
        {--asset= : только этот ресурс (id)}
        {--item= : только этот предмет (id)}';

    protected $description = 'Строит рецепты крафта из raw_response ресурсов и предметов';

    private const KINDS = [DropResolver::ASSET => 'assets', DropResolver::ITEM => 'items'];

    public function handle(): int
    {
        $dry  = (bool) $this->option('dry-run');
        $show = max(1, (int) $this->option('show'));

        $this->info('Синхронизация рецептов крафта' . ($dry ? ' [dry-run, в БД ничего не пишется]' : ''));

        $resolver = DropResolver::fromDatabase();

        // NPC: normalized_title => [[id, city_id], ...]; города: normalized_title => id
        $npcIndex = [];
        foreach (DB::table('npcs')->get(['id', 'city_id', 'normalized_title']) as $n) {
            $npcIndex[(string) $n->normalized_title][] = ['id' => (int) $n->id, 'city_id' => $n->city_id ? (int) $n->city_id : null];
        }
        $cityIndex = DB::table('cities')->pluck('id', 'normalized_title')->map(fn ($v) => (int) $v)->all();

        $only = [
            DropResolver::ASSET => $this->option('asset') !== null ? (int) $this->option('asset') : null,
            DropResolver::ITEM  => $this->option('item') !== null ? (int) $this->option('item') : null,
        ];
        $filtered = $only[DropResolver::ASSET] !== null || $only[DropResolver::ITEM] !== null;

        $stat = [
            DropResolver::ASSET => ['pages' => 0, 'blocks' => 0, 'skipped' => 0],
            DropResolver::ITEM  => ['pages' => 0, 'blocks' => 0, 'skipped' => 0],
        ];
        $desired  = []; // [kind][id] => list of recipes
        $withPage = []; // [kind][id] => true (у продукта есть raw_response)
        $badComp  = []; // title => [status, n, samples[]]
        $npcBad   = ['unknown' => [], 'ambiguous' => []]; // status => key => [name, city, n, samples[], event]
        $headers  = [];     // skill => n

        foreach (self::KINDS as $kind => $table) {
            if ($filtered && $only[$kind] === null) {
                continue;
            }

            $query = DB::table($table)->whereNotNull('raw_response')->where('raw_response', '<>', '')->orderBy('id');
            if ($only[$kind] !== null) {
                $query->where('id', $only[$kind]);
            }

            foreach ($query->cursor() as $row) {
                $withPage[$kind][(int) $row->id] = true;

                if (!CraftBlockParser::hasBlock($row->raw_response)) {
                    continue;
                }

                $stat[$kind]['pages']++;
                $parsed = CraftBlockParser::parse($row->raw_response);
                $headers[$parsed['skill'] ?? '—'] = ($headers[$parsed['skill'] ?? '—'] ?? 0) + 1;

                $isEvent = !empty($row->is_event)
                    || str_contains($row->raw_response, 'Категория ресурса: 🎠 Ивентовые')
                    || str_contains((string) $row->title, '[Ивент]');

                $merged = [];
                foreach ($parsed['blocks'] as $block) {
                    $stat[$kind]['blocks']++;

                    // компоненты
                    $comps = [];
                    $badBlock = false;
                    foreach ($block['components'] as $c) {
                        $r = $resolver->resolve(DropResolver::ASSET, $c['title']);
                        if ($r['status'] !== 'ok') {
                            $badBlock = true;
                            $k = $c['title'];
                            $badComp[$k]['status'] = $r['status'];
                            $badComp[$k]['n'] = ($badComp[$k]['n'] ?? 0) + 1;
                            if (count($badComp[$k]['samples'] ?? []) < 3) {
                                $badComp[$k]['samples'][] = $kind . ':' . $row->id;
                            }
                            continue;
                        }
                        $comps[$r['id']] = ($comps[$r['id']] ?? 0) + $c['qty'];
                    }
                    $gold = $block['gold'];
                    if ($badBlock || ($comps === [] && $gold === null)) {
                        $stat[$kind]['skipped']++;
                        continue;
                    }
                    ksort($comps);

                    // NPC
                    $npcIds = [];
                    foreach ($block['npcs'] as $npc) {
                        $res = $this->resolveNpc($npc, $npcIndex, $cityIndex);
                        $key = Normalizer::normalize($npc['name']) . '|' . Normalizer::normalize((string) $npc['city']);
                        if ($res['status'] === 'ok') {
                            $npcIds[$res['id']] = $res['id'];
                            continue;
                        }
                        $bad = &$npcBad[$res['status']][$key];
                        $bad['name']  = $npc['name'];
                        $bad['city']  = $npc['city'];
                        $bad['n']     = ($bad['n'] ?? 0) + 1;
                        $bad['event'] = ($bad['event'] ?? false) || $isEvent;
                        if (count($bad['samples'] ?? []) < 3) {
                            $bad['samples'][] = $kind . ':' . $row->id;
                        }
                        unset($bad);
                    }

                    $mergeKey = json_encode([$comps, $gold, $parsed['skill'], $block['level'], $block['energy']]);
                    if (isset($merged[$mergeKey])) {
                        $merged[$mergeKey]['npcs'] = $merged[$mergeKey]['npcs'] + $npcIds;
                    } else {
                        $merged[$mergeKey] = [
                            'skill'      => $parsed['skill'],
                            'level'      => $block['level'],
                            'energy'     => $block['energy'],
                            'gold'       => $gold,
                            'components' => $comps,
                            'npcs'       => $npcIds,
                        ];
                    }
                }

                foreach ($merged as $recipe) {
                    $recipe['npcs'] = array_values($recipe['npcs']);
                    sort($recipe['npcs']);
                    $recipe['sig'] = self::signature($recipe);
                    $desired[$kind][(int) $row->id][] = $recipe;
                }
            }
        }

        // что уже есть в БД
        $existing = $this->loadExisting($filtered ? $only : null);

        $toAdd = $toDelete = $same = $stale = $noPage = [];
        $dbCount = 0;

        foreach (array_keys(self::KINDS) as $kind) {
            $ids = array_unique(array_merge(array_keys($desired[$kind] ?? []), array_keys($existing[$kind] ?? [])));
            sort($ids);

            foreach ($ids as $id) {
                $want = $desired[$kind][$id] ?? [];
                $have = $existing[$kind][$id] ?? [];
                $dbCount += count($have);

                $haveBySig = [];
                foreach ($have as $h) {
                    $haveBySig[$h['sig']][] = $h['id'];
                }

                $keepIds = [];
                foreach ($want as $w) {
                    if (!empty($haveBySig[$w['sig']])) {
                        $keepIds[] = array_shift($haveBySig[$w['sig']]);
                        $same[] = [$kind, $id];
                    } else {
                        $toAdd[] = [$kind, $id, $w];
                    }
                }

                // лишние в БД
                foreach ($have as $h) {
                    if (in_array($h['id'], $keepIds, true)) {
                        continue;
                    }
                    if ($want !== []) {
                        $toDelete[] = [$kind, $id, $h['id']];            // продукт есть, рецепт изменился
                    } elseif (!empty($withPage[$kind][$id])) {
                        $stale[] = [$kind, $id, $h['id']];                // страница есть, блока крафта на ней нет
                    } else {
                        $noPage[] = [$kind, $id, $h['id']];               // raw_response у продукта нет — никогда не удаляем
                    }
                }
            }
        }

        $prune   = (bool) $this->option('prune');
        $deleteIds = array_map(fn ($d) => $d[2], $toDelete);
        if ($prune) {
            $deleteIds = array_merge($deleteIds, array_map(fn ($d) => $d[2], $stale));
        }

        // отчёт
        $this->newLine();
        $this->table(
            ['', 'страниц с блоком', 'блоков', 'блоков пропущено'],
            [
                ['ресурсы',  $stat['asset']['pages'], $stat['asset']['blocks'], $stat['asset']['skipped']],
                ['предметы', $stat['item']['pages'],  $stat['item']['blocks'],  $stat['item']['skipped']],
            ]
        );
        $this->table(
            ['рецептов в БД', 'без изм.', 'добавить', 'удалить (изменились)', 'блока на странице нет' . ($prune ? ' (удалить)' : ' (не трогаем)'), 'без raw_response (не трогаем)'],
            [[$dbCount, count($same), '+' . count($toAdd), '−' . count($toDelete), count($stale), count($noPage)]]
        );

        $this->section('Заголовки раздела крафта (craft_skill)', $headers, fn ($k, $v) => "{$k}: {$v}", $show * 3);

        if ($badComp) {
            uasort($badComp, fn ($a, $b) => $b['n'] <=> $a['n']);
            $this->warn(sprintf('Блоки пропущены из-за компонентов, которых нет среди ресурсов (%d названий):', count($badComp)));
            foreach (array_slice($badComp, 0, $show * 2, true) as $title => $d) {
                $this->line(sprintf('  [%s] ×%d  %s   (%s)', $d['status'], $d['n'], $title, implode(', ', $d['samples'])));
            }
        }

        if ($npcBad['unknown']) {
            uasort($npcBad['unknown'], fn ($a, $b) => $b['n'] <=> $a['n']);
            $this->warn(sprintf('NPC нет в таблице npcs (%d):', count($npcBad['unknown'])));
            foreach (array_slice($npcBad['unknown'], 0, $show * 2, true) as $d) {
                $this->line(sprintf(
                    '  ×%d  %s%s%s   (%s)',
                    $d['n'],
                    $d['name'],
                    $d['city'] ? ' (' . $d['city'] . ')' : '',
                    $d['event'] ? '   ← похоже на ивентового, is_event = 1' : '',
                    implode(', ', $d['samples'])
                ));
            }
        }

        if ($npcBad['ambiguous']) {
            $this->warn(sprintf('NPC с одинаковым названием, город не помог выбрать (%d):', count($npcBad['ambiguous'])));
            foreach (array_slice($npcBad['ambiguous'], 0, $show, true) as $d) {
                $this->line(sprintf('  ×%d  %s%s   (%s)', $d['n'], $d['name'], $d['city'] ? ' (' . $d['city'] . ')' : '', implode(', ', $d['samples'])));
            }
        }

        if ($toAdd) {
            $this->line('Примеры новых рецептов:');
            foreach (array_slice($toAdd, 0, $show) as [$kind, $id, $w]) {
                $this->line(sprintf(
                    '  %s:%d  %s%s  энергия %s  NPC: %d  компонентов: %d%s',
                    $kind,
                    $id,
                    $w['skill'] ?? '—',
                    $w['level'] ? ' / ' . $w['level'] : '',
                    $w['energy'] ?? '—',
                    count($w['npcs']),
                    count($w['components']),
                    $w['gold'] !== null ? '  золото: ' . $w['gold'] : ''
                ));
            }
        }

        if ($stale) {
            $this->line('Рецепты в БД, где на странице бота блока крафта нет (первые ' . $show . '):');
            foreach (array_slice($stale, 0, $show) as [$kind, $id, $rid]) {
                $this->line("  {$kind}:{$id}  (рецепт #{$rid})");
            }
        }

        if ($dry) {
            $this->comment('dry-run: БД не изменена.');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($deleteIds, $toAdd) {
            foreach (array_chunk($deleteIds, 500) as $chunk) {
                DB::table('craft_recipes')->whereIn('id', $chunk)->delete(); // компоненты и связи с NPC удаляются каскадом
            }

            $now = now();
            foreach ($toAdd as [$kind, $id, $w]) {
                $recipeId = DB::table('craft_recipes')->insertGetId([
                    'item_id'     => $kind === DropResolver::ITEM ? $id : null,
                    'asset_id'    => $kind === DropResolver::ASSET ? $id : null,
                    'craft_skill' => $w['skill'],
                    'craft_level' => $w['level'],
                    'energy_cost' => $w['energy'],
                    'gold_cost'   => $w['gold'],
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ]);

                $rows = [];
                foreach ($w['components'] as $assetId => $qty) {
                    $rows[] = ['craft_recipe_id' => $recipeId, 'asset_id' => $assetId, 'quantity' => $qty, 'created_at' => $now, 'updated_at' => $now];
                }
                if ($rows) {
                    DB::table('craft_recipe_item_components')->insert($rows);
                }

                if ($w['npcs']) {
                    DB::table('craft_recipe_npc')->insert(
                        array_map(fn ($npcId) => ['craft_recipe_id' => $recipeId, 'npc_id' => $npcId], $w['npcs'])
                    );
                }
            }
        });

        // рецепты изменились: снимок для /api/craft устарел (пересоберётся при ближайшем запросе или craft:generate)
        ApiCache::forgetCraft();

        $this->info(sprintf('Готово: добавлено %d, удалено %d.', count($toAdd), count($deleteIds)));

        return self::SUCCESS;
    }

    /** @return array{status: string, id?: int} */
    private function resolveNpc(array $npc, array $npcIndex, array $cityIndex): array
    {
        $cands = $npcIndex[Normalizer::normalize($npc['name'])] ?? [];

        if (count($cands) > 1 && $npc['city']) {
            $cityId = $cityIndex[Normalizer::normalize($npc['city'])] ?? null;
            if ($cityId !== null) {
                $filtered = array_values(array_filter($cands, fn ($c) => $c['city_id'] === $cityId));
                if ($filtered !== []) {
                    $cands = $filtered;
                }
            }
        }

        return match (true) {
            count($cands) === 1 => ['status' => 'ok', 'id' => $cands[0]['id']],
            count($cands) > 1   => ['status' => 'ambiguous'],
            default             => ['status' => 'unknown'],
        };
    }

    /**
     * Рецепты из БД: [kind][product_id] => [['id' => int, 'sig' => string], ...]
     *
     * @param array<string, ?int>|null $only
     */
    private function loadExisting(?array $only): array
    {
        $recipes = DB::table('craft_recipes')->get();
        if ($only !== null) {
            $recipes = $recipes->filter(fn ($r) => ($only[DropResolver::ASSET] !== null && (int) $r->asset_id === $only[DropResolver::ASSET])
                || ($only[DropResolver::ITEM] !== null && (int) $r->item_id === $only[DropResolver::ITEM]));
        }

        $comps = DB::table('craft_recipe_item_components')->get()->groupBy('craft_recipe_id');
        $npcs  = DB::table('craft_recipe_npc')->get()->groupBy('craft_recipe_id');

        $out = [];
        foreach ($recipes as $r) {
            $c = [];
            foreach ($comps->get($r->id, collect()) as $row) {
                $c[(int) $row->asset_id] = ($c[(int) $row->asset_id] ?? 0) + (int) $row->quantity;
            }
            ksort($c);

            $n = $npcs->get($r->id, collect())->pluck('npc_id')->map(fn ($v) => (int) $v)->sort()->values()->all();

            $recipe = [
                'skill'      => $r->craft_skill,
                'level'      => $r->craft_level,
                'energy'     => $r->energy_cost !== null ? (int) $r->energy_cost : null,
                'gold'       => $r->gold_cost !== null ? (int) $r->gold_cost : null,
                'components' => $c,
                'npcs'       => $n,
            ];

            $kind = $r->asset_id !== null ? DropResolver::ASSET : DropResolver::ITEM;
            $pid  = (int) ($r->asset_id ?? $r->item_id);
            $out[$kind][$pid][] = ['id' => (int) $r->id, 'sig' => self::signature($recipe)];
        }

        return $out;
    }

    private static function signature(array $r): string
    {
        return md5(json_encode([$r['skill'], $r['level'], $r['energy'], $r['gold'], $r['components'], $r['npcs']]));
    }

    private function section(string $title, array $data, callable $fmt, int $limit): void
    {
        if ($data === []) {
            return;
        }
        arsort($data);
        $this->line($title . ':');
        foreach (array_slice($data, 0, $limit, true) as $k => $v) {
            $this->line('  ' . $fmt($k, $v));
        }
    }
}
