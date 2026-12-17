<?php

namespace App\Services\ExternalImport;

use RuntimeException;

/**
 * Turns an iTestEMR *offline* (Microsoft Access) back-end into the capture files the normal
 * ITestEmrImport already understands, so the offline edition imports through the same path as the
 * cloud one (Legacy Imports → From other software → iTestEMR).
 *
 * The .accdb back-end (\\server\...\xtech\XxFileMain.accdb, encrypted) is first dumped to one
 * <TableName>.csv per table by resources/tools/itestemr-access-dump.ps1 (PHP has no Access driver).
 * This reads that dump directory and writes:
 *   patients.csv, records.html, payments.csv, balances.csv, spectacles.csv,
 *   frames.csv, lenses.csv, drug_prices.csv, accessories.csv, services.csv, insurers.csv
 *
 * Unlike the cloud Cash Payment Report, the Access payments carry the patient number (through the
 * invoice), so payments.csv includes a "Patient ID" column and ITestEmrImport matches them exactly.
 */
class ITestEmrAccessConverter
{
    /** @var array<string, array<int, array<string, string>>> table name => rows (lazily loaded) */
    private array $cache = [];

    public function __construct(private CsvTableReader $csv) {}

    /**
     * Reads the dump directory and writes the capture files into $outDir.
     *
     * @return array<int, string> the capture file names written
     */
    public function convert(string $dumpDir, string $outDir): array
    {
        if (! is_dir($dumpDir)) throw new RuntimeException("Dump directory not found: $dumpDir");
        if (! is_dir($outDir) && ! @mkdir($outDir, 0775, true) && ! is_dir($outDir)) throw new RuntimeException("Could not create output directory: $outDir");
        $this->dumpDir = rtrim($dumpDir, "/\\");
        $this->cache = [];

        $patients = $this->load('EyePatientsID');
        if (! $patients) throw new RuntimeException('EyePatientsID.csv is missing or empty — is this an iTestEMR Access dump?');
        $this->patientName = [];
        foreach ($patients as $p) {
            $name = trim(implode(' ', array_filter([$this->g($p, 'FirstName'), $this->g($p, 'OtherName'), $this->g($p, 'LastName')], 'strlen')));
            $this->patientName[$this->g($p, 'PatientsID')] = $name !== '' ? $name : 'Patient '.$this->g($p, 'PatientsID');
        }

        $written = [];
        $write = function (string $name, string $contents) use ($outDir, &$written) {
            file_put_contents($outDir.DIRECTORY_SEPARATOR.$name, $contents);
            $written[] = $name;
        };

        $write('patients.csv', $this->patientsCsv($patients));
        $write('records.html', $this->recordsHtml($patients));
        $write('payments.csv', $this->paymentsCsv());
        $write('balances.csv', $this->balancesCsv());
        $write('spectacles.csv', $this->spectaclesCsv());
        $write('frames.csv', $this->framesCsv());
        $write('lenses.csv', $this->lensesCsv());
        $write('drug_prices.csv', $this->drugPricesCsv());
        $write('accessories.csv', $this->accessoriesCsv());
        $write('services.csv', $this->servicesCsv());
        $write('insurers.csv', $this->insurersCsv());

        return $written;
    }

    private string $dumpDir = '';
    /** @var array<string, string> patient number => full name */
    private array $patientName = [];

    /** @return array<int, array<string, string>> */
    private function load(string $table): array
    {
        if (isset($this->cache[$table])) return $this->cache[$table];
        $path = $this->dumpDir.DIRECTORY_SEPARATOR.$table.'.csv';

        return $this->cache[$table] = is_file($path) ? $this->csv->read($path)['rows'] : [];
    }

    /** First non-empty value among the given columns. */
    private function g(array $row, string ...$keys): string
    {
        foreach ($keys as $k) if (isset($row[$k]) && trim((string) $row[$k]) !== '') return trim((string) $row[$k]);

        return '';
    }

    private function truthy(string $v): bool
    {
        return in_array(mb_strtolower(trim($v)), ['true', '-1', '1', 'yes'], true);
    }

