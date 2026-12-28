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

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$generatedDir = sys_get_temp_dir() . '/paypossible-gateway-unit-generated';

$generatedClassesAutoloader = new GeneratedClassesAutoloader(
    [
        new ExtensionAttributesGenerator(),
        new ExtensionAttributesInterfaceGenerator(),
        new FactoryGenerator(),
    ],
    new Io(new File(), $generatedDir)
);
spl_autoload_register([$generatedClassesAutoloader, 'load']);
