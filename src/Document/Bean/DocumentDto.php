<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Document\Bean;

final readonly class DocumentDto
{
    /** @param list<GroupDto> $groups */
    public function __construct(
        public ?string $projectName,
        public ?string $host,
        public ?string $description,
        public bool $isMarkdown,
        public array $groups,
    ) {}
}
