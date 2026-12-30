<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An accounting office. Its code is typed with the username and password on the sign-in page; its users, clients,
 * reports and classification runs are its own. The platform office runs the site (roles and offices are its to manage).
 */
class Office extends Model
{
    public const ACTIVE = 'active';
    public const DISABLED = 'disabled';

    /** 2–20 lowercase Latin letters, digits or dashes, starting with a letter or digit. */
    public const CODE_RULE = 'regex:/^[a-z0-9][a-z0-9-]{1,19}$/';

    /** The Arab countries (ISO 3166-1 alpha-2); the front end has the same list with their names and flags. */
    public const COUNTRIES = ['SA', 'AE', 'KW', 'QA', 'BH', 'OM', 'YE', 'EG', 'JO', 'IQ', 'SY', 'LB', 'PS', 'SD', 'LY', 'TN', 'DZ', 'MA', 'MR', 'SO', 'DJ', 'KM'];

    /** How an office may pay for its subscription: noted on the office only, nothing is collected yet (2026-12-24). */
    public const PAYMENT_WAYS = ['bank_transfer', 'mada', 'card', 'apple_pay', 'stc_pay', 'cash'];

    /** An office whose access ends within this many days is «ending soon». */
    public const ENDING_SOON_DAYS = 14;

    protected $fillable = ['name_ar', 'name_en', 'code', 'is_platform', 'status', 'profile', 'country', 'email', 'phone', 'payment_methods',
        'access_until', 'max_users', 'max_companies', 'notes', 'assigned_only'];

    /** As the table's default, so an office just made reads as on before it is read back. */
    protected $attributes = ['status' => self::ACTIVE];

    protected $casts = ['is_platform' => 'boolean', 'profile' => 'array', 'payment_methods' => 'array', 'access_until' => 'date:Y-m-d',
        'max_users' => 'integer', 'max_companies' => 'integer', 'assigned_only' => 'boolean'];

    /** The details its letters and auditor's reports carry (the office's profile page); what is not given is empty. */
    public const PROFILE_FIELDS = ['firm_name', 'firm_title', 'license', 'city', 'address', 'email', 'phone'];

    /**
     * The office's details for its documents: the firm's legal name (first line) and title (second line, «محاسبون ومراجعون
     * قانونيون»), its licence, city, address, email, phone and its partners who sign (name, licence).
     *
     * @return array{firm_name: string, firm_title: string, license: string, city: string, address: string, email: string, phone: string, partners: list<array{name: string, license: string}>}
     */
    public function documentProfile(): array
    {
        $p = (array) ($this->profile ?? []);
        $out = [];
        foreach (self::PROFILE_FIELDS as $f) {
            $out[$f] = trim((string) ($p[$f] ?? ''));
        }
        $out['firm_name'] = $out['firm_name'] !== '' ? $out['firm_name'] : (string) $this->name_ar;
        $out['firm_title'] = $out['firm_title'] !== '' ? $out['firm_title'] : 'محاسبون ومراجعون قانونيون';
        // An office named with its title («مكتب س محاسبون ومراجعون قانونيون»): the title once, on its own line.
        $name = preg_replace('/\s+/u', ' ', $out['firm_name']);
        $title = preg_replace('/\s+/u', ' ', $out['firm_title']);
        if ($name !== $title && str_ends_with($name, ' '.$title)) {
            $out['firm_name'] = trim(mb_substr($name, 0, mb_strlen($name) - mb_strlen($title)));
        }
        $out['partners'] = array_values(array_filter(array_map(fn ($x) => ['name' => trim((string) ($x['name'] ?? '')), 'license' => trim((string) ($x['license'] ?? ''))],
            (array) ($p['partners'] ?? [])), fn ($x) => $x['name'] !== ''));

        return $out;
    }

    protected function setCodeAttribute(?string $value): void
    {
        $this->attributes['code'] = $value === null ? null : mb_strtolower(trim($value));
    }

    public static function byCode(?string $code): ?self
    {
        $code = mb_strtolower(trim((string) $code));

        return $code === '' ? null : self::where('code', $code)->first();
    }

    /** On, and its access has not ended: only then do its staff and clients get in. */
    public function isActive(): bool
    {
        return $this->status === self::ACTIVE && ! $this->hasExpired();
    }

    /** The last day of access is over. The platform's own office never ends. */
    public function hasExpired(): bool
    {
        return ! $this->is_platform && $this->access_until !== null && $this->access_until->endOfDay()->isPast();
    }

    /** Why nobody of this office gets in now: its access ended, or it was switched off. */
    public function closedMessage(): string
    {
        return __($this->status === self::ACTIVE && $this->hasExpired() ? 'auth_pages.login.office_expired' : 'auth_pages.login.office_disabled');
    }

    /** Days of access left (0 on the last day, never below); null: no end. */
    public function daysLeft(): ?int
    {
        return $this->is_platform || $this->access_until === null ? null : max(0, (int) now()->startOfDay()->diffInDays($this->access_until, false));
    }

    /** Active staff (not clients), against max_users. */
    public function staffCount(): int
    {
        return $this->users()->whereNull('company_id')->where('status', User::ACTIVE)->count();
    }

    /** Why one more active employee, or company, is refused (the office's limit is reached); null when there is room. */
    public function noRoomFor(string $what): ?string
    {
        [$max, $used] = $what === 'users' ? [$this->max_users, fn () => $this->staffCount()]
            : [$this->max_companies, fn () => Company::withoutGlobalScopes()->where('office_id', $this->id)->count()];

        return $max !== null && $used() >= $max ? __("access.limit_{$what}", ['max' => $max]) : null;
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function name(): string
    {
        return app()->getLocale() === 'en' && $this->name_en ? $this->name_en : $this->name_ar;
    }
}
