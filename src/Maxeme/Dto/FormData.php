<?php

declare(strict_types=1);

namespace App\Maxeme\Dto;

use App\Maxeme\Validation\Text;
use App\Maxeme\Validation\TextField;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;

/**
 * A Maxeme form's fields, as the strings the form posts. Subclasses declare FIELDS (form field
 * name => property on both the DTO and the entity, in form order) plus their validation
 * constraints, and convert types in toEntityValue() where a property is not a string.
 *
 * Blank inputs become null, as the legacy forms stored them.
 */
abstract class FormData
{
    /** @var array<string, string> form field => property */
    public const FIELDS = [];

    /**
     * A name must not start like a spreadsheet formula (= + @): it would sit in the lists and their
     * exports as one (#850). A leading - stays allowed; the exports neutralise it themselves.
     */
    public const NOT_A_FORMULA = '/^(?![=+@])/';
    public const NOT_A_FORMULA_MESSAGE = 'A name cannot start with =, + or @.';

    public static function fromRequest(Request $request): static
    {
        return static::fromArray($request->request->all());
    }

    /** @param array<mixed> $values form field => posted value (a nested part of a bigger form) */
    public static function fromArray(array $values): static
    {
        $data = new static();
        foreach (static::FIELDS as $field => $property) {
            $raw = $values[$field] ?? null;
            $label = ucfirst(str_replace('_', ' ', $field));
            // A field that arrives as an array (`name[]=x`) is refused with a message instead of read as
            // blank: read as blank, it silently wiped the stored value on an edit (#896).
            if ($raw !== null && !is_scalar($raw)) {
                $data->{$property} = null;
                $data->inputProblems[$property] = sprintf('%s was not sent as text. Nothing was changed.', $label);
                continue;
            }
            $tier = self::tierOf($property);
            if ($tier === null) {
                $data->{$property} = \App\Service\TextInput::nullableString($raw);
                continue;
            }
            [$value, $problem] = Text::clean($raw, $tier->tier);
            $data->{$property} = $value;
            if ($problem !== null) {
                $data->inputProblems[$property] = ucfirst($tier->label ?? strtolower($label)) . ' ' . $problem;
            }
        }
        // QA #33: "1,250.00" / "$80" in a money field read as 1250.00 / 80.
        \App\Maxeme\Validation\FormattedInput::normalize($data);

        return $data;
    }

    /** @var array<string, string> property => why the posted value was refused (not text, invalid bytes, over its tier's cap) */
    private array $inputProblems = [];

    /** @return array<string, string> property => message, for what fromArray() refused */
    public function inputProblems(): array
    {
        return $this->inputProblems;
    }

    private static function tierOf(string $property): ?TextField
    {
        static $cache = [];
        $key = static::class . '::' . $property;
        if (!array_key_exists($key, $cache)) {
            $cache[$key] = (new \ReflectionProperty(static::class, $property))->getAttributes(TextField::class)[0] ?? null;
            $cache[$key] = $cache[$key]?->newInstance();
        }

        return $cache[$key];
    }

    public static function fromEntity(object $entity): static
    {
        $data = new static();
        foreach (static::FIELDS as $property) {
            $value = self::accessor()->getValue($entity, $property);
            $data->{$property} = match (true) {
                $value === null => null,
                $value instanceof \BackedEnum => (string) $value->value,
                default => (string) $value,
            };
        }

        return $data;
    }

    /** Writes every field onto $entity, except those listed in managedElsewhere(). */
    public function applyTo(object $entity): void
    {
        foreach (array_diff(static::FIELDS, $this->managedElsewhere()) as $property) {
            self::accessor()->setValue($entity, $property, $this->toEntityValue($property, $this->{$property}));
        }

        if (method_exists($entity, 'touch')) {
            $entity->touch();
        }
    }

    /** @return array<string, ?string> form field => value, for pre-filling an edit form */
    public function toFormValues(): array
    {
        $values = [];
        foreach (static::FIELDS as $field => $property) {
            $values[$field] = $this->{$property};
        }

        return $values;
    }

    /** The entity value for a (validated) form value. Override for non-string properties. */
    protected function toEntityValue(string $property, ?string $value): mixed
    {
        return $value;
    }

    /** @return list<string> properties the form shows but applyTo() must not write (a service applies them) */
    protected function managedElsewhere(): array
    {
        return [];
    }

    private static function accessor(): PropertyAccessorInterface
    {
        static $accessor;

        return $accessor ??= PropertyAccess::createPropertyAccessor();
    }
}
