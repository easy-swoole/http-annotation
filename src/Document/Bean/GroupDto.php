<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Document\Bean;

final readonly class GroupDto
{
    /** @param list<ApiDto> $apis */
    public function __construct(
        public string $controller,
        public string $groupName,
        public ?string $description,
        public bool $isMarkdown,
        public array $apis,
    ) {}
}
