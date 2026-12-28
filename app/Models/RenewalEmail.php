<?php

namespace App\Models;

use Database\Factories\RenewalEmailFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A renewal email queued for a member by the yearly campaign. Deleted if sending it fails, so
 * that the next run tries again.
 */
class RenewalEmail extends Model
{
    /** @use HasFactory<RenewalEmailFactory> */
    use HasFactory;

    protected $fillable = [
        'member_id',
        'year',
        'is_reminder',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'is_reminder' => 'boolean',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }
}
