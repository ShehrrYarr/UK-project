<?php

use App\Livewire\Concerns\ManagesTeam;
use App\Models\StaffTask;
use App\Services\Team\{StaffTasks, TeamAccess};
use App\Support\{TeamJson, Week};
use Livewire\Attributes\{Title, Url};
use Livewire\Volt\Component;

new #[Title('Tasks')] class extends Component
{
    use ManagesTeam;

    #[Url(except: '')]
    public string $date = '';

    public ?int $editing = null;

    /** @var array<string, mixed> */
    public array $form = ['title' => '', 'details' => '', 'lines' => '', 'for' => 'branch', 'user_ids' => [], 'repeat' => 'daily', 'weekdays' => [], 'starts_on' => '', 'ends_on' => '', 'due' => '', 'needs_photo' => false];

    public function with(StaffTasks $tasks, TeamAccess $access): array
    {
        $json = new TeamJson($this->me());

        return ['day' => $this->day(), 'staff' => $access->staffOf($this->shop())->pluck('name', 'id'),
            'tasks' => $tasks->forShop($this->shop(), $this->day())->map(fn (StaffTask $task) => $json->taskForManager($task, $this->day()))];
    }

    public function edit(?int $id = null): void
    {
        $this->editing = $id;
        $this->reset('form');
        $this->form['starts_on'] = $this->day();
        if ($id) {
            $task = StaffTask::with('people')->findOrFail($id);
            $this->form = ['title' => $task->title, 'details' => (string) $task->details, 'lines' => implode("\n", array_column($task->lines, 'text')), 'for' => $task->for_branch ? 'branch' : 'people',
                'user_ids' => array_map(strval(...), $task->people->modelKeys()), 'repeat' => $task->repeats, 'weekdays' => array_map(strval(...), $task->weekdays ?? []), 'starts_on' => $task->starts_on->toDateString(),
                'ends_on' => (string) $task->ends_on?->toDateString(), 'due' => substr((string) $task->due, 0, 5), 'needs_photo' => $task->needs_photo];
        }
        $this->openModal('task');
    }

    public function save(StaffTasks $tasks): void
    {
        $text = $this->form['lines'];
        $this->form['lines'] = preg_split('/\R/', (string) $text);
        try {
            $data = $this->validate(StaffTasks::rules('form.'), ['form.user_ids.required_if' => 'Choose who should do this.', 'form.weekdays.required_if' => 'Choose at least one day.', 'form.lines.max' => 'At most 50 lines.', 'form.lines.*.max' => 'A line can have at most 200 letters.'],
                ['form.title' => 'title', 'form.starts_on' => 'day', 'form.ends_on' => 'last day', 'form.due' => 'time'])['form'];
        } finally {
            $this->form['lines'] = $text;
        }
        $this->attempt(fn () => $tasks->save($this->me(), $this->shop(), $data, $this->editing ? StaffTask::findOrFail($this->editing) : null), 'Task saved.', 'task');
    }

    public function delete(int $id): void
    {
        StaffTask::findOrFail($id)->delete();
        $this->toast('Task deleted. It stays in the days before.');
    }

    private function day(): string
    {
        return preg_match('/^\d{4}-\d\d-\d\d$/', $this->date) && strtotime($this->date) ? $this->date : Week::today();
    }
}; ?>

