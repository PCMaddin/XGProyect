<?php

declare(strict_types=1);

namespace Tests\Unit\App\Http\Controllers\Install;

use App\Http\Controllers\Install\Steps\RequirementsController;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Regression: the installer wanted a config/xgp-db-config.php that no
 * checkout has, and the page only said it was not writable.
 */
#[CoversClass(RequirementsController::class)]
class RequirementsConfigFileTest extends TestCase
{
    public function testTheMissingConfigurationFileIsCreated(): void
    {
        $directory = sys_get_temp_dir() . '/xgp-config-' . uniqid();
        File::makeDirectory($directory);
        $this->app->useConfigPath($directory);

        try {
            $result = (new ReflectionMethod(RequirementsController::class, 'checkFilesPermissions'))->invoke(new RequirementsController());

            $this->assertIsArray($result);
            $this->assertSame('success', $result['result']);
            $this->assertSame("<?php\n", file_get_contents($directory . '/xgp-db-config.php'));
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
