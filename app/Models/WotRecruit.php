<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One recruit waiting in the barracks.
 *
 * Kept the way the Battle Pass roster is — a row per person — but with nothing
 * about where they are: a recruit is by definition not in a tank yet. What is
 * worth knowing is how they are trained (`zero_skills`, `skills`), which seat
 * they are meant for (`crew_role`, null for any) and where they came from
 * (`type`: normal, novelty, Battle Pass, Twitch CC or Holiday Ops).
 */
#[Fillable(['wot_account_id', 'wot_recruit_group_id', 'name', 'nation', 'gender', 'zero_skills', 'skills', 'crew_role', 'type'])]
class WotRecruit extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'zero_skills' => 'integer',
            'skills' => 'integer',
        ];
    }

    // Scopes

    /**
     * The most zero-skilled first, then the most trained, then by name with
     * the unnamed last.
     */
    public function scopeInDefaultOrder(Builder $query): Builder
    {
        return $query->orderByDesc('zero_skills')
            ->orderByDesc('skills')
            ->orderByRaw('name is null')
            ->orderBy('name')
            ->orderBy('id');
    }

    // Relationships

    public function account(): BelongsTo
    {
        return $this->belongsTo(WotAccount::class, 'wot_account_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(WotRecruitGroup::class, 'wot_recruit_group_id');
    }
}
