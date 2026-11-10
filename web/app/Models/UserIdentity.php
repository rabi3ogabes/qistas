<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One way in through another service: this person is that Google or Microsoft account.
 *
 * It is owned by the person, not by a workspace (one person can belong to several), so, like SignInEvent, it has no
 * BelongsToTenant and no tenant_id. A person has at most one identity per provider, and one provider account belongs to
 * one person (both are unique indexes). The e-mail the provider reported is kept for display only and is never used to
 * find or merge accounts. Deleted with the person.
 *
 * @property string $id
 * @property string $user_id
 * @property string $provider google or microsoft
 * @property string $subject the provider's stable id for the person
 * @property string|null $tenant_ref the provider's organisation id, where it has one
 * @property string|null $email what the provider reported, for display
 * @property bool $email_verified
 * @property Carbon $created_at
 * @property Carbon|null $last_used_at
 */
#[Fillable(['provider', 'subject', 'tenant_ref', 'email', 'email_verified', 'last_used_at'])]
class UserIdentity extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'email_verified' => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }
}
