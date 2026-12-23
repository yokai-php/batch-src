<?php

declare(strict_types=1);

namespace Yokai\Batch;

use Yokai\Batch\Reporting\Detail;
use Yokai\Batch\Reporting\ScalarRepresentation;

/**
 * This class represent something weird that should be reported but that will not block execution.
 * It is usually something about sanity/validation.
 * Warning can be added to the execution via {@see JobExecution::addWarning}.
 */
final readonly class Warning implements \Stringable
{
    public function __construct(
        /**
         * The warning message.
         */
        private string $message,
        /**
         * The warning message parameters.
         * @var array<string, string>
         */
        private array $parameters = [],
        /**
         * Some extra parameters that a developer has provided.
         * @var array<string, mixed>
         */
        private array $context = [],
    ) {
    }

    public function __toString(): string
    {
        return \strtr($this->message, $this->parameters);
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    /**
     * @return array<string, string>
     */
    public function getParameters(): array
    {
        return $this->parameters;
    }

    /**
     * @return array<string, mixed>
     */
    public function getContext(): array
    {
        return $this->context;
    }

    /**
     * The index of the item this warning is about, in the item reader ("itemIndex" in the context).
     * Null when the warning is not about an item.
     */
    public function getItemIndex(): int|string|null
    {
        $index = $this->context['itemIndex'] ?? null;
        if (\is_int($index) || \is_string($index)) {
            return $index;
        }

        return null;
    }

    /**
     * Maximum length, in bytes, of a string of the context of a reduced warning (see {@see Warning::reduced()}).
     */
    public const REDUCED_STRING_LENGTH = 1024;

    /**
     * A copy of this warning, as kept with {@see Detail::Full}:
     * every object or resource of the context (at any depth) is replaced by its {@see ScalarRepresentation}.
     * Arrays deeper than {@see ScalarRepresentation::MAX_DEPTH} levels are replaced by their representation.
     */
    public function sanitized(): self
    {
        /** @var array<string, mixed> $context keys are left untouched */
        $context = self::sanitizeContext($this->context, 0);

        return new self($this->message, $this->parameters, $context);
    }

    /**
     * A copy of this warning, as kept with {@see Detail::Reduced}:
     * every value of the context is a scalar, arrays, objects and resources are replaced by their {@see ScalarRepresentation},
     * and strings are truncated to {@see Warning::REDUCED_STRING_LENGTH} bytes.
     * The "trace" of an exception is not truncated: it is already shortened as the reporting policy decides.
     */
    public function reduced(): self
    {
        $context = [];
        foreach ($this->context as $key => $value) {
            $context[$key] = match (true) {
                $key === 'trace' && \is_string($value) => $value,
                \is_string($value) => ScalarRepresentation::string($value, self::REDUCED_STRING_LENGTH),
                \is_scalar($value) => $value,
                default => ScalarRepresentation::of($value),
            };
        }

        return new self($this->message, $this->parameters, $context);
    }

    /**
     * Arrays are copied, never changed: an array that references itself is not altered.
     *
     * @param array<mixed> $context
     *
     * @return array<mixed>
     */
    private static function sanitizeContext(array $context, int $depth): array
    {
        $sanitized = [];
        foreach ($context as $key => $value) {
            $sanitized[$key] = match (true) {
                \is_array($value) && $depth < ScalarRepresentation::MAX_DEPTH => self::sanitizeContext(
                    $value,
                    $depth + 1
                ),
                \is_scalar($value), $value === null => $value,
                default => ScalarRepresentation::of($value),
            };
        }

        return $sanitized;
    }
}
