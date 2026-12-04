<?php

declare(strict_types=1);

namespace App\Tests\Deploy;

use App\Deploy\ProdEnvCheck;
use PHPUnit\Framework\TestCase;

/** What app:verify-prod-env (run by bin/rbx-install.sh on every install and update) refuses and warns about. */
final class ProdEnvCheckTest extends TestCase
{
    /** @return array<string, string> */
    private static function good(): array
    {
        return [
            'APP_ENV' => 'prod', 'APP_SECRET' => str_repeat('a', 64), 'ADMIN_HOST' => 'admin.shop.example.com',
            'CUSTOMER_HOST' => 'shop.example.com', 'DATABASE_URL' => 'sqlite:///%kernel.project_dir%/var/data_%kernel.environment%.db',
            'MAILER_DSN' => 'smtp://u:p@smtp.example.com:587', 'MAILER_FROM' => 'noreply@shop.example.com',
        ];
    }

    public function testAGoodEnvironmentHasNoErrorsAndNoWarnings(): void
    {
        self::assertSame(['errors' => [], 'warnings' => []], ProdEnvCheck::inspect(self::good()));
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function badProvider(): iterable
    {
        yield 'not prod' => [['APP_ENV' => 'dev'], 'APP_ENV must be "prod".'];
        yield 'no secret' => [['APP_SECRET' => ''], 'APP_SECRET is not set.'];
        yield 'short secret' => [['APP_SECRET' => 'short'], 'APP_SECRET is shorter than 32 characters.'];
        yield '31 character secret' => [['APP_SECRET' => str_repeat('x', 31)], 'APP_SECRET is shorter than 32 characters.'];
        yield 'no admin host' => [['ADMIN_HOST' => ''], 'ADMIN_HOST is not set.'];
        yield 'no customer host' => [['CUSTOMER_HOST' => ' '], 'CUSTOMER_HOST is not set.'];
        yield 'admin on localhost' => [['ADMIN_HOST' => 'localhost'], 'ADMIN_HOST is still localhost.'];
        yield 'admin .localhost' => [['ADMIN_HOST' => 'admin.localhost'], 'ADMIN_HOST is still admin.localhost.'];
        yield 'customer on 127.0.0.1' => [['CUSTOMER_HOST' => '127.0.0.1'], 'CUSTOMER_HOST is still 127.0.0.1.'];
        yield 'mysql' => [['DATABASE_URL' => 'mysql://u:p@h/db'], 'DATABASE_URL must be a SQLite URL.'];
        yield 'no database url' => [['DATABASE_URL' => ''], 'DATABASE_URL must be a SQLite URL.'];
    }

    /**
     * @param array<string, string> $change
     *
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('badProvider')]
    public function testEachBrokenSettingIsAnError(array $change, string $error): void
    {
        $result = ProdEnvCheck::inspect($change + self::good());

        self::assertContains($error, $result['errors']);
    }

    public function testAMissingMailerIsOnlyAWarning(): void
    {
        $result = ProdEnvCheck::inspect(['MAILER_DSN' => 'null://null', 'MAILER_FROM' => ''] + self::good());

        self::assertSame([], $result['errors']);
        self::assertCount(2, $result['warnings']);
        self::assertStringContainsString('MAILER_DSN', $result['warnings'][0]);
        self::assertStringContainsString('MAILER_FROM', $result['warnings'][1]);
    }

    public function testNonScalarValuesCountAsUnset(): void
    {
        self::assertContains('APP_SECRET is not set.', ProdEnvCheck::inspect(['APP_SECRET' => ['x']] + self::good())['errors']);
    }
}
