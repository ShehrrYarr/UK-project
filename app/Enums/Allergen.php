<?php

namespace App\Enums;

enum Allergen: string
{
    case Celery = 'celery';
    case Gluten = 'gluten';
    case Crustaceans = 'crustaceans';
    case Eggs = 'eggs';
    case Fish = 'fish';
    case Lupin = 'lupin';
    case Milk = 'milk';
    case Molluscs = 'molluscs';
    case Mustard = 'mustard';
    case Nuts = 'nuts';
    case Peanuts = 'peanuts';
    case Sesame = 'sesame';
    case Soya = 'soya';
    case Sulphites = 'sulphites';

    public function label(): string
    {
        return match ($this) {
            self::Gluten => 'Cereals containing gluten',
            self::Nuts => 'Tree nuts',
            self::Sulphites => 'Sulphur dioxide / sulphites',
            default => ucfirst($this->value),
        };
    }
}
