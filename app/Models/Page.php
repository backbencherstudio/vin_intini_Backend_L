<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Page extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'slug',
        'content',
        'vision',
        'mission',
        'strategy',
        'founder_info',
        'team_members',
        'features_videos',
        'faqs',
        'leading_institutions',
        'testimonials',
        'section_settings',
        'is_active',
    ];

    protected $casts = [
        'founder_info' => 'array',
        'team_members' => 'array',
        'features_videos' => 'array',
        'faqs' => 'array',
        'leading_institutions' => 'array',
        'testimonials' => 'array',
        'section_settings' => 'array',
    ];

    /**
     * About Us sections an admin can hide from the website as a whole.
     */
    public const TOGGLEABLE_SECTIONS = ['team', 'testimonials', 'videos', 'faqs', 'leading_institutions'];

    /**
     * Whether a section is shown on the website. Sections are on until an admin turns them off.
     */
    public function sectionEnabled(string $section): bool
    {
        $value = ($this->section_settings ?? [])[$section] ?? true;

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    }

    /**
     * @return array<string, bool>
     */
    public function sectionSettings(): array
    {
        return collect(self::TOGGLEABLE_SECTIONS)
            ->mapWithKeys(fn (string $section): array => [$section => $this->sectionEnabled($section)])
            ->all();
    }

    /**
     * Rows without an is_active flag (saved before the switch existed) count as active.
     */
    public static function rowIsActive(array $row): bool
    {
        if (! array_key_exists('is_active', $row)) {
            return true;
        }

        return filter_var($row['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    }

    /**
     * A team member shown on its own above the home page team carousel.
     * Rows saved before the switch existed have no key and are not featured.
     */
    public static function rowIsFeatured(array $row): bool
    {
        return filter_var($row['is_featured'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
    }
}
