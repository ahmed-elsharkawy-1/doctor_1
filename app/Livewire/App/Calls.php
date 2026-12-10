<?php

namespace App\Livewire\App;

use App\Services\V1\Reliability\CallList;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Url;

/**
 * The confirmation calls for a day (tomorrow, unless she picks another):
 * every booking still to come, sorted by how likely the patient is not to
 * turn up, each with what to do. See App\Services\V1\Reliability\CallList.
 */
class Calls extends ClinicComponent
{
    /** Days from today: 0, 1 or 2. Bound to the query string. */
    #[Url(as: 'in', except: 1)]
    public int $in = 1;

    public function mount(): void
    {
        $this->requireAbility('queue.manage');
        // Part of the patient classes: no screen at a clinic without them.
        abort_unless($this->clinic()->reliability_classes_enabled, 404);
        $this->in = max(0, min(2, $this->in));
    }

    public function show(int $in): void
    {
        $this->in = max(0, min(2, $in));
    }

    public function render(): View
    {
        $this->requireAbility('queue.manage');

        $date = $this->clinic()->currentDay()->addDays($this->in);
        $calls = app(CallList::class);
        $sections = $calls->for($this->clinic(), $this->branch(), $date);

        return view('livewire.app.calls', [
            'date' => $date,
            'sections' => $sections,
            'windows' => $calls->riskyWindows($sections),
            'total' => array_sum(array_map('count', $sections)),
        ])->title(__('reliability.calls.title'));
    }
}
