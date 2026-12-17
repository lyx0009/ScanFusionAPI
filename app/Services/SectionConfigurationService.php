<?php

namespace App\Services;

use App\Models\DepartmentSection;
use Illuminate\Validation\ValidationException;

class SectionConfigurationService
{
    /**
     * Ensure the given section is configured for the department and year level.
     *
     * @throws ValidationException
     */
    public function ensureConfigured(
        ?int $departmentId,
        ?string $yearLevel,
        ?string $section,
        string $message = 'The selected section is not configured for this department and year level.',
    ): void {
        if ($departmentId === null || $yearLevel === null || $section === null) {
            throw ValidationException::withMessages([
                'section' => [
                    'A department, year level, and section are required to validate the student assignment.',
                ],
            ]);
        }

        $availableSections = $this->sectionsFor($departmentId, $yearLevel);

        if (! in_array($section, $availableSections, true)) {
            throw ValidationException::withMessages([
                'section' => [$message],
            ]);
        }
    }

    /**
     * @return array<int, string>
     */
    public function sectionsFor(int $departmentId, string $yearLevel): array
    {
        $configured = DepartmentSection::query()
            ->where('department_id', $departmentId)
            ->where('year_level', $yearLevel)
            ->value('sections');

        return is_string($configured)
            ? array_values(array_filter(
                array_map('trim', explode(',', $configured)),
                fn (string $value): bool => $value !== '',
            ))
            : [];
    }
}
