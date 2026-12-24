<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Bean;

use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Schema\DtoSchema;
use PHPUnit\Framework\TestCase;

trait AuditFields
{
    #[Param]
    public bool $visible = true;
}

class ParentDto extends AbstractDto
{
    #[Param]
    public int $id;

    #[Param]
    public string $removed;
}

final class ChildDto extends ParentDto
{
    use AuditFields;

    public string $removed = 'hidden';

    #[Param(key: 'external_id')]
    public int $id = 5;

    #[Param]
    public array $options = ['a' => ['b' => 0]];

    #[Param]
    public ?string $provided;

    public int $derived;

    protected function initialize(): void
    {
        $this->derived = $this->id * 2;
    }
}

final class ReadOnlyDto extends AbstractDto
{
    #[Param]
    public readonly int $id;
}

final class InitializationTest extends TestCase
{
    public function testInheritanceTraitAndWritableFields(): void
    {
        $dto = new ChildDto(['id' => '2', 'removed' => 'bad', 'visible' => false, 'provided' => null]);
        self::assertSame(2, $dto->id);
        self::assertSame(4, $dto->derived);
        self::assertSame('hidden', $dto->removed);
        self::assertFalse($dto->hasProvided('removed'));
        self::assertTrue($dto->hasProvided('provided'));
        self::assertNull($dto->provided);
        self::assertEquals(['id' => 2, 'provided' => null, 'visible' => false], $dto->toArray(1));
        $dto->options['a']['b'] = 1;
        $other = ChildDto::validate(['external_id' => 10]);
        self::assertSame(5, $other->id);
        self::assertSame(0, $other->options['a']['b']);
        self::assertFalse($other->hasProvided('provided'));
        self::assertNull($other->provided);
        self::assertSame([], $other->toArray(1));
        self::assertSame(['id' => 5], $other->toArray(only: ['id', 'unknown']));
        $this->expectException(\TypeError::class);
        DtoSchema::get(ChildDto::class)['id']->writeTo($other, '3');
    }

    public function testInvalidFilter(): void
    {
        $this->expectException(\ValueError::class);
        (new ChildDto())->toArray(4);
    }

    public function testReadonlyFieldRejected(): void
    {
        $this->expectException(Annotation::class);
        new ReadOnlyDto(['id' => 2]);
    }
}
