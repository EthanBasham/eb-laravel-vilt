<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A named group on the Recruits tab, which recruits are dragged into.
 *
 * Only a name: what a group is for is whatever its name says. A recruit is in
 * one group or none, and deleting a group returns its recruits to ungrouped.
 */
#[Fillable(['wot_account_id', 'name'])]
class WotRecruitGroup extends Model
{
    // Scopes

    /**
     * In the order they were made, so a new group lands at the end.
     */
    public function scopeInDefaultOrder(Builder $query): Builder
    {
        return $query->orderBy('id');
    }

    // Relationships

    public function account(): BelongsTo
    {
        return $this->belongsTo(WotAccount::class, 'wot_account_id');
    }

    /** @return HasMany<WotRecruit, $this> */
    public function recruits(): HasMany
    {
        return $this->hasMany(WotRecruit::class);
    }
}
