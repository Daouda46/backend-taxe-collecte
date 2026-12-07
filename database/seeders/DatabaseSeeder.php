<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * php artisan db:seed
     * Paramétrage de la mairie, puis comptes de test (hors production).
     */
    public function run(): void
    {
        $this->call(MairieSeeder::class);

        if (! app()->isProduction()) {
            $this->call(ComptesTestSeeder::class);
        }
    }
}
