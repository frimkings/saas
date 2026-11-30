<?php

namespace App\Support\Clinical;

use App\Models\Consultations;
use App\Models\Vital;

/**
 * A referral letter's clinical fields, written from the visit it comes from, so the doctor reviews
 * them instead of typing them again. Worded like the visit card (VisitCard). What the visit does not
 * hold says so ("Not recorded"), so a gap is seen rather than left blank. The letter keeps its own
 * copy: editing the visit later does not change a letter already written.
 */
class ReferralPrefill
{
    public const NOT_RECORDED = 'Not recorded';

    /** Anterior segment, front to back; the rest of VisitCard::STRUCTURES is posterior. */
    private const ANTERIOR = ['Lids', 'Conjunctiva', 'Cornea', 'AC', 'Iris', 'Pupil', 'Lens'];

    /** @return array{complaint: string, history: string, va_od: string, va_os: string, refraction: string, iop: string, anterior_segment: string, posterior_segment: string, diagnoses: list<string>, management: string} */
    public static function from(Consultations $c): array
    {
        $c->loadMissing(['diagnoses', 'refraction', 'cartItems.product', 'outsidePrescriptions']);

        return [
            'complaint' => self::complaint($c),
            'history' => self::history($c),
            'va_od' => self::va($c, 'OD'),
            'va_os' => self::va($c, 'OS'),
            'refraction' => self::refraction($c),
            'iop' => self::iop($c),
            'anterior_segment' => self::segment($c, self::ANTERIOR),
            'posterior_segment' => self::posterior($c),
            'diagnoses' => $c->diagnoses->pluck('name')->filter()->values()->all(),
            'management' => self::management($c),
        ];
    }

    private static function complaint(Consultations $c): string
    {
        $symptoms = VisitCard::symptoms($c);

        return collect([trim((string) $c->chiefComplaint), $symptoms !== '' ? 'Symptoms: '.$symptoms : null])
            ->filter(fn ($part) => VisitCard::filled($part))->implode('. ') ?: self::NOT_RECORDED;
    }

    /** Medical history, and the blood pressure / blood sugar taken at check-in for this visit. */
    private static function history(Consultations $c): string
    {
        $parts = [];
        if (VisitCard::filled($c->others)) $parts[] = trim((string) $c->others);
        if ($vital = self::vital($c)) {
            $measures = array_filter([$vital->bp() ? 'BP '.$vital->bp().' mmHg' : null, $vital->sugarLabel() ? 'Blood sugar '.$vital->sugarLabel() : null]);
            if ($measures) $parts[] = 'At this visit: '.implode(', ', $measures).'.';
        }

        return implode("\n", $parts) ?: self::NOT_RECORDED;
    }

    /** "6/18 unaided, 6/9 pinhole, 6/6 with glasses; best corrected 6/6". */
    private static function va(Consultations $c, string $eye): string
    {
        $parts = [];
        foreach (['unaided' => 'vaOD6m', 'pinhole' => 'vaODph', 'with glasses' => 'vaODcc'] as $how => $column) {
            $value = $c->{str_replace('OD', $eye, $column)};
            if (VisitCard::filled($value)) $parts[] = trim((string) $value).' '.$how;
        }
        $best = $c->refraction?->{'subjective_'.strtolower($eye).'_bcva'};
        $line = implode(', ', $parts);
        if (VisitCard::filled($best)) $line .= ($line ? '; ' : '').'best corrected '.trim((string) $best);

        return $line ?: self::NOT_RECORDED;
    }

    /** "OD -2.00 / -0.50 x 180 add +1.50; OS ...", from the subjective refraction (the older single-line one if that is all there is). */
    private static function refraction(Consultations $c): string
    {
        $r = $c->refraction;
        if (! $r) return self::NOT_RECORDED;

        $eyes = [];
        foreach (['OD' => 'od', 'OS' => 'os'] as $label => $eye) {
            $sphere = $r->{"subjective_{$eye}_sphere"};
            $cylinder = $r->{"subjective_{$eye}_cylinder"};
            $axis = $r->{"subjective_{$eye}_axis"};
            $add = $r->{"subjective_{$eye}_add"};
            $text = collect([
                VisitCard::filled($sphere) ? self::signed($sphere) : null,
                VisitCard::filled($cylinder) ? '/ '.self::signed($cylinder).(VisitCard::filled($axis) ? ' x '.$axis : '') : null,
                VisitCard::filled($add) ? 'add '.self::signed($add) : null,
            ])->filter()->implode(' ');
            if ($text === '') $text = trim((string) ($r->{'refraction'.$label} ?? ''));
            if ($text !== '') $eyes[] = $label.' '.$text;
        }

        return implode('; ', $eyes) ?: self::NOT_RECORDED;
    }

