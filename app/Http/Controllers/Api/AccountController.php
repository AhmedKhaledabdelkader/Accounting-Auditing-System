<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;

/** The signed-in user's own account over the API (the page's form, for the React front end): changing the password. */
class AccountController extends Controller
{
    /** The current password, then the new one twice; the same rules as the account page. Other API keys stay valid. */
    public function password(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
        ]);
        $request->user()->update(['password' => $data['password']]);

        return response()->json(['message' => __('auth_pages.account.password_saved')]);
    }
}
