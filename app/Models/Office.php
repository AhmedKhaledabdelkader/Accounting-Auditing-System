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

    protected $fillable = ['name_ar', 'name_en', 'code', 'is_platform', 'status', 'profile'];

    protected $casts = ['is_platform' => 'boolean', 'profile' => 'array'];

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

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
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
