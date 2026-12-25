<?php

namespace App\Services\Access;

use App\Models\AccessChange;
use App\Models\Office;
use App\Models\Role;
use App\Models\User;
use App\Services\Portal\Mailbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The accounts the two dashboards make (2026-12-24): an accounting office with its owner (the system's owner makes them),
 * and the office's employees with the Gmail they write to clients from (the office's owner makes them). Every change is in
 * the access log; a password is never kept in it.
 */
class OfficeAccounts
{
    /** What an office's own row holds, as the platform's form sends it. */
    public const OFFICE_FIELDS = ['name_ar', 'name_en', 'code', 'email', 'phone', 'country', 'payment_methods', 'access_until', 'max_users', 'max_companies', 'notes', 'status'];

    /** The office and its owner, both or neither. A new office's employees see only the companies assigned to them. */
    public function createOffice(array $data): Office
    {
        return DB::transaction(function () use ($data) {
            $office = Office::create(array_intersect_key($data, array_flip(self::OFFICE_FIELDS)) + ['status' => Office::ACTIVE, 'assigned_only' => true]);
            User::create(['office_id' => $office->id, 'name' => $data['owner_name'], 'username' => $data['owner_username'], 'password' => $data['owner_password'],
                'email' => $this->freeEmail($office->email), 'role_id' => Role::officeOwner()->id, 'status' => User::ACTIVE, 'locale' => 'ar']);
            AccessChange::record('office', $office->id, $office->name_ar, 'office_created', null, ['code' => $office->code, 'country' => $office->country, 'owner' => $data['owner_name']], null, $office->id);

            return $office;
        });
    }

    /** Changes the fields sent. An office switched off keeps its data; its people are refused at their next request (EnsureUserIsActive). */
    public function updateOffice(Office $office, array $data): Office
    {
        $before = $this->facts($office);
        $office->update(array_intersect_key($data, array_flip(self::OFFICE_FIELDS)));
        $after = $this->facts($office->refresh());
        if ($before !== $after) {
            $changed = array_keys(array_filter($after, fn ($v, $k) => $v !== $before[$k], ARRAY_FILTER_USE_BOTH));
            AccessChange::record('office', $office->id, $office->name_ar, 'office_changed', array_intersect_key($before, array_flip($changed)),
                array_intersect_key($after, array_flip($changed)), null, $office->id);
        }

        return $office;
    }

    /**
     * A new employee, active at once, with their Gmail when given (its app password is tested by a message to themselves).
     *
     * @return array{user: User, mail: array{ok: bool, message: ?string}|null}
     */
    public function createEmployee(Office $office, array $data): array
    {
        $user = DB::transaction(function () use ($office, $data) {
            // One creation at a time per office, so two at once can't both take the last place.
            $office = Office::whereKey($office->id)->lockForUpdate()->firstOrFail();
            if ($full = $office->noRoomFor('users')) {
                throw ValidationException::withMessages(['username' => $full]);
            }
            $user = User::create(['office_id' => $office->id, 'name' => $data['name'], 'username' => $data['username'], 'password' => $data['password'],
                'email' => $this->freeEmail($data['email'] ?? null), 'role_id' => $data['role_id'], 'status' => User::ACTIVE, 'locale' => 'ar']);
            AccessChange::record('user', $user->id, $user->name, 'user_created', null, ['username' => $user->username, 'role' => $user->role?->name()], null, $office->id);

            return $user;
        });

        return ['user' => $user, 'mail' => ! empty($data['app_password']) ? $this->linkGmail($user, $data['email'], $data['app_password']) : null];
    }

    /**
     * The employee's Gmail: kept encrypted (MailAccount) and tested at once.
     *
     * @return array{ok: bool, message: ?string}
     */
    public function linkGmail(User $user, string $email, string $appPassword): array
    {
        [, $host, $port, $security, , $imap] = config('mail_providers.gmail');
        $test = Mailbox::save($user, ['provider' => 'gmail', 'from_address' => $email, 'from_name' => $user->name, 'host' => $host, 'port' => $port,
            'security' => $security, 'username' => $email, 'password' => $appPassword, 'imap_host' => $imap], true);
        $user->email === null && ($free = $this->freeEmail($email)) && $user->update(['email' => $free]);
        AccessChange::record('user', $user->id, $user->name, 'mailbox_linked', null, ['email' => $email], null, $user->office_id);
        $why = $test['test'] ?? $test['imap'];

        return ['ok' => $why === null, 'message' => $why];
    }

    /** A new password, and out of every session and API key of theirs. */
    public function setPassword(User $user, string $password): void
    {
        $user->update(['password' => $password]);
        $user->signOutEverywhere();
        AccessChange::record('user', $user->id, $user->name, 'password_set', null, null, null, $user->office_id);
    }

    /** users.email is unique over the site: taken by another account, the new one goes without it. */
    private function freeEmail(?string $email): ?string
    {
        return $email && ! User::where('email', $email)->exists() ? $email : null;
    }

    private function facts(Office $office): array
    {
        return array_intersect_key($office->attributesToArray(), array_flip(self::OFFICE_FIELDS));
    }
}
