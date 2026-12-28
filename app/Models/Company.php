<?php

namespace App\Models;

use App\Concerns\StopsNewTickets;
use Carbon\CarbonImmutable;
use Database\Factories\CompanyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $contact_person
 * @property bool $is_active
 * @property CarbonImmutable|null $tickets_stopped_from First day new tickets are refused, in the office's timezone
 */
#[Fillable(['name', 'email', 'phone', 'contact_person', 'is_active', 'tickets_stopped_from'])]
class Company extends Model
{
    /** @use HasFactory<CompanyFactory> */
    use HasFactory, StopsNewTickets;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'tickets_stopped_from' => 'date',
        ];
    }

    /**
     * @return HasMany<Project, $this>
     */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /**
     * @return HasMany<User, $this>
     */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * @return HasMany<Ticket, $this>
     */
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }
}
