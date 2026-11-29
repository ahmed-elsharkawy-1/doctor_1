<?php

namespace App\Filament\Admin\Resources\Users\Pages;

use App\Filament\Admin\Resources\Users\UserResource;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    // Records are deactivated, never deleted: history references them.
    protected static string $resource = UserResource::class;

    /**
     * Which of its clinics the login owns, for the form to show.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['owned_clinics'] = $this->record->clinics()->wherePivot('is_owner', true)->pluck('clinics.id')->all();

        return $data;
    }

    /**
     * The branches select only saves what it shows: drop assignments to
     * branches of clinics the account left, or all of them once it is the
     * doctor, who needs none (ELA-17). Then which clinics an owner owns.
     */
    protected function afterSave(): void
    {
        $this->record->pruneBranches();

        // Which of its clinics an owner owns: asked only when it has several.
        $several = $this->record->is_owner && count((array) ($this->data['clinics'] ?? [])) > 1;
        $this->record->syncOwnership($several ? (array) ($this->data['owned_clinics'] ?? []) : null);
    }
}
