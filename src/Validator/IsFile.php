<?php

namespace EasySwoole\HttpAnnotation\Validator;

use EasySwoole\HttpAnnotation\Validator\AbstractInterface\AbstractValidator;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;
use Psr\Http\Message\UploadedFileInterface;

class IsFile extends AbstractValidator
{

    //单位  字节
    public int|null $maxSize = null;
    //ext不需要加.全部小写。客户端上传会自动转小写比对
    public array|null $allowExt = null;


    function __construct(int|null $maxSize = null,array|null $allowExt = null,string|null $errorMsg = null)
    {
        $this->maxSize = $maxSize;
        $this->allowExt = $allowExt;
        if ($errorMsg !== null) {
            $this->errorMsgTpl($errorMsg);
        }
    }

    protected function validate(ValidateRequest $validateRequest): bool
    {
        $file = $validateRequest->validateParam->parsedValue();
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK) {
            return false;
        }

        if ($this->maxSize && $file->getSize() > $this->maxSize) {
            return false;
        }

        if (!empty($this->allowExt)) {
            $ext = strtolower(pathinfo((string)$file->getClientFilename(), PATHINFO_EXTENSION));
            if ($ext === '' || !in_array($ext, $this->allowExt, true)) {
                return false;
            }
        }

        return true;
    }

    public static function ruleName(): string
    {
        return 'IsFile';
    }
}