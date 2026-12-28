<?php

namespace App\Livewire\Admin;

use App\Enums\TicketPriority;
use App\Models\BusinessHour;
use App\Models\Company;
use App\Models\Holiday;
use App\Models\Project;
use App\Models\SlaPolicy;
use App\Services\TicketManager;
use App\Support\BusinessCalendar;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

#[Title('Business Hours')]
class BusinessHours extends Component
{
    /**
     * The office week, keyed by ISO weekday (1 = Monday).
     *
     * @var array<int, array{open: bool, opens_at: string, closes_at: string}>
     */
    public array $days = [];

    public string $holidayDate = '';

    public string $holidayName = '';

    public string $stopCompany = '';

    /** Empty stops every system of the client. */
    public string $stopProject = '';

    public string $stopFrom = '';

    public function mount(): void
    {
        $hours = BusinessHour::query()->get()->keyBy('weekday');

        foreach (range(1, 7) as $weekday) {
            $hour = $hours->get($weekday);

            $this->days[$weekday] = [
                'open' => $hour !== null,
                'opens_at' => $hour ? substr($hour->opens_at, 0, 5) : '09:00',
                'closes_at' => $hour ? substr($hour->closes_at, 0, 5) : '18:00',
            ];
        }

        $this->stopFrom = $this->localNow->format('Y-m-d');
    }

    public function saveHours(TicketManager $manager): void
    {
        $rules = [];

        foreach (range(1, 7) as $weekday) {
            if ($this->days[$weekday]['open'] ?? false) {
                $rules["days.{$weekday}.opens_at"] = ['required', 'date_format:H:i'];
                $rules["days.{$weekday}.closes_at"] = ['required', 'date_format:H:i', "after:days.{$weekday}.opens_at"];
            }
        }

        $this->validate($rules, [
            'days.*.closes_at.after' => __('Closing time must be after opening time.'),
        ], ['days.*.opens_at' => __('opening time'), 'days.*.closes_at' => __('closing time')]);

        DB::transaction(function () {
            BusinessHour::query()->delete();

            foreach ($this->days as $weekday => $day) {
                if ($day['open']) {
                    BusinessHour::create(['weekday' => $weekday, 'opens_at' => $day['opens_at'], 'closes_at' => $day['closes_at']]);
                }
            }
        });

        // A week with no open days never fires a model event, so flush explicitly.
        BusinessCalendar::flush();

        $this->recalculated($manager, __('Business hours saved.'));
    }

    public function addHoliday(TicketManager $manager): void
    {
        $this->validate([
            'holidayDate' => [
                'required',
                'date_format:Y-m-d',
                function (string $attribute, mixed $value, \Closure $fail) {
                    if (Holiday::query()->whereDate('date', $value)->exists()) {
                        $fail(__('That date is already a holiday.'));
                    }
                },
            ],
            'holidayName' => ['required', 'string', 'max:100'],
        ], attributes: ['holidayDate' => __('date'), 'holidayName' => __('name')]);

        Holiday::create(['date' => $this->holidayDate, 'name' => $this->holidayName]);

        $this->reset('holidayDate', 'holidayName');
        unset($this->holidays);

        $this->recalculated($manager, __('Holiday added.'));
    }

    public function deleteHoliday(Holiday $holiday, TicketManager $manager): void
    {
        $holiday->delete();
        unset($this->holidays);

        $this->recalculated($manager, __('Holiday removed.'));
    }

    public function updatedStopCompany(): void
    {
        $this->stopProject = '';
    }

