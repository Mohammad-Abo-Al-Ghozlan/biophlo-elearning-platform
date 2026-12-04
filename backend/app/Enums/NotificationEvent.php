<?php

namespace App\Enums;

enum NotificationEvent: string
{
    case Announcement = 'announcement';
    case CourseUpdate = 'course_update';
    case Answer = 'answer';
    case Message = 'message';
    case Achievement = 'achievement';
    case WeeklyDigest = 'weekly_digest';

    public function kind(): string
    {
        return match ($this) {
            self::Announcement, self::CourseUpdate => 'course',
            self::Answer, self::Message => 'answer',
            self::Achievement => 'achievement',
            self::WeeklyDigest => 'digest',
        };
    }

    public function preference(): ?string
    {
        return match ($this) {
            self::Announcement, self::CourseUpdate => 'course_updates',
            self::Answer, self::Message => 'answers_and_messages',
            self::WeeklyDigest => 'weekly_digest',
            self::Achievement => null,
        };
    }

    /** @return list<string> */
    public function placeholders(): array
    {
        return match ($this) {
            self::Announcement => ['announcement_title'],
            self::CourseUpdate => ['course_title'],
            self::Answer => ['question_title', 'author_name'],
            self::Message => ['sender_name'],
            self::Achievement => ['badge_name'],
            self::WeeklyDigest => ['week_label'],
        };
    }
}
