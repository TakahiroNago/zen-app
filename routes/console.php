<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('zen:prune-consultations')->daily();
