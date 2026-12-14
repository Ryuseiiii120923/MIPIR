<?php

namespace App\Inspection\Actions;

use App\Inspection\Models\XBarCycleLog;
use App\Inspection\Models\XBarCycleProgress;
use App\Inspection\Services\Excel\XBarRecordRefresher;
use App\Inspection\Support\PartNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class GenerateExcel
{
    public function __invoke(Request $request)
    {
        $data = $request->validate([
            'partNo'    => 'required|array|min:1|max:2',
            'partNo.*'  => 'string',
            'dimension' => 'required|string',
        ]);

        $plant = auth('web')->user()?->Plant;
        abort_if(blank($plant), 403, 'Your account has no Plant.');

        $cycle = $this->resolveCycle($plant, array_values($data['partNo']), $data['dimension']);
        abort_if($cycle === null, 404, 'No X-Bar cycle found for the selected part and dimension.');

        $path = app(XBarRecordRefresher::class)->generateForJob(
            $plant,
            ['dimension' => $data['dimension'], 'transactionId' => $cycle['transactionId']],
            trim(Str::after($cycle['groupKey'], '|')),
        );

        abort_if($path === null || ! is_file($path), 500, 'Failed to generate the X-Bar file.');

        return response()->download($path);
    }

    private function resolveCycle(string $plant, array $partNos, string $dimension): ?array
    {
        foreach ($partNos as $partNo) {
            $prefix = PartNumber::base($partNo) . '|';

            $open = XBarCycleProgress::where('Plant', $plant)
                ->where('DimensionName', $dimension)
                ->where('GroupKey', 'like', $prefix . '%')
                ->whereNotNull('TransactionId')
                ->orderByDesc('CycleStart')
                ->first();

            if ($open) {
                return ['transactionId' => $open->TransactionId, 'groupKey' => $open->GroupKey];
            }

            $closed = XBarCycleLog::where('Plant', $plant)
                ->where('DimensionName', $dimension)
                ->where('GroupKey', 'like', $prefix . '%')
                ->orderByDesc('RecNo')
                ->first();

            if ($closed) {
                return ['transactionId' => $closed->TransactionId, 'groupKey' => $closed->GroupKey];
            }
        }

        return null;
    }
}