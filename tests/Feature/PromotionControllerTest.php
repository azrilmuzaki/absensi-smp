<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentClassPlacement;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class PromotionControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_preview_disables_execution_when_an_active_class_has_no_target(): void
    {
        $fromYear = AcademicYear::query()->create([
            'name' => '2026/2027',
            'is_active' => true,
        ]);
        $toYear = AcademicYear::query()->create([
            'name' => '2027/2028',
            'is_active' => false,
        ]);
        $schoolClass = SchoolClass::query()->create([
            'name' => 'KELAS 1',
            'academic_year_id' => $fromYear->id,
        ]);
        $student = Student::query()->create([
            'nis' => '4001',
            'name' => 'Siswa Preview',
            'status' => 'ACTIVE',
        ]);
        StudentClassPlacement::query()->create([
            'student_id' => $student->id,
            'school_class_id' => $schoolClass->id,
            'academic_year_id' => $fromYear->id,
        ]);

        $response = $this->actingAs(User::factory()->create())
            ->post(route('promotions.preview'), ['to_year_id' => $toYear->id]);

        $response->assertOk()
            ->assertSee('Eksekusi dinonaktifkan sampai diperbaiki.')
            ->assertSee('KELAS "KELAS 2" BELUM DIBUAT', false)
            ->assertSee('disabled', false);
    }

    public function test_preview_rejects_a_destination_year_before_the_active_year(): void
    {
        $fromYear = AcademicYear::query()->create([
            'name' => '2026/2027',
            'is_active' => true,
        ]);
        $toYear = AcademicYear::query()->create([
            'name' => '2025/2026',
            'is_active' => false,
        ]);

        $response = $this->actingAs(User::factory()->create())
            ->post(route('promotions.preview'), ['to_year_id' => $toYear->id]);

        $response->assertUnprocessable()
            ->assertSee('Tahun ajaran tujuan harus setelah tahun ajaran asal.');
    }
}
