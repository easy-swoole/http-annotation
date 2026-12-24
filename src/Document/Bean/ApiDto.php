<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Document\Bean;

final readonly class ApiDto
{
    /**
     * @param array{bodyMode: string, fields: list<array>} $request
     * @param list<array{statusCode: ?int, contentType: ?string, headers: array,
     *     description: ?string, isMarkdown: bool, type: ?string,
     *     enum?: list<array{name: string, value: int|string, text: string}>,
     *     fields: list<array>, items: null|array{type: string, fields: list<array>,
     *         enum?: list<array{name: string, value: int|string, text: string}>}}> $responses
     * @param list<array{title: ?string, description: ?string, isMarkdown: bool,
     *     request: ?array, response: ?array}> $examples
     */
    public function __construct(
        public string $action,
        public string $method,
        public string $path,
        public ?string $description,
        public bool $isMarkdown,
        public bool $deprecated,
        public array $request,
        public array $responses,
        public array $examples,
    ) {}
}
