<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('sitaliti:check-sla')
    ->hourly()
    ->withoutOverlapping(10);
