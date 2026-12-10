<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Contact;
use App\Models\FiscalDevice;
use App\Models\Invoice;
use App\Models\TaxRate;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\ChartOfAccountsService;
use App\Services\Fdms\DeviceRegistrationService;
use App\Services\Fdms\FiscalisationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Automatic fiscal-day close is each company's own setting, chosen by the
 * organisation owner (system-admin); times are Harare (FDMS) time.
 */
class FiscalDayAutoCloseTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        // The platform defaults for new devices, independent of the local .env.
        config(['services.fdms.auto_close_enabled' => true, 'services.fdms.auto_close_time' => '23:30']);

        $this->company = Company::create(['name' => 'Fiscal Co', 'code' => 'F', 'type' => 'holding', 'currency' => 'USD']);
        app(ChartOfAccountsService::class)->seedDefaultChart($this->company);
    }

    protected function fakeFdms(bool $submitFails = false, bool $closeFailsOnce = false, array $status = []): void
    {
        Http::fake([
            '*/Public/v1/*/RegisterDevice' => Http::response(['certificate' => '-----BEGIN CERTIFICATE-----FAKE-----END CERTIFICATE-----']),
            '*/Device/v1/*/GetConfig' => Http::response([
                'taxPayerName' => 'Fiscal Co (Pvt) Ltd', 'qrUrl' => 'https://fdmstest.zimra.co.zw',
                'applicableTaxes' => [
                    ['taxID' => 1, 'taxName' => 'Exempt'],
                    ['taxID' => 517, 'taxPercent' => 15.5, 'taxName' => 'Standard rated 15.5%'],
                ],
                'taxPayerDayMaxHrs' => 24, 'taxpayerDayEndNotificationHrs' => 2,
            ]),
            '*/Device/v1/*/OpenDay' => Http::response(['fiscalDayNo' => 1]),
            '*/Device/v1/*/SubmitReceipt' => $submitFails
                ? Http::response('FDMS unavailable', 503)
                : Http::response(['receiptID' => 1]),
            '*/Device/v1/*/CloseDay' => $closeFailsOnce
                ? Http::sequence()->push('FDMS unavailable', 503)->push(['operationID' => 'OP3'])
                : Http::response(['operationID' => 'OP3']),
            '*/Device/v1/*/GetStatus' => Http::response($status + ['fiscalDayStatus' => 'FiscalDayOpened']),
        ]);
    }

    protected function at(string $harareTime): void
    {
        $this->travelTo(Carbon::parse($harareTime, 'Africa/Harare'));
    }

    protected function registerDevice(): FiscalDevice
    {
        return app(DeviceRegistrationService::class)
            ->register($this->company, 40492, '00409983', 'TOOGLEFDMS0002', 'test');
    }

    protected function openDayAt(FiscalDevice $device, string $harareTime): void
    {
        $this->at($harareTime);
        app(FiscalisationService::class)->openDay($device->fresh());
    }

    protected function closeDaySent(): bool
    {
        return Http::recorded(fn (HttpRequest $request) => str_ends_with($request->url(), '/CloseDay'))->isNotEmpty();
    }

    protected function owner(): User
    {
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        $owner = User::factory()->create(['current_company_id' => $this->company->id]);
        setPermissionsTeamId($this->company->id);
        $owner->assignRole('system-admin');

        return $owner;
    }

    public function test_a_new_device_closes_automatically_at_2330_by_default(): void
    {
        $this->fakeFdms();
        $device = $this->registerDevice();

        $this->assertTrue($device->auto_close_enabled);
        $this->assertSame('23:30', $device->auto_close_time);
    }

    public function test_the_day_closes_once_the_company_close_time_has_passed(): void
    {
        $this->fakeFdms();
        $device = $this->registerDevice();
        $this->openDayAt($device, '2026-12-03 09:00');

        $this->at('2026-12-03 23:25');
        $this->artisan('fdms:auto-close')->assertSuccessful();
        $this->assertFalse($this->closeDaySent());
        $this->assertNotNull($device->fresh()->openDay());

        $this->at('2026-12-03 23:35');
        $this->artisan('fdms:auto-close')->assertSuccessful();
        $this->assertTrue($this->closeDaySent());
        $this->assertNull($device->fresh()->openDay());
    }

    public function test_each_company_uses_its_own_close_time(): void
    {
        $this->fakeFdms();
        $device = $this->registerDevice();
        $device->update(['auto_close_time' => '17:00']);
        $this->openDayAt($device, '2026-12-03 08:00');

        $this->at('2026-12-03 17:05');
        $this->artisan('fdms:auto-close')->assertSuccessful();

        $this->assertNull($device->fresh()->openDay());
    }

    public function test_nothing_closes_when_the_owner_turned_automatic_close_off(): void
    {
        $this->fakeFdms();
        $device = $this->registerDevice();
        $device->update(['auto_close_enabled' => false]);
        $this->openDayAt($device, '2026-12-03 09:00');

        $this->at('2026-12-04 08:00');
        $this->artisan('fdms:auto-close')->assertSuccessful();

        $this->assertFalse($this->closeDaySent());
        $this->assertNotNull($device->fresh()->openDay());
    }

    public function test_a_day_opened_after_the_close_time_waits_for_the_next_one(): void
    {
        $this->fakeFdms();
        $device = $this->registerDevice();
        $this->openDayAt($device, '2026-12-03 23:40');

        $this->at('2026-12-03 23:55');
        $this->artisan('fdms:auto-close')->assertSuccessful();
        $this->assertNotNull($device->fresh()->openDay());

        $this->at('2026-12-04 23:35');
        $this->artisan('fdms:auto-close')->assertSuccessful();
        $this->assertNull($device->fresh()->openDay());
    }

    public function test_a_day_left_open_while_auto_close_was_off_closes_once_switched_on(): void
    {
        $this->fakeFdms();
        $device = $this->registerDevice();
        $device->update(['auto_close_enabled' => false]);
        $this->openDayAt($device, '2026-12-03 09:00');

        $this->at('2026-12-04 10:00');
        $device->fresh()->update(['auto_close_enabled' => true]);
        $this->artisan('fdms:auto-close')->assertSuccessful();

        $this->assertNull($device->fresh()->openDay());
    }

    public function test_a_blocked_close_is_recorded_and_the_day_stays_open(): void
    {
        $this->fakeFdms(submitFails: true);
        $device = $this->registerDevice();
        $this->at('2026-12-03 09:00');
        try {
            app(FiscalisationService::class)->fiscalise($this->issueInvoice());
        } catch (\Throwable) {
            // The receipt is left 'failed' for the job to retry.
        }

        $this->at('2026-12-03 23:35');
        $this->artisan('fdms:auto-close')->assertFailed();

        $device->refresh();
        $this->assertNotNull($device->openDay());
        $this->assertStringContainsString('Resolve all pending, failed, or invalid', $device->auto_close_error);
        $this->assertNotNull($device->auto_close_failed_at);
        $this->assertFalse($this->closeDaySent());
    }

    /**
     * A CloseDay call that fails at ZIMRA (network, 5xx) used to mark the day
     * "failed", which nothing could close or replace — the company could not
     * fiscalise again. The day now stays open and the next run closes it.
     */
    public function test_a_close_that_fails_at_zimra_is_retried_on_the_next_run(): void
    {
        $this->fakeFdms(closeFailsOnce: true);
        $device = $this->registerDevice();
        $this->openDayAt($device, '2026-12-03 09:00');

        $this->at('2026-12-03 23:35');
        $this->artisan('fdms:auto-close')->assertFailed();
        $day = $device->fresh()->openDay();
        $this->assertNotNull($day, 'the day must still be open after a failed close');
        $this->assertStringContainsString('Closing failed', $day->error);

        $this->at('2026-12-03 23:40');
        $this->artisan('fdms:auto-close')->assertSuccessful();
        $this->assertSame('closed', $day->fresh()->status);
        $this->assertNull($device->fresh()->auto_close_error);
    }

    public function test_a_day_left_failed_by_the_old_code_can_still_be_closed(): void
    {
        $this->fakeFdms();
        $device = $this->registerDevice();
        $this->openDayAt($device, '2026-12-03 09:00');
        $day = $device->fresh()->openDay();
        $day->update(['status' => 'failed', 'error' => 'timeout']);

        $this->at('2026-12-03 23:35');
        $this->artisan('fdms:auto-close')->assertSuccessful();
        $this->assertSame('closed', $day->fresh()->status);
    }

    public function test_a_close_zimra_rejects_after_accepting_it_reopens_the_day(): void
    {
        $this->fakeFdms(status: ['fiscalDayStatus' => 'FiscalDayCloseFailed', 'lastFiscalDayNo' => 1, 'fiscalDayClosingErrorCode' => 'CountersMismatch']);
        $device = $this->registerDevice();
        $this->openDayAt($device, '2026-12-03 09:00');
        $day = $device->fresh()->openDay();
        $day->update(['status' => 'closed', 'closed_at' => now()]);

        app(FiscalisationService::class)->syncStatus($device->fresh());

        $this->assertSame('open', $day->fresh()->status);
        $this->assertStringContainsString('CountersMismatch', $day->fresh()->error);
    }

    public function test_only_the_organisation_owner_can_change_automatic_close(): void
    {
        $this->fakeFdms();
        $device = $this->registerDevice();
        $owner = $this->owner();

        $accountant = User::factory()->create(['current_company_id' => $this->company->id]);
        $accountant->companies()->attach($this->company->id);
        $accountant->assignRole('accountant');

        // Staff can see how the day is closed, but not change it.
        $this->actingAs($accountant)->get('/settings/fiscalisation')->assertOk();
        $this->actingAs($accountant)
            ->put('/settings/fiscalisation/auto-close', ['auto_close_enabled' => false])
            ->assertForbidden();

        $this->actingAs($owner)
            ->put('/settings/fiscalisation/auto-close', ['auto_close_enabled' => true, 'auto_close_time' => '25:00'])
            ->assertSessionHasErrors('auto_close_time');

        $this->actingAs($owner)
            ->put('/settings/fiscalisation/auto-close', ['auto_close_enabled' => true, 'auto_close_time' => '18:15'])
            ->assertRedirect();
        $this->assertSame('18:15', $device->fresh()->auto_close_time);

        $this->actingAs($owner)
            ->put('/settings/fiscalisation/auto-close', ['auto_close_enabled' => false])
            ->assertRedirect();
        $device->refresh();
        $this->assertFalse($device->auto_close_enabled);
        $this->assertSame('18:15', $device->auto_close_time, 'switching off keeps the chosen time');

        $this->assertDatabaseHas('audit_logs', [
            'auditable_type' => $device->getMorphClass(),
            'auditable_id' => $device->id,
            'user_id' => $owner->id,
            'action' => 'updated',
        ]);
    }

    protected function issueInvoice(): Invoice
    {
        $vat = TaxRate::create(['name' => 'VAT 15.5%', 'rate' => 15.5, 'is_active' => true, 'zimra_tax_id' => 517]);
        $client = Contact::create(['company_id' => $this->company->id, 'name' => 'Client', 'type' => 'customer']);
        $invoice = Invoice::create([
            'company_id' => $this->company->id, 'contact_id' => $client->id,
            'invoice_no' => 'INV-1', 'issue_date' => '2026-12-03', 'status' => 'draft',
            'subtotal' => 100, 'tax_rate_id' => $vat->id, 'tax_amount' => 15.5, 'total' => 115.5, 'currency' => 'USD',
        ]);
        $invoice->items()->create([
            'account_id' => app(ChartOfAccountsService::class)->find($this->company, '4000')->id,
            'description' => 'Consulting', 'quantity' => 1, 'unit_price' => 100, 'amount' => 100,
        ]);
        $user = User::factory()->create();

        return app(AccountingService::class)
            ->issueInvoice($invoice->fresh(['items', 'contact', 'company']), $user->id)
            ->load(['items.account', 'taxRate', 'contact']);
    }
}
