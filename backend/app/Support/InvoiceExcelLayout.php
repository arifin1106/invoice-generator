<?php

namespace App\Support;

class InvoiceExcelLayout
{
    public const LEVELS = ['P1', 'P2', 'K1', 'K2', 'Primary'];

    public const PRESCHOOL_LEVELS = ['P1', 'P2', 'K1', 'K2'];

    public const DEFAULT_TERMS = [
        'P1' => 4,
        'P2' => 6,
        'K1' => 4,
        'K2' => 8,
        'Primary' => 5,
    ];

    public const DEFAULT_SPP_TERMS = 2;

    public const IMPORT_MODES = ['create', 'replace_all', 'replace_items', 'payment_only'];

    public const STATUS_LABELS = [
        'paid' => 'Lunas',
        'partial' => 'Sebagian',
        'unpaid' => 'Belum Lunas',
    ];

    public static function normalizeLevel(?string $level): ?string
    {
        $level = trim((string) $level);

        if ($level === '') {
            return null;
        }

        foreach (self::LEVELS as $validLevel) {
            if (strcasecmp($level, $validLevel) === 0) {
                return $validLevel;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    public static function levelsFromRequest(?string $studentLevel): array
    {
        if (! $studentLevel) {
            return self::LEVELS;
        }

        $requested = array_map(
            fn (string $level) => self::normalizeLevel($level),
            explode(',', $studentLevel)
        );

        $requested = array_values(array_filter($requested));

        if ($requested === []) {
            return self::LEVELS;
        }

        return array_values(array_filter(
            self::LEVELS,
            fn (string $level) => in_array($level, $requested, true)
        ));
    }

    public static function defaultTerms(string $level): int
    {
        return self::DEFAULT_TERMS[$level] ?? 3;
    }

    /**
     * Excel examples store percentages as fractions (0.3 = 30%).
     * Some sheets use percentage points (30 = 30%).
     */
    public static function normalizePercent(float $value): float
    {
        if ($value <= 0) {
            return 0.0;
        }

        return $value <= 1 ? $value * 100 : $value;
    }

    public static function discountFraction(float $discount, float $amount): float
    {
        if ($amount <= 0) {
            return 0.0;
        }

        return min(1, max(0, $discount / $amount));
    }

    public static function statusLabel(?string $status): string
    {
        if ($status === null) {
            return 'Belum Lunas';
        }

        return self::STATUS_LABELS[$status] ?? 'Belum Lunas';
    }

    public static function itemStatusLabel(float $finalAmount, float $paidAmount): string
    {
        if ($finalAmount <= 0 || $paidAmount >= $finalAmount) {
            return 'Lunas';
        }

        if ($paidAmount <= 0) {
            return 'Belum Lunas';
        }

        return 'Sebagian';
    }

    public static function sppDescription(string $label, ?string $invoiceDate = null): string
    {
        $label = trim(preg_replace('/\s+/', ' ', $label) ?? $label);

        if (stripos($label, 'SPP') !== 0) {
            $label = 'SPP '.$label;
        }

        if (preg_match('/\b(19|20)\d{2}\b/', $label)) {
            return $label;
        }

        if ($invoiceDate && strcasecmp($label, 'SPP') !== 0) {
            $label .= ' '.substr($invoiceDate, 0, 4);
        }

        return $label;
    }
}
