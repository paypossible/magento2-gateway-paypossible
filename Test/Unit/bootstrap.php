<?php
/**
 * PayPossible PaymentGateway.
 *
 * Unit test bootstrap. Mirrors Magento's dev/tests/unit bootstrap so that generated
 * classes (factories, extension attributes) can be autoloaded and mocked.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

use Magento\Framework\Code\Generator\Io;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\TestFramework\Unit\Autoloader\ExtensionAttributesGenerator;
use Magento\Framework\TestFramework\Unit\Autoloader\ExtensionAttributesInterfaceGenerator;
use Magento\Framework\TestFramework\Unit\Autoloader\FactoryGenerator;
use Magento\Framework\TestFramework\Unit\Autoloader\GeneratedClassesAutoloader;

// Use the autoloader of whatever installed the module, so the tests run against that Magento's libraries.
$moduleDir = dirname(__DIR__, 2);
$autoloadCandidates = [
    $moduleDir . '/vendor/autoload.php',              // standalone checkout of this repository
    dirname($moduleDir, 2) . '/autoload.php',         // <project>/vendor/paypossible/payment-gateway
    dirname($moduleDir, 4) . '/vendor/autoload.php',  // <project>/app/code/PayPossible/PaymentGateway
];
$autoload = null;
foreach ($autoloadCandidates as $candidate) {
    if (is_file($candidate)) {
        $autoload = $candidate;
        break;
    }
}
if ($autoload === null) {
    throw new \RuntimeException(
        "No Composer autoloader found. Run `composer install`. Looked for:\n  " . implode("\n  ", $autoloadCandidates)
    );
}
require $autoload;

// Generate classes into a fresh directory per run, so classes generated for another Magento version or older code
// are never reused.
$generatedDir = sys_get_temp_dir() . '/paypossible-gateway-unit-' . bin2hex(random_bytes(8));
register_shutdown_function(static function () use ($generatedDir): void {
    $driver = new File();
    if ($driver->isDirectory($generatedDir)) {
        $driver->deleteDirectory($generatedDir);
    }
});

$generatedClassesAutoloader = new GeneratedClassesAutoloader(
    [
        new ExtensionAttributesGenerator(),
        new ExtensionAttributesInterfaceGenerator(),
        new FactoryGenerator(),
    ],
    new Io(new File(), $generatedDir)
);
spl_autoload_register([$generatedClassesAutoloader, 'load']);
