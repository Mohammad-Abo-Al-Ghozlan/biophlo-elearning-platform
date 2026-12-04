<?php

namespace App\Services;

final readonly class CoursePrerequisiteSet
{
    /** @param list<string> $requiredCourseIds */
    public function __construct(
        public string $courseId,
        public int $version,
        public array $requiredCourseIds,
    ) {}

    /** @return array{course_id: string, version: int, prerequisite_course_ids: list<string>} */
    public function toArray(): array
    {
        return [
            'course_id' => $this->courseId,
            'version' => $this->version,
            'prerequisite_course_ids' => $this->requiredCourseIds,
        ];
    }
}
