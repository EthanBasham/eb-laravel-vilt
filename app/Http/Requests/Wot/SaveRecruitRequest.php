<?php

namespace App\Http\Requests\Wot;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A recruit, on the way in or on the way to being edited.
 *
 * Every field is optional, adding included: a recruit needs no name, and the
 * columns default to a one-skill recruit with no zero-skills, for any role. An
 * edit sends the one field that changed.
 */
class SaveRecruitRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'nullable', 'string', 'max:100'],
            // The group the recruit is in, or null for none. Only the
            // account's own groups: another's id is as good as unknown.
            'wot_recruit_group_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('wot_recruit_groups', 'id')->where('wot_account_id', $this->user()?->wotAccount?->id),
            ],
            'nation' => ['sometimes', 'nullable', Rule::in(array_keys((array) config('wargaming.nations')))],
            'gender' => ['sometimes', 'nullable', Rule::in(array_keys((array) config('wargaming.crew_genders')))],
            // Zeroed-out XP steps, as on a crew member: see UpdateTankCrewRequest.
            'zero_skills' => ['sometimes', 'integer', 'min:0', 'max:2'],
            // Trained skills, as the game counts them on a recruit.
            'skills' => ['sometimes', 'integer', 'min:0', 'max:6'],
            // Null is any role.
            'crew_role' => ['sometimes', 'nullable', Rule::in(array_keys((array) config('wargaming.crew_roles')))],
            'type' => ['sometimes', Rule::in(array_keys((array) config('wargaming.crew_recruit_types')))],
        ];
    }
}
