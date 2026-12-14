<?php

use App\Inspection\Repositories\Contracts\DimensionMasterRepositoryInterface;
use App\Inspection\Services\Dimensions\DimensionsService;
use App\Traits\HasNotifications;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component
{
    use HasNotifications;
    public string $ppfNumber = '';
    public array $rows = [];
    public array $itemSuggestions = [];
    public string $partNo = '';
    public ?string $selectedCheckTime = null;
    public bool $readonly = false;
    public string $action = '';
    public string $pendingAxes = 'single';

    public ?int $activeModalIndex = null;
    public string $modalStep = 'choose';
    public int $pendingSets = 1;
    public int|string $moldingDieNo = 0;
    public array $limitsByItem = [];

    public function mount(
        ?string $selectedCheckTime = null,
        array $loadedRows = [],
        string $action,
        int $ppfno,
        string $partNo,
        int|string $moldingDieNo
    ): void {
        $this->selectedCheckTime = $selectedCheckTime;
        $this->ppfNumber = $ppfno;
        $this->partNo = $partNo;
        $this->moldingDieNo = $moldingDieNo;
        $this->rows = !empty($loadedRows) ? $this->service()->normalizeRows($loadedRows) : [
            [
                'item' => '',
                'editable' => true,
                'forXBar' => true,
                'specification' => '',
                'CL' => '',
                'judge' => '',
                'measurements' => [],
                'mode' => null,
                'sets' => null,
                'revealed' => false,
                'specType' => null,
                'specNominal' => '',
                'specTolerance' => '',
                'specUpper' => '',
                'specLower' => '',
                'device' => ''
            ],
            [
                'item' => 'Flash Thickness',
                'editable' => false,
                'specification' => '',
                'CL' => '',
                'judge' => '',
                'measurements' => [],
                'mode' => null,
                'sets' => null,
                'revealed' => false,
                'specType' => null,
                'specNominal' => '',
                'specTolerance' => '',
                'specUpper' => '',
                'specLower' => '',
                'device' => '',
            ],
        ];

        foreach ($this->rows as $i => $row) {
            $this->rows[$i]['forXBar'] ??= false;
            $this->rows[$i]['rowNo'] ??= $i + 1;

            if (!array_key_exists('revealed', $row)) {
                $count = count($row['measurements'] ?? []);
                $this->rows[$i]['revealed'] = $count > 0;
                $this->rows[$i]['mode'] = $count > 5 ? 'tightened' : ($count > 0 ? 'normal' : null);
                $this->rows[$i]['sets'] = $count > 0 ? (int) ceil($count / 5) : null;
            }
        }

        $this->action = $action;
        $this->readonly = in_array($action, ['view', 'delete'], true);

        $this->resolveFixedSpecifications();
        $this->syncToParent();

        if ($this->action === 'view' || $this->action === 'delete') {
            $this->readonly = true;
        }
    }

    private function nextRowNo(): int
    {
        $rowNos = array_map('intval', array_column($this->rows, 'rowNo'));

        return ($rowNos === [] ? 0 : max($rowNos)) + 1;
    }

    private function service(): DimensionsService
    {
        return app(DimensionsService::class);
    }

    private function syncToParent(): void
    {
        if ($this->selectedCheckTime !== null) {
            $this->dispatch('dimensions-synced', selectedCheckTime: $this->selectedCheckTime, rows: $this->rows);
        }
        $this->reportValidity();
    }

    private function clearBlockingErrors(array $times): void
    {
        foreach ($times as $time) {
            $this->dispatch('blocking-errors', source: 'dimensions:' . $time, errors: []);
        }
    }

    private function reportValidity(): void
    {
        $this->dispatch(
            'blocking-errors',
            source: 'dimensions:' . ($this->selectedCheckTime ?? 'default'),
            errors: $this->readonly ? [] : array_values($this->service()->missingRequiredFields($this->rows)),
        );
    }

    public function updated(string $property, mixed $value): void
    {
        if ($property === 'partNo') {
            $this->resolveFixedSpecifications();
        }

        if ($property === 'rows.0.item') {
            $this->itemSuggestions = app(DimensionMasterRepositoryInterface::class)->search($value, $this->partNo);
        }

        if (preg_match('/^rows\.(\d+)\.(specType|specNominal|specTolerance|specUpper|specLower|CL|measurements|measurements_y)(\..+)?$/', $property, $matches)) {
            $this->evaluateRow((int) $matches[1]);
        }
        if (preg_match('/^rows\.(\d+)\.item$/', $property, $m) && !empty($this->rows[(int) $m[1]]['editable'])) {
            $this->itemSuggestions = app(DimensionMasterRepositoryInterface::class)->search($value, $this->partNo);
        }
        if (str_starts_with($property, 'rows.')) {
            $this->syncToParent();
        }
        if (preg_match('/^rows\.(\d+)\.measurements(\..+)?$/', $property, $m)) {
            $this->dispatchXBarDraft((int) $m[1]);
        }
        if (preg_match('/^rows\.(\d+)\.(measurements|measurements_y)(\..+)?$/', $property, $m)) {
            $this->stampDuration((int) $m[1]);
        }
    }

    private function stampDuration(int $i): void
    {
        if ($this->readonly || ! isset($this->rows[$i])) {
            return;
        }

        $now = now()->toDateTimeString();

        if (empty($this->rows[$i]['startedAt'])) {
            $this->rows[$i]['startedAt'] = $now;
        }

        $this->rows[$i]['endedAt'] = $now;
    }

    private function resolveFixedSpecifications(): void
    {
        $repo = app(DimensionMasterRepositoryInterface::class);

        foreach ($this->rows as $i => $row) {
            if (!$row['editable']) {
                $this->applyMasterSpecification($i, $repo->getMasterSpecification($this->partNo, $row['item']));
                continue;
            }
            if (trim($row['item'] ?? '') !== '' && empty($row['specType'])) {
                $master = $repo->getMasterSpecification($this->partNo, $row['item'])
                    ?? $repo->getTempMaster($this->partNo, $row['item']);

                $this->applyMasterSpecification($i, $master);
            }
        }
    }

    private function dispatchXBarDraft(int $i): void
    {
        $row = $this->rows[$i] ?? null;

        if (
            ! $row || $this->readonly || empty($row['forXBar'])
            || trim($row['item'] ?? '') === '' || $this->selectedCheckTime === null
        ) {
            return;
        }

        $this->dispatch(
            'xbar-draft',
            dimItem: trim($row['item']),
            checkTime: $this->selectedCheckTime,
            measurements: array_values($row['measurements'] ?? []),
        );
    }

    private function evaluateRow(int $i): void
    {
         if (!isset($this->rows[$i])) {
        return;
    }
        $row = $this->rows[$i];
        $limits = $this->service()->computeLimits($row);
        $this->rows[$i]['specification'] = $this->service()->formatSpecification($row);
        $this->rows[$i]['upperLimit'] = $limits['upperLimit'] ?? null;
        $this->rows[$i]['lowerLimit'] = $limits['lowerLimit'] ?? null;

        $judgeInput = $row;
        $judgeInput['measurements'] = array_merge($row['measurements'] ?? [], $row['measurements_y'] ?? []);
        $this->rows[$i]['judge'] = $this->service()->judgeRow($judgeInput, $limits);

        if ($limits !== null) {
            $this->dispatch(
                'dimension-spec-limits-changed',
                rowIndex: $i,
                CSLx: (float) ($row['specNominal'] ?? 0),
                USLx: (float) $limits['judgingUpperLimit'],
                LSLx: (float) $limits['judgingLowerLimit'],
            );
        }
    }

    public function persistSpecification(int $i): void
    {
        if ($this->readonly) {
            return;
        }

        $this->service()->persistSpecification($this->partNo, $this->rows[$i]['item'] ?? '', $this->rows[$i]);
    }

    public function toggleJudge(int $rowIndex, int $slot): void
    {
        $current = $this->rows[$rowIndex]['judges'][$slot];
        $this->rows[$rowIndex]['judges'][$slot] = match ($current) {
            null => 'O',
            'O' => 'X',
            'X' => null,
        };
        $this->syncToParent();
    }

    public function initItem(int $i = 0): void
    {
        $itemName = trim($this->rows[$i]['item'] ?? '');

        if ($itemName === '') {
            return;
        }

        $this->dispatch('dimension-item-changed', dimItem: $itemName);

        $master = app(DimensionMasterRepositoryInterface::class)
            ->getMasterSpecification($this->partNo, $itemName);

        if ($master === null) {
            unset($this->rows[$i]['specType'], $this->rows[$i]['specNominal'], $this->rows[$i]['specTolerance'], $this->rows[$i]['specUpper'], $this->rows[$i]['specLower']);
        }

        if (trim((string) ($master['Specification'] ?? '')) === '') {
            $this->notifyFail('Empty Specs', 'Please inform Staff or GL to update the Dimension Master');
        }

        $this->applyMasterSpecification($i, $master);

        if ($this->isDuplicateXBar($i)) {
            $name = $this->rows[$i]['item'];

            $this->rows[$i]['item'] = '';
            $this->rows[$i]['forXBar'] = false;
            foreach (['specType', 'specNominal', 'specTolerance', 'specUpper', 'specLower', 'specification', 'CL', 'device'] as $key) {
                $this->rows[$i][$key] = in_array($key, ['specType']) ? null : '';
            }

            $this->notifyFail('Duplicate X-Bar', "{$name} is an X-Bar dimension and is already encoded in this check time.");
            $this->syncToParent();
            return;
        }
        $this->syncToParent();
    }

    private function isDuplicateXBar(int $i): bool
    {
        $row  = $this->rows[$i];
        $name = mb_strtolower(trim($row['item'] ?? ''));

        if ($name === '' || empty($row['forXBar'])) {
            return false;
        }

        foreach ($this->rows as $j => $other) {
            if (
                $j !== $i
                && !empty($other['forXBar'])
                && mb_strtolower(trim($other['item'] ?? '')) === $name
            ) {
                return true;
            }
        }

        return false;
    }
    // ------------------------------------------------------------------
    // Dimension config modal
    // ------------------------------------------------------------------

    public function openDimensionModal(int $index): void
    {
        if ($this->readonly) {
            return;
        }

        $this->activeModalIndex = $index;
        $this->modalStep = 'choose';
        $this->pendingSets = 1;
        $this->initItem($index);

        $this->pendingAxes = array_key_exists('measurements_y', $this->rows[$index] ?? [])
            ? 'xy'
            : 'single';
    }

    public function closeDimensionModal(): void
    {
        $this->activeModalIndex = null;
        $this->modalStep = 'choose';
        $this->pendingSets = 1;
        $this->pendingAxes = 'single';
    }

    public function cancelDimensionModal(): void
    {
        $i = $this->activeModalIndex;

        if ($i !== null && isset($this->rows[$i]) && empty($this->rows[$i]['revealed'])) {
            $isFixed = empty($this->rows[$i]['editable']);
            $isBlank = trim($this->rows[$i]['item'] ?? '') === '';

            if ($isFixed || $isBlank) {
                $this->closeDimensionModal();
                $this->removeDimension($i);
                return;
            }
        }

        $this->closeDimensionModal();
    }

    public function chooseNormal(): void
    {
        if ($this->activeModalIndex === null) {
            return;
        }

        $this->applyMeasurementCount($this->activeModalIndex, 5);
        $this->rows[$this->activeModalIndex]['mode'] = 'normal';
        $this->rows[$this->activeModalIndex]['sets'] = 1;
        $this->rows[$this->activeModalIndex]['revealed'] = true;

        $this->syncToParent();
        $this->closeDimensionModal();
    }

    public function chooseTightened(): void
    {
        $this->modalStep = 'sets';
    }

    public function confirmTightenedSets(): void
    {
        if ($this->activeModalIndex === null) {
            return;
        }

        $sets = max(1, (int) $this->pendingSets);
        $count = $sets * 5;

        $this->applyMeasurementCount($this->activeModalIndex, $count);
        $this->rows[$this->activeModalIndex]['mode'] = 'tightened';
        $this->rows[$this->activeModalIndex]['sets'] = $sets;
        $this->rows[$this->activeModalIndex]['revealed'] = true;

        $this->syncToParent();
        $this->closeDimensionModal();
    }

    private function applyMeasurementCount(int $index, int $count): void
    {
        $row = $this->rows[$index];

        $existing = $row['measurements'] ?? [];
        $this->rows[$index]['measurements'] = array_pad(array_slice($existing, 0, $count), $count, '');

        if ($this->pendingAxes === 'xy') {
            $existingY = $row['measurements_y'] ?? [];
            $this->rows[$index]['measurements_y'] = array_pad(array_slice($existingY, 0, $count), $count, '');
        } else {
            unset($this->rows[$index]['measurements_y']);
        }
    }

    public function reconfigureRow(int $index): void
    {
        $this->openDimensionModal($index);
    }

    private function applyMasterSpecification(int $i, ?array $master): void
    {
        $spec = $this->service()->resolveSpecFromMaster($master);

        if ($spec === null) {
            return;
        }

        $this->rows[$i] = array_merge($this->rows[$i], $spec);

        $this->evaluateRow($i);
    }

    public function AddNewDimension()
    {
        $this->rows[] = [
            'rowNo' => $this->nextRowNo(),
            'item' => '',
            'editable' => true,
            'forXBar' => false,
            'specification' => '',
            'CL' => '',
            'judge' => '',
            'measurements' => [],
            'mode' => null,
            'sets' => null,
            'revealed' => false,
            'specType' => null,
            'specNominal' => '',
            'specTolerance' => '',
            'specUpper' => '',
            'specLower' => '',
            'device' => ''
        ];
    }

    public function AddNewDimensionXBar()
    {
        $this->rows[] = [
            'rowNo' => $this->nextRowNo(),
            'item' => '',
            'editable' => true,
            'forXBar' => true,
            'specification' => '',
            'CL' => '',
            'judge' => '',
            'measurements' => [],
            'mode' => null,
            'sets' => null,
            'revealed' => false,
            'specType' => null,
            'specNominal' => '',
            'specTolerance' => '',
            'specUpper' => '',
            'specLower' => '',
            'device' => ''
        ];
    }
   public function removeDimension(int $index): void
{
    if ($this->readonly) {
        return;
    }

    if (!array_key_exists($index, $this->rows)) {
        return;
    }

    unset($this->rows[$index]);
    $this->rows = array_values($this->rows);

    if ($this->activeModalIndex !== null) {
        $this->closeDimensionModal();
    }

    $this->syncToParent();
}

    #[On('passMoldingDie')]
    public function fetchMoldingDie(string|int|null $moldingDieNo = null): void
    {
        $this->moldingDieNo = $moldingDieNo;
    }

    #[On('control-limit-synced')]
    public function onControlLimitSynced(array $draft): void
    {
        $item = mb_strtolower(trim((string) ($draft['dimItem'] ?? '')));

        if ($item === '') {
            return;
        }

        $this->limitsByItem[$item] = $draft;

        foreach ($this->rows as $i => $row) {
            if (mb_strtolower(trim($row['item'] ?? '')) === $item) {
                $this->evaluateXBarJudgements($i);
            }
        }

        $this->syncToParent();
    }

    private function evaluateXBarJudgements(int $i): void
    {
         if (!isset($this->rows[$i])) {
        return;
    }

        $row = $this->rows[$i];

        if (empty($row['forXBar'])) {
            return;
        }

        $limits = $this->limitsByItem[mb_strtolower(trim($row['item'] ?? ''))] ?? [];

        $this->rows[$i] = array_merge(
            $row,
            $this->service()->judgeXBar($row['measurements'] ?? [], $limits)
        );
    }
}
?>

