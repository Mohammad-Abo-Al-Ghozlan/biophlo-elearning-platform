<?php

namespace App\Enums;

enum LibraryKind: string
{
    case Resource = 'resources';
    case Paper = 'past-papers';

    public const RESOURCE_TYPES = ['study_guide', 'worksheet', 'diagram_pack', 'revision_notes', 'checklist', 'guided_notes'];

    public function table(): string
    {
        return $this === self::Resource ? 'biophlo.resources' : 'biophlo.papers';
    }

    /** @return array<string, TaxonomyType> */
    public function taxonomies(): array
    {
        $shared = ['subject_id' => TaxonomyType::Subjects, 'level_id' => TaxonomyType::Levels, 'curriculum_id' => TaxonomyType::Curricula];

        return $shared + ($this === self::Resource ? ['category_id' => TaxonomyType::Categories] : ['exam_board_id' => TaxonomyType::ExamBoards]);
    }

    /** @return array<string, array{string, string}> */
    public function files(): array
    {
        return $this === self::Resource
            ? ['resource' => ['asset_media_id', 'file_label']]
            : ['question' => ['paper_media_id', 'paper_label'], 'mark_scheme' => ['mark_scheme_media_id', 'mark_scheme_label']];
    }
}
