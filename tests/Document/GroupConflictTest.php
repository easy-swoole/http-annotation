<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Document;

use EasySwoole\HttpAnnotation\AnnotationChecker;
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, ApiGroup};
use EasySwoole\HttpAnnotation\Document\Document;
use EasySwoole\HttpAnnotation\Enum\HttpMethod;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

abstract class LookupBase extends AnnotationController
{
    #[Api]
    public function detail(): void {}
}

#[ApiGroup('Admin.PayChannel')]
final class ChannelLookup extends LookupBase {}

#[ApiGroup('Admin.PayChannel')]
final class ChannelEditor extends AnnotationController
{
    #[Api(HttpMethod::POST)]
    public function edit(): void {}
}

final class GroupConflictTest extends TestCase
{
    #[TestWith(['scan'])]
    #[TestWith(['scan2Html'])]
    public function testConflictIdentifiesBothConcreteControllersEvenForDifferentActions(string $entry): void
    {
        AnnotationChecker::check(__FILE__);
        $doc = new Document(__FILE__);
        $doc->getConfig()->setPathMap([ChannelEditor::class => ['edit' => '/edit']]);
        try {
            $doc->$entry();
            self::fail('Expected duplicate group');
        } catch (Annotation $error) {
            self::assertStringContainsString('Admin.PayChannel', $error->getMessage());
            self::assertStringContainsString(ChannelLookup::class, $error->getMessage());
            self::assertStringContainsString(ChannelEditor::class, $error->getMessage());
        }
    }
}
