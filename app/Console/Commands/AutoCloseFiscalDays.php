<?php

namespace App\Console\Commands;

use App\Models\FiscalDevice;
use App\Services\Fdms\FiscalisationService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Closes each company's open fiscal day once that company's own close
 * time has passed (or the day reaches ZIMRA's open-hours limit). Whether
 * this happens, and when, is the organisation owner's per-company choice
 * on the Fiscalisation page; the scheduler runs it every few minutes.
 *
 * FiscalisationService::closeDay refuses while any receipt of the day is
 * pending, failed or invalid, so the Z-report never goes out with wrong
 * totals. Such a day stays open, the reason is shown on the page, and
 * fdms:monitor alerts on the receipts themselves.
 */
class AutoCloseFiscalDays extends Command
{
    protected $signature = 'fdms:auto-close';

    protected $description = 'Close open fiscal days whose company close time has passed';

    public function handle(FiscalisationService $service): int
    {
        $failed = false;

        FiscalDevice::where('status', 'active')
            ->where('auto_close_enabled', true)
            ->with('company:id,name')
            ->get()
            ->each(function (FiscalDevice $device) use ($service, &$failed) {
                $day = $device->openDay();
                if (! $day || ! $device->isAutoCloseDue($day)) {
                    return;
                }

                try {
                    $closed = $service->closeDay($device);
                    $device->update(['auto_close_error' => null, 'auto_close_failed_at' => null]);
                    $this->info("{$device->company?->name}: fiscal day #{$closed->fiscal_day_no} closed.");
                } catch (Throwable $e) {
                    $failed = true;
                    $device->update([
                        'auto_close_error' => mb_substr($e->getMessage(), 0, 1000),
                        'auto_close_failed_at' => now(),
                    ]);
                    $this->error("{$device->company?->name}: {$e->getMessage()}");
                }
            });

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
