<?php

namespace EasySwoole\HttpAnnotation\Runtime;

use EasySwoole\Component\Singleton;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use Psr\Http\Message\ServerRequestInterface;
use Swoole\Coroutine;

class ArgContext
{
    use Singleton;

    /** @var array<int, array<string, array{hasBody: bool, valid: bool, value: mixed}>> 按协程 ID 和格式隔离。 */
    private array $decodedBodies = [];

    public function getJson(ServerRequestInterface $request): array
    {
        $value = $this->getDecodedBody($request, ParamFrom::JSON)['value'];
        return is_array($value) ? $value : [];
    }

    public function getXml(ServerRequestInterface $request): array
    {
        return $this->getXmlOrNull($request) ?? [];
    }

    /** @internal 保留空请求体返回 []、非法 XML 返回 null 的约定。 */
    public function getXmlOrNull(ServerRequestInterface $request): ?array
    {
        $result = $this->getDecodedBody($request, ParamFrom::XML);
        return $result['hasBody'] ? $result['value'] : [];
    }

    /**
     * @internal 空请求体允许尝试后续来源，合法 JSON null 已命中，格式错误则由根参数拒绝。
     * @return array{hasBody: bool, valid: bool, value: mixed}
     */
    public function getDecodedBody(ServerRequestInterface $request, ParamFrom $source, bool $cacheOnMiss = true): array
    {
        $cid = Coroutine::getCid();
        if ($cid > 0 && isset($this->decodedBodies[$cid][$source->name])) {
            return $this->decodedBodies[$cid][$source->name];
        }

        if ($source !== ParamFrom::JSON && $source !== ParamFrom::XML) {
            throw new \InvalidArgumentException("Unsupported request body source {$source->name}");
        }
        $body = (string)$request->getBody();
        if (trim($body) === '') {
            $result = ['hasBody' => false, 'valid' => true, 'value' => null];
        } elseif ($source === ParamFrom::JSON) {
            $value = json_decode($body, true);
            $result = ['hasBody' => true, 'valid' => json_last_error() === JSON_ERROR_NONE, 'value' => $value];
        } else {
            $value = $this->decodeXml($body);
            $result = ['hasBody' => true, 'valid' => $value !== null, 'value' => $value];
        }

        if ($cid > 0 && $cacheOnMiss) {
            if (!isset($this->decodedBodies[$cid])) {
                // 每个协程只注册一次，不捕获 Request、Param 或校验上下文。
                Coroutine::defer(function () use ($cid): void {
                    unset($this->decodedBodies[$cid]);
                });
            }
            $this->decodedBodies[$cid][$source->name] = $result;
        }
        return $result;
    }

    private function decodeXml(string $body): ?array
    {
        // 不切换 libxml 的错误收集模式，也不清空调用方已有的错误。
        $xml = simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($xml === false || dom_import_simplexml($xml)->ownerDocument->doctype !== null) {
            return null;
        }
        $data = json_decode(json_encode($xml), true);
        return is_array($data) ? $data : [];
    }
}
