<?php

declare(strict_types=1);

namespace App\Domains\Ulip\Enums;

/**
 * Vehicle categories published by ULIP TOLL_01.
 */
enum TollCategory: string
{
    case CarJeepVan = 'car_jeep_van';
    case LightCommercial = 'light_commercial';
    case BusTruck = 'bus_truck';
    case MultiAxle = 'multi_axle';
    case HeavyConstruction = 'heavy_construction';
    case FourToSixAxle = 'four_to_six_axle';
    case SevenOrMoreAxle = 'seven_or_more_axle';

    public function label(): string
    {
        return match ($this) {
            self::CarJeepVan => 'Car / Jeep / Van',
            self::LightCommercial => 'Light Commercial Vehicle',
            self::BusTruck => 'Bus / Truck',
            self::MultiAxle => 'Multi-Axle Vehicle',
            self::HeavyConstruction => 'Heavy Construction Machinery',
            self::FourToSixAxle => 'Four to Six Axle Vehicle',
            self::SevenOrMoreAxle => 'Seven or More Axle Vehicle',
        };
    }

    /**
     * Documented TOLL_01 response keys, with their original spelling and casing.
     *
     * @return array{single: string, return: string, monthly: string, commercial_registration: string}
     */
    public function responseKeys(): array
    {
        return match ($this) {
            self::CarJeepVan => self::rateKeys('carRate'),
            self::LightCommercial => self::rateKeys('lcvRate'),
            self::BusTruck => self::rateKeys('busRate'),
            self::MultiAxle => self::rateKeys('multiAxlerate'),
            self::HeavyConstruction => self::journeyKeys('hcmEme'),
            self::FourToSixAxle => self::journeyKeys('fourToSixExel'),
            self::SevenOrMoreAxle => self::journeyKeys('sevenOrMoreExel'),
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $category): array => ['value' => $category->value, 'label' => $category->label()],
            self::cases(),
        );
    }

    /**
     * @return array{single: string, return: string, monthly: string, commercial_registration: string}
     */
    private static function rateKeys(string $prefix): array
    {
        return [
            'single' => $prefix.'Single',
            'return' => $prefix.'Multi',
            'monthly' => $prefix.'Mth',
            'commercial_registration' => $prefix.'CommReg',
        ];
    }

    /**
     * @return array{single: string, return: string, monthly: string, commercial_registration: string}
     */
    private static function journeyKeys(string $prefix): array
    {
        return [
            'single' => $prefix.'Single',
            'return' => $prefix.'Return',
            'monthly' => $prefix.'Monthly',
            'commercial_registration' => $prefix.'CommReg',
        ];
    }
}
