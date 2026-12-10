<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\FiscalDevice;
use App\Models\FiscalReceipt;
use App\Models\User;
use App\Services\ChartOfAccountsService;
use App\Services\Fdms\DeviceRegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * FDMS certificates last months; IssueCertificate renews one for a new key
 * pair, authenticated with the current certificate.
 */
class FdmsCertificateRenewalTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Fiscal Co', 'code' => 'F', 'type' => 'holding', 'currency' => 'USD']);
        app(ChartOfAccountsService::class)->seedDefaultChart($this->company);
    }

    /** A real (self-signed) certificate valid for $days, so its expiry can be read. */
    protected function certificateValidFor(int $days): string
    {
        $args = DeviceRegistrationService::opensslArgs() + ['digest_alg' => 'sha256', 'private_key_bits' => 2048];
        $key = openssl_pkey_new($args);
        $csr = openssl_csr_new(['commonName' => 'ZIMRA-SN-0000040492'], $key, $args);
        openssl_x509_export(openssl_csr_sign($csr, null, $key, $days, $args), $pem);

        return $pem;
    }

    protected function fakeFdms(string $renewedCertificate): void
    {
        Http::fake([
            '*/Public/v1/*/RegisterDevice' => Http::response(['certificate' => $this->certificateValidFor(20)]),
            '*/Device/v1/*/GetConfig' => Http::response(['taxPayerName' => 'Fiscal Co', 'applicableTaxes' => []]),
            '*/Device/v1/*/IssueCertificate' => Http::response(['certificate' => $renewedCertificate]),
        ]);
    }

    protected function device(): FiscalDevice
    {
        $device = app(DeviceRegistrationService::class)->register($this->company, 40492, '00409983', 'SN', 'test');
        $device->update(['certificate_valid_until' => today()->addDays(20)]);

        return $device->fresh();
    }

    public function test_renewal_replaces_the_certificate_and_key_and_reads_the_new_expiry(): void
    {
        $renewed = $this->certificateValidFor(180);
        $this->fakeFdms($renewed);
        $device = $this->device();
        $oldKey = $device->private_key;

        $device = app(DeviceRegistrationService::class)->renewCertificate($device);

        $this->assertSame($renewed, $device->certificate);
        $this->assertNotSame($oldKey, $device->private_key, 'a fresh key pair is generated');
        $this->assertSame(today()->addDays(180)->toDateString(), $device->certificate_valid_until->toDateString());

        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/Device/v1/40492/IssueCertificate')
            && str_contains($request['certificateRequest'], 'BEGIN CERTIFICATE REQUEST'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'fiscal_certificate_renewed', 'auditable_id' => $device->id]);
    }

    public function test_renewal_waits_while_receipts_signed_with_the_old_key_are_unsubmitted(): void
    {
        $this->fakeFdms($this->certificateValidFor(180));
        $device = $this->device();
        $day = $device->days()->create(['fiscal_day_no' => 1, 'status' => 'open', 'opened_at' => now()]);
        FiscalReceipt::create([
            'fiscal_device_id' => $device->id, 'fiscal_day_id' => $day->id, 'receipt_type' => 'FiscalInvoice',
            'currency' => 'USD', 'receipt_counter' => 1, 'receipt_global_no' => 1, 'invoice_no' => 'INV-1',
            'receipt_date' => now(), 'total' => 10, 'payload' => [], 'hash' => 'h', 'device_signature' => 's',
            'status' => 'pending',
        ]);
        $certificate = $device->certificate;

        try {
            app(DeviceRegistrationService::class)->renewCertificate($device);
            $this->fail('Renewal should wait for unsubmitted receipts.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('receipts still waiting', $e->getMessage());
        }

        $this->assertSame($certificate, $device->fresh()->certificate);
        Http::assertNotSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/IssueCertificate'));
    }

    public function test_a_renewal_zimra_refuses_keeps_the_current_certificate_and_key(): void
    {
        Http::fake([
            '*/Public/v1/*/RegisterDevice' => Http::response(['certificate' => $this->certificateValidFor(20)]),
            '*/Device/v1/*/GetConfig' => Http::response(['taxPayerName' => 'Fiscal Co', 'applicableTaxes' => []]),
            '*/Device/v1/*/IssueCertificate' => Http::response('FDMS unavailable', 503),
        ]);
        $device = $this->device();
        $before = $device->only(['certificate', 'private_key']);

        try {
            app(DeviceRegistrationService::class)->renewCertificate($device);
            $this->fail('A refused renewal must throw.');
        } catch (\Throwable) {
        }

        $device = FiscalDevice::findOrFail($device->id);
        $this->assertSame($before, $device->only(['certificate', 'private_key']));
        $this->assertNull($device->renewal_private_key);
    }

    public function test_the_daily_command_renews_only_certificates_expiring_soon(): void
    {
        $this->fakeFdms($this->certificateValidFor(180));
        $expiring = $this->device();

        $other = Company::create(['name' => 'Later Co', 'code' => 'L', 'type' => 'holding', 'currency' => 'USD']);
        $later = app(DeviceRegistrationService::class)->register($other, 40493, '1', 'SN2', 'test');
        $later->update(['certificate_valid_until' => today()->addDays(90)]);
        $laterCertificate = $later->fresh()->certificate;

        $this->artisan('fdms:renew-certificates')->assertSuccessful();

        $this->assertSame(today()->addDays(180)->toDateString(), $expiring->fresh()->certificate_valid_until->toDateString());
        $this->assertSame($laterCertificate, $later->fresh()->certificate);
    }

    public function test_only_the_organisation_owner_can_renew_from_the_page(): void
    {
        $this->fakeFdms($this->certificateValidFor(180));
        $this->device();
        $this->seed(\Database\Seeders\RolesAndPermissionsSeeder::class);
        setPermissionsTeamId($this->company->id);

        $accountant = User::factory()->create(['current_company_id' => $this->company->id]);
        $accountant->companies()->attach($this->company->id);
        $accountant->assignRole('accountant');
        $this->actingAs($accountant)->post('/settings/fiscalisation/renew-certificate')->assertForbidden();

        $owner = User::factory()->create(['current_company_id' => $this->company->id]);
        $owner->assignRole('system-admin');
        $this->actingAs($owner)->post('/settings/fiscalisation/renew-certificate')
            ->assertRedirect()->assertSessionHas('success');
    }
}
