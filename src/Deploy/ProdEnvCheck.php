<?php

declare(strict_types=1);

namespace App\Deploy;

/**
 * The settings a production install cannot run without: bin/rbx-install.sh runs app:verify-prod-env after compiling .env.local.php
 * and stops the install or update when this reports an error. Pure: it only reads the array.
 */
final class ProdEnvCheck
{
    private const REQUIRED = ['APP_SECRET', 'ADMIN_HOST', 'CUSTOMER_HOST'];

    /**
     * @param array<string, mixed> $env
     *
     * @return array{errors: list<string>, warnings: list<string>}
     */
    public static function inspect(array $env): array
    {
        $value = static fn (string $key): string => trim(\is_scalar($env[$key] ?? null) ? (string) $env[$key] : '');
        $errors = [];
        $warnings = [];

        if ($value('APP_ENV') !== 'prod') {
            $errors[] = 'APP_ENV must be "prod".';
        }
        foreach (self::REQUIRED as $key) {
            if ($value($key) === '') {
                $errors[] = $key . ' is not set.';
            }
        }
        if ($value('APP_SECRET') !== '' && \strlen($value('APP_SECRET')) < 32) {
            $errors[] = 'APP_SECRET is shorter than 32 characters.';
        }
        foreach (['ADMIN_HOST', 'CUSTOMER_HOST'] as $key) {
            $host = strtolower($value($key));
            if ($host !== '' && ($host === 'localhost' || $host === '127.0.0.1' || str_ends_with($host, '.localhost'))) {
                $errors[] = $key . ' is still ' . $value($key) . '.';
            }
        }
        if ($value('ADMIN_HOST') !== '' && strtolower($value('ADMIN_HOST')) === strtolower($value('CUSTOMER_HOST'))) {
            $warnings[] = 'ADMIN_HOST and CUSTOMER_HOST are the same host.';
        }
        // .env supplies the default (the SQLite file under var/), so a console run always sees one; the installer and updater only handle SQLite.
        if (!str_starts_with($value('DATABASE_URL'), 'sqlite:')) {
            $errors[] = 'DATABASE_URL must be a SQLite URL.';
        }
        if ($value('MAILER_DSN') === '' || str_starts_with($value('MAILER_DSN'), 'null:')) {
            $warnings[] = 'MAILER_DSN is the null transport: no email will be sent.';
        }
        if ($value('MAILER_FROM') === '') {
            $warnings[] = 'MAILER_FROM is not set: outbound email has no From address.';
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }
}
