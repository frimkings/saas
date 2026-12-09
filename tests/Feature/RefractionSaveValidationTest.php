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

    /** 9 Dec 2026: the copy icon on the OD row fills the left eye from the right, one table at a time. */
    public function test_copy_icon_copies_the_right_eye_to_the_left(): void
    {
        $component = new PatientRecordsComponent;
        $component->state = [
            'objective_od_sphere' => '-1.25', 'objective_od_cylinder' => '-0.50', 'objective_od_axis' => 90, 'objective_od_va' => '6/60',
            'subjective_od_sphere' => '-1.00', 'subjective_od_add' => '1.50', 'subjective_od_bcva' => '6/9', 'refractionOD_near_va' => 'N5',
            'subjective_os_sphere' => '-3.00',
        ];

        $component->copyRightEyeToLeft('objective');
        $this->assertSame(['-1.25', '-0.50', 90, '6/60'], [$component->state['objective_os_sphere'], $component->state['objective_os_cylinder'], $component->state['objective_os_axis'], $component->state['objective_os_va']]);
        $this->assertSame('-3.00', $component->state['subjective_os_sphere'], 'the subjective is left alone');

        $component->copyRightEyeToLeft('subjective');
        $this->assertSame('-1.00', $component->state['subjective_os_sphere']);
        $this->assertNull($component->state['subjective_os_cylinder']);
        $this->assertSame(['1.50', '6/9', 'N5'], [$component->state['subjective_os_add'], $component->state['subjective_os_bcva'], $component->state['refractionOS_near_va']]);
    }

    /** 9 Dec 2026: powers keep their sign as typed, and the OD → OS copy carries it. */
    public function test_powers_show_their_sign_and_the_copy_keeps_it(): void
    {
        $this->assertSame('+0.50', PatientRecordsComponent::signedPower('0.5'));
        $this->assertSame('+0.50', PatientRecordsComponent::signedPower('+0.50'));
        $this->assertSame('-16.25', PatientRecordsComponent::signedPower('-16.250'));
        $this->assertSame('0.00', PatientRecordsComponent::signedPower('-0'));
        $this->assertNull(PatientRecordsComponent::signedPower(''));
        $this->assertSame('abc', PatientRecordsComponent::signedPower('abc'), 'left for validation to refuse');

        $component = new PatientRecordsComponent;
        $component->state = [];
        $component->state['subjective_od_sphere'] = '0.5';
        $component->updatedState('0.5', 'subjective_od_sphere');
        $component->state['subjective_od_cylinder'] = '-1.5';
        $component->updatedState('-1.5', 'subjective_od_cylinder');
        $this->assertSame(['+0.50', '-1.50'], [$component->state['subjective_od_sphere'], $component->state['subjective_od_cylinder']]);

        $component->copyRightEyeToLeft('subjective');
        $this->assertSame(['+0.50', '-1.50'], [$component->state['subjective_os_sphere'], $component->state['subjective_os_cylinder']]);
    }

    public function test_a_signed_power_passes_validation(): void
    {
        $component = new PatientRecordsComponent;
        $component->state = ['objective_od_sphere' => '+0.50', 'objective_od_cylinder' => '-16.25', 'objective_od_axis' => 90, 'objective_os_sphere' => '-2.00'];
        $component->saveRefraction(); // stops later only because no consultation is open
        $this->assertSame([], $component->getErrorBag()->toArray());
    }
}
