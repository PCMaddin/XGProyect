<?php

declare(strict_types=1);

namespace Tests\Unit\App\Http\Game;

use App\Http\Controllers\GameController;
use PHPUnit\Framework\Attributes\CoversClass;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Tests\TestCase;

/**
 * Regression: links led to pages that no longer exist (statistics,
 * resourceSettings, start), which the game answers with the overview, and
 * the start page linked to pages of the old index.php.
 */
#[CoversClass(GameController::class)]
class GamePageLinksTest extends TestCase
{
    public function testEveryLinkedPageExists(): void
    {
        $pages = (new ReflectionClass(GameController::class))->getConstant('PAGES');
        $this->assertIsArray($pages);
        $unknown = [];
        $links = 0;

        foreach (['app', 'resources'] as $directory) {
            /** @var SplFileInfo $file */
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($directory), RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                if (!in_array($file->getExtension(), ['php', 'js'], true)) {
                    continue;
                }

                $source = (string) file_get_contents($file->getPathname());
                $this->assertStringNotContainsString('index.php?page=', $source, $file->getPathname());
                preg_match_all('/game\.php\?page=([a-zA-Z0-9_]+)/', $source, $found);
                $links += count($found[1]);

                foreach (array_diff($found[1], array_keys($pages)) as $page) {
                    $unknown[] = $file->getFilename() . ': ' . $page;
                }
            }
        }

        $this->assertGreaterThan(100, $links);
        $this->assertSame([], $unknown);
    }
}
