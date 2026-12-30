<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Office;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The office's own details its letters and auditor's reports carry: the firm's legal name and title, its licence, city,
 * address, email and phone, and the partners who sign reports (name, licence). The office's admin keeps them.
 */
class OfficeProfileController extends Controller
{
    public function show(Request $request): View
    {
        $office = $this->office($request);

        return view('admin.office-profile', ['office' => $office, 'profile' => $office->documentProfile(), 'raw' => (array) ($office->profile ?? [])]);
    }

    public function save(Request $request): RedirectResponse
    {
        $office = $this->office($request);
        $data = $request->validate(\App\Http\Controllers\Api\OfficeProfileController::rules());
        $office->update(['profile' => \App\Http\Controllers\Api\OfficeProfileController::profile($data)]);

        return redirect()->route('admin.office-profile')->with('status', __('office_profile.saved'));
    }

    private function office(Request $request): Office
    {
        $office = Office::find($request->user()->office_id);
        abort_unless($office, 404);

        return $office;
    }
}
