<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\ConsultationReview;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class ConsultationReviewController extends Controller
{
    /**
     * The weekly or monthly look back. It is a premium feature: other members see what it offers
     * and a link to the plans, and none of their consultations are read.
     */
    public function __invoke(Request $request, ConsultationReview $consultationReview): View
    {
        $period = $request->query('period');
        if (! is_string($period) || ! array_key_exists($period, ConsultationReview::PERIODS)) {
            $period = 'week';
        }

        $user = $request->user();

        return view('review', [
            'period' => $period,
            'review' => $user instanceof User && $user->plan === User::PLAN_PREMIUM
                ? $consultationReview->forPeriod($user, $period)
                : null,
        ]);
    }
}
