<?php

namespace App\Models;

use App\Models\Concerns\BelongsToClinic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * An alert on a patient's chart (allergy, drug resistance, chronic condition, important note).
 * Not branch-scoped: the chart is shared by all branches. Never deleted, only resolved.
 */
class PatientAlert extends Model
{
    use BelongsToClinic;

    public const ALLERGY = 'allergy';
    public const RESISTANCE = 'resistance';
    public const CHRONIC = 'chronic';
    public const NOTE = 'note';

    public const TYPES = [
        self::ALLERGY => 'Allergy',
        self::RESISTANCE => 'Drug resistance / intolerance',
        self::CHRONIC => 'Chronic condition',
        self::NOTE => 'Important note',
    ];

    public const CRITICAL = 'critical';
    public const INFO = 'info';

    protected $fillable = [
        'clinic_id', 'patient_id', 'branch_id', 'type', 'level', 'title', 'details', 'created_by',
        'resolved_at', 'resolved_by', 'resolve_reason',
    ];

    protected $casts = ['resolved_at' => 'datetime'];

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('resolved_at');
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function author()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function resolver()
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? ucfirst((string) $this->type);
    }

    /** Short label for the header strip, e.g. "Allergy: Penicillin". */
    public function shortLabel(): string
    {
        return match ($this->type) {
            self::ALLERGY => 'Allergy: '.$this->title,
            self::RESISTANCE => 'Resistant: '.$this->title,
            default => $this->title,
        };
    }

    public function icon(): string
    {
        return match ($this->type) {
            self::ALLERGY => 'fa-allergies',
            self::RESISTANCE => 'fa-pills',
            self::CHRONIC => 'fa-heartbeat',
            default => 'fa-sticky-note',
        };
    }

    public function isCritical(): bool
    {
        return $this->level === self::CRITICAL;
    }

    /** Is this an alert a prescribed drug is checked against? */
    public function checksDrugs(): bool
    {
        return in_array($this->type, [self::ALLERGY, self::RESISTANCE], true);
    }

    /**
     * The words of the title a drug name is matched on: "Penicillin, sulfa drugs" → penicillin, sulfa.
     * Words under 4 letters and generic words are left out, so "Eye drops" matches nothing on its own.
     */
    public function matchWords(): array
    {
        $ignore = ['drug', 'drugs', 'allergy', 'allergic', 'with', 'eye', 'eyes', 'drops', 'tablet', 'tablets',
            'cream', 'ointment', 'resistant', 'resistance', 'intolerance', 'reaction', 'group', 'class', 'based'];

        return collect(preg_split('/[^a-z0-9]+/i', mb_strtolower($this->title)) ?: [])
            ->filter(fn ($w) => mb_strlen($w) >= 4 && ! in_array($w, $ignore, true))
            ->unique()->values()->all();
    }

    public function matchesDrug(string $name): bool
    {
        $name = mb_strtolower($name);
        foreach ($this->matchWords() as $word) {
            if (str_contains($name, $word)) {
                return true;
            }
        }

        return false;
    }
}
