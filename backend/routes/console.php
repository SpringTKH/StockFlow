<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('stockflow:recover-payment-finalizations --limit=50')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('stockflow:expire-unpaid-orders --limit=50')
    ->everyMinute()
    ->withoutOverlapping();
