<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Document;

use EasySwoole\HttpAnnotation\Attributes\ApiExample;
use EasySwoole\HttpAnnotation\Attributes\ApiGroup;
use EasySwoole\HttpAnnotation\Attributes\ApiResponse;
use EasySwoole\HttpAnnotation\Bean\Example\RequestExample;
use EasySwoole\HttpAnnotation\Bean\Example\ResponseExample;
use EasySwoole\HttpAnnotation\Document\Bean\ApiDto;
use EasySwoole\HttpAnnotation\Document\Bean\DocumentDto;
use EasySwoole\HttpAnnotation\Document\Bean\GroupDto;
use EasySwoole\HttpAnnotation\Enum\ContentType;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Schema\ControllerScanner;
use EasySwoole\HttpAnnotation\Schema\ControllerSchema;
use EasySwoole\HttpAnnotation\Schema\FieldScanner;
use EasySwoole\Http\ReflectionCache;
use Throwable;

final class Document
{
    private readonly Config $config;

    public function __construct(
        private readonly string $directory,
        private readonly string $controllerNameSpace = 'App\HttpController',
    ) {
        $this->config = new Config();
    }

    public function getConfig(): Config
    {
        return $this->config;
    }

    public function scan(): DocumentDto
    {
        $requests = new RequestSchema(new RuleDescription($this->config->getRuleDescriptions()));
        $responses = new ResponseSchema();
        $groups = [];
        $owners = [];
        foreach (ControllerScanner::classes($this->directory) as $class) {
            $reflection = ReflectionCache::getClassReflection($class);
            $group = FieldScanner::attribute($reflection, ApiGroup::class);
            if ($group === null) {
                continue;
            }
            $controller = ControllerSchema::get($class);
            $apis = [];
            $location = "$class ApiGroup";
            try {
                $info = FieldFormat::description($group->description);
                foreach ($controller->actions as $name => $action) {
                    $location = "$class::$name";
                    if (isset($owners[$group->groupName][$name])) {
                        $first = $owners[$group->groupName][$name];
                        throw new Annotation("ApiGroup '{$group->groupName}' 中的同名接口与 $first 冲突");
                    }
                    $owners[$group->groupName][$name] = $location;
                    $method = $reflection->getMethod($name);
                    $api = $action->api;
                    $description = FieldFormat::description($api->description);
                    $request = $requests->build($controller, $action);
                    $examples = $schemas = [];
                    foreach ($method->getAttributes(ApiResponse::class) as $i => $attr) {
                        $location = "$class::$name ApiResponse[$i]";
                        $schemas[] = $responses->build($attr->newInstance());
                    }
                    foreach ($method->getAttributes(ApiExample::class) as $i => $attr) {
                        $location = "$class::$name ApiExample[$i]";
                        $examples[] = $this->example($attr->newInstance());
                    }
                    $apis[] = new ApiDto(
                        $name, $api->allowMethod->name,
                        $this->config->getPathMap()[$class][$name] ?? $this->buildRequestPath($class, $name),
                        $description['description'], $description['isMarkdown'], $api->deprecated,
                        $request, $schemas, $examples,
                    );
                }
                if ($apis) {
                    $groups[] = new GroupDto($class, $group->groupName, $info['description'], $info['isMarkdown'], $apis);
                }
            } catch (Throwable $error) {
                throw new Annotation($location . ': ' . $error->getMessage(), previous: $error);
            }
        }
        $info = FieldFormat::description($this->config->getDescription());
        return new DocumentDto($this->config->getProjectName(), $this->config->getHost(),
            $info['description'], $info['isMarkdown'], $groups);
    }

    private function buildRequestPath(string $class, string $action): string
    {
        $prefix = trim($this->controllerNameSpace, '\\') . '\\';
        $segments = explode('\\', str_starts_with($class, $prefix) ? substr($class, strlen($prefix)) : $class);
        if (end($segments) === 'Index') {
            array_pop($segments);
        }
        $segments = array_map('lcfirst', $segments);
        $segments[] = $action === 'index' ? '' : $action;
        return '/' . implode('/', $segments);
    }

    private function example(ApiExample $example): array
    {
        if (!$example->request && !$example->response) {
            throw new Annotation('ApiExample requires request or response');
        }
        return [
            'title' => $example->title, ...FieldFormat::description($example->description),
            'request' => $this->message($example->request),
            'response' => $this->message($example->response),
        ];
    }

    private function message(RequestExample|ResponseExample|null $example): ?array
    {
        if (!$example) {
            return null;
        }
        $headers = $example->headers;
        if (!array_key_exists('content-type', array_change_key_case($headers))) {
            $type = $example->getContentType();
            if ($type !== null) {
                $headers['Content-Type'] = $type instanceof ContentType ? $type->value : $type;
            }
        }
        return [
            ...FieldFormat::description($example->description),
            'headers' => $headers, 'body' => $example->getBody(),
            ...($example instanceof RequestExample ? ['route' => $example->route, 'query' => $example->query]
                : ['statusCode' => $example->statusCode]),
        ];
    }

    public function scan2Html(): string
    {
        $doc = $this->scan();
        $markdown = [];
        $exampleParams = [];
        $parser = new \EasySwoole\ParserDown\ParserDown();
        $parser->setSafeMode(true);
        $render = static function (array|object|null $node) use (&$markdown, $parser): void {
            $data = (array) $node;
            if ($data['isMarkdown'] ?? false) {
                $text = $data['description'];
                $markdown[$text] ??= $parser->text($text);
            }
        };
        $render($doc);
        foreach ($doc->groups as $group) {
            $render($group);
            foreach ($group->apis as $api) {
                $render($api);
                foreach ($api->responses as $response) {
                    $render($response);
                }
                foreach ($api->examples as $i => $example) {
                    $render($example);
                    $render($example['request']);
                    $render($example['response']);
                    // Format before the browser can round large IDs or drop a trailing .0.
                    foreach (['route', 'query'] as $part) {
                        $values = $example['request'][$part] ?? [];
                        if ($values) {
                            $exampleParams["{$group->controller}::{$api->action}"][$i][$part] = json_encode(
                                $values,
                                JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE
                                | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                            );
                        }
                    }
                }
            }
        }
        return strtr(file_get_contents(__DIR__ . '/doc.tpl'), [
            '{{title}}' => htmlspecialchars($doc->projectName ?? 'API 文档', ENT_QUOTES, 'UTF-8'),
            '{{styles}}' => file_get_contents(__DIR__ . '/assets/doc.css'),
            '{{script}}' => file_get_contents(__DIR__ . '/assets/try-response.js') . "\n"
                . file_get_contents(__DIR__ . '/assets/doc.js'),
            '{{data}}' => json_encode(compact('doc', 'markdown', 'exampleParams'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG
                | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
        ]);
    }
}
