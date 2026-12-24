<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Schema;

use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, Param};
use EasySwoole\HttpAnnotation\Bean\AbstractDto;
use EasySwoole\HttpAnnotation\Schema\{ControllerSchema, DtoSchema};
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;

#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY)]
final readonly class YieldingParam extends Param
{
    public function __construct()
    {
        parent::__construct();
        if (CacheTest::$pause) {
            CacheTest::$pause = false;
            Coroutine::yield();
        }
    }
}

final class Shared extends AbstractDto
{
    #[YieldingParam]
    public int $id;
}

final class SharedController extends AnnotationController
{
    #[Api]
    public function lookup(#[YieldingParam] int $id): void {}
}

final class CacheTest extends TestCase
{
    public static bool $pause = false;

    public function testFirstSuccessfulPublisherWins(): void
    {
        $results = [];
        Coroutine\run(static function () use (&$results): void {
            foreach ([
                static fn() => ControllerSchema::get(SharedController::class),
                static fn() => DtoSchema::get(Shared::class)['id'],
            ] as $get) {
                self::$pause = true;
                $cid = Coroutine::create(static function () use (&$results, $get): void {
                    $results[] = $get();
                });
                $results[] = $get();
                Coroutine::resume($cid);
                $results[] = $get();
            }
        });
        self::assertCount(6, $results);
        self::assertSame($results[0], $results[1]);
        self::assertSame($results[0], $results[2]);
        self::assertSame($results[3], $results[4]);
        self::assertSame($results[3], $results[5]);
    }
}
