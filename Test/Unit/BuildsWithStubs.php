<?php
/**
 * Copyright (c) 2026 Payfast (Pty) Ltd
 *
 * Author: App Inlet (Pty) Ltd
 *
 * Released under the GNU General Public License
 */

namespace PayGate\PayWeb\Test\Unit;

use Magento\Framework\ObjectManagerInterface;
use PayGate\PayWeb\Model\Config;
use Psr\Log\AbstractLogger;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Builds a class that has a long constructor: every dependency a test does not name is a stub that does nothing
 */
trait BuildsWithStubs
{
    /**
     * @param class-string $class
     * @param array<string, object> $given Dependencies by constructor parameter name
     *
     * @return object
     */
    protected function build(string $class, array $given = []): object
    {
        // The controllers ask the object manager for the module's configuration when they are built
        if (!isset($given['objectManager'])) {
            $objectManager = $this->createStub(ObjectManagerInterface::class);
            $objectManager->method('create')->willReturn($this->createStub(Config::class));
            $given['objectManager'] = $objectManager;
        }

        $arguments = [];
        foreach ((new ReflectionMethod($class, '__construct'))->getParameters() as $parameter) {
            $type = $parameter->getType();
            if (array_key_exists($parameter->getName(), $given)) {
                $arguments[] = $given[$parameter->getName()];
            } elseif ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $arguments[] = $this->createStub($type->getName());
            } else {
                $arguments[] = $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : [];
            }
        }

        return new $class(...$arguments);
    }

    /**
     * A logger that keeps every line it is given, in ->lines
     *
     * @return AbstractLogger
     */
    protected function recordingLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var string[] */
            public array $lines = [];

            /**
             * @inheritDoc
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = (string)$message;
            }
        };
    }
}
