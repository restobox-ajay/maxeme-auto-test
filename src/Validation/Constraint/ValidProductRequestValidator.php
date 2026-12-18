<?php

declare(strict_types=1);

namespace App\Validation\Constraint;

use App\Entity\ProductCategory;
use App\Entity\ProductCore;
use App\Maxeme\Validation\AmountTier;
use App\Service\UploadLimit;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/** Line-for-line port of the checks ProductController::validateProductRequest() used to run by hand. */
final class ValidProductRequestValidator extends ConstraintValidator
{
    private const ALLOWED_IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    private const MAX_IMAGE_SIZE_BYTES = 5 * 1024 * 1024;
    private const MAX_NAME = 255;
    private const MAX_SKU = 80;
    private const MAX_AMOUNT = 999999.99;

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ValidProductRequest) {
            throw new UnexpectedTypeException($constraint, ValidProductRequest::class);
        }

        if (!is_string($value)) {
            throw new UnexpectedValueException($value, 'string');
        }

        $hasBadMime = false;
        $hasTooLarge = false;
        $hasUploadFailed = false;
        foreach ($constraint->images as $imageFile) {
            // QA 874: PHP refused it for its size (never reached the app as a file): too large, not "a bad type".
            if (!$imageFile->isValid()) {
                if (UploadLimit::exceededPhpLimit($imageFile)) {
                    $hasTooLarge = true;
                } else {
                    $hasUploadFailed = true;
                }
                continue;
            }
            if (!in_array($imageFile->getMimeType(), self::ALLOWED_IMAGE_MIMES, true)) {
                $hasBadMime = true;
            } elseif ($imageFile->getSize() > UploadLimit::maxBytes(self::MAX_IMAGE_SIZE_BYTES)) {
                $hasTooLarge = true;
            }
        }
        if ($hasBadMime) {
            $this->context->buildViolation('Each image must be a JPG, PNG, WebP, or GIF file.')->atPath('images')->addViolation();
        }
        if ($hasTooLarge) {
            $this->context->buildViolation(sprintf('Each image must be smaller than %s.', UploadLimit::maxLabel(self::MAX_IMAGE_SIZE_BYTES)))->atPath('images')->addViolation();
        }
        if ($hasUploadFailed) {
            $this->context->buildViolation('An image did not upload completely. Please choose it again.')->atPath('images')->addViolation();
        }

        if ($value === '') {
            $this->context->buildViolation('Product name is required.')->atPath('name')->addViolation();
        }
        if ($constraint->sku === '') {
            $this->context->buildViolation('SKU is required.')->atPath('sku')->addViolation();
        }

        // QA 682: the columns' own limits (SQLite stored a 1000-character name and a 300-character SKU).
        if (mb_strlen($value) > self::MAX_NAME) {
            $this->context->buildViolation(sprintf('Product name is at most %d characters.', self::MAX_NAME))->atPath('name')->addViolation();
        }
        if (mb_strlen($constraint->sku) > self::MAX_SKU) {
            $this->context->buildViolation(sprintf('SKU is at most %d characters.', self::MAX_SKU))->atPath('sku')->addViolation();
        }

        if ($constraint->sku !== '') {
            // QA 681: "QACH-1001" and "qach-1001" are the same SKU (the SKU arrives trimmed).
            $match = $constraint->entityManager->getRepository(ProductCore::class)->createQueryBuilder('p')
                ->andWhere('LOWER(p.sku) = :sku')->setParameter('sku', mb_strtolower($constraint->sku))
                ->setMaxResults(1)->getQuery()->getOneOrNullResult();
            if ($match instanceof ProductCore && ($constraint->existingProductId === null || $match->getId() !== $constraint->existingProductId)) {
                $this->context->buildViolation($match->getSku() === $constraint->sku
                    ? sprintf('SKU "%s" is already in use.', $constraint->sku)
                    : sprintf('SKU "%s" is already in use as "%s" (SKUs ignore capitals).', $constraint->sku, $match->getSku()))->atPath('sku')->addViolation();
            }
        }

        $categoryId = $constraint->categoryId;
        if ($categoryId !== '' && (!ctype_digit($categoryId) || (int) $categoryId <= 0 || !$constraint->entityManager->find(ProductCategory::class, (int) $categoryId) instanceof ProductCategory)) {
            $this->context->buildViolation('Please choose a valid category.')->atPath('category_id')->addViolation();
        }

        foreach ([
            'weight' => ['Weight', $constraint->weight],
            'cost_price' => ['Cost Price', $constraint->costPrice],
            'original_price' => ['Original Price', $constraint->originalPrice],
            'sale_price' => ['Sale Price', $constraint->salePrice],
            'deposit' => ['Deposit', $constraint->deposit],
            'default_price' => ['Price', $constraint->defaultPrice],
        ] as $field => [$label, $raw]) {
            if ($raw !== '' && !self::isNonNegativeNumeric($raw)) {
                $this->context->buildViolation(sprintf('%s must be a valid non-negative number.', $label))->atPath($field)->addViolation();
            } elseif ($raw !== '' && (float) str_replace(',', '', $raw) > self::MAX_AMOUNT) {
                // QA 682: 99,999,999.99 was taken as a price.
                $this->context->buildViolation(sprintf('%s is at most %s.', $label, number_format(self::MAX_AMOUNT, 2)))->atPath($field)->addViolation();
            }
        }

        // #913: Default Price is what a repair order or invoice line is charged, so it is also held to
        // the AmountTier::LinePrice ceiling (the loop above only checks it is a number below 999,999.99).
        $plain = str_replace(',', '', $constraint->defaultPrice);
        if ($constraint->defaultPrice !== '' && self::isNonNegativeNumeric($constraint->defaultPrice) && AmountTier::LinePrice->exceeds($plain) && (float) $plain <= self::MAX_AMOUNT) {
            $this->context->buildViolation(sprintf('Default Price is at most %s.', number_format(AmountTier::LinePrice->maxCents() / 100, 2)))->atPath('default_price')->addViolation();
        }
    }

    private static function isNonNegativeNumeric(string $value): bool
    {
        // #910: only a well-formed amount: digits with an optional decimal part, thousands commas only in
        // groups of three. "1,5" (read as 15), "1e3" (1000) and "1,2,3,4" (1234) are refused, not guessed at.
        if (preg_match('/^(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?$/', trim($value)) !== 1) {
            return false;
        }
        $normalized = str_replace(',', '', $value);
        if (!is_numeric($normalized)) {
            return false;
        }

        return (float) $normalized >= 0;
    }
}
