<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Schema;

use EasySwoole\HttpAnnotation\AnnotationChecker;
use EasySwoole\HttpAnnotation\Document\Document;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use EasySwoole\HttpAnnotation\Schema\ControllerScanner;
use PHPUnit\Framework\TestCase;

final class DiscoveryTest extends TestCase
{
    public function testCheckCountsConcreteControllersEvenWhenCachedOrOmittedFromDocumentation(): void
    {
        $dir = sys_get_temp_dir() . '/annotation-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $cases = [
            'Ordinary' => ['class Ordinary extends \EasySwoole\Http\AbstractInterface\Controller {}', 0, 0],
            'Base' => ['abstract class Base extends AnnotationController { #[Api] public function index(): void {} }', 0, 0],
            'Ungrouped' => ['final class Ungrouped extends Base {}', 1, 0],
            'EmptyGroup' => ["#[ApiGroup('Empty')] final class EmptyGroup extends AnnotationController {}", 1, 0],
            'Grouped' => ["#[ApiGroup('Demo')] final class Grouped extends Base {}", 1, 1],
        ];
        $header = <<<'PHP'
<?php
namespace Demo\Counting;
use EasySwoole\HttpAnnotation\AnnotationController;
use EasySwoole\HttpAnnotation\Attributes\{Api, ApiGroup};
PHP;
        try {
            self::assertSame(0, AnnotationChecker::check($dir));
            $total = 0;
            foreach ($cases as $name => [$source, $count, $groups]) {
                $file = "$dir/$name.php";
                file_put_contents($file, "$header\n$source");
                require $file;
                self::assertSame($count, AnnotationChecker::check($file), $name);
                self::assertCount($groups, (new Document($file))->scan()->groups, $name);
                $total += $count;
                self::assertSame($total, AnnotationChecker::check($dir), $name);
            }
            self::assertSame(3, AnnotationChecker::check($dir));
            self::assertCount(1, (new Document($dir))->scan()->groups);
        } finally {
            foreach (glob("$dir/*.php") as $file) {
                unlink($file);
            }
            rmdir($dir);
        }
    }

    public function testDocumentSkipsInvalidUngroupedControllerButCheckerRejectsIt(): void
    {
        $dir = sys_get_temp_dir() . '/annotation-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $file = $dir . '/Mixed.php';
        file_put_contents($file, <<<'PHP'
<?php
namespace Demo\Discovery {
    use EasySwoole\HttpAnnotation\AnnotationController;
    use EasySwoole\HttpAnnotation\Attributes\{Api, ApiGroup};
    abstract class Base extends AnnotationController {
        #[Api] public function index(): void {}
    }
    #[ApiGroup('Demo')]
    final class /* marker */ Index extends Base {}
}
namespace {
    final class BrokenExample extends \Demo\Discovery\Base {
        #[\EasySwoole\HttpAnnotation\Attributes\Api]
        public function run(int $missing): void {}
    }
}
PHP);
        $other = $dir . '/NoClasses.php';
        file_put_contents($other, <<<'PHP'
<?php
throw new Exception('must not run');
/* class Fake {} */
$label = 'class Fake';
$object = new class {};
$name = Unknown::class;
PHP);
        $loader = static function (string $name) use ($file): void {
            if ($name === 'Demo\Discovery\Base') {
                require_once $file;
            }
        };
        spl_autoload_register($loader);
        try {
            self::assertSame([], iterator_to_array(ControllerScanner::classes($other)));
            self::assertSame(['Demo\Discovery\Index', 'BrokenExample'], iterator_to_array(ControllerScanner::classes($dir)));
            $groups = (new Document($dir, 'Demo\Discovery'))->scan()->groups;
            self::assertCount(1, $groups);
            self::assertSame('Demo\Discovery\Index', $groups[0]->controller);
            self::assertSame('/', $groups[0]->apis[0]->path);
            $this->expectException(Annotation::class);
            $this->expectExceptionMessage('BrokenExample::run');
            AnnotationChecker::check($dir);
        } finally {
            spl_autoload_unregister($loader);
            unlink($file);
            unlink($other);
            rmdir($dir);
        }
    }

    public function testMissingDirectory(): void
    {
        $this->expectException(Annotation::class);
        $this->expectExceptionMessage('absent-dir');
        AnnotationChecker::check(__DIR__ . '/absent-dir');
    }
}