    /** "4/2/2025 12:00:00 AM" → "2025-04-02"; null when blank or an Access epoch date. */
    private function pdate(string $v): ?string
    {
        $v = trim($v);
        if ($v === '') return null;
        $d = explode(' ', $v)[0];
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $d, $m)) {
            [, $mo, $da, $yr] = array_map('intval', $m);
            if ($yr < 1901 || ! checkdate($mo, $da, $yr)) return null;

            return sprintf('%04d-%02d-%02d', $yr, $mo, $da);
        }

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $d) ? substr($d, 0, 10) : null;
    }

    /** "12/30/1899 9:18:08 AM" → "09:18:08"; null when blank. */
    private function ptime(string $v): ?string
    {
        if (trim($v) === '' || ! preg_match('/(\d{1,2}):(\d{2})(?::(\d{2}))?\s*(AM|PM)?/i', $v, $m)) return null;
        $h = (int) $m[1];
        $ap = strtoupper($m[4] ?? '');
        if ($ap === 'PM' && $h < 12) $h += 12;
        if ($ap === 'AM' && $h === 12) $h = 0;

        return sprintf('%02d:%s:%s', $h, $m[2], $m[3] ?? '00');
    }

    private function money(string $v): string
    {
        $v = str_replace([',', ' '], '', trim($v));

        return is_numeric($v) ? (string) round((float) $v, 2) : '0';
    }

    /** A visit's date: ExamsDate, else the ClinicVisitDate used by check-in-only visits. */
    private function examDate(array $e): ?string
    {
        return $this->pdate($this->g($e, 'ExamsDate')) ?? $this->pdate($this->g($e, 'ClinicVisitDate'));
    }

    // ---- capture files ---------------------------------------------------

    private function patientsCsv(array $patients): string
    {
        $rows = [];
        foreach ($patients as $p) {
            $pid = $this->g($p, 'PatientsID');
            $rows[] = [
                'Patients ID' => $pid, 'Name' => $this->patientName[$pid], 'Sex' => $this->g($p, 'Sex'),
                'DOB' => $this->pdate($this->g($p, 'DOB')) ?? '', 'Contact' => $this->g($p, 'PatientContact1', 'PatientContact2'),
                'E-mail' => $this->g($p, 'PxEmail'), 'Address' => $this->g($p, 'Residence'), 'Occupation' => $this->g($p, 'Occupation'),
                'Next of Kin' => $this->g($p, 'NextofkinRelation'), 'Next of Kin Contact' => $this->g($p, 'NextOfKinContact'),
                'Insurance Scheme' => $this->g($p, 'InsureScheme'), 'Insurance#' => $this->g($p, 'InsureNumber'),
                'First Visit' => $this->pdate($this->g($p, 'DateOfFirstVisit')) ?? '', 'internal_id' => $pid,
            ];
        }

        return $this->csvOut(['Patients ID', 'Name', 'Sex', 'DOB', 'Contact', 'E-mail', 'Address', 'Occupation',
            'Next of Kin', 'Next of Kin Contact', 'Insurance Scheme', 'Insurance#', 'First Visit', 'internal_id'], $rows);
    }

    private function recordsHtml(array $patients): string
    {
        $exams = $this->load('EyeExamsID');
        $vitals = $this->index($this->load('EyeExamsVitals'), 'ExamsID');
        $refs = $this->index($this->load('EyeExamsRef'), 'ExamsID');
        $specs = $this->index($this->load('EyeSpecsRx'), 'ExamsID');
        $hx = $this->index($this->load('EyeExamsHx'), 'ExamsID');
        // Anterior and posterior segment exam findings (newer per-eye tables preferred, older single-value as fallback),
        // plus any scanned documents noted against the visit — folded into the visit notes so nothing is dropped.
        $antNew = $this->index($this->load('AntPostAssessment'), 'ExamsID');
        $antOld = $this->index($this->load('EyeExamsAntSeg'), 'ExamsID');
        $funNew = $this->index($this->load('FundusAssessment'), 'ExamsID');
        $funOld = $this->index($this->load('EyeExamsFundus'), 'ExamsID');
        $paFiles = $this->group($this->load('PaFiles'), 'ExamsID');
        $dxByExam = $this->group($this->load('EyeExamsDiagnosis'), 'ExamsID');
        $medByExam = $this->group($this->load('EyeExamsMed'), 'ExamsID');
        $examsByPx = $this->group($exams, 'PatientsID');
        $apptByPx = $this->group($this->load('AppointmentTime'), 'PatientsID');

        $parts = [];
        foreach ($patients as $p) {
            $pid = $this->g($p, 'PatientsID');
            $pexams = array_values(array_filter($examsByPx[$pid] ?? [], fn ($e) => $this->examDate($e)));
            usort($pexams, fn ($a, $b) => [$this->examDate($a), $this->ptime($this->g($a, 'ExamsTime')) ?? ''] <=> [$this->examDate($b), $this->ptime($this->g($b, 'ExamsTime')) ?? '']);
            if (! $pexams) continue;

            // The latest future, unseen appointment becomes the review on the last visit.
            $future = null;
            foreach ($apptByPx[$pid] ?? [] as $a) {
                $d = $this->pdate($this->g($a, 'AppDate'));
                if ($d && ! $this->truthy($this->g($a, 'Seen')) && ($future === null || $d > $future[0])) $future = [$d, $this->ptime($this->g($a, 'AppTime')) ?? '09:00:00'];
            }

            $buf = '<section class="px"><div class="cover-page"><div class="cover-patient-title">Patient Folder</div>'
                .'<table class="cover-table"><tbody>'
                .'<tr><td><strong>Patient Name:</strong></td><td>'.$this->e($this->patientName[$pid]).'</td></tr>'
                .'<tr><td><strong>Patient ID:</strong></td><td>'.$this->e($pid).'</td></tr></tbody></table></div>';

            $count = count($pexams);
            foreach ($pexams as $n => $e) {
                $eid = $this->g($e, 'ExamsID');
                $d = $this->examDate($e);
                $t = $this->ptime($this->g($e, 'ExamsTime')) ?? '12:00:00';
                $buf .= '<div class="section"><div class="section-title">Visit #'.($n + 1).' – '.$d.'</div>'
                    .'<table class="table-clinic"><tbody>'
                    .'<tr><th>Doctor</th><td>'.$this->e($this->g($e, 'Clinician')).'</td><th>Visit ID</th><td>'.$this->e($eid).'</td></tr>'
                    .'<tr><th>Visit Time</th><td>'.$d.' '.$t.'</td><th>Room</th><td>'.$this->e($this->g($e, 'ConsultingRoom')).'</td></tr>'
                    .'</tbody></table></div>';

                // Vision & Vitals
                $v = $vitals[$eid] ?? [];
                $vrow = fn ($label, $od, $os, $ou) => '<tr><th>'.$label.'</th><td>'.$this->e($this->g($v, $od)).'</td><td>'.$this->e($this->g($v, $os)).'</td><td>'.$this->e($this->g($v, $ou)).'</td></tr>';
                $vbox = '';
                foreach (['Pulse' => 'Pulse', 'Blood Pressure' => 'BP', 'Temperature' => 'Temp', 'Weight' => 'Weight', 'Blood Sugar' => 'BloodSugar'] as $lbl => $col) {
                    if (($val = $this->g($v, $col)) !== '') $vbox .= '<div class="vital-box"><strong>'.$lbl.'</strong><br> '.$this->e($val).' </div>';
                }
                $buf .= '<div class="section"><div class="section-title">Vision &amp; Vitals</div>'
                    .'<table class="table-clinic"><thead><tr><th></th><th>OD</th><th>OS</th><th>OU</th></tr></thead><tbody>'
                    .$vrow('Unaided VA', 'Unaided_OD', 'Unaided_OS', 'Unaided_OU')
                    .$vrow('Pinhole', 'PH_OD', 'PH_OS', 'PH_OU')
                    .$vrow('IOP (mmHg)', 'IOP_OD', 'IOP_OS', 'IOP_OU')
                    .'</tbody></table>'.($vbox ? '<div class="vitals-grid">'.$vbox.'</div>' : '').'</div>';

                // History (and the examination findings that fold into the visit notes)
                $h = $hx[$eid] ?? [];
                $anterior = $this->anteriorText($antNew[$eid] ?? [], $antOld[$eid] ?? []);
                $posterior = $this->posteriorText($funNew[$eid] ?? [], $antNew[$eid] ?? [], $funOld[$eid] ?? []);
                $examNotes = $this->examRemarks($antNew[$eid] ?? [], $antOld[$eid] ?? [], $funNew[$eid] ?? [], $funOld[$eid] ?? []);
                $scans = [];
                foreach ($paFiles[$eid] ?? [] as $pf) {
                    $nm = $this->g($pf, 'FileName');
                    if ($nm !== '') $scans[] = $nm.(($d = $this->pdate($this->g($pf, 'DatePaFile'))) ? ' ('.$d.')' : '');
                }
                $buf .= '<div class="section"><div class="section-title">History</div>'
                    .'<p><span class="label">Presenting Complaint:</span> '.$this->e($this->g($h, 'PC')).'</p>'
                    .'<p><span class="label">Hx of Complaint:</span> '.$this->e($this->g($h, 'HxPC')).'</p>'
                    .'<p><span class="label">Medical History:</span> '.$this->e($this->g($h, 'PMHx')).'</p>'
                    .'<p><span class="label">Drug History:</span> '.$this->e($this->g($h, 'DrugHx')).'</p>'
                    .($anterior ? '<p><span class="label">Anterior Segment:</span> '.$this->e($anterior).'</p>' : '')
                    .($posterior ? '<p><span class="label">Posterior Segment:</span> '.$this->e($posterior).'</p>' : '')
                    .($examNotes ? '<p><span class="label">Examination Notes:</span> '.$this->e($examNotes).'</p>' : '')
                    .($scans ? '<p><span class="label">Scanned Documents:</span> '.$this->e(implode('; ', $scans)).'</p>' : '')
                    .'</div>';

                // Diagnosis & Treatment
                $dx = $dxByExam[$eid] ?? [];
                $medsIn = array_values(array_filter($medByExam[$eid] ?? [], fn ($m) => ! $this->truthy($this->g($m, 'ExtRx'))));
                $medsExt = array_values(array_filter($medByExam[$eid] ?? [], fn ($m) => $this->truthy($this->g($m, 'ExtRx'))));
                $medLine = function ($m) {
                    $extra = trim(implode(' ', array_filter([$this->g($m, 'DrugFreq'), $this->g($m, 'DrugDosageDuration')], 'strlen')));

                    return $this->g($m, 'DrugName').($extra !== '' ? ' – '.$extra : '');
                };
                $dxh = '<p class="label">Diagnosis:</p>';
                $i = 0;
                foreach ($dx as $row) if (($name = $this->g($row, 'Diagnosis')) !== '') { $i++; $dxh .= '<p>'.$i.'. '.$this->e($name.($this->g($row, 'EyeAffected') ? ' ('.$this->g($row, 'EyeAffected').')' : '')).'</p>'; }
                $medh = '<p class="label">Medication:</p>';
                $i = 0;
                foreach ($medsIn as $m) if ($this->g($m, 'DrugName') !== '') { $i++; $medh .= '<p>'.$i.'. '.$this->e($medLine($m)).'</p>'; }
                $buf .= '<div class="section"><div class="section-title">Diagnosis &amp; Treatment</div>'.$dxh.$medh.'</div>';
                if ($medsExt) {
                    $lis = '';
                    foreach ($medsExt as $m) if ($this->g($m, 'DrugName') !== '') $lis .= '<li>'.$this->e($medLine($m)).'</li>';
                    $buf .= '<div class="section"><div class="section-title">External Medication</div><strong>External Medication:</strong><ol>'.$lis.'</ol></div>';
                }

                // Refraction
                if (isset($refs[$eid])) {
                    $r = $refs[$eid];
                    $auto = $this->autoNorm($this->g($r, 'AutoRef'));
                    $extra = ($this->g($r, 'SRxAdd') ? '<p><strong>Add:</strong> '.$this->e($this->g($r, 'SRxAdd')).'</p>' : '')
                        .($this->g($r, 'PD') ? '<p><strong>PD:</strong> '.$this->e($this->g($r, 'PD')).'</p>' : '');
                    $by = $this->g($r, 'DoneBy', 'staff');
                    $buf .= '<div class="section"><div class="section-title">Refraction'.($by ? ' – By '.$this->e($by) : '').'</div>'
                        .$this->rxTable($r).$extra.($auto ? '<pre>'.$this->e($auto).'</pre>' : '').'</div>';
                }

                // Spectacle Prescription
                if (isset($specs[$eid])) {
                    $s = $specs[$eid];
                    $extra = ($this->g($s, 'SRxAdd') ? '<p><strong>Add:</strong> '.$this->e($this->g($s, 'SRxAdd')).'</p>' : '')
                        .($this->g($s, 'PD') ? '<p><strong>PD:</strong> '.$this->e($this->g($s, 'PD')).'</p>' : '');
                    $buf .= '<div class="section"><div class="section-title">Spectacle Prescription</div>'.$this->rxTable($s).$extra.'</div>';
                }

                // Review (last visit only)
                if ($n + 1 === $count && $future) {
                    $buf .= '<div class="section"><div class="section-title">Review &amp; Follow-Up</div>'
                        .'<table style="width:100%"><tbody><tr>'
                        .'<td><strong>Review Period:</strong> </td>'
                        .'<td><strong>Next Visit:</strong> '.$future[0].' 00:00:00</td>'
                        .'<td><strong>Time:</strong> '.$future[1].'</td></tr></tbody></table></div>';
                }
            }
            $parts[] = $buf.'</section>';
        }

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Patient Folder — Print All Records</title></head><body>'
            .implode('', $parts).'</body></html>';
    }

    /** An OD/OS sphere–cylinder–axis–VA table the records reader parses. */
    private function rxTable(array $r): string
    {
        $row = fn ($eye, $s, $c, $a, $va) => '<tr><td><strong>'.$eye.'</strong></td><td>'.$this->e($this->g($r, $s)).'</td><td>'.$this->e($this->g($r, $c)).'</td><td>'.$this->e($this->g($r, $a)).'</td><td>'.$this->e($this->g($r, $va)).'</td></tr>';

        return '<table style="width:100%"><thead><tr><th>Eye</th><th>Sphere</th><th>Cylinder</th><th>Axis</th><th>VA</th></tr></thead><tbody>'
            .$row('OD', 'SphereOD', 'CylOD', 'AxisOD', 'VAOD').$row('OS', 'SphereOS', 'CylOS', 'AxisOS', 'VAOS').'</tbody></table>';
    }

    /** "Cornea OD clear / OS hazy", collapsed to "Cornea clear" when both eyes read the same; null when neither reads. */
    private function pair(array $r, string $label, string $odCol, string $osCol): ?string
    {
        $od = $this->g($r, $odCol);
        $os = $this->g($r, $osCol);
        if ($od === '' && $os === '') return null;
        if ($od !== '' && $od === $os) return $label.' '.$od;

        return $label.' OD '.($od !== '' ? $od : '—').' / OS '.($os !== '' ? $os : '—');
    }

    /** One iTestEMR field value such as "OD: clear\nOS: hazy" put on one line as "OD clear / OS hazy". */
    private function flat(string $v): string
    {
        $v = trim(preg_replace('/\s*[\r\n]+\s*/', ' / ', str_replace(["\r", '\n'], ["\n", "\n"], $v)));

        return preg_replace('/\b(OD|OS)\s*:\s*/', '$1 ', $v);
    }

    /** Anterior-segment findings: the per-eye table if present, else the older single-value one. */
    private function anteriorText(array $new, array $old): string
    {
        if ($new) {
            $parts = array_filter([
                $this->pair($new, 'Adnexa', 'Adnexa_OD', 'Adnexa_OS'), $this->pair($new, 'Lids', 'EyeLids_OD', 'EyeLids_OS'),
                $this->pair($new, 'Conjunctiva', 'Conjunctiva_OD', 'Conjunctiva_OS'), $this->pair($new, 'Cornea', 'Cornea_OD', 'Cornea_OS'),
                $this->pair($new, 'Sclera', 'Sclera_OD', 'Sclera_OS'), $this->pair($new, 'AC', 'AC_OD', 'AC_OS'),
                $this->pair($new, 'Iris/Pupil', 'IrisPupil_OD', 'IrisPupil_OS'), $this->pair($new, 'Lens', 'Lens_OD', 'Lens_OS'),
                $this->pair($new, 'Vitreous', 'Vitreous_OD', 'Vitreous_OS'),
            ]);

            return implode('; ', $parts);
        }
        $fields = ['Adnexa' => 'OcularAdnexa', 'Lids' => 'Lids', 'Conjunctiva' => 'Conjunctiva', 'Cornea' => 'Cornea',
            'Sclera' => 'Sclera', 'AC' => 'AC', 'Iris/Pupil' => 'IrisPupil', 'Lens' => 'Lens', 'Vitreous' => 'Vitreous'];
        $parts = [];
        foreach ($fields as $label => $col) if (($v = $this->g($old, $col)) !== '') $parts[] = $label.' '.$this->flat($v);

        return implode('; ', $parts);
    }

    /** Posterior-segment / fundus findings: the dedicated per-eye table, else the combined one, else the older one. */
    private function posteriorText(array $fun, array $antNew, array $old): string
    {
        if ($fun) {
            $parts = array_filter([
                $this->pair($fun, 'Disc', 'Disc_OD', 'Disc_OS'), $this->pair($fun, 'CDR', 'CDR_OD', 'CDR_OS'),
                $this->pair($fun, 'Media', 'Media_OD', 'Media_OS'), $this->pair($fun, 'Vessels', 'BloodVessel_OD', 'BloodVessel_OS'),
                $this->pair($fun, 'Macula', 'Macula_OD', 'Macula_OS'), $this->pair($fun, 'Retina', 'Retina_OD', 'Retina_OS'),
                $this->pair($fun, 'Periphery', 'Peripherals_OD', 'Peripherals_OS'),
            ]);

            return implode('; ', $parts);
        }
        if ($antNew) {
            $parts = array_filter([
                $this->pair($antNew, 'Disc', 'Disc_OD', 'Disc_OS'), $this->pair($antNew, 'CDR', 'CDR_OD', 'CDR_OS'),
                $this->pair($antNew, 'Vessels', 'BV_OD', 'BV_OS'), $this->pair($antNew, 'Macula', 'Macula_OD', 'Macula_OS'),
                $this->pair($antNew, 'Retina', 'Retina_OD', 'Retina_OS'),
            ]);
            if ($parts) return implode('; ', $parts);
        }
        $fields = ['Disc' => 'Disc', 'CDR' => 'CDR', 'Media' => 'Media', 'Vessels' => 'BloodVessels', 'Macula' => 'Macula', 'Retina' => 'Retina'];
        $parts = [];
        foreach ($fields as $label => $col) if (($v = $this->g($old, $col)) !== '') $parts[] = $label.' '.$this->flat($v);

        return implode('; ', $parts);
    }

    /** Free-text examination remarks from whichever tables hold them. */
    private function examRemarks(array $antNew, array $antOld, array $funNew, array $funOld): string
    {
        $parts = array_filter(array_unique([
            $this->g($antNew, 'AntRemarks'), $this->g($antOld, 'Remarks'),
            $this->g($funNew, 'FundusRemarks'), $this->g($antNew, 'FundusRemarks'), $this->g($funOld, 'FundusRemarks'),
        ], SORT_STRING), fn ($v) => $v !== '');

        return implode('; ', $parts);
    }

    /** "OD.+1.75/-2.25*45\nOS.+4.25/-1.00*160" → "OD = +1.75/-2.25*45 ; OS = +4.25/-1.00*160" so the reader structures it. */
    private function autoNorm(string $txt): string
    {
        $txt = str_replace('\n', "\n", $txt);
        $out = [];
        foreach (preg_split('/[\r\n]+/', $txt) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $out[] = preg_replace_callback('/^(OD|OS)\s*[.:=]?\s*/i', fn ($m) => strtoupper($m[1]).' = ', $line);
        }

        return implode(' ; ', $out);
    }

    private function paymentsCsv(): string
    {
        $inv = $this->index($this->load('PayInvoiceID'), 'PayInvoiceID');
        $rows = [];
        foreach ($this->load('PaymentID') as $r) {
            if ((float) $this->money($this->g($r, 'AmountPaid')) <= 0) continue;
            $pid = $this->g($inv[$this->g($r, 'PayInvoiceID')] ?? [], 'PatientsID');
            $rows[] = ['Date' => $this->pdate($this->g($r, 'PaymentDate')) ?? '', 'No' => $this->g($r, 'PaymentID', 'ID'),
                'Patient' => $this->patientName[$pid] ?? '', 'Patient ID' => $pid, 'Mode' => $this->g($r, 'PaymentMode'),
                'Amount' => $this->money($this->g($r, 'AmountPaid')), 'Taken By' => $this->g($r, 'PayStaff')];
        }

        return $this->csvOut(['Date', 'No', 'Patient', 'Patient ID', 'Mode', 'Amount', 'Taken By'], $rows);
    }

    private function balancesCsv(): string
    {
        $inv = $this->index($this->load('PayInvoiceID'), 'PayInvoiceID');
        $rows = [];
        foreach ($this->load('PaymentID') as $r) {
            if ((float) $this->money($this->g($r, 'Balance')) <= 0) continue;
            $pid = $this->g($inv[$this->g($r, 'PayInvoiceID')] ?? [], 'PatientsID');
            $rows[] = ['Invoice' => $this->g($r, 'PayInvoiceID'), 'Patient ID' => $pid, 'Net TopUp' => $this->money($this->g($r, 'TotalTopUp')),
                'Amount Paid' => $this->money($this->g($r, 'AmountPaid')), 'Balance' => $this->money($this->g($r, 'Balance')),
                'Date' => $this->pdate($this->g($r, 'PaymentDate')) ?? ''];
        }

        return $this->csvOut(['Invoice', 'Patient ID', 'Net TopUp', 'Amount Paid', 'Balance', 'Date'], $rows);
    }

    private function spectaclesCsv(): string
    {
        $rx = function ($r, $s, $c, $a) {
            $out = $this->g($r, $s);
            if ($this->g($r, $c)) $out .= '/'.$this->g($r, $c);
            if ($this->g($r, $a)) $out .= 'x'.$this->g($r, $a);

            return $out;
        };
        $rows = [];
        foreach ($this->load('EyeSpecsOrders') as $r) {
            $total = (float) $this->money($this->g($r, 'CostTotal')) ?: (float) $this->money($this->g($r, 'AmountDue'));
            $rows[] = ['Order ID' => $this->g($r, 'SpecsOrdersID'), 'Patient ID' => $this->g($r, 'PatientsID'),
                'Date' => $this->pdate($this->g($r, 'DateDispensed', 'OrderDate')) ?? '',
                'RE Rx' => $rx($r, 'SphereOD', 'CylOD', 'AxisOD'), 'LE Rx' => $rx($r, 'SphereOS', 'CylOS', 'AxisOS'),
                'Add OD' => $this->g($r, 'SRxAdd'), 'Add OS' => $this->g($r, 'SRxAdd'), 'PD' => $this->g($r, 'PD'),
                'Lens' => $this->g($r, 'SpecsType'), 'Lens Price' => $this->money($this->g($r, 'CostOfOrder')),
                'Frame' => $this->g($r, 'FrameFullcode'), 'Frame Price' => $this->money($this->g($r, 'CostOfFrame')),
                'Total' => (string) $total, 'Staff' => $this->g($r, 'SpecsStaff'), 'Remarks' => $this->g($r, 'SpecsOrderRemarks')];
        }

        return $this->csvOut(['Order ID', 'Patient ID', 'Date', 'RE Rx', 'LE Rx', 'Add OD', 'Add OS', 'PD', 'Lens', 'Lens Price', 'Frame', 'Frame Price', 'Total', 'Staff', 'Remarks'], $rows);
    }

    private function framesCsv(): string
    {
        $frames = [];
        foreach ($this->load('EyeFramesInventory') as $r) {
            $code = $this->g($r, 'FrameCode', 'FrameFullCode');
            if ($code !== '' && ! isset($frames[$code])) $frames[$code] = $r;
        }
        $rows = [];
        $i = 0;
        foreach ($frames as $code => $r) {
            $i++;
            $rows[] = ['#' => $i, 'Frame Code' => $code, 'Cost' => $this->money($this->g($r, 'FrameBuyCost')),
                'Price Low' => $this->money($this->g($r, 'SellingPrice')), 'Price High' => $this->money($this->g($r, 'SellingPrice')),
                'Created' => $this->pdate($this->g($r, 'Stockdate')) ?? ''];
        }

        return $this->csvOut(['#', 'Frame Code', 'Cost', 'Price Low', 'Price High', 'Created'], $rows);
    }

    private function lensesCsv(): string
    {
        $rows = [];
        foreach ($this->load('LensPrices') as $r) {
            $rows[] = ['LensID' => $this->g($r, 'LensID'), 'Lens Type' => $this->g($r, 'LensType'), 'Index' => $this->g($r, 'LensIndex'),
                'Coating' => $this->g($r, 'LensCoating'), 'Reflectivity' => $this->g($r, 'LensReflectivity'),
                'Sph Range' => $this->g($r, 'SphereRange'), 'Cyl Range' => $this->g($r, 'CylRange'), 'Add Range' => $this->g($r, 'AddRange'),
                'Cost' => $this->money($this->g($r, 'Cost')), 'Sell' => $this->money($this->g($r, 'Price'))];
        }

        return $this->csvOut(['LensID', 'Lens Type', 'Index', 'Coating', 'Reflectivity', 'Sph Range', 'Cyl Range', 'Add Range', 'Cost', 'Sell'], $rows);
    }

    private function drugPricesCsv(): string
    {
        $rows = [];
        foreach ($this->load('EyeDrugInventory') as $r) {
            if ($this->truthy($this->g($r, 'InActive'))) continue;
            $rows[] = ['ID' => $this->g($r, 'DrugID'), 'Drug Name' => $this->g($r, 'DrugName'), 'Quantity Bought' => $this->g($r, 'DrugQuantityBought'),
                'Unit Price (₵)' => $this->money($this->g($r, 'UnitPrice')), 'Selling Price (₵)' => $this->money($this->g($r, 'sellingPrice')), 'Route' => $this->g($r, 'DrugRoute')];
        }

        return $this->csvOut(['ID', 'Drug Name', 'Quantity Bought', 'Unit Price (₵)', 'Selling Price (₵)', 'Route'], $rows);
    }

    private function accessoriesCsv(): string
    {
        $rows = [];
        foreach ($this->load('AccessoryID') as $r) {
            $left = (int) (float) ($this->g($r, 'QuantityBought') ?: 0) - (int) (float) ($this->g($r, 'QuantitySold') ?: 0);
            $rows[] = ['ID' => $this->g($r, 'AccessoryID'), 'Accessory' => $this->g($r, 'NameAccessory'), 'Sell' => $this->money($this->g($r, 'SellingPrice')), 'Qty Left' => (string) $left];
        }

        return $this->csvOut(['ID', 'Accessory', 'Sell', 'Qty Left'], $rows);
    }

    private function servicesCsv(): string
    {
        $rows = [];
        foreach ($this->load('ProductsID') as $r) {
            if (($name = $this->g($r, 'ProductName')) === '') continue;
            $type = $this->truthy($this->g($r, 'Surgery')) ? 'Surgery' : ($this->truthy($this->g($r, 'Investigations')) ? 'Investigation' : 'Service');
            $rows[] = ['Product ID' => $this->g($r, 'ProductsID'), 'Product/Service' => $name, 'Price' => $this->money($this->g($r, 'ProductBill')), 'Type' => $type];
        }

        return $this->csvOut(['Product ID', 'Product/Service', 'Price', 'Type'], $rows);
    }

    private function insurersCsv(): string
    {
        $rows = [];
        foreach ($this->load('InsureCompany') as $r) {
            if ($this->truthy($this->g($r, 'Inactive')) || ($name = $this->g($r, 'InsureName')) === '') continue;
            $rows[] = ['Insurance Name' => $name, 'Type' => $this->g($r, 'InsureType') ?: 'Private', 'Contact #1' => $this->g($r, 'Contact#1'), 'Address' => $this->g($r, 'Address')];
        }

        return $this->csvOut(['Insurance Name', 'Type', 'Contact #1', 'Address'], $rows);
    }

    // ---- small helpers ---------------------------------------------------

    /** table rows keyed by one column's value (first wins). */
    private function index(array $rows, string $key): array
    {
        $out = [];
        foreach ($rows as $r) if (($k = $this->g($r, $key)) !== '' && ! isset($out[$k])) $out[$k] = $r;

        return $out;
    }

    /** table rows grouped into lists by one column's value. */
    private function group(array $rows, string $key): array
    {
        $out = [];
        foreach ($rows as $r) if (($k = $this->g($r, $key)) !== '') $out[$k][] = $r;

        return $out;
    }

    private function e(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** A UTF-8-BOM CSV like the capture files, so CsvTableReader reads it back identically. */
    private function csvOut(array $headers, array $rows): string
    {
        $q = fn ($v) => preg_match('/[",\r\n]/', (string) $v) ? '"'.str_replace('"', '""', (string) $v).'"' : (string) $v;
        $lines = [implode(',', array_map($q, $headers))];
        foreach ($rows as $r) $lines[] = implode(',', array_map(fn ($h) => $q($r[$h] ?? ''), $headers));

        return "\u{FEFF}".implode("\r\n", $lines)."\r\n";
    }
}
