<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Office;
use App\Services\Access\SignChain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * 2026-12-27: the office's positions and sign-off chain (SignChain): read by the staff (the team dialog, the sign-off bars),
 * changed by whoever manages the office's users.
 */
class OfficePositionsController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(['positions' => SignChain::positions($request->user()->office_id), 'kinds' => SignChain::KINDS,
            'can_edit' => $request->user()->hasPermission('users.manage')]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'positions' => ['required', 'array', 'min:2', 'max:15'],
            'positions.*.key' => ['nullable', 'string', 'max:8'],
            'positions.*.title' => ['required', 'string', 'max:60', 'distinct'],
            'positions.*.kind' => ['required', Rule::in(SignChain::KINDS)],
        ]);
        $kinds = array_column($data['positions'], 'kind');
        if (! in_array('prepare', $kinds, true) || ! in_array('review', $kinds, true)) {
            throw ValidationException::withMessages(['positions' => app()->getLocale() === 'en'
                ? 'The chain needs at least one preparing position and one reviewing position.'
                : 'السلسلة تحتاج منصبًا واحدًا على الأقل يُعِدّ، ومنصبًا يراجع.']);
        }
        $office = Office::findOrFail($request->user()->office_id);

        return response()->json(['positions' => SignChain::save($office, $data['positions']), 'kinds' => SignChain::KINDS, 'can_edit' => true]);
    }
}
