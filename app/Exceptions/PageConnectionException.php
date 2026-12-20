<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

final class PageConnectionException extends RuntimeException
{
    public readonly string $module;

    public readonly string $localizationKey;

    public readonly string $errorCode;

    /** @var array<string, string> */
    public readonly array $arguments;

    public function __construct(string $reason, public readonly string $category = 'validation')
    {
        $this->module = 'connected_accounts';
        $this->errorCode = 'PAGE_'.strtoupper($reason);
        $this->localizationKey = 'pages.'.$reason;
        $this->arguments = [];
        parent::__construct($this->errorCode);
    }
}
