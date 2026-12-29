<?php

namespace App\Http\Controllers;

use App\Services\DailyZengo;
use Illuminate\Contracts\View\View;

class DailyZengoController extends Controller
{
    public function __invoke(DailyZengo $dailyZengo): View
    {
        return view('daily-zengo', ['saying' => $dailyZengo->today()]);
    }
}
