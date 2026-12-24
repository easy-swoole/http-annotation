<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Document;

use EasySwoole\HttpAnnotation\Bean\Description\Markdown;
use EasySwoole\HttpAnnotation\Bean\Description\Text;

final class Config
{
    private ?string $projectName = null;
    private ?string $host = null;
    private string|Text|Markdown|null $description = null;
    private array $pathMap = [];
    private array $ruleDescriptions = [];

    public function setProjectName(string $name): void { $this->projectName = $name; }
    public function setHost(string $host): void { $this->host = $host; }
    public function setDescription(string|Text|Markdown $description): void { $this->description = $description; }
    public function setPathMap(array $pathMap): void { $this->pathMap = $pathMap; }
    public function setRuleDescriptions(array $templates): void { $this->ruleDescriptions = $templates; }

    public function getProjectName(): ?string { return $this->projectName; }
    public function getHost(): ?string { return $this->host; }
    public function getDescription(): string|Text|Markdown|null { return $this->description; }
    public function getPathMap(): array { return $this->pathMap; }
    public function getRuleDescriptions(): array { return $this->ruleDescriptions; }
}
