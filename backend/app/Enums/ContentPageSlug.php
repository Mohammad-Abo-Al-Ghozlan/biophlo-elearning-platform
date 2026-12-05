<?php

namespace App\Enums;

enum ContentPageSlug: string
{
    case Home = 'home';
    case About = 'about';
    case Instructor = 'instructor';
    case Privacy = 'privacy';
    case Terms = 'terms';
    case Cookies = 'cookies';
    case Accessibility = 'accessibility';

    public function kind(): string
    {
        return match ($this) {
            self::Home, self::About, self::Instructor => $this->value,
            default => 'legal',
        };
    }

    public function blockType(int $index): string
    {
        return match (true) {
            $this->kind() === 'legal' => 'legal_section',
            $index === 0 && $this === self::Home => 'hero',
            $index === 0 && $this === self::Instructor => 'profile',
            default => 'section',
        };
    }
}
