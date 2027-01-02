<?php

declare(strict_types=1);

namespace EasySwoole\HttpAnnotation\Tests\Document;

use EasySwoole\HttpAnnotation\Document\Document;
use EasySwoole\HttpAnnotation\Exception\Annotation;
use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;

final class DocumentAssetTest extends TestCase
{
    // Load Document from a temporary copy so __DIR__ points to disposable assets.
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRequiredAssetsFailWithTheirPathAndCanBeRestored(): void
    {
        $source = dirname(__DIR__, 2) . '/src/Document';
        $dir = realpath(sys_get_temp_dir()) . '/annotation-' . bin2hex(random_bytes(6));
        mkdir("$dir/assets", recursive: true);
        $assets = ['doc.tpl', 'assets/doc.css', 'assets/try-request.js', 'assets/try-response.js', 'assets/doc.js'];
        try {
            copy("$source/Document.php", "$dir/Document.php");
            require "$dir/Document.php";
            $doc = new Document(__DIR__ . '/Fixtures/Orders.php');
            $project = $doc->scan();
            foreach ($assets as $file) {
                copy("$source/$file", "$dir/$file");
            }
            $expected = $doc->renderHtml($project);
            foreach ($assets as $file) {
                $path = "$dir/$file";
                foreach ([null, '', " \t\n"] as $content) {
                    if ($content === null) {
                        unlink($path);
                    } else {
                        file_put_contents($path, $content);
                    }
                    try {
                        $doc->renderHtml($project);
                        self::fail("Expected an error for $file");
                    } catch (Annotation $error) {
                        self::assertStringContainsString($path, $error->getMessage());
                    }
                }
                copy("$source/$file", $path);
                self::assertSame($expected, $doc->renderHtml($project));
            }
        } finally {
            foreach (['Document.php', ...$assets] as $file) {
                if (is_file("$dir/$file")) {
                    unlink("$dir/$file");
                }
            }
            rmdir("$dir/assets");
            rmdir($dir);
        }
    }
}
