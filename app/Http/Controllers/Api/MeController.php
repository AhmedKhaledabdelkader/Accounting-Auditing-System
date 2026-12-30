<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Support\Llm\AiBudget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Who is signed in (FE-18): the user, their office and role, and what they may do, so a client shows only what it can
 * call. `permissions` is the list the API checks (config/permissions.php); `abilities` the same as a map, for lookups.
 */
class MeController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(self::present($request->user()));
    }

    public static function present(User $user): array
    {
        $granted = array_values(array_filter(Role::catalogue(), fn (string $p) => $user->hasPermission($p)));
        $office = $user->office;
        $company = $user->isClient() ? $user->company : null;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'email' => $user->email,
            'locale' => $user->locale ?: config('app.locale'),
            'status' => $user->status,
            'kind' => $user->isClient() ? 'client' : 'staff',
            // 2026-12-24: whose dashboard opens (super_admin, office_owner, employee, client).
            'account_type' => $user->accountType(),
            'is_admin' => $user->isAdmin(),
            'office' => $office ? ['id' => $office->id, 'code' => $office->code, 'name_ar' => $office->name_ar, 'name_en' => $office->name_en, 'is_platform' => (bool) $office->is_platform] : null,
            'company' => $company ? ['id' => $company->id, 'name_ar' => $company->name_ar] : null,
            'role' => $user->role ? ['id' => $user->role->id, 'name' => $user->role->name(), 'is_admin' => (bool) $user->role->is_admin,
                'sign_level' => $user->role->sign_level] : null,
            // B3: the client files whose team the user is on («ملفاتي»).
            'my_files' => $user->id !== null && ! $user->isClient() ? count(\App\Services\Access\Team::filesOf($user)) : 0,
            'permissions' => $granted,
            'abilities' => array_fill_keys($granted, true) ?: new \stdClass,
            'ai_budget' => $user->id !== null ? AiBudget::of($user->id) : null,
        ];
    }
}