    /**
     * Refuse new tickets for a client, or for one of its systems, from the chosen day.
     * Saving one that is already on the list changes its date.
     */
    public function stopTickets(): void
    {
        $this->validate([
            'stopCompany' => ['required', Rule::exists('companies', 'id')],
            'stopProject' => ['nullable', Rule::exists('projects', 'id')->where('company_id', $this->stopCompany)],
            'stopFrom' => ['required', 'date_format:Y-m-d'],
        ], attributes: ['stopCompany' => __('client'), 'stopProject' => __('system'), 'stopFrom' => __('date')]);

        $target = $this->stopProject !== ''
            ? Project::query()->findOrFail($this->stopProject)
            : Company::query()->findOrFail($this->stopCompany);

        $target->update(['tickets_stopped_from' => $this->stopFrom]);

        $this->reset('stopCompany', 'stopProject');
        $this->stopFrom = $this->localNow->format('Y-m-d');
        unset($this->stoppedCompanies, $this->stoppedProjects);

        Flux::toast(variant: 'success', text: $target->hasStoppedNewTickets()
            ? __('New tickets are stopped for :name.', ['name' => $target->name])
            : __('New tickets for :name will stop on :date.', ['name' => $target->name, 'date' => $target->tickets_stopped_from->translatedFormat('d M Y')]));
    }

    public function allowCompany(Company $company): void
    {
        $this->allowTickets($company);
    }

    public function allowProject(Project $project): void
    {
        $this->allowTickets($project);
    }

    protected function allowTickets(Company|Project $target): void
    {
        $target->update(['tickets_stopped_from' => null]);
        unset($this->stoppedCompanies, $this->stoppedProjects);

        Flux::toast(variant: 'success', text: __('The stop on :name is removed.', ['name' => $target->name]));
    }

    /**
     * Clients to choose from; inactive ones cannot submit tickets anyway.
     *
     * @return Collection<int, Company>
     */
    #[Computed]
    public function companies(): Collection
    {
        return Company::query()->where('is_active', true)->orderBy('name')->get();
    }

    /**
     * Active systems of the client chosen in the stop form.
     *
     * @return Collection<int, Project>
     */
    #[Computed]
    public function companyProjects(): Collection
    {
        return Project::query()
            ->where('is_active', true)
            ->where('company_id', (int) $this->stopCompany)
            ->orderBy('name')
            ->get();
    }

    /**
     * Clients stopped as a whole, now or from a later date.
     *
     * @return Collection<int, Company>
     */
    #[Computed]
    public function stoppedCompanies(): Collection
    {
        return Company::query()->whereNotNull('tickets_stopped_from')->orderBy('name')->get();
    }

    /**
     * Systems stopped on their own, now or from a later date.
     *
     * @return Collection<int, Project>
     */
    #[Computed]
    public function stoppedProjects(): Collection
    {
        return Project::query()->with('company')->whereNotNull('tickets_stopped_from')->orderBy('name')->get();
    }

    /**
     * Holidays from the start of last year onwards, so the list stays short.
     *
     * @return Collection<int, Holiday>
     */
    #[Computed]
    public function holidays(): Collection
    {
        return Holiday::query()
            ->where('date', '>=', now()->subYear()->startOfYear())
            ->orderBy('date')
            ->get();
    }

    /**
     * Priorities set to run on business hours, for the summary at the top.
     *
     * @return list<TicketPriority>
     */
    #[Computed]
    public function businessPriorities(): array
    {
        return array_values(array_filter(TicketPriority::cases(), fn (TicketPriority $priority) => SlaPolicy::usesBusinessHours($priority)));
    }

    #[Computed]
    public function calendar(): BusinessCalendar
    {
        return app(BusinessCalendar::class);
    }

    /**
     * The current moment in the office's own timezone.
     */
    #[Computed]
    public function localNow(): CarbonImmutable
    {
        return now()->setTimezone($this->calendar->timezone());
    }

    /**
     * Re-time open tickets against the new calendar and report back.
     */
    protected function recalculated(TicketManager $manager, string $message): void
    {
        unset($this->calendar, $this->businessPriorities);

        $moved = $manager->recalculateOpenDueDates();

        Flux::toast(variant: 'success', text: $moved > 0
            ? $message.' '.trans_choice('Deadlines updated on :count open ticket.|Deadlines updated on :count open tickets.', $moved)
            : $message);
    }
}
