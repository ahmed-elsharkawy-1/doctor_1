<?php

namespace App\Services\V1\Reliability;

use App\Enums\PatientLinkStatus;
use App\Models\Clinic;
use App\Models\Patient;
use App\Models\PatientLink;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Files the clinic says are one person, and files that might be.
 *
 * A patient who books from a second number gets a second file. When its full
 * name (NameKey, three parts or more) matches a file on another number, the
 * secretary is asked; nothing is decided for her. "Same person" links the
 * two, and from then the reliability rules (class, points, pauses, ban) read
 * both files as one. "Not the same" is remembered, so the pair never comes
 * up again. Files are never merged: each keeps its number, code and visits,
 * and its messages go to its own number.
 *
 * Links chain: A–B and B–C make A, B and C one person.
 */
final class PatientLinks
{
    /**
     * Ids of every file linked to this one, itself included, smallest first.
     *
     * @return list<int>
     */
    public function groupIds(Patient $patient): array
    {
        return $this->groupsFor($patient->clinic_id, [$patient->id])[$patient->id];
    }

    /**
     * The same for many files of one clinic, in two queries at most.
     *
     * @param  iterable<int>  $patientIds
     * @return array<int, list<int>> keyed by the ids asked for
     */
    public function groupsFor(int $clinicId, iterable $patientIds): array
    {
        $ids = collect($patientIds)->filter()->unique()->values();

        $pairs = PatientLink::query()
            ->where('clinic_id', $clinicId)
            ->where('status', PatientLinkStatus::LINKED)
            ->get(['patient_id', 'other_patient_id']);

        $neighbours = [];

        foreach ($pairs as $pair) {
            $neighbours[$pair->patient_id][] = $pair->other_patient_id;
            $neighbours[$pair->other_patient_id][] = $pair->patient_id;
        }

        $groups = [];

        foreach ($ids as $id) {
            $seen = [$id => true];
            $queue = [$id];

            while ($queue !== []) {
                foreach ($neighbours[array_shift($queue)] ?? [] as $next) {
                    if (! isset($seen[$next])) {
                        $seen[$next] = true;
                        $queue[] = $next;
                    }
                }
            }

            $group = array_keys($seen);
            sort($group);
            $groups[$id] = $group;
        }

        return $groups;
    }

    /**
     * Every file linked to this one, itself excluded.
     *
     * @return Collection<int, Patient>
     */
    public function linked(Patient $patient): Collection
    {
        $ids = array_values(array_diff($this->groupIds($patient), [$patient->id]));

        return Patient::query()->whereIn('id', $ids)->orderBy('id')->get();
    }

    /**
     * Files on another number with the same full name, not yet decided.
     *
     * @return Collection<int, Patient>
     */
    public function possibleMatches(Patient $patient): Collection
    {
        return collect($this->possibleMatchesFor($patient->clinic, collect([$patient]))[$patient->id] ?? []);
    }

    /**
     * The same for a day's patients at once.
     *
     * @param  Collection<int, Patient>  $patients
     * @return array<int, list<Patient>> keyed by patient id; only those with a match
     */
    public function possibleMatchesFor(Clinic $clinic, Collection $patients): array
    {
        $keys = $patients->pluck('name_key')->filter()->unique()->values();

        if ($keys->isEmpty()) {
            return [];
        }

        $sameName = $clinic->patients()
            ->whereIn('name_key', $keys)
            ->orderBy('id')
            ->get()
            ->groupBy('name_key');

        $decided = PatientLink::query()
            ->where('clinic_id', $clinic->id)
            ->whereIn('patient_id', $sameName->flatten()->pluck('id'))
            ->get(['patient_id', 'other_patient_id'])
            ->mapWithKeys(fn (PatientLink $link): array => [$link->patient_id.'-'.$link->other_patient_id => true]);

        $matches = [];

        foreach ($patients as $patient) {
            if ($patient->name_key === null) {
                continue;
            }

            $found = $sameName->get($patient->name_key, collect())
                ->filter(fn (Patient $other): bool => $other->id !== $patient->id
                    && $other->phone !== $patient->phone
                    && ! isset($decided[$this->pairKey($patient->id, $other->id)]))
                ->values()
                ->all();

            if ($found !== []) {
                $matches[$patient->id] = $found;
            }
        }

        return $matches;
    }

    /** The secretary: these two files are one person. */
    public function link(Patient $patient, Patient $other, ?User $by = null): void
    {
        $this->decide($patient, $other, PatientLinkStatus::LINKED, $by);
    }

    /**
     * The secretary: these two are different people — or a link made by
     * mistake. Either way the pair is not raised again.
     */
    public function separate(Patient $patient, Patient $other, ?User $by = null): void
    {
        $this->decide($patient, $other, PatientLinkStatus::DISMISSED, $by);
    }

    private function decide(Patient $patient, Patient $other, PatientLinkStatus $status, ?User $by): void
    {
        abort_if($patient->clinic_id !== $other->clinic_id || $patient->id === $other->id, 404);

        [$low, $high] = $patient->id < $other->id ? [$patient->id, $other->id] : [$other->id, $patient->id];

        PatientLink::query()->updateOrCreate(
            ['patient_id' => $low, 'other_patient_id' => $high],
            ['clinic_id' => $patient->clinic_id, 'status' => $status, 'decided_by' => $by?->id ?? auth()->id()],
        );
    }

    private function pairKey(int $a, int $b): string
    {
        return min($a, $b).'-'.max($a, $b);
    }
}
