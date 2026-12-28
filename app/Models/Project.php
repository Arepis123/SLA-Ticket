<?php

namespace App\Models;

use App\Concerns\StopsNewTickets;
use Carbon\CarbonImmutable;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $company_id
 * @property string $name
 * @property string|null $code
 * @property string|null $url
 * @property string|null $description
 * @property bool $is_active
 * @property CarbonImmutable|null $tickets_stopped_from First day new tickets are refused, in the office's timezone
 * @property-read Company $company
 */
#[Fillable(['company_id', 'name', 'code', 'url', 'description', 'is_active', 'tickets_stopped_from'])]
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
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
     * Whether clients can report new tickets for this system: neither it nor its client is stopped.
     */
    public function acceptsNewTickets(): bool
    {
        return ! $this->hasStoppedNewTickets() && ! $this->company->hasStoppedNewTickets();
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return HasMany<Ticket, $this>
     */
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }
}
