<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Exception;

use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use RuntimeException;
use Throwable;

final class ParamValidateFail extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly string $methodName,
        private readonly ?ParamFrom $source,
        private readonly ?string $fieldPath,
        private readonly ?string $ruleName,
        private readonly string $messageKey,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function getMethodName(): string { return $this->methodName; }
    public function getSource(): ?ParamFrom { return $this->source; }
    public function getFieldPath(): ?string { return $this->fieldPath; }
    public function getRuleName(): ?string { return $this->ruleName; }
    public function getMessageKey(): string { return $this->messageKey; }
}
