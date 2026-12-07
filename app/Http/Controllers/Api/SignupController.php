<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Role;
use Illuminate\Http\JsonResponse;

/**
 * Before signing in: the roles a new account may ask for (the sign-up page's list, for the React front end). Only the roles
 * the admin opened for sign-up; never an admin's or a client's.
 */
class SignupController extends Controller
{
    public function roles(): JsonResponse
    {
        $roles = Role::where('open_for_signup', true)->where('is_admin', false)->where('is_client', false)->orderBy('name_ar')->get();

        return response()->json(['roles' => $roles->map(fn (Role $r) => ['id' => $r->id, 'name' => app()->getLocale() === 'en' && $r->name_en ? $r->name_en : $r->name_ar,
            'name_ar' => $r->name_ar, 'name_en' => $r->name_en])->values()->all()]);
    }
}
