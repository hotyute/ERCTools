<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;

/** Shared definitions for Site Settings, rota editors and server validation. */
final class RotaTextSizes
{
    public const LOWEST = 6;
    public const HIGHEST = 72;
    public const FITTED_MINIMUM_DEFAULT = 8;
    public const FITTED_MINIMUM_LOWEST = 1;
    public const CONTROLS = [
        'shift' => ['label' => 'Shift codes', 'min' => 6, 'max' => 32, 'default' => null],
        'cell' => ['label' => 'Cell notes', 'min' => 12, 'max' => 32, 'default' => 14],
        'day' => ['label' => 'Day details', 'min' => 12, 'max' => 24, 'default' => 13],
    ];

    public static function settingsDefaults(): array
    {
        $defaults = ['rota_custom_text_min_px' => (string) self::FITTED_MINIMUM_DEFAULT];
        foreach (self::CONTROLS as $kind => $control) {
            foreach (['min', 'max'] as $bound) {
                $defaults["rota_text_{$kind}_{$bound}"] = (string) $control[$bound];
            }
        }
        return $defaults;
    }

    public static function fromSettings(array $settings): array
    {
        $limits = [];
        foreach (self::CONTROLS as $kind => $control) {
            $limits[$kind] = [
                'min' => $settings["rota_text_{$kind}_min"] ?? $control['min'],
                'max' => $settings["rota_text_{$kind}_max"] ?? $control['max'],
            ];
        }
        return self::normalise($limits);
    }

    public static function normaliseFittedMinimum(mixed $value = self::FITTED_MINIMUM_DEFAULT): int
    {
        $size = filter_var($value, FILTER_VALIDATE_INT);
        return $size !== false && $size >= self::FITTED_MINIMUM_LOWEST && $size <= self::HIGHEST
            ? $size : self::FITTED_MINIMUM_DEFAULT;
    }

    public static function normalise(array $limits = []): array
    {
        $normalised = [];
        foreach (self::CONTROLS as $kind => $control) {
            $minimum = filter_var($limits[$kind]['min'] ?? $control['min'], FILTER_VALIDATE_INT);
            $maximum = filter_var($limits[$kind]['max'] ?? $control['max'], FILTER_VALIDATE_INT);
            if ($minimum === false || $maximum === false || $minimum < self::LOWEST
                || $maximum > self::HIGHEST || $minimum > $maximum) {
                $minimum = $control['min'];
                $maximum = $control['max'];
            }
            $normalised[$kind] = [
                'min' => $minimum,
                'max' => $maximum,
                'default' => $control['default'] === null ? null : max($minimum, min($maximum, $control['default'])),
            ];
        }
        return $normalised;
    }

    public static function validate(mixed $value, string $kind, array $limits, ?int $existing = null): ?int
    {
        if ($value === null || $value === '') return null;
        $size = filter_var($value, FILTER_VALIDATE_INT);
        $range = $limits[$kind];
        if ($size !== false && (($size >= $range['min'] && $size <= $range['max']) || $size === $existing)) {
            return $size;
        }
        $label = self::CONTROLS[$kind]['label'];
        throw new InvalidArgumentException("Choose a size for $label between {$range['min']}px and {$range['max']}px, or use the default.");
    }
}
