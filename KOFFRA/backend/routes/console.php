<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

/*
| Tâches planifiées. Sur Hostinger : une tâche cron chaque minute
|   /usr/bin/php /home/u590111860/apps/koffra/artisan schedule:run >> /dev/null 2>&1
| (voir docs/11). Contrôle : php artisan koffra:status
|
| Hostinger désactive proc_open : Schedule::command() (qui lance un sous-processus) y échoue
| à chaque minute. Les tâches s'exécutent donc dans le processus du planificateur (Schedule::call).
*/

// Battement de cœur : prouve que le cron du serveur exécute bien le planificateur.
Schedule::call(fn () => Cache::forever('koffra:scheduler:heartbeat', now()->toIso8601String()))
    ->everyMinute()
    ->name('koffra-heartbeat');

Schedule::call(fn () => Artisan::call('koffra:prune'))
    ->dailyAt('03:15')
    ->name('koffra:prune');

Schedule::call(fn () => Artisan::call('queue:work', ['--stop-when-empty' => true, '--tries' => 3]))
    ->everyMinute()
    ->name('koffra:queue')
    ->withoutOverlapping();
