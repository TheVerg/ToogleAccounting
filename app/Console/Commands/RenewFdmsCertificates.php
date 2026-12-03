<?php

namespace App\Console\Commands;

use App\Models\FiscalDevice;
use App\Services\Fdms\DeviceRegistrationService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Renews FDMS device certificates before they expire. ZIMRA issues them
 * for months, not years; an expired certificate stops every submission
 * for that company. Runs daily, so a failed attempt (ZIMRA down, receipts
 * still waiting) is retried the next day while fdms:monitor keeps
 * warning about the approaching expiry.
 */
class RenewFdmsCertificates extends Command
{
    protected $signature = 'fdms:renew-certificates {--days= : Renew certificates expiring within this many days}';

    protected $description = 'Renew FDMS device certificates that expire soon';

    public function handle(DeviceRegistrationService $registration): int
    {
        $days = (int) ($this->option('days') ?? config('services.fdms.certificate_renew_days', 30));
        $failed = false;

        FiscalDevice::where('status', 'active')
            ->whereNotNull('certificate_valid_until')
            ->whereDate('certificate_valid_until', '<=', today()->addDays($days))
            ->with('company:id,name')
            ->get()
            ->each(function (FiscalDevice $device) use ($registration, &$failed) {
                try {
                    $renewed = $registration->renewCertificate($device);
                    $this->info("{$device->company?->name}: certificate renewed, valid until {$renewed->certificate_valid_until?->toDateString()}.");
                } catch (Throwable $e) {
                    $failed = true;
                    $this->error("{$device->company?->name}: certificate renewal failed: {$e->getMessage()}");
                }
            });

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
