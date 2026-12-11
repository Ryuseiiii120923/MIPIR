<?php

namespace App\Inspection\Listeners;

use App\Inspection\Events\XBarCycleFull;
use App\Inspection\Models\XBarCycleLog;
use App\Inspection\Services\Excel\XBarRecordRefresher;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

class NotifyStaffXBarFull
{
    public function handle(XBarCycleFull $event): void
    {
        $config   = config('services.teams_notify');
        $channels = $this->resolveChannels($event->plant, $config);

        if (empty($channels)) {
            Log::warning('X-Bar full: no Teams channel mapped for plant, notification skipped', [
                'plant'       => $event->plant,
                'dimension'   => $event->dimension,
                'transaction' => $event->transactionId,
            ]);
            return;
        }

        $filePath = $this->ensureFile($event);
        $hasFile  = $filePath !== null;

        $url = $hasFile
            ? URL::temporarySignedRoute('xbar.download', now()->addDays(7), ['transaction' => $event->transactionId])
            : rtrim($config['dashboard_url'], '/') . '#x-bar-generation';

        $partNumbers = collect($event->partNumbers)->filter()->unique()->values();

        $partLabel = $partNumbers->count() > 3
            ? $partNumbers->take(3)->implode(', ') . ' +' . ($partNumbers->count() - 3) . ' more'
            : $partNumbers->implode(', ');

        try {
            $response = Http::timeout(5)->post($config['url'], [
                'title'       => '📊 X-Bar Full',
                'message'     => "X-Bar for {$event->dimension} is full (25 subgroups). Plant {$event->plant}, Part Number(s): {$partLabel}.",
                'url'         => $url,
                'button_text' => $hasFile ? 'Download X-Bar' : 'Open X-Bar Generation',
                'channels'    => $channels,
            ]);

            if (! $response->successful()) {
                Log::warning('X-Bar full Teams notification was rejected', [
                    'status'      => $response->status(),
                    'url'         => $config['url'],
                    'body'        => mb_substr($response->body(), 0, 500),
                    'dimension'   => $event->dimension,
                    'transaction' => $event->transactionId,
                    'channels'    => $channels,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('X-Bar full Teams notification failed', [
                'dimension' => $event->dimension,
                'channels'  => $channels,
                'error'     => $e->getMessage(),
            ]);
        }
    }

    /**
     * Ibalik ang path ng X-Bar file. Kung wala pa, subukang i-generate agad.
     */
    private function ensureFile(XBarCycleFull $event): ?string
    {
        $path = $this->existingFile($event->transactionId);

        if ($path !== null) {
            return $path;
        }

        Log::warning('X-Bar full: file missing at notify time, regenerating', [
            'dimension'   => $event->dimension,
            'transaction' => $event->transactionId,
        ]);

        try {
            app(XBarRecordRefresher::class)->refresh(
                $event->ppf,
                $event->plant,
                null,
                [[
                    'dimension'     => $event->dimension,
                    'transactionId' => $event->transactionId,
                ]]
            );
        } catch (\Throwable $e) {
            Log::error('X-Bar full: regenerate failed', [
                'transaction' => $event->transactionId,
                'error'       => $e->getMessage(),
            ]);
        }

        $path = $this->existingFile($event->transactionId);

        if ($path === null) {
            Log::error('X-Bar full: still no file after regenerate', [
                'transaction' => $event->transactionId,
                'filePath'    => XBarCycleLog::where('TransactionId', $event->transactionId)->value('FilePath'),
            ]);
        }

        return $path;
    }

    private function existingFile(string $transactionId): ?string
    {
        $filePath = XBarCycleLog::where('TransactionId', $transactionId)->value('FilePath');

        return ($filePath && is_file($filePath)) ? $filePath : null;
    }

    private function resolveChannels(?string $plant, array $config): array
    {
        $key      = strtoupper(trim((string) $plant));
        $plantMap = array_change_key_case($config['plant_channels'] ?? [], CASE_UPPER);

        return isset($plantMap[$key]) ? [$plantMap[$key]] : [];
    }
}