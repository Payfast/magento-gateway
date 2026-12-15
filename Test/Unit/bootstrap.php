<?php
/**
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

// Bootstrap for the unit tests. They mock Magento's classes, so they need Magento's code base but no database
// and no installed store.

error_reporting(E_ALL);
ini_set('display_errors', '1');

// The module sits in app/code/PayGate/PayWeb of a Magento code base: in the pipeline and in the DDEV store alike
$autoloader = __DIR__ . '/../../../../../../vendor/autoload.php';

if (!file_exists($autoloader)) {
    throw new \RuntimeException(
        "Magento's autoloader was not found. Run the tests from app/code/PayGate/PayWeb inside a Magento code base."
    );
}

$loader = require_once $autoloader;

// Without an installed store the module is not registered, so its classes are mapped here
if ($loader instanceof \Composer\Autoload\ClassLoader) {
    $loader->addPsr4('PayGate\\PayWeb\\', dirname(__DIR__, 2) . '/');
}

// Makes "<Class>Factory" classes on demand, as Magento's own unit test framework does, so tests can stub them
if (class_exists(\Magento\Framework\TestFramework\Unit\Autoloader\GeneratedClassesAutoloader::class)) {
    $generated = new \Magento\Framework\TestFramework\Unit\Autoloader\GeneratedClassesAutoloader(
        [new \Magento\Framework\TestFramework\Unit\Autoloader\FactoryGenerator()],
        new \Magento\Framework\Code\Generator\Io(
            new \Magento\Framework\Filesystem\Driver\File(),
            sys_get_temp_dir() . '/payweb-unit-generated'
        )
    );
    spl_autoload_register([$generated, 'load']);
}
