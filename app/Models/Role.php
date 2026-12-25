<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/** A set of permissions the admin gives to users; an admin role has every permission. */
class Role extends Model
{
    protected $fillable = ['name_ar', 'name_en', 'is_admin', 'open_for_signup', 'is_client', 'sign_level', 'key'];

    protected $casts = ['is_admin' => 'boolean', 'open_for_signup' => 'boolean', 'is_client' => 'boolean'];

    /** The role given to a client's portal user (its only permission is portal.use). */
    public static function client(): ?self
    {
        return self::where('is_client', true)->orderBy('id')->first();
    }

    /** The role of an accounting office's owner: an administrator inside their office (User::PLATFORM_ONLY keeps the site's own out). */
    public static function officeOwner(): self
    {
        return self::firstOrCreate(['key' => 'office_owner'], ['name_ar' => 'مالك المكتب', 'name_en' => 'Office owner', 'is_admin' => true, 'open_for_signup' => false]);
    }

    /** The administrator's role of the platform's own office. */
    public static function administrator(): self
    {
        return self::where('is_admin', true)->where('is_client', false)->whereNull('key')->orderBy('id')->first()
            ?? self::create(['name_ar' => 'مدير النظام', 'name_en' => 'Administrator', 'is_admin' => true, 'open_for_signup' => false]);
    }

    /** The staff roles an office gives: its own administrator's is «office owner», the platform's «administrator» (never both). */
    public static function forOffice(?Office $office)
    {
        $platform = $office === null || $office->is_platform;

        return self::where('is_client', false)->where(fn ($q) => $q->where('is_admin', false)
            ->orWhere(fn ($w) => $platform ? $w->whereNull('key') : $w->where('key', 'office_owner'))
            // One its people already hold stays listed.
            ->orWhereHas('users', fn ($u) => $u->where('office_id', $office?->id)))->orderByDesc('is_admin')->orderBy('id');
    }

    /** Every permission key the app knows (config/permissions.php). */
    public static function catalogue(): array
    {
        return array_merge(...array_values(config('permissions')));
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** The role's permission keys; all of them for an admin role. */
    public function permissions(): array
    {
        if ($this->is_admin) {
            return self::catalogue();
        }

        return $this->permissionCache ??= DB::table('role_permissions')->where('role_id', $this->id)->pluck('permission')->all();
    }

    public function allows(string $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }

    /** Replaces the role's permissions; unknown keys are dropped. */
    public function syncPermissions(array $keys): void
    {
        $keys = array_values(array_intersect(self::catalogue(), $keys));
        DB::transaction(function () use ($keys) {
            DB::table('role_permissions')->where('role_id', $this->id)->delete();
            DB::table('role_permissions')->insert(array_map(fn ($k) => ['role_id' => $this->id, 'permission' => $k], $keys));
        });
        $this->permissionCache = null;
    }

    /** The role's sign-off level in words (B3): المراجع / مدير المراجعة / الشريك; null without one. */
    public function levelName(): ?string
    {
        return $this->sign_level ? __("access.levels.{$this->sign_level}") : null;
    }

    /** The role's name in the page's language. */
    public function name(): string
    {
        return app()->getLocale() === 'en' && $this->name_en ? $this->name_en : $this->name_ar;
    }

    private ?array $permissionCache = null;
}
