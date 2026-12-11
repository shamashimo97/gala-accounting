<?php

namespace App\Http\Controllers;

use App\Models\FeeAgreement;
use App\Models\Property;
use App\Services\MasterData\FeeAgreementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class FeeAgreementController extends Controller
{
    public function store(Request $request, Property $property, FeeAgreementService $fees): RedirectResponse
    {
        // Entered by an accountant or super admin from the signed agreement: confirmed on entry.
        $fees->set($property, $request->only(array_keys($fees->rules())), confirmedBy: $request->user());

        return back()->with('status', 'Fee agreement added.');
    }

    public function confirm(Request $request, FeeAgreement $feeAgreement, FeeAgreementService $fees): RedirectResponse
    {
        $fees->confirm($feeAgreement, $request->user());

        return back()->with('status', 'Fee agreement confirmed.');
    }
}
