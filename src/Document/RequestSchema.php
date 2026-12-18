<?php

namespace EasySwoole\HttpAnnotation\Document;

use EasySwoole\HttpAnnotation\Attributes\ListParam;
use EasySwoole\HttpAnnotation\Attributes\ObjectParam;
use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Enum\ParamFrom;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Runtime\DtoSchemaCache;
use EasySwoole\HttpAnnotation\Validator\Bean\ValidateRequest;

/** @internal 将公共参数和 action 参数展开为文档树，不修改缓存中的定义。 */
final class RequestSchema
{
    public function __construct(private Config $config) {}

    public function build(array|ObjectParam|ListParam $params): array
    {
        if ($params instanceof ObjectParam) {
            // 根对象直接展示子字段，保留请求体来源，不增加路径前缀。
            return $this->buildFields(
                DtoSchemaCache::getInstance()->getFields($params->class),
                $this->sourceNames($params),
                ancestors: [$params->class => true]
            );
        }
        if ($params instanceof ListParam) {
            $fields = $this->buildFields(['body' => $params]);
            $fields['body']['isRoot'] = true;
            return $fields;
        }
        return $this->buildFields($params);
    }

    /** @param array<string, Param> $params */
    private function buildFields(
        array $params,
        ?array $sources = null,
        int $depth = 0,
        string $prefix = '',
        array $ancestors = []
    ): array
    {
        if ($depth > ValidateRequest::MAX_NESTING_DEPTH) {
            throw new Annotation('ObjectParam/ListParam nesting must not exceed ' . ValidateRequest::MAX_NESTING_DEPTH . ' levels');
        }

        $fields = [];
        foreach ($params as $name => $param) {
            $path = $prefix === '' ? $name : $prefix . '.' . $name;
            $field = [
                'type' => $param->type?->name,
                'from' => $sources ?? $this->sourceNames($param),
                'description' => $param->description ? $param->description->toString() : null,
                'defaultValue' => $param->value,
                'ignoreAction' => $param->ignoreAction,
                'deprecated' => $param->deprecated,
                'validateRules' => $this->describeRules($param, $path),
            ];

            if ($param instanceof ObjectParam) {
                $field['type'] = 'object';
                if ($param->class !== null && !isset($ancestors[$param->class])) {
                    $field['children'] = $this->buildFields(
                        DtoSchemaCache::getInstance()->getFields($param->class),
                        $field['from'],
                        $depth + 1,
                        $path,
                        $ancestors + [$param->class => true]
                    );
                }
            } elseif ($param instanceof ListParam) {
                $field['type'] = 'array';
                $item = $param->getItemTemplate();
                if ($item !== null) {
                    $itemPath = $path . '[]';
                    $field['items'] = $this->buildFields(
                        [$itemPath => $item],
                        $field['from'],
                        $depth + 1,
                        ancestors: $ancestors
                    )[$itemPath];
                }
            }
            $fields[$name] = $field;
        }
        return $fields;
    }

    private function sourceNames(Param $param): array
    {
        return array_map(static fn(ParamFrom $source): string => $source->name, $param->from);
    }

    private function describeRules(Param $param, string $path): array
    {
        $rules = [];
        foreach ($param->validate as $rule) {
            $rules[$rule::ruleName()] = [
                'msg' => $rule->errorMsg($path, $this->config->getValidateMsgMap()),
                'args' => $rule->getRuleArgs(),
            ];
        }
        return $rules;
    }
}
