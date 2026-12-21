<?php

declare(strict_types=1);

namespace Simp\Pindrop\Modules\xvideos\src\Service;

use InvalidArgumentException;

/** Carries per-field validation messages that are written to be shown to the visitor. */
final class ValidationException extends InvalidArgumentException
{
    /** @param array<string,string> $errors field name => message */
    public function __construct(private readonly array $errors)
    {
        parent::__construct('Validation failed: ' . implode(', ', array_keys($errors)));
    }

    /** @return array<string,string> */
    public function errors(): array
    {
        return $this->errors;
    }
}
