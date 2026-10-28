<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
 
Schedule::command('cronbots:run')
                ->everyMinute();

Schedule::command('survey-campaigns:complete')
                ->everyMinute();

Schedule::command('survey-takes:complete')
                ->everyMinute();

Schedule::command('meetings:process')
                ->everyMinute();

Schedule::command('queues:run')
                ->everyMinute();
                

Schedule::command('tokens:reset-period')
                ->daily();

Schedule::command('statuses:sweep')
                ->everyFiveMinutes();

Schedule::command('calls:purge-retention')
                ->daily();

Schedule::command('remote-richbots:prune-recordings')
                ->dailyAt('03:30');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();


