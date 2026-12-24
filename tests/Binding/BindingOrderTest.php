<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Binding;

use EasySwoole\HttpAnnotation\Attributes\Param;
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Exception\ParamValidateFail;
use EasySwoole\HttpAnnotation\Validator\{Func, Min, Optional, Required, ValidateRequest};
use PHPUnit\Framework\TestCase;

final class Profile extends AbstractDto
{
    #[Param(validate: [new Required()])]
    public ?int $id;
}

final class Check extends AbstractDto
{
    public static array $trace = [];
    public static ?\Throwable $throw = null;

    #[Param(validate: [new Func([self::class, 'check'])])]
    public int $min = 0;

    #[Param(preHandler: [self::class, 'trim'], treatAsMissing: [null], treatAsNull: [''],
        validate: [new Optional(), new Min(1)])]
    public ?int $max = null;

    #[Param(validate: [new Optional()])]
    public Profile $profile;

    public static function trim(string $value): string
    {
        self::$trace[] = 'pre';
        if (self::$throw) {
            throw self::$throw;
        }
        return trim($value);
    }

    public static function check(ValidateRequest $request): bool
    {
        self::$trace[] = [$request->value('max'), $request->isMissing('max'), $request->hasSet('max'), $request->value('profile')];
        return true;
    }
}

final class BindingOrderTest extends TestCase
{
    protected function setUp(): void
    {
        Check::$trace = [];
        Check::$throw = null;
    }

    public function testConvertAllBeforeValidatingAndExplicitNull(): void
    {
        Check::validate(['max' => ' 3 ', 'profile' => ['id' => '2']]);
        self::assertSame(['pre', [3, false, true, ['id' => '2']]], Check::$trace);
        Check::$trace = [];
        $dto = Check::validate(['max' => null, 'profile' => ['id' => '2']]);
        self::assertFalse($dto->hasProvided('max'));
        self::assertSame([[null, true, false, ['id' => '2']]], Check::$trace);
        $dto = Check::validate(['max' => ' ', 'profile' => ['id' => '2']]);
        self::assertTrue($dto->hasProvided('max'));
        self::assertNull($dto->max);
        self::assertSame(2, $dto->profile->id);
    }

    public function testSkipDoesNotDisableChildValidation(): void
    {
        try {
            Check::validate([]);
            self::fail();
        } catch (ParamValidateFail $e) {
            self::assertSame('profile.id', $e->getFieldPath());
            self::assertSame('Required', $e->getRuleName());
            self::assertSame([[null, true, false, null]], Check::$trace);
        }
    }

    public function testConversionShortCircuitsAllRules(): void
    {
        try {
            Check::validate(['max' => 'invalid']);
            self::fail();
        } catch (ParamValidateFail $e) {
            self::assertSame('type.int', $e->getMessageKey());
            self::assertSame(['pre'], Check::$trace);
        }
    }

    public function testStrictHandlerAndExceptionChain(): void
    {
        try {
            Check::validate(['max' => 2]);
            self::fail();
        } catch (ParamValidateFail $e) {
            self::assertSame('input.preHandler', $e->getMessageKey());
            self::assertInstanceOf(\TypeError::class, $e->getPrevious());
            self::assertSame([], Check::$trace);
        }
    }

    public function testHandlerExceptionRetainsCauseWithoutExposingItsMessage(): void
    {
        Check::$throw = new \RuntimeException('internal service error');
        try {
            Check::validate(['max' => '2']);
            self::fail('Expected handler failure');
        } catch (ParamValidateFail $error) {
            self::assertSame('input.preHandler', $error->getMessageKey());
            self::assertSame('max', $error->getFieldPath());
            self::assertSame(Check::$throw, $error->getPrevious());
            self::assertStringNotContainsString('internal service error', $error->getMessage());
        } finally {
            Check::$throw = null;
        }
    }

    public function testControlExceptionsPropagateUnchanged(): void
    {
        foreach ([\Swoole\Coroutine\CanceledException::class, \Swoole\Coroutine\TimeoutException::class,
            \Swoole\ExitException::class] as $class) {
            Check::$throw = new $class();
            try {
                Check::validate(['max' => '1']);
                self::fail();
            } catch (\Throwable $e) {
                self::assertSame(Check::$throw, $e);
            } finally {
                Check::$throw = null;
            }
        }
    }
}
