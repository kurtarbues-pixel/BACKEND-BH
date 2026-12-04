<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Support\BusinessTime;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('invoices:generate')->monthlyOn(1, '01:00');
Schedule::command('invoices:mark-overdue')->dailyAt('02:00');
Schedule::command('invoices:send-due-reminders')
    ->dailyAt('09:00')
    ->timezone(BusinessTime::timezone())
    ->withoutOverlapping();
Schedule::command('leases:sync-expired')->dailyAt('00:05')->timezone('Asia/Manila');
Schedule::command('leases:activate-scheduled')->dailyAt('00:10')->timezone('Asia/Manila');
Schedule::command('leases:notify-upcoming-end')->dailyAt('09:00');
Schedule::command('inquiries:expire-offers')->everyFiveMinutes();

