<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentClassPlacement;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PromotionService
{
    /**
     * @return list<array{
     *     from_class: SchoolClass,
     *     to_class_name: ?string,
     *     to_class: ?SchoolClass,
     *     will_graduate: bool,
     *     mapping_supported: bool,
     *     students: Collection<int, Student>,
     *     student_count: int
     * }>
     */
    public function buildPromotionMap(AcademicYear $fromYear, AcademicYear $toYear): array
    {
        $fromClasses = SchoolClass::query()
            ->where('academic_year_id', $fromYear->id)
            ->with(['placements.student'])
            ->orderBy('name')
            ->get();

        $toClasses = SchoolClass::query()
            ->where('academic_year_id', $toYear->id)
            ->get()
            ->keyBy(fn (SchoolClass $schoolClass): string => $this->normalizeClassName($schoolClass->name));

        $map = [];

        foreach ($fromClasses as $class) {
            $targetName = $this->resolveTargetClass($class->name);
            $willGraduate = $targetName === 'LULUS';
            $toClass = $targetName !== null && ! $willGraduate
                ? $toClasses->get($this->normalizeClassName($targetName))
                : null;

            $students = $class->placements
                ->map(fn (StudentClassPlacement $placement): ?Student => $placement->student)
                ->filter(fn (?Student $student): bool => $student?->status === 'ACTIVE');

            $map[] = [
                'from_class' => $class,
                'to_class_name' => $targetName,
                'to_class' => $toClass,
                'will_graduate' => $willGraduate,
                'mapping_supported' => $targetName !== null,
                'students' => $students,
                'student_count' => $students->count(),
            ];
        }

        return $map;
    }

    public function yearTransitionError(AcademicYear $fromYear, AcademicYear $toYear): ?string
    {
        if ($fromYear->id === $toYear->id) {
            return 'Tahun ajaran tujuan tidak boleh sama dengan tahun asal.';
        }

        if (! $fromYear->is_active) {
            return 'Tahun ajaran asal harus menjadi tahun yang aktif.';
        }

        if ($toYear->is_active) {
            return 'Tahun ajaran tujuan harus belum aktif.';
        }

        $fromOrder = $this->academicYearOrder($fromYear);
        $toOrder = $this->academicYearOrder($toYear);

        if ($fromOrder === null || $toOrder === null) {
            return 'Urutan tahun tidak dapat diperiksa. Isi tanggal mulai atau gunakan nama tahun seperti 2026/2027.';
        }

        if ($toOrder <= $fromOrder) {
            return 'Tahun ajaran tujuan harus setelah tahun ajaran asal.';
        }

        return null;
    }

    /**
     * Jalankan mass promotion setelah konfirmasi admin.
     * Proses dibatalkan sebelum perubahan jika kelas tujuan tidak lengkap.
     *
     * @return array{promoted: int, graduated: int, details: list<array{from: string, to: ?string, count: int, graduate: bool}>}
     */
    public function execute(AcademicYear $fromYear, AcademicYear $toYear): array
    {
        return DB::transaction(function () use ($fromYear, $toYear): array {
            $fromYear = AcademicYear::query()->lockForUpdate()->findOrFail($fromYear->id);
            $toYear = AcademicYear::query()->lockForUpdate()->findOrFail($toYear->id);

            $yearTransitionError = $this->yearTransitionError($fromYear, $toYear);
            if ($yearTransitionError !== null) {
                throw new DomainException($yearTransitionError);
            }

            $promotionMap = $this->buildPromotionMap($fromYear, $toYear);
            $this->assertPromotionMapIsComplete($promotionMap);

            $promoted = 0;
            $graduated = 0;
            $details = [];

            foreach ($promotionMap as $entry) {
                foreach ($entry['students'] as $student) {
                    if ($entry['will_graduate']) {
                        $student->update(['status' => 'LULUS']);
                        $graduated++;
                    } else {
                        StudentClassPlacement::updateOrCreate(
                            [
                                'student_id' => $student->id,
                                'academic_year_id' => $toYear->id,
                            ],
                            [
                                'school_class_id' => $entry['to_class']->id,
                            ]
                        );
                        $promoted++;
                    }
                }

                $details[] = [
                    'from' => $entry['from_class']->name,
                    'to' => $entry['to_class_name'],
                    'count' => $entry['student_count'],
                    'graduate' => $entry['will_graduate'],
                ];
            }

            AuditLog::record('mass_promotion.executed', null, null, [
                'from_year' => $fromYear->name,
            ], [
                'to_year' => $toYear->name,
                'promoted' => $promoted,
                'graduated' => $graduated,
                'details' => $details,
            ]);

            return [
                'promoted' => $promoted,
                'graduated' => $graduated,
                'details' => $details,
            ];
        });
    }

    private function assertPromotionMapIsComplete(array $promotionMap): void
    {
        foreach ($promotionMap as $entry) {
            if ($entry['student_count'] === 0) {
                continue;
            }

            if (! $entry['mapping_supported']) {
                throw new DomainException("Format nama kelas {$entry['from_class']->name} belum didukung. Tidak ada siswa yang diubah.");
            }

            if (! $entry['will_graduate'] && $entry['to_class'] === null) {
                throw new DomainException("Kelas tujuan {$entry['to_class_name']} belum dibuat. Tidak ada siswa yang diubah.");
            }
        }
    }

    private function academicYearOrder(AcademicYear $year): ?int
    {
        if ($year->start_date !== null) {
            return (int) $year->start_date->format('Ymd');
        }

        if (preg_match('/^(\d{4})\s*[\/-]\s*\d{4}$/', trim($year->name), $matches) !== 1) {
            return null;
        }

        return ((int) $matches[1] * 10000) + 101;
    }

    private function resolveTargetClass(string $className): ?string
    {
        $normalizedName = $this->normalizeClassName($className);

        if (preg_match('/^KELAS\s*([1-3])(?<section>\s*-\s*.+|\s+[A-Z0-9]+)?$/u', $normalizedName, $matches) === 1) {
            $currentGrade = (int) $matches[1];

            if ($currentGrade === 3) {
                return 'LULUS';
            }

            return 'KELAS '.($currentGrade + 1).($matches['section'] ?? '');
        }

        $parts = explode('-', $normalizedName, 2);
        $level = $parts[0] ?? '';
        $suffix = isset($parts[1]) ? '-'.$parts[1] : '';

        $nextLevel = match ($level) {
            'VII' => 'VIII',
            'VIII' => 'IX',
            'IX' => 'LULUS',
            default => null,
        };

        if ($nextLevel === null || $nextLevel === 'LULUS') {
            return $nextLevel;
        }

        return $nextLevel.$suffix;
    }

    private function normalizeClassName(string $className): string
    {
        return mb_strtoupper(trim($className), 'UTF-8');
    }
}
