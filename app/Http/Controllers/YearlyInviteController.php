<?php

namespace App\Http\Controllers;

use App\Support\YearlyInvite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The studio's invitation to pay yearly: closing it (App\Support\YearlyInvite). */
class YearlyInviteController extends Controller
{
    public function dismiss(Request $request): JsonResponse|RedirectResponse
    {
        YearlyInvite::dismiss($request->user());

        return $request->expectsJson() ? response()->json(['ok' => true]) : back();
    }
}
