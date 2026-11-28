<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\ProductTour\TourState;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TourController extends Controller
{
    public function complete(Request $request, TourState $tourState): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $tourState->markCompleted($user);

        return back();
    }
}
