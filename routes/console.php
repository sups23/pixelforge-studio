<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('pixelforge:sync')->everyFiveSeconds()->withoutOverlapping(2);
