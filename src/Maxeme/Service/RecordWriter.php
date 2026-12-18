<?php

declare(strict_types=1);

namespace App\Maxeme\Service;

use App\Maxeme\Dto\FormData;
use App\Maxeme\Entity\SoftDeletable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Validates, saves and soft-deletes the Maxeme records edited through a FormData form. */
final class RecordWriter
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
    ) {
    }

    /** @return array<string, string> property => message */
    public function validate(object $data): array
    {
        $problems = $data instanceof FormData ? $data->inputProblems() : [];

        return $problems + FieldErrors::from($this->validator->validate($data));
    }

    /**
     * Validation of an EDIT of $stored. A record brought over from the old app can hold a value the
     * new rules refuse (a "N/A" plate, "84436 MILE", a phone with a note). If the user left such a
     * field as it is stored, it must not block saving what they did change (#607): its error is
     * dropped and returned in $kept (property => message) so the caller can flag it. A field the user
     * changed, or a blank one, is validated as always.
     *
     * @param array<string, string>|null $kept filled with the errors waived
     *
     * @return array<string, string> property => message
     */
    public function validateEdit(FormData $data, object $stored, ?array &$kept = null): array
    {
        $errors = $this->validate($data);
        $kept = [];
        if ($errors === []) {
            return [];
        }
        $before = $data::fromEntity($stored);
        foreach ($errors as $property => $message) {
            if (property_exists($data, $property) && isset($data->{$property}) && !isset($data->inputProblems()[$property])
                && $data->{$property} === ($before->{$property} ?? null)) {
                $kept[$property] = $message;
                unset($errors[$property]);
            }
        }

        return $errors;
    }

    /** Applies $data (already validated) to $entity and saves it, new or not. */
    public function save(object $entity, FormData $data): void
    {
        $data->applyTo($entity);
        $this->entityManager->persist($entity);
        $this->entityManager->flush();
    }

    public function delete(SoftDeletable $entity): void
    {
        $entity->deactivate();
        $this->entityManager->flush();
    }
}
