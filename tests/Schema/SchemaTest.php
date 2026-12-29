<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Schema;

use EasySwoole\Http\Message\UploadFile;
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, ListItems, OnRequest, Param, PreCall};
use EasySwoole\HttpAnnotation\Attributes\Xml\{XmlText, XmlItem};
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Enum\{HttpMethod as M, ParamFrom as F, ParamType};
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Schema\{ControllerSchema, ConversionFailure, DtoSchema, FieldDefinition, FieldScanner};
use EasySwoole\HttpAnnotation\Validator\{Required, Min, RequiredWith, WhenIn, WhenFieldIn};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DynamicHandler
{
    public static function clean(string $value): string { return trim($value); }
    public static function __callStatic(string $name, array $args): string { return 'dynamic'; }
}

final class Search extends AbstractDto
{
    #[Param(validate: [new Required()])]
    #[ListItems(ParamType::INT, validate: [new Min(1)])]
    #[XmlItem('id')]
    public array $ids = ['1', '2'];
}

final class HeaderDto extends AbstractDto
{
    #[Param(F::HEADER)]
    public int $id;
}

final class InvalidServiceDto extends AbstractDto
{
    #[Param]
    public \stdClass $service;
}

final class RecursiveDto extends AbstractDto
{
    #[Param]
    #[ListItems(RecursiveDto::class)]
    public array $children;
}

abstract class Secured extends AnnotationController
{
    #[OnRequest(1)]
    protected function guard(): bool { return true; }
}

abstract class MissingAnnotation extends Secured
{
    protected function guard(): bool { return true; }
}

final class InvalidOverride extends MissingAnnotation
{
    #[OnRequest]
    protected function guard(): bool { return true; }
}

final class Conflict extends Secured
{
    #[OnRequest(1)]
    protected function second(): bool { return true; }

    #[Api(ignoreOnRequest: ['second'])]
    public function list(): void {}
}

final class MissingOrder extends Secured
{
    #[OnRequest]
    protected function second(): bool { return true; }
}

final class LargeOrders extends AnnotationController
{
    #[OnRequest(PHP_INT_MAX)]
    protected function last(): bool { return true; }

    #[OnRequest(PHP_INT_MAX - 1)]
    protected function first(): bool { return true; }

    #[Api]
    public function read(): void {}
}

