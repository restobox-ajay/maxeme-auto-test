<?php

declare(strict_types=1);

namespace App\Tests\Upload;

use App\EventSubscriber\UploadTooLargeSubscriber;
use App\Service\UploadLimit;
use App\Validation\Constraint\ValidCsvUpload;
use App\Validation\Constraint\ValidProductRequest;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Symfony\Component\Validator\Validation;

/** QA 874: oversized product images and CSV imports are refused as "too big", with the limit, never a 500 or "not a valid CSV". */
final class UploadTooLargeTest extends TestCase
{
    protected function tearDown(): void
    {
        UploadLimit::overrideIni([]);
    }

    private function ini(string $upload, string $post): void
    {
        UploadLimit::overrideIni(['upload_max_filesize' => $upload, 'post_max_size' => $post]);
    }

    /** What PHP hands over for a file above upload_max_filesize: an UploadedFile flagged UPLOAD_ERR_INI_SIZE with nothing behind it. */
    private function refusedBigFile(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'up');

        return new UploadedFile($path, 'big.csv', null, UPLOAD_ERR_INI_SIZE, true);
    }

    /** @return list<string> */
    private function messages(object $violations): array
    {
        return array_map(static fn ($violation): string => (string) $violation->getMessage(), iterator_to_array($violations));
    }

    public function testIniSizesAreReadAndClamped(): void
    {
        self::assertSame(2 * 1024 * 1024, UploadLimit::iniBytes('2M'));
        self::assertSame(0, UploadLimit::iniBytes('0'));
        $this->ini('3M', '8M');
        self::assertSame(3 * 1024 * 1024, UploadLimit::maxBytes(5 * 1024 * 1024), 'PHP\'s smaller limit wins over the app cap');
        $this->ini('20M', '32M');
        self::assertSame('5 MB', UploadLimit::maxLabel(5 * 1024 * 1024), 'the app cap wins when PHP allows more');
    }

    public function testCsvAboveThePhpLimitSaysItIsTooBigAndGivesTheLimit(): void
    {
        $this->ini('2M', '8M');
        $messages = $this->messages(Validation::createValidator()->validate($this->refusedBigFile(), new ValidCsvUpload()));

        self::assertCount(1, $messages);
        self::assertStringContainsString('too big', $messages[0]);
        self::assertStringContainsString('2 MB', $messages[0]);
        self::assertStringNotContainsString('valid CSV', $messages[0]);
    }

    public function testProductImageAboveThePhpLimitIsASizeErrorNotACrash(): void
    {
        $this->ini('2M', '8M');
        $violations = Validation::createValidator()->validate('Widget', new ValidProductRequest(
            sku: 'W-1', images: [$this->refusedBigFile()], categoryId: '', entityManager: $this->createStub(EntityManagerInterface::class),
            existingProductId: null, weight: '', costPrice: '', originalPrice: '', salePrice: '', deposit: '',
        ));

        self::assertContains('Each image must be smaller than 2 MB.', $this->messages($violations));
    }

    public function testRequestAbovePostMaxIsRefusedWithAMessageNotACsrfError(): void
    {
        $this->ini('8M', '1M');
        $request = Request::create('/admin/product/import', 'POST', server: ['CONTENT_LENGTH' => 3 * 1024 * 1024]);
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        try {
            (new UploadTooLargeSubscriber())->onKernelRequest($event);
            self::fail('An oversized body must be refused.');
        } catch (ValidationFailedException $exception) {
            $message = (string) $exception->getViolations()[0]->getMessage();
            self::assertStringContainsString('too big', $message);
            self::assertStringContainsString('1 MB', $message);
        }

        // A normal-size request, or one whose fields arrived, is left alone.
        $small = Request::create('/x', 'POST', ['a' => 'b'], server: ['CONTENT_LENGTH' => 100]);
        (new UploadTooLargeSubscriber())->onKernelRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $small, HttpKernelInterface::MAIN_REQUEST));
        $this->addToAssertionCount(1);
    }
}
