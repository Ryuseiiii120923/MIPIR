<?php

namespace App\Inspection\Services\Dimensions;

use App\Inspection\Repositories\Contracts\DimensionMasterRepositoryInterface;

class DimensionsService
{

    /** Empty when the type is missing, or a value that type needs is blank. */
    public function isSpecificationEmpty(array $row): bool
    {
        $filled = fn(string $key): bool => trim((string) ($row[$key] ?? '')) !== '';

        return match ($row['specType'] ?? null) {
            'max', 'min' => !$filled('specNominal'),
            'tolerance' => !$filled('specNominal') || !$filled('specTolerance'),
            'tolerance_diff' => !$filled('specNominal') || !$filled('specUpper') || !$filled('specLower'),
            default => true,
        };
    }


    public function requiredFieldErrors(array $row): array
    {
        if (array_key_exists('revealed', $row) && !$row['revealed']) {
            return [];
        }

        if (!array_key_exists('revealed', $row) && empty($row['measurements'])) {
            return [];
        }

        $item = trim((string) ($row['item'] ?? ''));
        $label = $item !== '' ? $item : 'Dimension';
        $errors = [];

        $hasSpecificationText = trim((string) ($row['specification'] ?? '')) !== '';

        if (!$hasSpecificationText && $this->isSpecificationEmpty($row)) {
            $errors['specification'] = "{$label}: specification is empty. Please inform Staff or GL to update the Dimension Master.";
        }

        // if (
        //     in_array(mb_strtolower($item), self::CL_REQUIRED_ITEMS, true)
        //     && trim((string) ($row['CL'] ?? '')) === ''
        // ) {
        //     $errors['CL'] = "{$label}: control limit is required.";
        // }

        return $errors;
    }


    /** Flat list of messages across many rows. */
    public function missingRequiredFields(array $rows): array
    {
        return collect($rows)
            ->flatMap(fn(array $row) => array_values($this->requiredFieldErrors($row)))
            ->all();
    }
    public function __construct(
        private DimensionMasterRepositoryInterface $repo
    ) {}

    public function displaySpecification(string $partNo, string $dimensionName): array
    {
        return [
            'specification' => $this->repo->getMasterSpecification($partNo, $dimensionName),
        ];
    }



    /**
     * Derive a row's specType/specNominal/specTolerance/specUpper/specLower
     * fields from a DimensionMaster record. Returns null if no master match.
     */
    public function resolveSpecFromMaster(?array $master): ?array
    {
        if ($master === null) {
            return null;
        }

        $nominal = (float) $master['Specification'];
        $upper = (float) $master['UpperLimit'];
        $lower = (float) $master['LowerLimit'];
        $device = $master['Device'];

        $isZero = fn(float $v): bool => abs($v) < 1e-9;

        if ($isZero($lower) && !$isZero($upper)) {
            return [
                'specType' => 'max',
                'specNominal' => (string) $nominal,
                'specTolerance' => '',
                'specUpper' => (string) $upper,
                'specLower' => '',
                'device' => $device,
            ];
        }

        if ($isZero($upper) && !$isZero($lower)) {
            return [
                'specType' => 'min',
                'specNominal' => (string) $nominal,
                'specTolerance' => '',
                'specUpper' => '',
                'specLower' => (string) $lower,
                'device' => $device,
            ];
        }

        if ($upper != $lower) {
            return [
                'specType' => 'tolerance_diff',
                'specNominal' => (string) $nominal,
                'specTolerance' => '',
                'specUpper' => (string) $upper,
                'specLower' => (string) $lower,
                'device' => $device,
            ];
        }

        return [
            'specType' => 'tolerance',
            'specNominal' => (string) $nominal,
            'specTolerance' => (string) round($upper, 4),
            'specUpper' => '',
            'specLower' => '',
            'device' => $device,
        ];
    }

    public function computeLimits(array $row): ?array
    {
        $type = $row['specType'] ?? null;
        $nominal = is_numeric($row['specNominal'] ?? null) ? (float) $row['specNominal'] : null;

        if ($type === null || $type === '' || $nominal === null) {
            return null;
        }

        return match ($type) {
            'max' => $this->maxLimits($row, $nominal),
            'min' => $this->minLimits($row, $nominal),
            'tolerance' => $this->toleranceLimits($row, $nominal),
            'tolerance_diff' => $this->toleranceDiffLimits($row, $nominal),
            default => null,
        };
    }

    private function maxLimits(array $row, float $nominal): array
    {
        $max = is_numeric($row['specUpper'] ?? null) ? (float) $row['specUpper'] : $nominal;

        return [
            'upperLimit' => $max,
            'lowerLimit' => 0.000,
            'judgingUpperLimit' => $max,
            'judgingLowerLimit' => 0.000,
        ];
    }

    private function minLimits(array $row, float $nominal): array
    {
        $min = is_numeric($row['specLower'] ?? null) ? (float) $row['specLower'] : $nominal;

        return [
            'upperLimit' => 0.000,
            'lowerLimit' => $min,
            'judgingUpperLimit' => 0.000,
            'judgingLowerLimit' => $min,
        ];
    }

    private function toleranceLimits(array $row, float $nominal): ?array
    {
        $tolerance = is_numeric($row['specTolerance'] ?? null) ? (float) $row['specTolerance'] : null;

        if ($tolerance === null) {
            return null;
        }

        return [
            'upperLimit' => $tolerance,
            'lowerLimit' => $tolerance,
            'judgingUpperLimit' => $nominal + $tolerance,
            'judgingLowerLimit' => $nominal - $tolerance,
        ];
    }