    private static function signed($value): string
    {
        if (! is_numeric($value)) return trim((string) $value);

        return ((float) $value > 0 ? '+' : '').number_format((float) $value, 2);
    }

    /** From the consultation, or else from check-in (vitals). */
    private static function iop(Consultations $c): string
    {
        $od = $c->IOPOD;
        $os = $c->IOPOS;
        $source = '';
        if (! VisitCard::filled($od) && ! VisitCard::filled($os) && ($vital = self::vital($c))) {
            [$od, $os] = [$vital->iop_od, $vital->iop_os];
            $source = ' (at check-in)';
        }
        if (! VisitCard::filled($od) && ! VisitCard::filled($os)) return self::NOT_RECORDED;

        $show = fn ($v) => VisitCard::filled($v) ? rtrim(rtrim((string) $v, '0'), '.') : '—';

        return 'OD '.$show($od).' / OS '.$show($os).' mmHg'.$source;
    }

    /** Abnormal structures eye by eye, then the normal ones in one line. */
    private static function segment(Consultations $c, array $labels): string
    {
        $lines = [];
        $normal = [];
        foreach ($labels as $label) {
            [$odColumn, $osColumn] = VisitCard::STRUCTURES[$label];
            $od = $c->$odColumn;
            $os = $c->$osColumn;
            if (! VisitCard::filled($od) && ! VisitCard::filled($os)) continue;
            if ((! VisitCard::filled($od) || VisitCard::isNormal($od)) && (! VisitCard::filled($os) || VisitCard::isNormal($os))) {
                $normal[] = $label;
                continue;
            }
            $lines[] = $label.': OD '.(VisitCard::filled($od) ? trim((string) $od) : '—').'; OS '.(VisitCard::filled($os) ? trim((string) $os) : '—');
        }
        if ($normal) $lines[] = 'Normal: '.implode(', ', $normal).'.';

        return implode("\n", $lines) ?: self::NOT_RECORDED;
    }

    private static function posterior(Consultations $c): string
    {
        $text = self::segment($c, array_values(array_diff(array_keys(VisitCard::STRUCTURES), self::ANTERIOR)));
        if (VisitCard::filled($c->cdrOD) || VisitCard::filled($c->cdrOS)) {
            $cdr = 'C/D ratio: OD '.(VisitCard::filled($c->cdrOD) ? $c->cdrOD : '—').'; OS '.(VisitCard::filled($c->cdrOS) ? $c->cdrOS : '—');
            $text = $text === self::NOT_RECORDED ? $cdr : $text."\n".$cdr;
        }

        return $text;
    }

    /** Medicines given here and to buy at a pharmacy, then other items (lenses, frames). */
    private static function management(Consultations $c): string
    {
        $prescribed = VisitCard::prescribed($c);
        $lines = $prescribed['medicines'];
        foreach ($c->outsidePrescriptions as $drug) {
            $lines[] = $drug->name.collect([$drug->eye, $drug->frequency, $drug->durationLabel()])->filter()->map(fn ($p) => ' — '.strtolower($p))->implode('').' (to buy at a pharmacy)';
        }
        if ($prescribed['items']) $lines[] = 'Also: '.implode(', ', $prescribed['items']).'.';
        if (VisitCard::filled($c->notes)) $lines[] = trim((string) $c->notes);

        return implode("\n", $lines);
    }

    private static function vital(Consultations $c): ?Vital
    {
        if (! $c->clearance_id) return null;

        return Vital::query()->where('patient_id', $c->patient_id)->where('clearance_id', $c->clearance_id)->latest('recorded_at')->first();
    }
}
