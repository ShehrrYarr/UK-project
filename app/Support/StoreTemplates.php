<?php

namespace App\Support;

/** The storefront designs. Each has views in resources/views/store/templates/{key} and a stylesheet of the same name. */
final class StoreTemplates
{
    public const DEFAULT = 'bold';

    public const ALL = [
        'bold' => ['name' => 'Bold Street', 'about' => 'Oversized type and hard edges, for burger and street food brands.',
            'brand' => '#ffd400', 'accent' => '#e3170a', 'hero' => 'burger-trio', 'second' => 'burger-fries',
            'headline' => 'Stacked. Smashed. Sorted.', 'subheadline' => 'Order from your nearest shop and we will start cooking straight away.'],
        'fresh' => ['name' => 'Fresh Market', 'about' => 'Light, green and tidy, for salads, wraps and bowls.',
            'brand' => '#0f7a4a', 'accent' => '#ff7a1a', 'hero' => 'salad', 'second' => 'bowl',
            'headline' => 'Good food, ready when you are', 'subheadline' => 'Made to order for pickup or delivery.'],
        'grill' => ['name' => 'Dark Grill', 'about' => 'Dark and smoky with full-width photos, for grills, steak and BBQ.',
            'brand' => '#ff5a1f', 'accent' => '#f4b942', 'hero' => 'ribs', 'second' => 'skewers',
            'headline' => 'Cooked over fire', 'subheadline' => 'Straight off the grill, to your door or ready to pick up.'],
        'retro' => ['name' => 'Retro Diner', 'about' => 'Chequered strips, sunbursts and script lettering in the style of a 1950s diner.',
            'brand' => '#d4213d', 'accent' => '#12908e', 'hero' => 'burger-meal', 'second' => 'burger-dark',
            'headline' => 'Pull up a stool', 'subheadline' => 'Burgers, fries and cold drinks, made the way they used to be.'],
        'express' => ['name' => 'Clean Express', 'about' => 'Minimal and quick. The shop finder comes first and the basket is always in view.',
            'brand' => '#1746ff', 'accent' => '#c8f04b', 'hero' => 'table', 'second' => 'burger-fries',
            'headline' => 'Order in a minute', 'subheadline' => 'Find your shop, pick your food, done.'],
        'family' => ['name' => 'Family Table', 'about' => 'Rounded, colourful and friendly, for pizza, chicken and sharing.',
            'brand' => '#d8371f', 'accent' => '#ffc531', 'hero' => 'picnic', 'second' => 'wings',
            'headline' => 'Dinner is sorted', 'subheadline' => 'Something for everyone, delivered or ready to pick up.'],
        'premium' => ['name' => 'Premium Kitchen', 'about' => 'Quiet and elegant with large photos, for restaurants and higher prices.',
            'brand' => '#6b1d34', 'accent' => '#b08a4e', 'hero' => 'dining', 'second' => 'interior',
            'headline' => 'Our kitchen, at your table', 'subheadline' => 'Order for pickup or delivery.'],
    ];

    /** @return array<string, string> */
    public static function get(?string $key): array
    {
        return self::ALL[self::key($key)];
    }

    public static function key(?string $key): string
    {
        return isset(self::ALL[$key]) ? $key : self::DEFAULT;
    }

    /**
     * The brand's two colours, or the template's when it chose none, each with a readable text colour for on top.
     *
     * @param  array<string, mixed>  $content  of the storefront
     * @return array{brand: string, on_brand: string, accent: string, on_accent: string}
     */
    public static function colours(?string $template, array $content): array
    {
        $pick = fn (string $which) => preg_match('/^#[0-9a-f]{6}$/i', (string) ($content["{$which}_color"] ?? '')) ? $content["{$which}_color"] : self::get($template)[$which];

        return ['brand' => $pick('brand'), 'on_brand' => self::textOn($pick('brand')), 'accent' => $pick('accent'), 'on_accent' => self::textOn($pick('accent'))];
    }

    /** Black or white, whichever is easier to read on this background. */
    public static function textOn(string $hex): string
    {
        [$r, $g, $b] = array_map(function (string $part) {
            $value = hexdec($part) / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(ltrim($hex, '#'), 2));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b > 0.179 ? '#111111' : '#ffffff';
    }
}
