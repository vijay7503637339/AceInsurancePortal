<?php
declare(strict_types=1);

namespace AcePortal;

/**
 * Resolves the effective status for each of the four customer-facing coverages.
 * Active, Cancelled and Pending are admin-managed. Expired is derived from the
 * coverage's own end date so it changes automatically without a scheduled job.
 */
final class PolicyCoverageStatus
{
    public const COVERAGE_TYPES = [
        'commercial_general_liability',
        'automobile_liability',
        'physical_damage',
        'motor_truck_cargo',
    ];

    public const MANUAL_STATUSES = ['active', 'cancelled', 'pending'];
    public const FILTER_STATUSES = ['active', 'cancelled', 'pending', 'expired'];

    private const LABELS = [
        'commercial_general_liability' => 'Commercial General Liability',
        'automobile_liability' => 'Automobile Liability',
        'physical_damage' => 'Physical Damage',
        'motor_truck_cargo' => 'Motor Truck Cargo',
    ];

    private const SHORT_LABELS = [
        'commercial_general_liability' => 'General Liability',
        'automobile_liability' => 'Auto Liability',
        'physical_damage' => 'Physical Damage',
        'motor_truck_cargo' => 'Motor Truck Cargo',
    ];

    public static function manualStatus(mixed $status): string
    {
        $value = strtolower(trim((string)($status ?? '')));
        return in_array($value, self::MANUAL_STATUSES, true) ? $value : 'active';
    }

    public static function effectiveStatus(
        mixed $manualStatus,
        mixed $expirationDate,
        ?string $today = null
    ): string {
        $endDate = self::validDate($expirationDate);
        $currentDate = self::validDate(
            $today ?? (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d')
        ) ?? (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');

        // The coverage remains in force through its end date and expires the next day.
        if ($endDate !== null && $endDate < $currentDate) {
            return 'expired';
        }

        return self::manualStatus($manualStatus);
    }

    public static function forCoverage(
        array $coverageData,
        string $coverageType,
        mixed $parentExpirationDate = null,
        ?string $today = null
    ): string {
        $details = is_array($coverageData[$coverageType] ?? null)
            ? $coverageData[$coverageType]
            : [];

        $expirationDate = trim((string)($details['expiration_date'] ?? ''));
        // Auto Liability's original dates are stored in the parent policy columns.
        if ($expirationDate === '' && $coverageType === 'automobile_liability') {
            $expirationDate = trim((string)($parentExpirationDate ?? ''));
        }

        return self::effectiveStatus(
            $details['status'] ?? 'active',
            $expirationDate,
            $today
        );
    }

    /**
     * Return only the selected customer-facing coverage statuses for a policy.
     *
     * @return array<string, string> Coverage key => effective status
     */
    public static function forPolicy(array $policy, ?string $today = null): array
    {
        $coverageData = $policy['coverage_data'] ?? [];
        if (is_string($coverageData)) {
            $decoded = json_decode($coverageData, true);
            $coverageData = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($coverageData)) {
            $coverageData = [];
        }

        $selectedTypes = is_array($coverageData['insurance_types'] ?? null)
            ? array_values(array_unique(array_map('strval', $coverageData['insurance_types'])))
            : [];

        $statuses = [];
        foreach (self::COVERAGE_TYPES as $coverageType) {
            if (!in_array($coverageType, $selectedTypes, true)) {
                continue;
            }

            $statuses[$coverageType] = self::forCoverage(
                $coverageData,
                $coverageType,
                $policy['expiration_date'] ?? null,
                $today
            );
        }

        return $statuses;
    }

    public static function label(string $coverageType): string
    {
        return self::LABELS[$coverageType] ?? ucwords(str_replace('_', ' ', $coverageType));
    }

    public static function shortLabel(string $coverageType): string
    {
        return self::SHORT_LABELS[$coverageType] ?? self::label($coverageType);
    }

    public static function cssClass(string $status): string
    {
        $normalized = in_array($status, self::FILTER_STATUSES, true) ? $status : 'active';
        return 'is-' . $normalized;
    }

    private static function validDate(mixed $value): ?string
    {
        $value = trim((string)($value ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date && $date->format('Y-m-d') === $value ? $value : null;
    }
}