<div x-data="{
    focusNextCard(currentIndex) {
        const next = document.querySelector(`[data-card-index='${currentIndex + 1}'] input[data-first-measurement]`);
        if (next) next.focus();
    },
    focusY(cardIndex, slotIndex) {
        const y = document.querySelector(`[data-card-index='${cardIndex}'] input[data-y-index='${slotIndex}']`);
        if (y) y.focus();
    },
    focusX(cardIndex, slotIndex) {
        const x = document.querySelector(`[data-card-index='${cardIndex}'] input[data-x-index='${slotIndex}']`);
        if (x) x.focus();
    },
    afterY(cardIndex, slotIndex) {
    const nextX = document.querySelector(`[data-card-index='${cardIndex}'] input[data-x-index='${slotIndex + 1}']`);
    if (nextX) {
        nextX.focus();
    } else {
        this.focusNextCard(cardIndex);
    }
},
    focusMeasurement(cardIndex, slotIndex) {
        const el = document.querySelector(`[data-card-index='${cardIndex}'] input[data-measurement-index='${slotIndex}']`);
        if (el) el.focus();
    },
    nextMeasurement(cardIndex, slotIndex) {
        const next = document.querySelector(`[data-card-index='${cardIndex}'] input[data-measurement-index='${slotIndex + 1}']`);
        if (next) {
            next.focus();
        } else {
            this.focusNextCard(cardIndex);
        }
    }
}"
    x-on:focus.capture="$event.target.matches('input[type=text], input[type=number]') && $event.target.select()">
    <div class="bg-gray-700 w-full">
        <p class="text-4xl font-extrabold text-center text-white p-4 mt-4">Dimensions</p>
    </div>

    <div class="mt-3 flex flex-row gap-2">
        <button
            type="button"
            wire:click="AddNewDimension"
            @if($readonly) disabled @endif
            class="p-3 rounded-xl bg-green-700 text-md text-white
               hover:bg-green-600
               transition-colors duration-200
               flex items-center gap-1">
            Add New Dimension
        </button>

        <button
            type="button"
            wire:click="AddNewDimensionXBar"
            @if($readonly) disabled @endif
            class="p-3 rounded-xl bg-green-700 text-md text-white
               hover:bg-green-600
               transition-colors duration-200
               flex items-center gap-1">
            Add New X-Bar
        </button>
    </div>



    <div class="w-full mx-auto mt-3 @if($readonly) opacity-50 cursor-not-allowed @endif">
        @foreach ($rows as $i => $row)
        @php $isXBar = (bool) ($row['forXBar'] ?? false); @endphp
        <div wire:key="dim-row-{{ $i }}" data-card-index="{{ $i }}" class="w-full mb-4">
            @if (!$row['revealed'])

            <div class="w-full flex items-center gap-3 bg-white border border-gray-200 rounded-2xl p-5 hover:border-blue-300 hover:bg-blue-50/40 transition-all">
                <button
                    type="button"
                    wire:click="openDimensionModal({{ $i }})"
                    @if($readonly) disabled @endif
                    class="flex-1 flex items-center justify-between text-left">
                    <div class="flex items-center gap-3">
                        <div class="w-11 h-11 rounded-xl bg-green-100 flex items-center justify-center">
                            <i class="ti ti-ruler-2 text-xl text-green-700"></i>
                        </div>
                        <div>
                            <p class="font-medium text-base">Dimension entry</p>
                            @if($isXBar)
                            <span class="text-xs font-medium px-2 py-0.5 rounded-full bg-purple-100 text-purple-700">X-Bar Table</span>
                            @endif
                            <p class="text-sm text-gray-500">{{ $row['item'] ?: 'Enter item' }}</p>
                        </div>
                    </div>
                    <span class="text-sm text-blue-600 font-medium flex items-center gap-1">
                        Set up <i class="ti ti-chevron-right"></i>
                    </span>
                </button>

                @if(!$readonly)
                <button
                    type="button"
                    wire:click="removeDimension({{ $i }})"
                    class="shrink-0 text-sm text-gray-500 hover:text-red-600 flex items-center gap-1 px-3 py-2">
                    <i class="ti ti-x text-base"></i> Cancel
                </button>
                @endif
            </div>

            @else

            <div class="bg-white border border-gray-200 rounded-2xl p-6 w-full">
                {{-- Header --}}
                <div class="flex items-start justify-between mb-5">
                    <div class="flex items-center gap-3">
                        <div class="w-11 h-11 rounded-xl bg-green-100 flex items-center justify-center">
                            <i class="ti ti-ruler-2 text-xl text-green-700"></i>
                        </div>
                        <div>
                            <p class="font-medium text-base">Dimension entry</p>
                            <p class="text-sm text-gray-500 flex flex-wrap items-center gap-1">
                                <span>{{ $row['item'] ?: 'Enter item' }}</span>
                                @if($isXBar)
                                <span class="text-xs font-medium px-2 py-0.5 rounded-full bg-purple-100 text-purple-700">X-Bar Table</span>
                                @endif
                                <span class="text-xs font-medium px-2 py-0.5 rounded-full {{ $row['mode'] === 'tightened' ? 'bg-amber-100 text-amber-700' : 'bg-blue-100 text-blue-700' }}">
                                    {{ $row['mode'] === 'tightened' ? 'Tightened · ' . $row['sets'] . ' set' . ($row['sets'] > 1 ? 's' : '') : 'Normal' }}
                                </span>

                                @if(array_key_exists('measurements_y', $row))
                                <span class="text-xs font-medium px-2 py-0.5 rounded-full bg-teal-100 text-teal-700">X &amp; Y</span>
                                @endif
                            </p>
                        </div>
                    </div>

                    <div class="flex items-center gap-3 shrink-0">
                        <button type="button" wire:click="reconfigureRow({{ $i }})" @if($readonly) disabled @endif
                            class="text-sm text-gray-500 hover:text-blue-600 flex items-center gap-1">
                            <i class="ti ti-settings text-base"></i> Reconfigure
                        </button>


                        <button
                            type="button"
                            @if($readonly) disabled @endif
                            @click.prevent="if (confirm('Delete this dimension row?')) $wire.removeDimension({{ $i }})"
                            class="text-sm text-red-500 hover:text-red-700 flex items-center gap-1">
                            <i class="ti ti-trash text-base"></i> Delete
                        </button>
                    </div>
                </div>

                {{-- Item / Device / Specification --}}
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                    <div>
                        <label class="text-sm font-medium block mb-1.5">Item</label>
                        @if ($row['editable'])
                        <input type="text" wire:model.live.debounce.400ms="rows.{{ $i }}.item"
                            wire:blur="initItem({{ $i }})"
                            list="item-suggestions"
                            class="w-full bg-gray-50 border-0 rounded-lg px-3 py-2"
                            placeholder="Enter item"
                            @if($readonly) disabled @endif>

                        <datalist id="item-suggestions">
                            @foreach ($itemSuggestions as $suggestion)
                            <option value="{{ $suggestion }}"></option>
                            @endforeach
                        </datalist>
                        @else
                        <div class="w-full bg-gray-50 rounded-lg px-3 py-2 font-medium">{{ $row['item'] }}</div>
                        @endif
                    </div>

                    <div>
                        <label class="text-sm font-medium block mb-1.5">Measuring Device</label>
                        <input type="text" wire:model.live.debounce.400ms="rows.{{ $i }}.device"
                            class="w-full bg-gray-50 border-0 rounded-lg px-3 py-2 text-center"
                            placeholder="Enter the measuring device use" @if($readonly) disabled @endif>
                    </div>

                    <div class="md:col-span-2">
                        <label class="text-sm font-medium block mb-1.5">Specification</label>
                        <div class="flex items-center gap-2">
                            <select wire:model.live.debounce.400ms="rows.{{ $i }}.specType"
                                class="bg-gray-50 border-0 rounded-lg px-2 py-2 text-sm"
                                disabled>

                                <option value="">Select</option>
                                <option value="max">MAX</option>
                                <option value="min">MIN</option>
                                <option value="tolerance">±</option>
                                <option value="tolerance_diff">TOLERANCE DIFF</option>
                            </select>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            @if(($row['specType'] ?? '') === 'max')
                            <input type="text" wire:model.live.debounce.400ms="rows.{{ $i }}.specNominal"
                                class="w-24 bg-gray-50 border-0 rounded-lg px-3 py-2 text-center"
                                placeholder="1.20" @if($readonly) disabled @endif>
                            <span class="text-sm text-gray-500 font-medium">MAX</span>
                            <input type="text" wire:model.live.debounce.400ms="rows.{{ $i }}.specUpper"
                                class="w-24 bg-gray-50 border-0 rounded-lg px-3 py-2 text-center"
                                placeholder="0.30" @if($readonly) disabled @endif>

                            @elseif(($row['specType'] ?? '') === 'min')
                            <input type="text" wire:model.live.debounce.400ms="rows.{{ $i }}.specNominal"
                                class="w-24 bg-gray-50 border-0 rounded-lg px-3 py-2 text-center"
                                placeholder="1.20" @if($readonly) disabled @endif>
                            <span class="text-sm text-gray-500 font-medium">MIN</span>
                            <input type="text" wire:model.live.debounce.400ms="rows.{{ $i }}.specLower"
                                class="w-24 bg-gray-50 border-0 rounded-lg px-3 py-2 text-center"
                                placeholder="0.30" @if($readonly) disabled @endif>

                            @elseif(($row['specType'] ?? '') === 'tolerance')
                            <input type="text" wire:model.live.debounce.400ms="rows.{{ $i }}.specNominal"
                                class="w-20 bg-gray-50 border-0 rounded-lg px-3 py-2 text-center"
                                placeholder="1.20" @if($readonly) disabled @endif>
                            <span class="text-sm text-gray-500 font-medium">±</span>
                            <input type="text" wire:model.live.debounce.400ms="rows.{{ $i }}.specTolerance"
                                class="w-20 bg-gray-50 border-0 rounded-lg px-3 py-2 text-center"
                                placeholder="0.10" @if($readonly) disabled @endif>
                            @elseif(($row['specType'] ?? '') === 'tolerance_diff')
                            <input type="text" wire:model.live.debounce.400ms="rows.{{ $i }}.specNominal"
                                class="w-20 bg-gray-50 border-0 rounded-lg px-3 py-2 text-center"
                                placeholder="1.20" @if($readonly) disabled @endif>
                            <span class="text-sm text-gray-500 font-medium">+</span>
                            <input type="text" wire:model.live.debounce.400ms="rows.{{ $i }}.specUpper"
                                class="w-20 bg-gray-50 border-0 rounded-lg px-3 py-2 text-center"
                                placeholder="0.10" @if($readonly) disabled @endif>
                            <span class="text-sm text-gray-500 font-medium">-</span>
                            <input type="text" wire:model.live.debounce.400ms="rows.{{ $i }}.specLower"
                                class="w-20 bg-gray-50 border-0 rounded-lg px-3 py-2 text-center"
                                placeholder="0.10" @if($readonly) disabled @endif>
                            @endif
                        </div>
                    </div>
                </div>

                @if($isXBar)
                <div class="mb-4 rounded-xl border border-purple-200 bg-purple-50/40 p-4">
                    <p class="text-sm font-medium text-purple-700 mb-2">X-Bar Control Limits</p>
                    <livewire:inspection::partials.specs-control-limit
                        :dimItem="$row['item']"
                        :partNo="$partNo"
                        :moldDie="$moldingDieNo"
                        :rowIndex="$i"
                        :measurements="$row['measurements'] ?? []"
                        :key="'specs-control-limit-'.$i" />

                    @if(trim($row['item'] ?? '') !== '')
                    <livewire:inspection::partials.x-bar-chart
                        :partNo="$partNo"
                        :dimItem="$row['item']"
                        :moldDie="$moldingDieNo"
                        :ppfNo="$ppfNumber"
                        :key="'x-bar-chart-'.$i.'-'.$row['item'].'-'.$moldingDieNo" />
                    @endif
                </div>
                @endif
                <div class="mb-4">
                    <label class="text-sm font-medium block mb-1.5">Control Limit</label>
                    <input type="text" wire:model.live.debounce.400ms="rows.{{ $i }}.CL"
                        class="w-full bg-gray-50 border-0 rounded-lg px-3 py-2 text-gray-500"
                        placeholder="Refer to parts WI" @if($readonly) disabled @endif>
                </div>

                <hr class="border-gray-200 my-4">

                {{-- Measurements --}}
                @php
                $hasY = array_key_exists('measurements_y', $row);
                $axes = $hasY ? ['measurements' => 'X', 'measurements_y' => 'Y'] : ['measurements' => null];
                @endphp

                @foreach ($axes as $field => $axisLabel)
                @php
                $values = $row[$field] ?? [];
                $total = count($values);
                $setsCount = (int) ceil($total / 5);
                @endphp

                <div class="mb-1 {{ $axisLabel === 'Y' ? 'mt-4' : '' }}">
                    <label class="text-sm font-medium block mb-1.5">
                        @if ($axisLabel)
                        <span class="text-xs font-semibold px-2 py-0.5 rounded-full bg-teal-100 text-teal-700 mr-1">{{ $axisLabel }}</span>
                        @endif
                        Measurements
                        <span class="text-gray-400 font-normal">({{ $total }} total)</span>
                    </label>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-x-8 gap-y-3">
                    @for ($s = 0; $s < $setsCount; $s++)
                        <div wire:key="dim-{{ $i }}-{{ $field }}-mset-{{ $s }}" class="flex flex-col gap-1.5">
                            @if ($setsCount > 1)
                            <p class="text-xs text-gray-400">Set {{ $s + 1 }}</p>
                            @endif
                            <div class="flex flex-wrap gap-2">
                            @for ($k = 0; $k < 5; $k++)
                                @php $j=$s * 5 + $k; @endphp
                                @if ($j < $total)
                                <input @if($readonly) disabled @endif type="text"
                                wire:model.live.debounce.400ms="rows.{{ $i }}.{{ $field }}.{{ $j }}"
                                wire:key="dim-{{ $i }}-{{ $field }}-m-{{ $j }}"
                                @if ($hasY)
                                @if ($axisLabel==='X' )
                                @keydown.enter.prevent="focusY({{ $i }}, {{ $j }})"
                                data-x-index="{{ $j }}"
                                @else
                                @keydown.enter.prevent="afterY({{ $i }}, {{ $j }})"
                                data-y-index="{{ $j }}"
                                @endif
                                @else
                                @keydown.enter.prevent="nextMeasurement({{ $i }}, {{ $j }})"
                                data-measurement-index="{{ $j }}"
                                @endif
                                @if ($j===0 && $axisLabel !=='Y' ) data-first-measurement @endif
                                class="w-16 bg-gray-50 border-0 rounded-lg text-center py-2"
                                placeholder="{{ $j + 1 }}">
                                @endif
                                @endfor
                            </div>
                        </div>
                @endfor
            </div>
            @endforeach
            <hr class="border-gray-200 my-4">

            {{-- Judgement now INSIDE the card --}}
            <div class="flex items-center justify-between">
                <div class="w-40">
                    <label class="text-sm font-medium block mb-1.5">Judgement</label>
                    <input type="text" wire:model="rows.{{ $i }}.judge"
                        class="w-full bg-gray-50 border-0 rounded-lg px-3 py-2 text-gray-500 text-center"
                        readonly>
                </div>
                <button @if($readonly) disabled @endif type="button" class="text-sm text-gray-500 hover:text-gray-700">Clear</button>
            </div>
        </div>
        @endif
    </div>
    @endforeach
