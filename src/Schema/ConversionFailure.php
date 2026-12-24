<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Schema;

/** @internal */
final class ConversionFailure extends \InvalidArgumentException
{
    public function __construct(
        public readonly string $messageKey,
        public readonly ?int $index = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($index === null ? $messageKey : $messageKey . '[' . $index . ']', 0, $previous);
    }
}
