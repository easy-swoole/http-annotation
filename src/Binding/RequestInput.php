<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Binding;

use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Schema\FieldDefinition;
use EasySwoole\Http\Message\UploadFile;
use EasySwoole\Http\Request;

final class RequestInput
{
    private ?array $json = null;
    private ?XmlInput $xml = null;

    public function __construct(private readonly Request $request) {}

    /** @return array{bool, mixed, list<ParamFrom>} Missing, value, sources for diagnostics. */
    public function read(FieldDefinition $field, string $method): array
    {
        $key = $field->key;
        foreach ($field->sources as $from) {
            switch ($from) {
                case ParamFrom::RAW_POST:
                    return [false, (string) $this->request->getBody(), [$from]];
                case ParamFrom::HEADER:
                    $values = $this->request->getHeader($key);
                    if ($values === []) {
                        continue 2;
                    }
                    return [false, $field->type === 'array' ? $values : $values[0], [$from]];
                case ParamFrom::FILE:
                    $value = $this->upload($method, $key);
                    break;
                case ParamFrom::XML:
                    $this->xml ??= new XmlInput((string) $this->request->getBody());
                    $value = $this->xml->read($field, $method);
                    break;
                default:
                    $data = match ($from) {
                        ParamFrom::GET => $this->request->getQueryParams(),
                        ParamFrom::POST => $this->request->getParsedBody() ?? [],
                        ParamFrom::COOKIE => $this->request->getCookieParams(),
                        ParamFrom::ROUTE => $this->request->getRouteParams(),
                        ParamFrom::JSON => $this->json ??= $this->decodeJson($method),
                    };
                    if (array_key_exists($key, $data)) {
                        return [false, $data[$key], [$from]];
                    }
                    continue 2;
            }
            if ($value !== null) {
                return [false, $value, [$from]];
            }
        }
        return [true, null, $field->sources];
    }

    private function decodeJson(string $method): array
    {
        $body = (string) $this->request->getBody();
        try {
            $root = json_decode($body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $error) {
            throw new ParamValidateFail($method, [ParamFrom::JSON], null, 'parse.json', $error);
        }
        if (!$root instanceof \stdClass) {
            throw new ParamValidateFail($method, [ParamFrom::JSON], null, 'parse.json');
        }
        return (array) $root;
    }

    private function upload(string $method, string $key): ?UploadFile
    {
        $file = $this->request->getUploadedFile($key);
        if ($file === null || ($file instanceof UploadFile && $file->getError() === UPLOAD_ERR_NO_FILE)) {
            return null;
        }
        if (!$file instanceof UploadFile || $file->getError() !== UPLOAD_ERR_OK) {
            throw new ParamValidateFail($method, [ParamFrom::FILE], FieldDefinition::appendKey('', $key), 'input.upload');
        }
        return $file;
    }
}
