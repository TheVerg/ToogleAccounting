<?php

namespace App\Services\Fdms;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\FiscalDevice;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Registers this software as a Virtual Fiscal Device with FDMS: generate
 * an RSA-2048 keypair locally (the private key never leaves the server),
 * send a CSR with the one-time activation key, store the issued
 * certificate, and snapshot the taxpayer configuration.
 */
class DeviceRegistrationService
{
    public function __construct(protected FdmsClient $client) {}

    public function register(Company $company, int $deviceId, string $activationKey, string $serialNo, string $environment): FiscalDevice
    {
        [$privateKeyPem, $csrPem] = $this->generateKeyAndCsr($deviceId, $serialNo);

        $certificate = $this->client->registerDevice($deviceId, $environment, $activationKey, $csrPem);

        $device = FiscalDevice::updateOrCreate(
            ['company_id' => $company->id, 'environment' => $environment],
            [
                'device_id' => $deviceId,
                'serial_no' => $serialNo,
                'model_name' => config('services.fdms.model_name'),
                'model_version' => config('services.fdms.model_version'),
                'status' => 'active',
                'certificate' => $certificate,
                'private_key' => $privateKeyPem,
            ],
        );

        // A brand-new device starts from the platform defaults; re-registering
        // keeps whatever the company's owner already chose.
        if ($device->wasRecentlyCreated) {
            $device->update([
                'auto_close_enabled' => (bool) config('services.fdms.auto_close_enabled', true),
                'auto_close_time' => config('services.fdms.auto_close_time', '23:30'),
            ]);
        }

        // Confirmation + operating data: taxpayer name/TIN/branch, the
        // applicable taxes as ZIMRA knows them, and the QR base URL.
        try {
            $config = $this->client->getConfig($device);
            $device->update([
                'config' => $config,
                'certificate_valid_until' => isset($config['certificateValidTill'])
                    ? substr((string) $config['certificateValidTill'], 0, 10)
                    : null,
            ]);
        } catch (RuntimeException) {
            // Registration succeeded; config can be fetched later.
        }

        return $device->fresh();
    }

    /**
     * Renew the device certificate before it expires (FDMS IssueCertificate):
     * a fresh key pair and CSR, authenticated with the current certificate.
     *
     * Refused while any receipt is still unsubmitted: those payloads are
     * signed with the current key, and once the certificate changes FDMS
     * would no longer match them. That check and the swap both happen under
     * the device row lock that receipt numbering also takes, so no receipt
     * can be signed with a key that is being replaced.
     *
     * The new key is saved before ZIMRA is asked, and if ZIMRA issues a
     * certificate but saving it fails, it is saved again outside the failed
     * transaction — the key and certificate are never only in memory.
     */
    public function renewCertificate(FiscalDevice $device): FiscalDevice
    {
        [$privateKeyPem, $csrPem] = $this->generateKeyAndCsr((int) $device->device_id, $device->serial_no);
        FiscalDevice::whereKey($device->id)->update(['renewal_private_key' => $privateKeyPem]);

        $issued = null;
        try {
            return DB::transaction(function () use ($device, $privateKeyPem, $csrPem, &$issued) {
                $device = FiscalDevice::whereKey($device->id)->lockForUpdate()->firstOrFail();

                if ($device->receipts()->whereIn('status', ['pending', 'failed'])->exists()) {
                    throw new RuntimeException(
                        'Submit or resolve the receipts still waiting for ZIMRA before renewing the certificate.'
                    );
                }

                $issued = $this->client->issueCertificate($device, $csrPem);

                return $this->installCertificate($device, $issued, $privateKeyPem);
            });
        } catch (Throwable $e) {
            if ($issued === null) {
                // ZIMRA issued nothing: the current certificate and key stand.
                FiscalDevice::whereKey($device->id)->update(['renewal_private_key' => null]);

                throw $e;
            }

            report($e);

            return $this->installCertificate(FiscalDevice::findOrFail($device->id), $issued, $privateKeyPem);
        }
    }

    protected function installCertificate(FiscalDevice $device, string $certificate, string $privateKeyPem): FiscalDevice
    {
        $oldExpiry = $device->certificate_valid_until?->toDateString();

        $device->update([
            'certificate' => $certificate,
            'private_key' => $privateKeyPem,
            'renewal_private_key' => null,
            'certificate_valid_until' => self::certificateExpiry($certificate) ?? $device->certificate_valid_until,
        ]);

        AuditLog::record('fiscal_certificate_renewed', $device, [
            'certificate_valid_until' => ['old' => $oldExpiry, 'new' => $device->certificate_valid_until?->toDateString()],
        ], $device->company_id);

        return $device->fresh();
    }

    /** Expiry date (Y-m-d) read from the certificate itself, or null if unreadable. */
    public static function certificateExpiry(string $certificatePem): ?string
    {
        $parsed = @openssl_x509_parse($certificatePem);

        return isset($parsed['validTo_time_t']) ? date('Y-m-d', $parsed['validTo_time_t']) : null;
    }

    /**
     * RSA-2048 + SHA-256 CSR with the mandated subject:
     * CN=ZIMRA-{serialNo}-{deviceId zero-padded to 10 digits}.
     */
    protected function generateKeyAndCsr(int $deviceId, string $serialNo): array
    {
        $args = self::opensslArgs() + [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'digest_alg' => 'sha256',
        ];

        $key = openssl_pkey_new($args);
        if ($key === false) {
            throw new RuntimeException('Could not generate the device keypair: '.openssl_error_string());
        }

        $commonName = sprintf('ZIMRA-%s-%s', $serialNo, str_pad((string) $deviceId, 10, '0', STR_PAD_LEFT));

        $csr = openssl_csr_new(
            [
                'commonName' => $commonName,
                'countryName' => 'ZW',
                'organizationName' => 'Zimbabwe Revenue Authority',
                'stateOrProvinceName' => 'Zimbabwe',
            ],
            $key,
            $args,
        );
        if ($csr === false) {
            throw new RuntimeException('Could not generate the certificate request: '.openssl_error_string());
        }

        openssl_pkey_export($key, $privateKeyPem, null, self::opensslArgs());
        openssl_csr_export($csr, $csrPem);

        return [$privateKeyPem, $csrPem];
    }

    /**
     * Windows PHP builds often ship without a default OpenSSL config;
     * point at the bundled one when the environment doesn't.
     */
    public static function opensslArgs(): array
    {
        if (getenv('OPENSSL_CONF') !== false) {
            return [];
        }

        foreach ([
            dirname(PHP_BINARY).'/extras/ssl/openssl.cnf',
            dirname(PHP_BINARY).'/extras/openssl/openssl.cnf',
        ] as $cnf) {
            if (is_file($cnf)) {
                return ['config' => $cnf];
            }
        }

        return [];
    }
}
