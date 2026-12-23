<?php

declare(strict_types=1);

namespace Yokai\Batch;

use Throwable;
use Yokai\Batch\Reporting\Detail;
use Yokai\Batch\Reporting\ScalarRepresentation;

/**
 * This class represent an exception that occurred during a {@see JobExecution}.
 * Failure can be added to the execution via {@see JobExecution::addFailureException}.
 */
final readonly class Failure implements \Stringable
{
    /**
     * Maximum length, in bytes, of the message and of each parameter of a reduced failure
     * (see {@see Failure::reduced()}).
     */
    public const REDUCED_STRING_LENGTH = 1024;

    public function __construct(
        /**
         * The exception class
         */
        private string $class,
        /**
         * The exception message {@see Throwable::getMessage}
         */
        private string $message,
        /**
         * The exception code {@see Throwable::getCode}
         */
        private int $code,
        /**
         * Some extra parameters that a developer has provided
         * @var array<string, string>
         */
        private array $parameters = [],
        /**
         * The exception trace {@see Throwable::getTraceAsString}
         */
        private string|null $trace = null,
    ) {
    }

    /**
     * Static constructor from an exception.
     *
     * @param array<string, string> $parameters
     */
    public static function fromException(Throwable $exception, array $parameters = []): self
    {
        return new self(
            $exception::class,
            $exception->getMessage(),
            $exception->getCode(),
            $parameters,
            self::buildTrace($exception),
        );
    }

    public function __toString(): string
    {
        return \strtr($this->message, $this->parameters);
    }

    public function getClass(): string
    {
        return $this->class;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function getCode(): int
    {
        return $this->code;
    }

    /**
     * @return array<string, string>
     */
    public function getParameters(): array
    {
        return $this->parameters;
    }

    public function getTrace(): string|null
    {
        return $this->trace;
    }

    /**
     * A copy of this failure, as kept with {@see Detail::Reduced}:
     * the message and the parameters are truncated to {@see Failure::REDUCED_STRING_LENGTH} bytes.
     *
     * @param string|null $trace The trace to keep, already shortened as the reporting policy decides
     */
    public function reduced(string|null $trace): self
    {
        $string = fn(string $value) => ScalarRepresentation::string($value, self::REDUCED_STRING_LENGTH);

        return new self(
            $this->class,
            $string($this->message),
            $this->code,
            \array_map($string, $this->parameters),
            $trace,
        );
    }

    private static function buildTrace(Throwable $exception, bool $deep = false): string
    {
        $trace = ($deep ? 'Caused by: ' : '') . $exception::class . ': ' . $exception->getMessage()
            . ' (at ' . $exception->getFile() . '(' . $exception->getLine() . '))' . PHP_EOL
            . \str_replace("\n", \PHP_EOL, $exception->getTraceAsString());

        if ($exception->getPrevious() !== null) {
            $trace .= \PHP_EOL . self::buildTrace($exception->getPrevious(), true);
        }

        return $trace;
    }
}
