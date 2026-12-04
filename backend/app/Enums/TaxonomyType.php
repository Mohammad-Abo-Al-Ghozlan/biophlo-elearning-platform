<?php

namespace App\Enums;

enum TaxonomyType: string
{
    case Subjects = 'subjects';
    case Categories = 'categories';
    case Curricula = 'curricula';
    case ExamBoards = 'exam-boards';
    case Grades = 'grades';
    case Levels = 'levels';
}
