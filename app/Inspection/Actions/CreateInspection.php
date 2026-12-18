<?php

namespace App\Inspection\Actions;

use App\Auth\Services\CurrentActor;
use App\Domain\XBar\Repositories\XBarRepository;
use App\Inspection\Events\XBarCycleFull;
use App\Inspection\Models\ChckTRemarks;
use App\Inspection\Models\CheckTime;
use App\Inspection\Models\Defect;
use App\Inspection\Models\EncodingDuration;
use App\Inspection\Models\MIPIRDimensionMeasure;
use App\Inspection\Models\MIPIRInspectionRecord;
use App\Inspection\Models\SmallDefect;
use App\Inspection\Repositories\MIPIRInspectionReporsitory;
use App\Inspection\Services\EncodingDurationRecorder;
use App\Inspection\Services\Excel\InsertTightenedDefects;
use App\Inspection\Services\Excel\MipirRecordRefresher;
use App\Inspection\Services\Excel\TightenedFlashRefresher;
use App\Inspection\Services\Excel\TightenedGapOffsetRefresher;
use App\Inspection\Services\Excel\XBarRecordRefresher;
use App\Inspection\Services\Saving\CreateInspectionService;
use App\Inspection\Services\XBarCycleTracker;
use App\Inspection\Support\PartNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class CreateInspection
{
    private const SMALL_DEFECT_MARKER = '[Small Defects]';

    public function execute(int $ppf, array $draft, bool $recordDuration = true): array
    {
        $ppfLookUp = $draft['ppfLookup'] ?? null;
        $checkTimes = $draft['check-time']['check-time'] ?? [];
        $dateEncodeCheck = $draft['check-time']['date-encode'] ?? [];
        $startTimeByTime = $draft['check-time']['start-time'] ?? [];
        $endTimeByTime = $draft['check-time']['end-time'] ?? [];
        $touchedCheckTimes = $draft['check-time']['touched'] ?? $checkTimes;
        $defects = $draft['defects']['defects'] ?? [];
        $smallDefects = $draft['defects']['smallDefects'] ?? [];
        $modeByTime = $draft['defects']['mode'] ?? [];
        $shotsByTime = $draft['defects']['shots'] ?? [];
        $ngpercent = $draft['defects']['ngPercent'] ?? null;
        $defectJudge = $draft['defects']['judgement'] ?? null;
        $dimensions = $draft['dimensions'] ?? [];
        $remarks = $draft['remarks'] ?? [];
        $deletedCheckTimes = $draft['check-time']['deleted'] ?? [];
        $dateJudge = $draft['judgement']['dateOfJudge'] ?? null;
        $inspectorNo = app(CurrentActor::class)->inspectorNo() ?? null;
        $xbarJobs = [];
        $fullCycles = [];
        $defectBatches = [];
        $composedRemarks = [];
        foreach ($checkTimes as $time) {
            $defectBatches[$time] = $this->defectBatchesFor($time, $defects, $smallDefects, $modeByTime, $shotsByTime);
            $composedRemarks[$time] = $this->composeRemarks($remarks[$time] ?? '', $defectBatches[$time]);
        }

        if (empty($ppfLookUp['productionLotNo']) || empty($ppfLookUp['machineNo'])) {
            throw new \InvalidArgumentException('Process details are required to create an inspection.');
        }

        if (empty($checkTimes)) {
            throw new \InvalidArgumentException('At least one check time is required to create an inspection.');
        }

        if (empty($checkTimes)) {
            throw new \InvalidArgumentException('At least one check time is required to create an inspection.');
        }

        $this->assertMeasurementsAreSane($dimensions, $touchedCheckTimes);


        DB::transaction(function () use ($composedRemarks, $dateEncodeCheck, $defectBatches, $defectJudge, $inspectorNo, $ngpercent, $ppf, $ppfLookUp, $touchedCheckTimes, $dimensions, $dateJudge, $remarks, &$xbarJobs, &$fullCycles) {
            $plant    = app(CurrentActor::class)->plant();
            $groupKey = XBarCycleTracker::groupKey((string) ($ppfLookUp['partNo'] ?? ''), $ppfLookUp['moldNo'] ?? null);
            foreach ($touchedCheckTimes as $checkTime) {
                $isExistingCheckTime = MIPIRInspectionRecord::where('PPFNo', $ppf)
                    ->where('Checktime', $checkTime)
                    ->exists();
                $existingTransactionByKey = MIPIRDimensionMeasure::where('PPFNo', $ppf)
                    ->where('Checktime', $checkTime)
                    ->get(['DimItem', 'RowNo', 'Set', 'xbarTransaction'])
                    ->mapWithKeys(fn($m) => ["{$m->DimItem}|{$m->RowNo}|{$m->Set}" => $m->xbarTransaction])
                    ->all();
                $existingDefect = Defect::where('PPFNo', $ppf)
                    ->where('Checktime', $checkTime)
                    ->first(['Judgement', 'NGPercent']);

                $judgementForTime = $defectJudge[$checkTime]
                    ?? ($existingDefect ? ($existingDefect->Judgement ? 'X' : 'O') : null);

                $ngPercentForTime = $ngpercent[$checkTime]
                    ?? $existingDefect?->NGPercent
                    ?? 0;

                $draftItems = collect($dimensions[$checkTime] ?? [])->pluck('item')->filter()->all();
                $keepGapOffset = ! in_array('Gap-Offset', $draftItems, true);

                MIPIRDimensionMeasure::where('PPFNo', $ppf)
                    ->where('Checktime', $checkTime)
                    ->when($keepGapOffset, fn($q) => $q->where('DimItem', 'not like', 'Gap-Offset%'))
                    ->delete();
                Defect::where('PPFNo', $ppf)->where('Checktime', $checkTime)->delete();
                ChckTRemarks::where('PPFNo', $ppf)->where('CheckTime', $checkTime)->delete();
                SmallDefect::where('PPFNo', $ppf)->where('Checktime', $checkTime)->delete();
                CheckTime::where('PPFNo', $ppf)->where('Checktime', $checkTime)->delete();
                MIPIRInspectionRecord::where('PPFNo', $ppf)->where('Checktime', $checkTime)->delete();

                app(CreateInspectionService::class)->createInspectionRecord([
                    'PPFNo' => $ppf,
                    'PartNo' => $ppfLookUp['partNo'] ?? null,
                    'MDNo' => $ppfLookUp['moldNo'] ?? null,
                    'NoofCavity' => $ppfLookUp['noOfCavity'] ?? null,
                    'NQR' => $ppfLookUp['nqr'] ?? null,
                    'ProdLotNo' => $ppfLookUp['productionLotNo'],
                    'MachineNo' => $ppfLookUp['machineNo'],
                    'Checktime' => $checkTime ?? null,
                    'DateJudge' => $dateJudge ?? now(),
                    'InspectBy' => app(CurrentActor::class)->id() ?? null,
                    'Year' => now()->year,
                    'MoldingOperator' => $ppfLookUp['moldOperator'] ?? null
                ]);

                app(CreateInspectionService::class)->saveCheckTime([
                    'PPFNo' => $ppf,
                    'PartNo' => $ppfLookUp['partNo'] ?? null,
                    'Checktime' => $checkTime,
                    'DateEncode' => $dateEncodeCheck[$checkTime] ?? now(),
                    'MachineNo' => $ppfLookUp['machineNo'] ?? null
                ]);

                app(CreateInspectionService::class)->saveRemarksByTime([
                    'PPFNo' => $ppf,
                    'PartNo' => $ppfLookUp['partNo'] ?? null,
                    'MachineNo' => $ppfLookUp['machineNo'],
                    'CheckTime' => $checkTime ?? null,
                    'ProdLotNo' => $ppfLookUp['productionLotNo'],
                    'Remarks' => $composedRemarks[$checkTime] ?? '',
                ]);

                Log::debug('defect block', [
                    'ppf'     => $ppf,
                    'time'    => $checkTime,
                    'mode'    => $draft['defects']['mode'][$checkTime] ?? 'normal',
                    'batches' => $defectBatches[$checkTime] ?? 'MISSING',
                ]);

                foreach ($defectBatches[$checkTime] ?? [] as $batch) {
                    $defectRows = $batch['defects'];
                    if ($batch['shot'] !== null && $defectRows === []) {
                        $defectRows = [['type' => null, 'qty' => 0]];
                    }



                    foreach ($defectRows as $defect) {
                        app(CreateInspectionService::class)->createDefect([
                            'PPFNo' => $ppf,
                            'PartNo' => $ppfLookUp['partNo'] ?? null,
                            'MDNo' => $ppfLookUp['moldNo'] ?? null,
                            'ProdLotNo' => $ppfLookUp['productionLotNo'],
                            'MachineNo' => $ppfLookUp['machineNo'],
                            'Checktime' => $checkTime,
                            'Shot' => $batch['shot'],
                            'Defect' => $defect['type'] ?? null,
                            'Qty' => $defect['qty'] ?? 0,
                            'Judgement' => $judgementForTime === 'X' ? 1 : 0,
                            'NGPercent' => $ngPercentForTime,
                        ]);

                        $smallRows = $defect['type'] !== null
                            ? ($batch['smallDefects'][$defect['type']] ?? [])
                            : [];

                        foreach ($smallRows as $small) {
                            app(MIPIRInspectionReporsitory::class)->createSmall([
                                'PPFNo' => $ppf,
                                'Checktime' => $checkTime,
                                'shot' => $batch['shot'],
                                'largeDefect' => $defect['type'],
                                'smallDefect' => $small['type'],
                                'qty' => $small['qty']
                            ]);
                        }
                    }
                }

                $rowsForThisTime = $dimensions[$checkTime] ?? [];
                foreach ($rowsForThisTime as $row) {

                    $measurements = $row['measurements'] ?? [];
                    $mode = $row['mode'] ?? null;
                    $judge = ($row['judge'] ?? null) === 'O' ? 0 : 1;
                    $itemName = trim((string) ($row['item'] ?? '')) ?: null;
                    $forXBar = $row['forXBar'] ?? false;
                    $controlLimit = $row['CL'] ?? "";
                    $isXBarTracked = ! in_array($itemName, ['Flash Thickness', 'Gap-Offset'], true);
                    $rowNo = $row['rowNo'] ?? null;

                    $setsCount = (int) ceil(count($measurements) / 5);

                    for ($s = 0; $s < $setsCount; $s++) {
                        $chunk = array_slice($measurements, $s * 5, 5);
                        $set   = $s + 1;
                        $transactionId = null;
                        $xbarResult = null;

                        if ($isExistingCheckTime) {
                            $transactionId = $existingTransactionByKey["{$itemName}|{$rowNo}|{$set}"]
                                ?? $existingTransactionByKey["{$itemName}||{$set}"]
                                ?? null;
                        } elseif ($isXBarTracked && $itemName && $forXBar) {
                            $xbarResult = app(XBarCycleTracker::class)->recordSubgroup(
                                $plant,
                                $itemName,
                                $groupKey,
                                $dateEncodeCheck[$checkTime] ?? now()->toDateTimeString()
                            );
                            $transactionId = $xbarResult['transactionId'];
                        }

                        app(CreateInspectionService::class)->createDimensionMeasure([
                            'PPFNo'      => $ppf,
                            'MDNo'       => $ppfLookUp['moldNo'] ?? null,
                            'PartNo'     => $ppfLookUp['partNo'] ?? null,
                            'ProdLotNo'  => $ppfLookUp['productionLotNo'],
                            'MachineNo'  => $ppfLookUp['machineNo'],
                            'Checktime'  => $checkTime,
                            'Mode'       => $mode,
                            'Set'        => $s + 1,
                            'Specs'      => $row['specification'] ?? null,
                            'DimItem'    => $itemName,
                            'Judge'      => $judge,
                            'CL' => $controlLimit,
                            'forXBar'    => $forXBar,
                            'xbarTransaction' => $transactionId,
                            '1' => number_format((float) ($chunk[0] ?? 0), 4, '.', ''),
                            '2' => number_format((float) ($chunk[1] ?? 0), 4, '.', ''),
                            '3' => number_format((float) ($chunk[2] ?? 0), 4, '.', ''),
                            '4' => number_format((float) ($chunk[3] ?? 0), 4, '.', ''),
                            '5' => number_format((float) ($chunk[4] ?? 0), 4, '.', ''),
                            'InspectedBy' => $inspectorNo,
                            'RowNo' => $rowNo,
                        ]);

                        if ($isXBarTracked && $itemName && $forXBar && $transactionId) {
                            if ($xbarResult !== null && $xbarResult['shouldGenerate']) {
                                app(XBarCycleTracker::class)->closeCycle(
                                    $plant,
                                    $itemName,
                                    $groupKey,
                                    $xbarResult['cycleStart'],
                                    $xbarResult['cycleEnd'],
                                    $transactionId
                                );

                                $fullCycles[$transactionId] = [
                                    'plant'         => $plant,
                                    'dimension'     => $itemName,
                                    'transactionId' => $transactionId,
                                    'cycleStart'    => $xbarResult['cycleStart'],
                                    'cycleEnd'      => $xbarResult['cycleEnd'],
                                ];
                            }

                            $xbarJobs["{$itemName}|{$transactionId}"] = [
                                'dimension'     => $itemName,
                                'transactionId' => $transactionId,
                            ];
                        }
                    }

                    if (isset($row['measurements_y'])) {
                        $yMeasurements = $row['measurements_y'];
                        $ySetsCount = (int) ceil(count($yMeasurements) / 5);

                        for ($s = 0; $s < $ySetsCount; $s++) {
                            $yChunk = array_slice($yMeasurements, $s * 5, 5);

                            app(CreateInspectionService::class)->createDimensionMeasure([
                                'PPFNo'      => $ppf,
                                'MDNo'       => $ppfLookUp['moldNo'] ?? null,
                                'PartNo'     => $ppfLookUp['partNo'] ?? null,
                                'ProdLotNo'  => $ppfLookUp['productionLotNo'],
                                'MachineNo'  => $ppfLookUp['machineNo'],
                                'Checktime'  => $checkTime,
                                'Mode'       => $mode,
                                'Set'        => $s + 1,
                                'Specs'      => $row['specification'] ?? null,
                                'DimItem'    => ($row['item'] ?? '') . ' (Y)',
                                'Judge'      => $judge,
                                'CL' => $controlLimit,
                                '1' => number_format((float) ($yChunk[0] ?? 0), 4, '.', ''),
                                '2' => number_format((float) ($yChunk[1] ?? 0), 4, '.', ''),
                                '3' => number_format((float) ($yChunk[2] ?? 0), 4, '.', ''),
                                '4' => number_format((float) ($yChunk[3] ?? 0), 4, '.', ''),
                                '5' => number_format((float) ($yChunk[4] ?? 0), 4, '.', ''),
                                'InspectedBy' => $inspectorNo,
                                'RowNo'       => $rowNo,
                            ]);
                        }
                    }
                }
            }
        });

        DB::transaction(function () use ($ppf, $deletedCheckTimes, $ppfLookUp) {
            $plant    = app(CurrentActor::class)->plant();
            $groupKey = XBarCycleTracker::groupKey((string) ($ppfLookUp['partNo'] ?? ''), $ppfLookUp['moldNo'] ?? null);

            foreach ($deletedCheckTimes as $deleted) {
                $checkTime = $deleted['time'];
                $rows = $deleted['dimensions'] ?? [];

                MIPIRDimensionMeasure::where('PPFNo', $ppf)->where('Checktime', $checkTime)->delete();
                Defect::where('PPFNo', $ppf)->where('Checktime', $checkTime)->delete();
                ChckTRemarks::where('PPFNo', $ppf)->where('CheckTime', $checkTime)->delete();
                SmallDefect::where('PPFNo', $ppf)->where('Checktime', $checkTime)->delete();
                CheckTime::where('PPFNo', $ppf)->where('Checktime', $checkTime)->delete();
                MIPIRInspectionRecord::where('PPFNo', $ppf)->where('Checktime', $checkTime)->delete();
                EncodingDuration::where('PPFNo', $ppf)->where('Checktime', $checkTime)->delete();

                if ($plant === null) {
                    continue;
                }

                foreach ($rows as $row) {
                    $itemName = $row['item'] ?? null;
                    $forXBar = $row['forXBar'] ?? false;
                    $isXBarTracked = ! in_array($itemName, ['Flash Thickness', 'Gap-Offset'], true);

                    if (! $isXBarTracked || ! $forXBar || ! $itemName) {
                        continue;
                    }

                    $setsCount = (int) ceil(count($row['measurements'] ?? []) / 5);

                    for ($s = 0; $s < $setsCount; $s++) {
                        app(XBarCycleTracker::class)->reverseSubgroup($plant, $itemName, $groupKey);
                    }
                }
            }
        });
        $this->refreshTightenedExcels($ppf, $touchedCheckTimes, $dimensions, $deletedCheckTimes);
        $this->refreshTightenedDefectsExcel($ppf, $ppfLookUp, $inspectorNo, $checkTimes, $modeByTime, $shotsByTime);
        app(MipirRecordRefresher::class)->refresh($ppf);
        if ($xbarJobs !== []) {
            app(XBarRecordRefresher::class)->refresh(
                $ppf,
                app(CurrentActor::class)->plant(),
                null,
                array_values($xbarJobs)
            );
        }

        if ($recordDuration) {
            $recorder = app(EncodingDurationRecorder::class);

            foreach ($touchedCheckTimes as $checkTime) {
                $legacy = EncodingDuration::where('PPFNo', $ppf)
                    ->where('Checktime', $checkTime)
                    ->whereNull('RowNo')
                    ->first();

                $fallbackStart = $legacy->StartDatetime ?? ($startTimeByTime[$checkTime] ?? now()->toDateTimeString());
                $fallbackEnd   = $endTimeByTime[$checkTime] ?? now()->toDateTimeString();

                $keptRowNos = [];

                foreach ($dimensions[$checkTime] ?? [] as $row) {
                    $item  = trim((string) ($row['item'] ?? ''));
                    $rowNo = isset($row['rowNo']) ? (int) $row['rowNo'] : 0;

                    if ($item === '' || $rowNo < 1) {
                        continue;
                    }

                    $keptRowNos[] = $rowNo;

                    $recorder->record(
                        $ppf,
                        $checkTime,
                        $rowNo,
                        $item,
                        ['partNo' => $ppfLookUp['partNo'] ?? null, 'machineNo' => $ppfLookUp['machineNo'] ?? null],
                        $row['startedAt'] ?? $fallbackStart,
                        $row['endedAt'] ?? $fallbackEnd,
                    );
                }

                // Tanggalin ang lumang per-checktime row at ang rows ng tinanggal na dimensions.
                // Hindi ginagalaw ang RowNo = 0 (Gap-Offset).
                EncodingDuration::where('PPFNo', $ppf)
                    ->where('Checktime', $checkTime)
                    ->where(function ($q) use ($keptRowNos) {
                        $q->whereNull('RowNo')
                            ->orWhere(function ($w) use ($keptRowNos) {
                                $w->where('RowNo', '>', 0);
                                if (! empty($keptRowNos)) {
                                    $w->whereNotIn('RowNo', $keptRowNos);
                                }
                            });
                    })
                    ->delete();
            }
        } else {
            Log::info('EncodingDuration: skipped, recordDuration is false', ['PPFNo' => $ppf]);
        }

        foreach ($fullCycles as $cycle) {
            $partNumbers = MIPIRDimensionMeasure::where('xbarTransaction', $cycle['transactionId'])
                ->distinct()
                ->pluck('PartNo')
                ->map(fn($p) => trim((string) $p))
                ->filter()
                ->unique()
                ->values()
                ->all();

            if ($partNumbers === []) {
                $partNumbers = array_filter([trim((string) ($ppfLookUp['partNo'] ?? ''))]);
            }

            event(new XBarCycleFull(
                ppf: $ppf,
                plant: (string) $cycle['plant'],
                dimension: $cycle['dimension'],
                transactionId: (string) $cycle['transactionId'],
                partNumbers: $partNumbers,
                cycleStart: $cycle['cycleStart'],
                cycleEnd: $cycle['cycleEnd'],
            ));
        }

        return ['xbarFull' => array_values($fullCycles)];
    }

    private function refreshTightenedExcels(int $ppf, array $touchedCheckTimes, array $dimensions, array $deletedCheckTimes): void
    {
        $touches = function (string $item) use ($touchedCheckTimes, $dimensions, $deletedCheckTimes): bool {
            foreach ($touchedCheckTimes as $checkTime) {
                foreach ($dimensions[$checkTime] ?? [] as $row) {
                    if (($row['item'] ?? null) === $item) {
                        return true;
                    }
                }
            }

            foreach ($deletedCheckTimes as $deleted) {
                foreach ($deleted['dimensions'] ?? [] as $row) {
                    if (($row['item'] ?? null) === $item) {
                        return true;
                    }
                }
            }

            return false;
        };

        if ($touches('Flash Thickness')) {
            app(TightenedFlashRefresher::class)->refresh($ppf);
        }

        if ($touches('Gap-Offset')) {
            app(TightenedGapOffsetRefresher::class)->refresh($ppf);
        }
    }

    private function composeRemarks(string $remarks, array $batches): string
    {
        $base = trim(preg_replace(
            '/\s*' . preg_quote(self::SMALL_DEFECT_MARKER, '/') . '.*$/s',
            '',
            $remarks
        ));

        $parts = [];

        foreach ($batches as $batch) {
            $prefix = $batch['shot'] !== null ? "Shot {$batch['shot']} " : '';

            foreach ($batch['defects'] as $defect) {
                $large = $defect['type'] ?? null;

                if ($large === null) {
                    continue;
                }

                $smalls = collect($batch['smallDefects'][$large] ?? [])
                    ->filter(fn($s) => (float) ($s['qty'] ?? 0) > 0)
                    ->map(fn($s) => "{$s['type']} ({$s['qty']})")
                    ->values();

                if ($smalls->isNotEmpty()) {
                    $parts[] = "{$prefix}{$large}: " . $smalls->implode(', ');
                }
            }
        }

        if ($parts === []) {
            return $base;
        }

        return trim($base . ' ' . self::SMALL_DEFECT_MARKER . ' ' . implode('; ', $parts));
    }

    private function defectBatchesFor(
        string $checkTime,
        array $defects,
        array $smallDefects,
        array $modeByTime,
        array $shotsByTime
    ): array {
        if (($modeByTime[$checkTime] ?? 'normal') !== 'tightened') {
            return [[
                'shot'         => null,
                'defects'      => $defects[$checkTime] ?? [],
                'smallDefects' => $smallDefects[$checkTime] ?? [],
            ]];
        }

        return collect($shotsByTime[$checkTime] ?? [])
            ->map(fn(array $shot) => [
                'shot'         => isset($shot['shot']) ? (int) $shot['shot'] : null,
                'defects'      => $shot['defects'] ?? [],
                'smallDefects' => $shot['smallDefects'] ?? [],
            ])
            ->values()
            ->all();
    }

    private function refreshTightenedDefectsExcel(
        int $ppf,
        array $ppfLookUp,
        $inspectorNo,
        array $checkTimes,
        array $modeByTime,
        array $shotsByTime
    ): void {
        $cavity = (float) ($ppfLookUp['noOfCavity'] ?? 0);
        $nqr    = (float) ($ppfLookUp['nqr'] ?? 0);

        $judgements = [];

        foreach ($checkTimes as $checkTime) {
            if (($modeByTime[$checkTime] ?? 'normal') !== 'tightened') {
                continue;
            }

            foreach ($shotsByTime[$checkTime] ?? [] as $shot) {
                $label = (int) ($shot['shot'] ?? 0);

                if ($label < 1) {
                    continue;
                }

                $ng  = collect($shot['defects'] ?? [])->sum(fn($d) => (float) ($d['qty'] ?? 0));
                $pct = $cavity > 0 ? ($ng / $cavity) * 100 : 0;

                $judge = $pct > $nqr ? 'X' : 'O';
                $judgements[$label] = ($judgements[$label] ?? 'O') === 'X' ? 'X' : $judge;
            }
        }

        ksort($judgements);

        $hasTightened = collect($checkTimes)
            ->contains(fn($t) => ($modeByTime[$t] ?? 'normal') === 'tightened');

        try {
            $partNo = trim((string) ($ppfLookUp['partNo'] ?? ''));
            $base   = app(PartNumber::class)->base($ppf);

            app(InsertTightenedDefects::class)->sync([
                'partNo'     => $partNo,
                'basePartNo' => $base !== '' ? $base : PartNumber::base($partNo),
                'partName'   => $ppfLookUp['partName'] ?? '',
                'machineNo'  => $ppfLookUp['machineNo'] ?? '',
                'moldNo'     => $ppfLookUp['moldNo'] ?? '',
                'lotNo'      => $ppfLookUp['productionLotNo'] ?? '',
                'inspector'  => $inspectorNo,
            ], $judgements, ensureFile: $hasTightened);
        } catch (\Throwable $e) {
            Log::error('Tightened defects SAIR Excel failed', [
                'PPFNo' => $ppf,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function assertMeasurementsAreSane(array $dimensions, array $checkTimes): void
    {
        $columnMax = 999.999; // decimal(6,3)
        $errors = [];

        foreach ($checkTimes as $checkTime) {
            foreach ($dimensions[$checkTime] ?? [] as $row) {
                $item = $row['item'] ?? 'Unknown';
                [$nominal, $tol] = $this->parseSpecs($row['specification'] ?? null);

                foreach (['measurements' => '', 'measurements_y' => ' (Y)'] as $key => $suffix) {
                    foreach (array_values($row[$key] ?? []) as $i => $raw) {
                        if ($raw === null || $raw === '') {
                            continue;
                        }

                        $label = "Check time {$checkTime} - {$item}{$suffix} #" . ($i + 1);

                        if (! is_numeric($raw)) {
                            $errors[] = "{$label}: '{$raw}' is not a number.";
                            continue;
                        }

                        $value = (float) $raw;

                        if (abs($value) > $columnMax) {
                            $errors[] = "{$label}: {$raw} is out of range (max {$columnMax}). Check for typo.";
                            continue;
                        }

                        if ($nominal !== null && $tol > 0 && abs($value - $nominal) > $tol * 10) {
                            $errors[] = "{$label}: {$raw} is too far from spec ({$nominal} ± {$tol}). Check for typo.";
                        }
                    }
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages(['measurements' => $errors]);
        }
    }

    private function parseSpecs(?string $specs): array
    {
        if ($specs && preg_match('/([\d.]+)\s*±\s*([\d.]+)/u', $specs, $m)) {
            return [(float) $m[1], (float) $m[2]];
        }

        return [null, null];
    }
}
