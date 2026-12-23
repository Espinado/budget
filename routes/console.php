<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('savings:accrue-interest')
    ->dailyAt('00:10')
    ->timezone('Europe/Riga')
    ->withoutOverlapping();

Schedule::command('credits:accrue-interest')
    ->dailyAt('00:20')
    ->timezone('Europe/Riga')
    ->withoutOverlapping();

Schedule::command('payments:send-reminders')
    ->everyFifteenMinutes()
    ->withoutOverlapping();
