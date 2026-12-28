<?php

namespace Tests\Feature;

use App\Livewire\Admin\BusinessHours;
use App\Livewire\Tickets\Create;
use App\Models\Company;
use App\Models\Project;
use App\Models\Ticket;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class StopNewTicketsTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $client;

    protected Company $company;

    protected Project $payroll;

    protected Project $booking;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        config(['sla.timezone' => 'Asia/Kuala_Lumpur']);
        $this->travelTo(CarbonImmutable::parse('2026-12-28 10:00', 'Asia/Kuala_Lumpur'));

        $this->admin = User::factory()->admin()->create();
        $this->company = Company::factory()->create(['name' => 'Acme']);
        $this->payroll = Project::factory()->for($this->company)->create(['name' => 'Payroll']);
        $this->booking = Project::factory()->for($this->company)->create(['name' => 'Booking']);
        $this->client = User::factory()->client($this->company)->create();
    }

    protected function submit(Project $project): Testable
    {
        return $this->fillReport($project)->call('save');
    }

    protected function fillReport(Project $project): Testable
    {
        return Livewire::actingAs($this->client)->test(Create::class)
            ->set('project_id', (string) $project->id)
            ->set('title', 'Export fails')
            ->set('description', 'The export button returns an error');
    }

    public function test_stopping_one_system_leaves_the_others_open(): void
    {
        Livewire::actingAs($this->admin)->test(BusinessHours::class)
            ->assertSet('stopFrom', '2026-12-28')
            ->set('stopCompany', (string) $this->company->id)
            ->set('stopProject', (string) $this->payroll->id)
            ->call('stopTickets')
            ->assertHasNoErrors()
            ->assertSet('stopCompany', '')
            ->assertSeeInOrder(['Acme', 'Payroll', 'Stopped', 'Allow again']);

        $this->submit($this->payroll)->assertHasErrors('project_id')->assertSee('This system is not accepting new tickets.');
        $this->assertDatabaseCount('tickets', 0);

        $this->submit($this->booking)->assertHasNoErrors()->assertSee('No longer accepting new tickets: Payroll.');
        $this->assertDatabaseCount('tickets', 1);
    }

    public function test_stopping_a_client_stops_all_its_systems_and_says_why(): void
    {
        $other = Project::factory()->create();

        Livewire::actingAs($this->admin)->test(BusinessHours::class)
            ->set('stopCompany', (string) $this->company->id)
            ->call('stopTickets')
            ->assertHasNoErrors();

        $this->actingAs($this->client)->get(route('tickets.create'))
            ->assertOk()
            ->assertSee('New tickets are no longer accepted')
            ->assertSee('Booking and Payroll')
            ->assertDontSee('Submit ticket');
        $this->submit($this->payroll)->assertHasErrors('project_id');
        $this->submit($this->booking)->assertHasErrors('project_id');

        $this->client = User::factory()->client($other->company)->create();
        $this->submit($other)->assertHasNoErrors();
        $this->assertSame($other->id, Ticket::query()->sole()->project_id);
    }

    public function test_a_form_left_open_is_refused_once_the_stop_begins(): void
    {
        $form = $this->fillReport($this->payroll);

        $this->payroll->update(['tickets_stopped_from' => '2026-12-28']);

        $form->call('save')->assertHasErrors('project_id');
        $this->assertDatabaseCount('tickets', 0);
    }

    public function test_a_future_stop_begins_at_midnight_office_time(): void
    {
        Livewire::actingAs($this->admin)->test(BusinessHours::class)
            ->set('stopCompany', (string) $this->company->id)
            ->set('stopFrom', '2027-01-01')
            ->call('stopTickets')
            ->assertHasNoErrors()
            ->assertSeeInOrder(['Acme', 'All systems', 'Scheduled']);

        $this->travelTo(CarbonImmutable::parse('2026-12-31 23:59', 'Asia/Kuala_Lumpur'));
        $this->submit($this->payroll)->assertHasNoErrors();

        $this->travelTo(CarbonImmutable::parse('2027-01-01 00:00', 'Asia/Kuala_Lumpur'));
        $this->submit($this->payroll)->assertHasErrors('project_id');
    }

    public function test_systems_of_one_client_can_stop_on_different_dates(): void
    {
        $portal = Project::factory()->for($this->company)->create(['name' => 'Portal']);
        $page = Livewire::actingAs($this->admin)->test(BusinessHours::class);

        foreach ([[$this->payroll, '2027-01-01'], [$this->booking, '2027-04-01']] as [$project, $date]) {
            $page->set('stopCompany', (string) $this->company->id)
                ->set('stopProject', (string) $project->id)
                ->set('stopFrom', $date)
                ->call('stopTickets')
                ->assertHasNoErrors();
        }

        // Which systems still take tickets on each day.
        foreach ([
            '2026-12-31' => ['Booking', 'Payroll', 'Portal'],
            '2027-01-01' => ['Booking', 'Portal'],
            '2027-03-31' => ['Booking', 'Portal'],
            '2027-04-01' => ['Portal'],
        ] as $day => $open) {
            $this->travelTo(CarbonImmutable::parse("{$day} 09:00", 'Asia/Kuala_Lumpur'));
            $form = Livewire::actingAs($this->client)->test(Create::class);
            $this->assertSame($open, $form->instance()->projects->pluck('name')->all(), $day);
        }

        $this->submit($portal)->assertHasNoErrors();
        $this->submit($this->booking)->assertHasErrors('project_id');
    }

    public function test_the_date_can_be_changed_and_the_stop_removed(): void
    {
        $this->company->update(['tickets_stopped_from' => '2027-01-01']);
        $this->payroll->update(['tickets_stopped_from' => '2026-12-01']);

        $page = Livewire::actingAs($this->admin)->test(BusinessHours::class)
            ->set('stopCompany', (string) $this->company->id)
            ->set('stopFrom', '2027-02-01')
            ->call('stopTickets');
        $this->assertSame('2027-02-01', $this->company->fresh()->tickets_stopped_from->format('Y-m-d'));

        $page->call('allowCompany', $this->company->id)->call('allowProject', $this->payroll->id)
            ->assertSee('All active clients can submit tickets.');
        $this->assertNull($this->company->fresh()->tickets_stopped_from);
        $this->submit($this->payroll)->assertHasNoErrors();
    }

    public function test_the_stop_form_checks_its_input(): void
    {
        $foreign = Project::factory()->create();

        Livewire::actingAs($this->admin)->test(BusinessHours::class)
            ->set('stopFrom', '')
            ->call('stopTickets')
            ->assertHasErrors(['stopCompany', 'stopFrom'])
            ->set('stopCompany', (string) $this->company->id)
            ->set('stopProject', (string) $foreign->id)
            ->set('stopFrom', '2026-12-28')
            ->call('stopTickets')
            ->assertHasErrors('stopProject');

        $this->assertNull($foreign->fresh()->tickets_stopped_from);
    }

    public function test_existing_tickets_carry_on_after_a_stop(): void
    {
        $ticket = Ticket::factory()->for($this->payroll)->create(['reporter_id' => $this->client->id]);
        $this->company->update(['tickets_stopped_from' => '2026-12-01']);

        $this->actingAs($this->client)->get(route('tickets.show', $ticket))->assertOk();
        $this->assertTrue($this->client->can('comment', $ticket));
    }
}
