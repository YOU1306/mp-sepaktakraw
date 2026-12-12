<?php

namespace App\Console\Commands;

use DateTimeImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Shakil\AadhaarOffline\Security\CertificateStore;
use Throwable;

#[Signature('app:production-readiness {--first-run : Validate one-time bootstrap credentials}')]
#[Description('Fail unless required production security, delivery, and Aadhaar configuration is present')]
class ProductionReadinessCheck extends Command
{
    public function handle(): int
    {
        $failures = [];

        $this->require(config('app.env') === 'production', 'APP_ENV must be production.', $failures);
        $this->require(config('app.debug') === false, 'APP_DEBUG must be false.', $failures);
        $this->require(str_starts_with((string) config('app.url'), 'https://'), 'APP_URL must use https://.', $failures);
        $this->require(config('security.enforce_https'), 'SECURITY_ENFORCE_HTTPS must be true.', $failures);
        $this->require(config('security.enforce_canonical_host'), 'SECURITY_ENFORCE_CANONICAL_HOST must be true.', $failures);
        $this->require(config('security.csp_enabled'), 'SECURITY_CSP_ENABLED must be true.', $failures);
        $this->require(config('session.secure'), 'SESSION_SECURE_COOKIE must be true.', $failures);
        $this->require(config('queue.default') !== 'sync', 'QUEUE_CONNECTION must use a persistent queue such as redis.', $failures);
        $this->require(config('cache.default') !== 'array', 'CACHE_STORE must use a shared store such as redis.', $failures);
        $this->validateMail($failures);
        if ($this->option('first-run')) {
            $this->validateSuperAdmin($failures);
        }
        $this->validateAadhaarCertificates($failures);

        if ($failures !== []) {
            $this->components->error('Production readiness check failed.');
            foreach ($failures as $failure) {
                $this->line('  - '.$failure);
            }

            return self::FAILURE;
        }

        $this->components->info('Production readiness checks passed.');

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $failures
     */
    protected function validateMail(array &$failures): void
    {
        $mailer = (string) config('mail.default');
        $smtp = (array) config("mail.mailers.$mailer", []);

        $this->require($mailer === 'smtp', 'MAIL_MAILER must be smtp.', $failures);
        $this->require(! empty($smtp['host']), 'MAIL_HOST is required.', $failures);
        $this->require(! empty($smtp['username']), 'MAIL_USERNAME is required.', $failures);
        $this->require(! empty($smtp['password']), 'MAIL_PASSWORD is required.', $failures);
        $this->require(
            filter_var(config('mail.from.address'), FILTER_VALIDATE_EMAIL) !== false,
            'MAIL_FROM_ADDRESS must be a valid email address.',
            $failures,
        );
    }

    /**
     * @param  list<string>  $failures
     */
    protected function validateSuperAdmin(array &$failures): void
    {
        $email = (string) config('bootstrap.super_admin.email');
        $password = (string) config('bootstrap.super_admin.password');

        $this->require(
            filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
            'SUPER_ADMIN_EMAIL must be a valid email address.',
            $failures,
        );
        $this->require(
            strlen($password) >= 12
                && preg_match('/[a-z]/', $password)
                && preg_match('/[A-Z]/', $password)
                && preg_match('/\d/', $password)
                && preg_match('/[^A-Za-z0-9]/', $password),
            'SUPER_ADMIN_PASSWORD must have 12+ characters with upper/lower-case, number, and symbol.',
            $failures,
        );
    }

    /**
     * @param  list<string>  $failures
     */
    protected function validateAadhaarCertificates(array &$failures): void
    {
        $paths = (array) config('services.aadhaar.offline_certificates', []);
        $trustedFingerprints = (array) config('services.aadhaar.offline_certificate_fingerprints', []);

        if ($paths === []) {
            $failures[] = 'AADHAAR_OFFLINE_CERTIFICATES must contain at least one UIDAI certificate path.';

            return;
        }

        try {
            $descriptions = CertificateStore::fromPaths($paths)->describe();
        } catch (Throwable $exception) {
            $failures[] = 'UIDAI certificate configuration is invalid: '.$exception->getMessage();

            return;
        }

        $hasCurrentCertificate = false;
        $now = new DateTimeImmutable;
        foreach ($descriptions as $certificate) {
            $fingerprint = mb_strtoupper(str_replace(':', '', $certificate['fingerprint']));
            if (! in_array($fingerprint, $trustedFingerprints, true)) {
                $failures[] = 'UIDAI certificate fingerprint is not pinned for '.$certificate['source'].'.';
            }

            $validFrom = $certificate['valid_from'];
            $validTo = $certificate['valid_to'];
            if ($validFrom === null || $validTo === null) {
                $failures[] = 'UIDAI certificate validity dates could not be read for '.$certificate['source'].'.';
            } elseif ($validFrom <= $now && $validTo >= $now) {
                $hasCurrentCertificate = true;
            }
        }

        $this->require(
            $hasCurrentCertificate,
            'At least one configured UIDAI certificate must be currently valid.',
            $failures,
        );
    }

    /**
     * @param  list<string>  $failures
     */
    protected function require(bool $condition, string $message, array &$failures): void
    {
        if (! $condition) {
            $failures[] = $message;
        }
    }
}
