<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StudioProjectsSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['21 орта мектеп · 20 жылдық', 'Айбергенов мектебі · 10 жылдық', 'Байжансай мектебі · 50 жылдық', 'Қоңырат №1 орта мектеп · 20 жылдық'] as $name) {
            if (! DB::table('projects')->where('name', $name)->exists()) {
                DB::table('projects')->insert(['name' => $name, 'invite' => Str::random(48), 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }
}
