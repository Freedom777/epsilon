<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Порядок важен: сначала пользователи и товары, потом цены
     * (listings ссылаются на products и tg_users).
     *
     * CSV-файлы должны лежать в database/seeders/data/:
     * assets.csv
     * cities.csv
     * items.csv
     * locations.csv
     * mobs.csv
     *
     * Связи дропа (mob_drop_assets / mob_drop_items) в CSV не хранятся: их строит команда
     * mobs:sync-drop из raw_response мобов, ресурсов и предметов (вызывается ниже, после всех сидеров).
     * users.csv
 */

    public function run(): void
    {
        User::factory()->create([
            'name' => 'Oleg Liubchenko',
            'email' => 'oleg.liubchenko.php@gmail.com',
        ]);

        $this->call([
            CitiesSeeder::class,        // города
            NpcsSeeder::class,          // жители (до локаций: locations.npc_id -> npcs)
            LocationsSeeder::class,     // локации
            AssetsSeeder::class,
            ItemsSeeder::class,
            MobsSeeder::class,
            TgUsersSeeder::class,       // 706 пользователей
            // InitialPricesSeeder::class, // базовая линия цен для детектора аномалий
        ]);

        // Производные данные — из raw_response: связи «моб ↔ ресурс/предмет» и рецепты крафта
        // (взамен старых LinkTablesSeeder и CraftRecipesSeeder с CSV)
        foreach (['mobs:sync-drop', 'craft:sync'] as $command) {
            // $this->command есть только при запуске из консоли; из кода (тесты, tinker) вызываем через фасад
            if ($this->command) {
                $this->command->call($command);
            } else {
                \Illuminate\Support\Facades\Artisan::call($command);
            }
        }
    }
}
