<?php

declare(strict_types=1);

namespace App\Tests\Regression;

use PHPUnit\Framework\TestCase;

/**
 * Keeps the regression gates honest: every fixed bug in tests/Regression/gates.php has at least one
 * test, every listed test exists, and every listed PHPUnit test is in phpunit.dist.xml's "regression"
 * suite (the suite bin/regression-gate and CI run). Deleting or un-listing a gate makes this fail.
 */
final class RegressionGatesTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    /** @return array<int, array{title: string, tests: list<string>}> */
    private static function gates(): array
    {
        return require __DIR__ . '/gates.php';
    }

    public function testEveryFixedBugHasAtLeastOneGateTest(): void
    {
        foreach (self::gates() as $task => $gate) {
            self::assertNotSame('', trim($gate['title']), "#$task has no title");
            self::assertNotEmpty($gate['tests'], "#$task has no gate test");
        }
    }

    public function testEveryGateTestExists(): void
    {
        foreach (self::gates() as $task => $gate) {
            foreach ($gate['tests'] as $file) {
                self::assertMatchesRegularExpression('#^tests/.+(Test|Cest)\.php$#', $file, "#$task: $file is not a test file");
                self::assertFileExists(self::ROOT . '/' . $file, "#$task's gate test $file was deleted or moved");
            }
        }
    }

    public function testEveryGateUnitTestIsInTheRegressionSuite(): void
    {
        $xml = simplexml_load_file(self::ROOT . '/phpunit.dist.xml');
        self::assertNotFalse($xml);
        $suite = $xml->xpath('//testsuite[@name="regression"]/file');
        self::assertNotEmpty($suite, 'phpunit.dist.xml has no "regression" suite');
        $listed = array_map(static fn (\SimpleXMLElement $f): string => trim((string) $f), $suite);

        foreach (self::gates() as $task => $gate) {
            foreach ($gate['tests'] as $file) {
                if (str_ends_with($file, 'Test.php')) {
                    self::assertContains($file, $listed, "#$task's gate test $file is not in the regression suite, so bin/regression-gate and CI skip it");
                }
            }
        }
        self::assertContains('tests/Regression/RegressionGatesTest.php', $listed, 'this guard must run with the gates');
    }
}
