<?php

namespace Tests\Feature\Services;

use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentClassPlacement;
use App\Services\PromotionService;
use DomainException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class PromotionServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_numeric_school_classes_move_up_and_class_three_graduates(): void
    {
        $fromYear = $this->createAcademicYear('2026/2027', true);
        $toYear = $this->createAcademicYear('2027/2028', false);

        $classOne = $this->createClass($fromYear, 'KELAS 1');
        $classTwo = $this->createClass($fromYear, 'KELAS 2');
        $classThree = $this->createClass($fromYear, 'KELAS 3');
        $nextClassTwo = $this->createClass($toYear, 'KELAS 2');
        $nextClassThree = $this->createClass($toYear, 'KELAS 3');

        $studentOne = $this->createStudent('1001', $classOne, $fromYear);
        $studentTwo = $this->createStudent('1002', $classTwo, $fromYear);
        $studentThree = $this->createStudent('1003', $classThree, $fromYear);

        $result = app(PromotionService::class)->execute($fromYear, $toYear);

        $this->assertSame(2, $result['promoted']);
        $this->assertSame(1, $result['graduated']);
        $this->assertDatabaseHas('student_class_placements', [
            'student_id' => $studentOne->id,
            'school_class_id' => $nextClassTwo->id,
            'academic_year_id' => $toYear->id,
        ]);
        $this->assertDatabaseHas('student_class_placements', [
            'student_id' => $studentTwo->id,
            'school_class_id' => $nextClassThree->id,
            'academic_year_id' => $toYear->id,
        ]);
        $this->assertSame('LULUS', $studentThree->fresh()->status);
        $this->assertDatabaseMissing('student_class_placements', [
            'student_id' => $studentThree->id,
            'academic_year_id' => $toYear->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'mass_promotion.executed',
        ]);
        $auditLog = AuditLog::query()->where('action', 'mass_promotion.executed')->firstOrFail();
        $this->assertSame(2, $auditLog->new_data['promoted']);
        $this->assertSame(1, $auditLog->new_data['graduated']);
    }

    public function test_numeric_and_roman_class_names_map_to_the_next_grade(): void
    {
        $fromYear = $this->createAcademicYear('2026/2027', true);
        $toYear = $this->createAcademicYear('2027/2028', false);

        foreach (['KELAS 1', 'KELAS 2', 'KELAS 3', 'VII-A', 'VIII-A', 'IX-A'] as $name) {
            $this->createClass($fromYear, $name);
        }

        foreach (['KELAS 2', 'KELAS 3', 'VIII-A', 'IX-A'] as $name) {
            $this->createClass($toYear, $name);
        }

        $map = app(PromotionService::class)->buildPromotionMap($fromYear, $toYear);
        $targetsBySource = [];

        foreach ($map as $entry) {
            $targetsBySource[$entry['from_class']->name] = $entry['to_class_name'];
        }

        $this->assertSame('KELAS 2', $targetsBySource['KELAS 1']);
        $this->assertSame('KELAS 3', $targetsBySource['KELAS 2']);
        $this->assertSame('LULUS', $targetsBySource['KELAS 3']);
        $this->assertSame('VIII-A', $targetsBySource['VII-A']);
        $this->assertSame('IX-A', $targetsBySource['VIII-A']);
        $this->assertSame('LULUS', $targetsBySource['IX-A']);
    }

    public function test_promotion_is_rejected_without_changing_students_when_a_target_class_is_missing(): void
    {
        $fromYear = $this->createAcademicYear('2026/2027', true);
        $toYear = $this->createAcademicYear('2027/2028', false);
        $student = $this->createStudent('2001', $this->createClass($fromYear, 'KELAS 1'), $fromYear);

        try {
            app(PromotionService::class)->execute($fromYear, $toYear);
            $this->fail('Promotion should reject the missing KELAS 2 destination.');
        } catch (DomainException $exception) {
            $this->assertSame('Kelas tujuan KELAS 2 belum dibuat. Tidak ada siswa yang diubah.', $exception->getMessage());
        }

        $this->assertDatabaseMissing('student_class_placements', [
            'student_id' => $student->id,
            'academic_year_id' => $toYear->id,
        ]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'mass_promotion.executed']);
    }

    public function test_promotion_rejects_a_destination_year_before_the_active_year(): void
    {
        $fromYear = $this->createAcademicYear('2026/2027', true);
        $toYear = $this->createAcademicYear('2025/2026', false);

        try {
            app(PromotionService::class)->execute($fromYear, $toYear);
            $this->fail('Promotion should reject an older destination year.');
        } catch (DomainException $exception) {
            $this->assertSame('Tahun ajaran tujuan harus setelah tahun ajaran asal.', $exception->getMessage());
        }

        $this->assertDatabaseMissing('audit_logs', ['action' => 'mass_promotion.executed']);
    }

    public function test_promotion_rejects_a_source_year_that_is_not_active(): void
    {
        $fromYear = $this->createAcademicYear('2026/2027', false);
        $toYear = $this->createAcademicYear('2027/2028', false);

        try {
            app(PromotionService::class)->execute($fromYear, $toYear);
            $this->fail('Promotion should require the source year to be active.');
        } catch (DomainException $exception) {
            $this->assertSame('Tahun ajaran asal harus menjadi tahun yang aktif.', $exception->getMessage());
        }

        $this->assertDatabaseMissing('audit_logs', ['action' => 'mass_promotion.executed']);
    }

    public function test_promotion_rejects_a_destination_year_that_is_already_active(): void
    {
        $fromYear = $this->createAcademicYear('2026/2027', true);
        $toYear = $this->createAcademicYear('2027/2028', true);

        try {
            app(PromotionService::class)->execute($fromYear, $toYear);
            $this->fail('Promotion should require the destination year to be inactive.');
        } catch (DomainException $exception) {
            $this->assertSame('Tahun ajaran tujuan harus belum aktif.', $exception->getMessage());
        }

        $this->assertDatabaseMissing('audit_logs', ['action' => 'mass_promotion.executed']);
    }

    public function test_promotion_rejects_an_unrecognized_class_without_changing_students(): void
    {
        $fromYear = $this->createAcademicYear('2026/2027', true);
        $toYear = $this->createAcademicYear('2027/2028', false);
        $student = $this->createStudent('3001', $this->createClass($fromYear, 'KELAS EMPAT'), $fromYear);

        try {
            app(PromotionService::class)->execute($fromYear, $toYear);
            $this->fail('Promotion should reject an unrecognized source class.');
        } catch (DomainException $exception) {
            $this->assertSame('Format nama kelas KELAS EMPAT belum didukung. Tidak ada siswa yang diubah.', $exception->getMessage());
        }

        $this->assertDatabaseMissing('student_class_placements', [
            'student_id' => $student->id,
            'academic_year_id' => $toYear->id,
        ]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'mass_promotion.executed']);
    }

    private function createAcademicYear(string $name, bool $isActive): AcademicYear
    {
        return AcademicYear::query()->create([
            'name' => $name,
            'start_date' => null,
            'end_date' => null,
            'is_active' => $isActive,
        ]);
    }

    private function createClass(AcademicYear $year, string $name): SchoolClass
    {
        return SchoolClass::query()->create([
            'name' => $name,
            'academic_year_id' => $year->id,
        ]);
    }

    private function createStudent(string $nis, SchoolClass $class, AcademicYear $year): Student
    {
        $student = Student::query()->create([
            'nis' => $nis,
            'name' => "Siswa {$nis}",
            'status' => 'ACTIVE',
        ]);

        StudentClassPlacement::query()->create([
            'student_id' => $student->id,
            'school_class_id' => $class->id,
            'academic_year_id' => $year->id,
        ]);

        return $student;
    }
}
