<?php

if (config('parser.cron.enabled')) {
    Schedule::command('telegram:fetch')
        ->everyThirtyMinutes()
        ->withoutOverlapping(30)
        ->appendOutputTo(storage_path('logs/fetch.log'))
        ->then(fn() => Artisan::call('telegram:parse'))
        ->then(fn() => Artisan::call('market:generate'));
}
