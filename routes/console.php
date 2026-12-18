<?php

use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('studio:admin {phone}', function () {
    $phone = preg_replace('/[+\s()\-]/', '', $this->argument('phone'));
    $user = User::where('phone', $phone)->first();
    if (! $user) {
        $this->error('Осы нөмірмен аккаунт табылмады.');

        return 1;
    }
    $user->role = 'admin';
    $user->save();
    $this->info('Әкімші рөлі берілді.');

    return 0;
})->purpose('Тіркелген қолданушыны әкімші ету');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');
