<?php

namespace App\Support;

use App\Models\Storefront;

/** What a brand wrote and chose for its storefront. Empty settings fall back to the template's own text, colours and photos. */
class StoreContent
{
    public readonly string $template;

    /** @var array<string, mixed> */
    public readonly array $content;

    /** @var array<string, string> */
    public readonly array $defaults;

    /** @param  bool  $preview  the draft instead of what customers see */
    public function __construct(Storefront $storefront, public readonly bool $preview = false, ?string $previewTemplate = null)
    {
        $this->template = StoreTemplates::key($previewTemplate ?? ($preview ? $storefront->template : $storefront->published_template));
        $this->defaults = StoreTemplates::get($this->template);
        $this->content = array_replace_recursive(Storefront::blankContent(), ($preview ? $storefront->content : $storefront->published_content) ?? []);
    }

    public function text(string $key): string
    {
        return ($this->content[$key] ?? '') !== '' ? (string) $this->content[$key] : ($this->defaults[$key] ?? '');
    }

    public function image(string $which): string
    {
        $path = $this->content["{$which}_image"];

        return $path ? asset('storage/'.$path) : asset('assets/images/store/'.$this->defaults[$which].'.jpg');
    }

    public function shows(string $section): bool
    {
        return (bool) ($this->content['sections'][$section] ?? true);
    }

    public function colour(string $which): string
    {
        $chosen = (string) $this->content["{$which}_color"];

        return preg_match('/^#[0-9a-f]{6}$/i', $chosen) ? $chosen : $this->defaults[$which];
    }

    /**
     * Offers that have not ended.
     *
     * @return list<array{title: string, text: string, code: string, last_day: ?string, image: ?string}>
     */
    public function offers(): array
    {
        if (! $this->shows('offers')) {
            return [];
        }
        $today = now(tenant_timezone())->toDateString();
        $offers = array_filter($this->content['offers'], fn (array $offer) => ($offer['last_day'] ?? '') === '' || ($offer['last_day'] ?? $today) >= $today);

        return array_values(array_map(fn (array $offer) => [
            'title' => $offer['title'], 'text' => $offer['text'] ?? '', 'code' => $offer['code'] ?? '', 'last_day' => ($offer['last_day'] ?? '') ?: null,
            'image' => ($offer['image'] ?? null) ? asset('storage/'.$offer['image']) : null,
        ], $offers));
    }

    /** @return list<array{title: string, image: string}> the big pictures on the app's home screen, never empty */
    public function banners(): array
    {
        return array_map(fn (array $banner) => ['title' => $banner['title'] ?? '', 'image' => asset('storage/'.$banner['image'])], array_values($this->content['banners']))
            ?: [['title' => $this->text('headline'), 'image' => $this->image('hero')]];
    }

    /** @return array<string, string> */
    public function social(): array
    {
        return array_filter(['Instagram' => $this->content['instagram'], 'Facebook' => $this->content['facebook'], 'TikTok' => $this->content['tiktok']]);
    }
}