final class BadBody extends AnnotationController
{
    #[OnRequest]
    protected function first(#[Param(F::JSON)] int $id): bool { return true; }

    #[Api(M::POST, F::POST)]
    public function create(#[Param] int $a): void {}
}

final class GoodBody extends AnnotationController
{
    #[OnRequest]
    protected function first(#[Param(F::RAW_POST)] string $body): bool { return true; }

    #[Api(M::POST, F::JSON)]
    public function create(#[Param] int $a): void {}

    #[Api(ignoreOnRequest: ['first'])]
    public function get(#[Param] Search $request): void {}
}

final class BadNested extends AnnotationController
{
    #[Api]
    public function read(#[Param(key: 'nested')] HeaderDto $nested): void {}
}

final class DuplicateHeader extends AnnotationController
{
    #[Api]
    public function read(#[Param(F::HEADER, 'Id')] int $x, #[Param(F::HEADER)] int $id): void {}
}

final class BadXml extends AnnotationController
{
    #[Api(M::POST, F::XML)]
    public function read(#[Param] #[XmlText] string $value, #[Param] string $key): void {}
}

final class InvalidField extends AnnotationController
{
    #[Api]
    public function other(): void {}

    #[Api]
    public function read(#[Param(validate: [new WhenIn([1], else: [new RequiredWith(['missing'])])])] int $id): void {}
}

class BadDefault extends AnnotationController
{
    #[Api]
    public function read(#[Param] #[ListItems(ParamType::INT)] array $ids = ['1', null]): void {}
}

final class InheritedBadDefault extends BadDefault {}

final class MissingParam extends AnnotationController
{
    #[Api]
    public function import(#[ListItems] array $rows): void {}
}

final class ReferenceArgument extends AnnotationController
{
    #[Api]
    public function edit(#[Param] int &$id): void {}
}

final class VariadicArgument extends AnnotationController
{
    #[OnRequest(paramFrom: F::GET)]
    protected function guard(#[Param] int ...$ids): bool { return true; }
}

final class InvalidListSource extends AnnotationController
{
    #[Api(paramFrom: F::COOKIE)]
    public function read(#[Param] Search $request): void {}
}

final class MissingRootParam extends AnnotationController
{
    #[Api]
    public function read(Search $dto): void {}
}

final class MissingHookParam extends AnnotationController
{
    #[OnRequest]
    protected function verify(Search $dto): bool { return true; }
}

final class NullableRoot extends AnnotationController
{
    #[Api]
    public function read(#[Param] ?Search $filter = null): void {}
}

final class ValidatedRoot extends AnnotationController
{
    #[Api]
    public function read(#[Param(validate: [new Required()])] Search $filter): void {}
}

final class PreprocessedRoot extends AnnotationController
{
    #[Api]
    public function read(#[Param(preHandler: 'trim')] Search $filter): void {}
}

final class MissingPolicyRoot extends AnnotationController
{
    #[Api]
    public function read(#[Param(treatAsMissing: [0])] Search $filter): void {}
}

final class NullPolicyRoot extends AnnotationController
{
    #[Api]
    public function read(#[Param(treatAsNull: [''])] Search $filter): void {}
}

final class ListRoot extends AnnotationController
{
    #[Api]
    public function read(#[Param] #[ListItems] Search $filter): void {}
}

final class XmlRoot extends AnnotationController
{
    #[Api]
    public function read(#[Param] #[XmlText] Search $filter): void {}
}

final class BadRootSource extends AnnotationController
{
    #[Api]
    public function read(#[Param(F::HEADER)] Search $filter): void {}
}

final class RootConflict extends AnnotationController
{
    #[Api]
    public function read(#[Param] Search $first, #[Param] Search $second): void {}
}

final class FieldConflict extends AnnotationController
{
    #[Api]
    public function read(#[Param] array $ids, #[Param] Search $filter): void {}
}

final class CrossScope extends AnnotationController
{
    #[Api]
    public function read(#[Param] Search $filter, #[Param(validate: [new RequiredWith(['ids'])])] ?string $name): void {}
}

final class RootBodyConflict extends AnnotationController
{
    #[Api(M::POST, F::JSON)]
    public function read(#[Param] int $id, #[Param(F::POST)] Search $filter): void {}
}

final class BadItem extends AnnotationController
{
    #[Api]
    public function read(
        #[Param] int $other,
        #[Param] #[ListItems(validate: [new WhenFieldIn('other', [1], [new Required()])])] array $ids,
    ): void {}
}

final class SchemaTest extends TestCase
{
    public static function invalidControllers(): iterable
    {
        yield [InvalidOverride::class, 'MissingAnnotation::guard'];
        yield [Conflict::class, 'order 1'];
        yield [MissingOrder::class, 'Missing OnRequest order for second'];
        yield [BadBody::class, 'JSON, POST'];
        yield [BadNested::class, 'nested.id'];
        yield [DuplicateHeader::class, 'HEADER.id'];
        yield [BadXml::class, 'XmlText'];
        yield [InvalidField::class, 'missing'];
        yield [BadDefault::class, '[1]'];
        yield [MissingParam::class, 'MissingParam::import.rows: ListItems requires Param'];
        yield [ReferenceArgument::class, 'ReferenceArgument::edit.id: Reference parameter'];
        yield [VariadicArgument::class, 'VariadicArgument::guard.ids: Variadic parameter'];
        yield [MissingRootParam::class, 'read.dto requires Param'];
        yield [MissingHookParam::class, 'verify.dto requires Param'];
        yield [NullableRoot::class, 'Root DTO'];
        yield [ValidatedRoot::class, 'Root DTO only accepts from'];
        yield [PreprocessedRoot::class, 'Root DTO only accepts from'];
        yield [MissingPolicyRoot::class, 'Root DTO only accepts from'];
        yield [NullPolicyRoot::class, 'Root DTO only accepts from'];
        yield [ListRoot::class, 'ListItems cannot be applied'];
        yield [XmlRoot::class, 'XmlText cannot be applied'];
        yield [BadRootSource::class, 'Invalid default source HEADER'];
        yield [RootConflict::class, 'first.ids and second.ids both read GET.ids'];
        yield [FieldConflict::class, 'ids and filter.ids both read GET.ids'];
        yield [CrossScope::class, "invalid reference 'ids'"];
        yield [RootBodyConflict::class, 'JSON, POST'];
        yield [BadItem::class, 'other'];
    }

    #[DataProvider('invalidControllers')]
    public function testEntireClassRejected(string $class, string $message): void
    {
        self::assertSame(3, HeaderDto::validate(['id' => '3'])->id);
        $this->expectException(Annotation::class);
        $this->expectExceptionMessage($message);
        ControllerSchema::get($class);
    }

    public function testInheritedSourceErrorIdentifiesMethodAndFieldWithoutChangingDto(): void
    {
        try {
            ControllerSchema::get(InvalidListSource::class);
            self::fail('Expected invalid inherited list source');
        } catch (Annotation $error) {
            self::assertSame(InvalidListSource::class . '::read.request.ids: Invalid list source COOKIE', $error->getMessage());
            self::assertInstanceOf(Annotation::class, $error->getPrevious());
            self::assertNull(DtoSchema::get(Search::class)['ids']->sources);
        }
    }

    public function testScanErrorKeepsDistinctOwnersAndOriginalCause(): void
    {
        $location = BadDefault::class . '::read.ids: ';
        foreach ([BadDefault::class, InheritedBadDefault::class] as $class) {
            try {
                ControllerSchema::get($class);
                self::fail('Expected invalid list default');
            } catch (Annotation $error) {
                if ($class === InheritedBadDefault::class) {
                    self::assertStringStartsWith($class . ': ' . $location, $error->getMessage());
                    $error = $error->getPrevious();
                    self::assertInstanceOf(Annotation::class, $error);
                }
                self::assertStringStartsWith($location, $error->getMessage());
                self::assertInstanceOf(ConversionFailure::class, $error->getPrevious());
                self::assertSame(1, $error->getPrevious()->index);
            }
        }
    }

    public function testHookOrderIsOptionalForOneAndUsesExactIntegersForMultiple(): void
    {
        $single = ControllerSchema::get(GoodBody::class)->actions['create'];
        self::assertSame(['first'], array_column($single->onRequests, 'name'));
        $multiple = ControllerSchema::get(LargeOrders::class)->actions['read'];
        self::assertSame(['first', 'last'], array_column($multiple->onRequests, 'name'));
    }

    public function testAppendKeyDistinguishesLiteralKeysFromNestedPaths(): void
    {
        self::assertSame('user', FieldDefinition::appendKey('', 'user'));
        self::assertSame('user.name', FieldDefinition::appendKey('user', 'name'));
        self::assertSame('["user.name"]', FieldDefinition::appendKey('', 'user.name'));
        self::assertSame('items[0].@id', FieldDefinition::appendKey('items[0]', '@id'));
        self::assertSame('items[0][""]', FieldDefinition::appendKey('items[0]', ''));
        self::assertSame('items[0]["单价[元/件]\"A\""]', FieldDefinition::appendKey('items[0]', '单价[元/件]"A"'));
    }

    public function testSourceIsolationAndBodyOrder(): void
    {
        $original = DtoSchema::get(Search::class)['ids'];
        $schema = ControllerSchema::get(GoodBody::class);
        self::assertSame([F::RAW_POST, F::JSON], $schema->actions['create']->bodySources);
        self::assertSame([], $schema->actions['get']->bodySources);
        self::assertNull($schema->findApi('Get'));
        self::assertNull($schema->findApi(null));
        $bound = $schema->actions['get']->method->parameters['request']->fields['ids'];
        self::assertSame([F::GET], $bound->sources);
        self::assertSame([1, 2], $bound->defaultValue);
        $props = get_object_vars($original);
        $props['sources'] = [F::GET];
        self::assertSame($props, get_object_vars($bound));
        self::assertNull($original->sources);
        self::assertSame($original, DtoSchema::get(Search::class)['ids']);
        $this->expectException(Annotation::class);
        $original->withSources([F::COOKIE]);
    }

    public function testCycle(): void
    {
        $this->expectException(Annotation::class);
        $this->expectExceptionMessage('RecursiveDto.children');
        DtoSchema::get(RecursiveDto::class);
    }

    public function testDtoCannotDeclareAnArbitraryObjectField(): void
    {
        $this->expectException(Annotation::class);
        $this->expectExceptionMessage('InvalidServiceDto.service');
        DtoSchema::get(InvalidServiceDto::class);
    }

    public static function invalidParameters(): iterable
    {
        yield [static fn(#[Param([F::HEADER, F::COOKIE])] #[ListItems(ParamType::INT)] array $ids) => null];
        yield [static fn(#[Param] array|int $value) => null];
        yield [static fn(#[Param] int &$value) => null];
        yield [static fn(#[Param] int ...$value) => null];
        yield [static fn(#[Param] \DateTime $value) => null];
        yield [static fn(#[Param(F::GET)] \Stringable $service) => null];
        yield [static fn(#[Param] UploadFile $file) => null];
        yield [static fn(#[Param(F::FILE)] \stdClass $file) => null];
        yield [static fn(#[Param(F::FILE, preHandler: 'trim')] UploadFile $file) => null];
        yield [static fn(#[Param([F::GET, F::ROUTE])] string $value) => null];
        yield [static fn(#[Param([F::GET, F::GET])] string $value) => null];
        yield [static fn(#[Param(preHandler: DynamicHandler::class . '::clean')] string $value) => null];
        yield [static fn(#[Param(preHandler: [DynamicHandler::class, 'typo'])] string $value) => null];
        yield [static fn(#[Param(treatAsMissing: [0], treatAsNull: [0])] ?int $value) => null];
        yield [static fn(#[Param] array $value = [new \stdClass()]) => null];
        yield [static fn(#[Param] #[ListItems(Search::class, [new Required()])] array $value) => null];
    }

    #[DataProvider('invalidParameters')]
    public function testInvalidField(\Closure $function): void
    {
        $this->expectException(Annotation::class);
        $parameter = (new \ReflectionFunction($function))->getParameters()[0];
        FieldScanner::fromParameter($parameter, FieldScanner::param($parameter));
    }
}
