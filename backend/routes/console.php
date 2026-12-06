<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('ashlab:maintain')->everyMinute()->withoutOverlapping();
Schedule::command('ashlab:blocklists')->dailyAt('03:30')->withoutOverlapping();
Schedule::command('ashlab:billing')->hourly()->withoutOverlapping();