    private function toleranceDiffLimits(array $row, float $nominal): ?array
    {
        $upper = is_numeric($row['specUpper'] ?? null) ? (float) $row['specUpper'] : null;
        $lower = is_numeric($row['specLower'] ?? null) ? (float) $row['specLower'] : null;

        if ($upper === null || $lower === null) {
            return null;
        }

        return [
            'upperLimit' => $upper,
            'lowerLimit' => $lower,
            'judgingUpperLimit' => $nominal + abs($upper),
            'judgingLowerLimit' => $nominal - abs($lower),
        ];
    }
    public function judgeRow(array $row, ?array $limits): string
    {
        if ($limits === null) {
            return '-';
        }

        $measurements = $row['measurements'] ?? [];
        $filled = array_filter($measurements, fn($v) => $v !== null && trim((string) $v) !== '');

        if (count($filled) === 0) {
            return '-';
        }
        $cl = $row['CL'] ?? null;
        $hasCL = is_numeric($cl);

        foreach ($filled as $val) {
            if (!is_numeric($val)) {
                continue;
            }

            $ok = match ($row['specType']) {
                'max' => (float) $val <= $limits['judgingUpperLimit'],
                'min' => (float) $val >= $limits['judgingLowerLimit'],
                'tolerance' => (float) $val >= $limits['judgingLowerLimit'] && (float) $val <= $limits['judgingUpperLimit'],
                'tolerance_diff' => (float) $val >= $limits['judgingLowerLimit'] && (float) $val <= $limits['judgingUpperLimit'],
                default => true,
            };

            $okCL = !$hasCL || match ($row['specType']) {
                'max' => (float) $val <= (float) $cl,
                'min' => (float) $val >= (float) $cl,
                default => true,
            };

            if (!$ok || !$okCL) {
                return 'X';
            }
        }

        return 'O';
    }

    public function persistSpecification(string $partNo, string $item, array $row): bool
    {
        $item = trim($item);
        $device = $row['device'];
        if ($item === '' || trim($partNo) === '') {
            return false;
        }

        $limits = $this->computeLimits($row);

        if ($limits === null) {
            return false;
        }

        $this->repo->updateOrCreateSpecification(
            $partNo,
            $item,
            $device,
            number_format((float) $row['specNominal'], 3, '.', ''),
            number_format((float) $limits['upperLimit'], 3, '.', ''),
            number_format((float) $limits['lowerLimit'], 3, '.', '')
        );

        return true;
    }

    public function formatSpecification(array $row): string
    {
        $limits = $this->computeLimits($row);

        if ($limits === null) {
            return '';
        }

        $nominal = $this->trimNumber((float) $row['specNominal']);

        return match ($row['specType']) {
            'max' => "{$nominal} MAX " . $this->trimNumber($limits['judgingUpperLimit']),
            'min' => "{$nominal} MIN " . $this->trimNumber($limits['judgingLowerLimit']),
            'tolerance' => "{$nominal} ± " . $this->trimNumber((float) $row['specTolerance']),
            'tolerance_diff' => "{$nominal} ("
                . $this->trimNumber($limits['judgingLowerLimit'])
                . ' ~ '
                . $this->trimNumber($limits['judgingUpperLimit'])
                . ')',
            default => '',
        };
    }

    private function trimNumber(float $value, int $decimals = 3): string
    {
        return number_format((float) $value, $decimals, '.', '');
    }

    public function judgeXBar(array $measurements, array $limits): array
    {
        $num = fn($v) => is_numeric($v) ? round((float) $v, 4) : null;

        $result = ['judgeXCL' => null, 'judgeRSL' => null, 'judgeRCL' => null];

        $sets = collect(array_chunk(array_values($measurements), 5))
            ->map(fn($chunk) => array_map($num, $chunk))
            ->filter(fn($set) => count($set) === 5 && !in_array(null, $set, true))
            ->values();

        if ($sets->isEmpty()) {
            return $result;
        }

        $means = $sets->map(fn($s) => round(array_sum($s) / 5, 4));
        $ranges = $sets->map(fn($s) => round(max($s) - min($s), 4));

        $judge = function ($values, ?float $low, ?float $high): ?string {
            if ($low === null && $high === null) {
                return null;
            }

            return $values->every(fn($v) => ($low === null || $v >= $low) && ($high === null || $v <= $high))
                ? 'O'
                : 'X';
        };

        $result['judgeXCL'] = $judge($means, $num($limits['LCLx'] ?? null), $num($limits['UCLx'] ?? null));
        $result['judgeRSL'] = $judge($ranges, $num($limits['LSLr'] ?? null), $num($limits['USLr'] ?? null));
        $result['judgeRCL'] = $judge($ranges, $num($limits['LCLr'] ?? null), $num($limits['UCLr'] ?? null));

        return $result;
    }

    public function normalizeMeasurement(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }

        $s = trim($value);

        return preg_match('/^([+-]?)\.(\d+)$/', $s, $m)
            ? $m[1] . '0.' . $m[2]
            : $s;
    }

    public function normalizeRows(array $rows): array
    {
        $rows = array_values($rows);

        foreach ($rows as $i => $row) {
            foreach (['measurements', 'measurements_y'] as $key) {
                if (isset($row[$key]) && is_array($row[$key])) {
                    $rows[$i][$key] = array_values(
                        array_map(fn($v) => $this->normalizeMeasurement($v), $row[$key])
                    );
                }
            }

            $rows[$i] += [
                'item'          => '',
                'editable'      => true,
                'forXBar'       => false,
                'specification' => '',
                'CL'            => '',
                'judge'         => '',
                'measurements'  => [],
                'specType'      => null,
                'specNominal'   => '',
                'specTolerance' => '',
                'specUpper'     => '',
                'specLower'     => '',
                'device'        => '',
            ];
        }

        return $rows;
    }
}