</div>

@if($activeModalIndex !== null && isset($rows[$activeModalIndex]))
    <div class="fixed inset-0 bg-black/40 flex items-center justify-center z-50">
        <div class="bg-white rounded-xl p-6 w-full max-w-sm shadow-lg">

        @if($modalStep === 'choose')
        <h3 class="text-lg font-semibold mb-1">
            Configure {{ $rows[$activeModalIndex]['item'] ?: 'this dimension' }}
        </h3>

        <p class="text-sm text-gray-500 mb-3">How will this be measured?</p>
        <div class="flex gap-2 mb-5">
            <button type="button" wire:click="$set('pendingAxes', 'single')"
                class="flex-1 rounded-xl border-2 py-3 text-sm font-medium transition-all {{ $pendingAxes === 'single' ? 'border-blue-500 bg-blue-50 text-blue-700' : 'border-gray-200 text-gray-600 hover:border-gray-300' }}">
                One measurement
                <span class="block text-xs font-normal text-gray-400 mt-0.5">Single input</span>
            </button>
            <button type="button" wire:click="$set('pendingAxes', 'xy')"
                class="flex-1 rounded-xl border-2 py-3 text-sm font-medium transition-all {{ $pendingAxes === 'xy' ? 'border-teal-500 bg-teal-50 text-teal-700' : 'border-gray-200 text-gray-600 hover:border-gray-300' }}">
                X and Y
                <span class="block text-xs font-normal text-gray-400 mt-0.5">Two inputs</span>
            </button>
        </div>

        <p class="text-sm text-gray-500 mb-3">Is this a normal or tightened inspection?</p>
        <div class="flex gap-3">
            <button type="button" wire:click="chooseNormal"
                class="flex-1 border-2 border-gray-200 hover:border-blue-500 hover:bg-blue-50 rounded-xl py-4 text-sm font-medium text-gray-700 hover:text-blue-700 transition-all">
                <i class="ti ti-target text-2xl block mx-auto mb-1"></i>
                Normal
                <span class="block text-xs text-gray-400 font-normal mt-0.5">
                    {{ $pendingAxes === 'xy' ? '5 X + 5 Y' : '5 measurements' }}
                </span>
            </button>
            <button type="button" wire:click="chooseTightened"
                class="flex-1 border-2 border-gray-200 hover:border-amber-500 hover:bg-amber-50 rounded-xl py-4 text-sm font-medium text-gray-700 hover:text-amber-700 transition-all">
                <i class="ti ti-adjustments text-2xl block mx-auto mb-1"></i>
                Tightened
                <span class="block text-xs text-gray-400 font-normal mt-0.5">Multiple sets</span>
            </button>
        </div>

        <div class="flex justify-end mt-5">
            <button wire:click="cancelDimensionModal" type="button" class="px-4 py-2 text-sm text-gray-500">Cancel</button>
        </div>
        @else
        <h3 class="text-lg font-semibold mb-1">Tightened inspection</h3>
        <p class="text-sm text-gray-500 mb-4">How many sets of 5 measurements?</p>

        <input type="number" min="1" wire:model="pendingSets"
            class="w-full border rounded-lg px-3 py-2 text-sm text-center" />
        <p class="text-xs text-gray-400 mt-1.5 text-center">
            @if($pendingAxes === 'xy')
            = {{ max(1, (int) $pendingSets) * 5 }} X + {{ max(1, (int) $pendingSets) * 5 }} Y measurements
            @else
            = {{ max(1, (int) $pendingSets) * 5 }} total measurements
            @endif
        </p>

        <div class="flex justify-end gap-2 mt-5">
            <button wire:click="$set('modalStep', 'choose')" type="button" class="px-4 py-2 text-sm text-gray-500">Back</button>
            <button wire:click="confirmTightenedSets" type="button"
                class="px-4 py-2 text-sm text-white bg-blue-600 hover:bg-blue-700 rounded-lg">Confirm</button>
        </div>
        @endif
        </div>
    </div>
@endif
</div>