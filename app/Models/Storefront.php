<?php

namespace App\Models;

use App\Support\StoreTemplates;

class Storefront extends TenantModel
{
    public const SECTIONS = ['offers', 'featured', 'about', 'reviews', 'shops'];

    public const MAX_OFFERS = 4;

    public const MAX_BANNERS = 5;

    protected function casts(): array
    {
        return ['is_live' => 'boolean', 'content' => 'array', 'published_content' => 'array', 'published_at' => 'datetime'];
    }

    public static function current(): self
    {
        return self::firstOrCreate([], ['template' => StoreTemplates::DEFAULT, 'content' => []]);
    }

    /** Customers can order: part of the plan, switched on by the brand and published at least once. Call it inside the brand's context. */
    public static function isOpen(Tenant $tenant): bool
    {
        return $tenant->hasOnlineOrdering() && self::where('is_live', true)->whereNotNull('published_at')->exists();
    }

    /** @return array<string, mixed> every key the settings form edits */
    public static function blankContent(): array
    {
        return [
            'brand_color' => '', 'accent_color' => '', 'headline' => '', 'subheadline' => '', 'hero_image' => null, 'second_image' => null,
            'announcement' => '', 'about_title' => '', 'about_text' => '', 'offers' => [], 'banners' => [],
            'instagram' => '', 'facebook' => '', 'tiktok' => '', 'terms' => '', 'privacy' => '',
            'sections' => array_fill_keys(self::SECTIONS, true),
        ];
    }

    public function publish(): void
    {
        $this->update(['published_template' => $this->template, 'published_content' => $this->content, 'published_at' => now()]);
    }

    public function hasUnpublishedChanges(): bool
    {
        return $this->published_at === null || $this->template !== $this->published_template || $this->content != $this->published_content;
    }
}