<div>
    <x-ui.header title="Tasks" parent="Team">
        <button type="button" class="btn btn-primary" wire:click="edit"><i class="ri-add-line me-1"></i>New task</button>
    </x-ui.header>
    <div class="hstack gap-2 mb-4">
        @php($move = fn (int $days) => date('Y-m-d', strtotime("{$day} {$days} day")))
        <button type="button" class="btn btn-light icon-btn-sm" wire:click="$set('date', '{{ $move(-1) }}')" aria-label="Day before"><i class="ri-arrow-left-s-line"></i></button>
        <span class="fw-medium">{{ $day === Week::today() ? 'Today, ' : '' }}{{ date('l j F', strtotime($day)) }}</span>
        <button type="button" class="btn btn-light icon-btn-sm" wire:click="$set('date', '{{ $move(1) }}')" aria-label="Next day"><i class="ri-arrow-right-s-line"></i></button>
    </div>
    <div class="row g-4">
        @forelse ($tasks as $task)
            <div class="col-md-6 col-xxl-4" wire:key="task-{{ $task['id'] }}">
                <div class="card h-100 mb-0"><div class="card-body">
                    <div class="hstack justify-content-between align-items-start mb-2">
                        <h5 class="mb-0">{{ $task['title'] }}</h5>
                        @if ($task['done_count'] >= $task['expected']) <x-ui.badge color="success">Done</x-ui.badge>
                        @elseif ($task['overdue']) <x-ui.badge color="danger">Not done</x-ui.badge>
                        @else <x-ui.badge color="secondary">{{ $task['expected'] > 1 ? "{$task['done_count']} of {$task['expected']}" : 'Open' }}</x-ui.badge> @endif
                    </div>
                    <div class="text-muted fs-12 mb-2">{{ $task['for'] === 'branch' ? 'Whole branch' : collect($task['people'])->pluck('name')->join(', ') }}{{ $task['due'] ? ', by '.$task['due'] : '' }}{{ $task['needs_photo'] ? ', with a photo' : '' }}</div>
                    @if ($task['details']) <p class="mb-2">{{ $task['details'] }}</p> @endif
                    @foreach ($task['runs'] as $run)
                        <div class="border-top pt-2 mt-2">
                            {{ $run['user']['name'] }}: {{ $run['done_at'] ? 'done at '.date_create($run['done_at'])->format('H:i') : count($run['checked']).' of '.count($task['lines']).' ticked' }}
                            @if ($run['note']) <div class="fst-italic">{{ $run['note'] }}</div> @endif
                            @if ($run['photo']) <a href="{{ route('shop.tasks.photo', ['run' => $run['id']]) }}" target="_blank" rel="noopener"><img src="{{ route('shop.tasks.photo', ['run' => $run['id']]) }}" alt="Photo of {{ $task['title'] }}" class="rounded mt-2 d-block" style="height: 110px" loading="lazy"></a> @endif
                        </div>
                    @endforeach
                    @if ($task['lines'] && ! $task['runs']) <ul class="text-muted mb-0 ps-4">@foreach ($task['lines'] as $line) <li>{{ $line['text'] }}</li> @endforeach</ul> @endif
                    @if ($task['deleted']) <div class="text-muted fs-12 mt-2">This task has been deleted.</div>
                    @else
                        <div class="mt-3">
                            <x-ui.action icon="ri-pencil-line" label="Edit" wire:click="edit({{ $task['id'] }})" />
                            <x-ui.action icon="ri-delete-bin-line" color="danger" label="Delete" x-on:click="$confirm('Nobody sees it any more from now on. What was done stays.', () => $wire.delete({{ $task['id'] }}), { button: 'Delete' })" />
                        </div>
                    @endif
                </div></div>
            </div>
        @empty
            <div class="col-12"><div class="card card-body text-center text-muted py-8">No tasks for this day.</div></div>
        @endforelse
    </div>

    <x-ui.modal id="task" size="lg" :title="$editing ? 'Edit task' : 'New task'" submit="save">
        <x-ui.input label="Title" model="form.title" placeholder="Clean the fryer" required />
        <x-ui.textarea label="Details" model="form.details" />
        <x-ui.textarea label="Checklist" model="form.lines" rows="4" hint="One line for each step. Everything must be ticked before the task is done." />
        <div class="row">
            <x-ui.select col="col-md-6 mb-4" label="Who" model="form.for" :options="['branch' => 'Whole branch, one person does it', 'people' => 'Certain people, each of them does it']" live />
            <x-ui.select col="col-md-6 mb-4" label="How often" model="form.repeat" :options="StaffTask::REPEATS" live />
            @if ($form['for'] === 'people') <x-ui.choices col="col-12 mb-4" label="People" model="form.user_ids" :options="$staff" multiple required /> @endif
            @if ($form['repeat'] === 'weekdays')
                <x-ui.field col="col-12 mb-4" label="Days" model="form.weekdays" required>
                    <div class="d-flex flex-wrap gap-3">@foreach (['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'] as $i => $name)
                        <label class="form-check"><input type="checkbox" class="form-check-input" value="{{ $i + 1 }}" wire:model="form.weekdays"> {{ $name }}</label>
                    @endforeach</div>
                </x-ui.field>
            @endif
            <x-ui.input col="col-md-4 mb-4" :label="$form['repeat'] === 'once' ? 'Day' : 'First day'" model="form.starts_on" type="date" required />
            @if ($form['repeat'] !== 'once') <x-ui.input col="col-md-4 mb-4" label="Last day" model="form.ends_on" type="date" hint="Empty: until you delete it." /> @endif
            <x-ui.input col="col-md-4 mb-4" label="Done by" model="form.due" type="time" />
        </div>
        <x-ui.switch label="A photo is needed" model="form.needs_photo" :hint="'Photos are deleted after '.\App\Models\StaffTaskRun::PHOTO_DAYS.' days.'" />
    </x-ui.modal>
</div>
