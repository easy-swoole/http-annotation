<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\Http\Message\UploadFile;

final class IsFile extends AbstractValidator
{
    public readonly array $allowExt;

    public function __construct(
        public readonly ?int $maxSize = null,
        array $allowExt = [],
        ?string $errorMsg = null,
    ) {
        parent::__construct($errorMsg);
        $this->allowExt = array_map('strtolower', $allowExt);
    }

    public static function ruleName(): string
    {
        return 'IsFile';
    }

    public function validate(ValidateRequest $request): bool
    {
        $v = $request->value();
        if (!$v instanceof UploadFile || $v->getError() !== UPLOAD_ERR_OK) {
            return false;
        }
        if ($this->maxSize !== null && $v->getSize() > $this->maxSize) {
            return false;
        }
        $ext = strtolower(pathinfo((string) $v->getClientFilename(), PATHINFO_EXTENSION));
        return !$this->allowExt || in_array($ext, $this->allowExt, true);
    }
}
