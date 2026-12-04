<?php

namespace Tests\Feature;

use App\Livewire\Doctor\PatientRecordsComponent;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RefractionSaveValidationTest extends TestCase
{
    public function test_missing_bcva_opens_subjective_section_and_explains_failure(): void
    {
        $component = new PatientRecordsComponent;
        $component->refractionSection = 'dispensing';
        $component->state = [
            'dispensing_required' => true,
            'pd' => 62,
            'lensType' => 'SV AR',
            'subjective_od_sphere' => -3,
            'subjective_os_sphere' => -5,
            'subjective_od_cylinder' => 0,
            'subjective_os_cylinder' => '0.00',
            'objective_od_cylinder' => 0,
            'objective_os_cylinder' => '0.00',
        ];

        try {
            $component->saveRefraction();
            $this->fail('Missing BCVA must prevent saving.');
        } catch (ValidationException $e) {
            $this->assertSame('subjective', $component->refractionSection);
            $this->assertEqualsCanonicalizing(
                ['state.subjective_od_bcva', 'state.subjective_os_bcva'],
                array_keys($e->errors())
            );
            $this->assertStringContainsString('best corrected visual acuity', $e->errors()['state.subjective_od_bcva'][0]);
        }
    }

    public function test_nonzero_cylinder_requires_axis_and_opens_objective_section(): void
    {
        $component = new PatientRecordsComponent;
        $component->refractionSection = 'dispensing';
        $component->state = [
            'objective_od_cylinder' => -4.75,
            'subjective_od_sphere' => -3,
            'subjective_os_sphere' => -5,
            'subjective_od_bcva' => '6/6',
            'subjective_os_bcva' => '6/6',
        ];

        try {
            $component->saveRefraction();
            $this->fail('Nonzero cylinder must require an axis.');
        } catch (ValidationException $e) {
            $this->assertSame('objective', $component->refractionSection);
            $this->assertSame(['state.objective_od_axis'], array_keys($e->errors()));
        }
    }

    /** 4 Dec 2026: objective findings may be saved before the subjective is done; no limit on cylinder. */
    public function test_objective_only_with_a_high_cylinder_passes_validation(): void
    {
        $component = new PatientRecordsComponent;
        $component->state = [
            'objective_od_sphere' => -2, 'objective_od_cylinder' => -12.5, 'objective_od_axis' => 90,
            'objective_os_sphere' => '-1.75', 'objective_os_cylinder' => '', 'subjective_od_sphere' => '',
        ];

        $component->saveRefraction(); // stops later only because no consultation is open
        $this->assertSame([], $component->getErrorBag()->toArray());
    }

    public function test_subjective_still_needed_when_glasses_are_to_be_dispensed(): void
    {
        $component = new PatientRecordsComponent;
        $component->state = ['objective_od_sphere' => -2, 'objective_os_sphere' => -2, 'dispensing_required' => true, 'pd' => 62, 'lensType' => 'SV AR'];

        try {
            $component->saveRefraction();
            $this->fail('Dispensing needs the subjective prescription.');
        } catch (ValidationException $e) {
            $this->assertEqualsCanonicalizing(
                ['state.subjective_od_sphere', 'state.subjective_os_sphere', 'state.subjective_od_bcva', 'state.subjective_os_bcva'],
                array_keys($e->errors())
            );
        }
    }

    public function test_an_empty_refraction_is_not_saved(): void
    {
        $component = new PatientRecordsComponent;
        $component->state = [];
        $component->saveRefraction();
        $this->assertTrue($component->getErrorBag()->has('state.objective_od_sphere'));
    }
}
