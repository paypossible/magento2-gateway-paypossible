<?php
/**
 * PayPossible PaymentGateway.
 *
 * @category  PayPossible
 * @package   PayPossible_PaymentGateway
 * @author    PayPossible PaymentGateway
 * @copyright PayPossible PaymentGateway
 */

namespace PayPossible\PaymentGateway\Test\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Test-double helpers that work the same on PHPUnit 9, 10 and 12.
 *
 * PHPUnit 12 reports every mock object that configures no expectations. Use createStub() for collaborators a test
 * only reads from, createMock() only where the test sets expectations, and these helpers for the rest.
 */
trait TestDoubleTrait
{
    /**
     * Create a double of a concrete class without running its constructor, stubbing only $methods.
     *
     * All other methods keep their real behaviour, which suits Magento data objects populated with setData().
     * PHPUnit 12.5+ can build this as a stub; older versions only offer a mock builder and don't report mocks
     * without expectations.
     *
     * @param string $className
     * @param string[] $methods
     * @return object
     */
    private function partialStub(string $className, array $methods = []): object
    {
        if (method_exists(TestCase::class, 'getStubBuilder')) {
            return static::getStubBuilder($className)
                ->disableOriginalConstructor()
                ->onlyMethods($methods)
                ->getStub();
        }

        return $this->getMockBuilder($className)
            ->disableOriginalConstructor()
            ->onlyMethods($methods)
            ->getMock();
    }

    /**
     * Build a real object, passing $arguments by constructor parameter name and a stub for every other object.
     *
     * Optional object parameters are stubbed too, so Magento constructors never fall back to
     * ObjectManager::getInstance(). Scalars without an argument take their default value, or null.
     *
     * @param string $className
     * @param array $arguments
     * @return object
     * @throws \LogicException When a required scalar has no value, or an argument matches no parameter
     */
    private function newObject(string $className, array $arguments = []): object
    {
        $constructor = (new \ReflectionClass($className))->getConstructor();
        if ($constructor === null) {
            return new $className();
        }

        $values = [];
        foreach ($constructor->getParameters() as $parameter) {
            $name = $parameter->getName();
            $type = $parameter->getType();
            if (array_key_exists($name, $arguments)) {
                $values[] = $arguments[$name];
                unset($arguments[$name]);
            } elseif ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
                $values[] = $this->createStub($type->getName());
            } elseif ($parameter->isDefaultValueAvailable()) {
                $values[] = $parameter->getDefaultValue();
            } elseif ($parameter->allowsNull()) {
                $values[] = null;
            } else {
                throw new \LogicException(sprintf('Cannot build %s: pass a value for $%s.', $className, $name));
            }
        }
        if ($arguments) {
            throw new \LogicException(sprintf(
                '%s has no constructor parameter named: %s',
                $className,
                implode(', ', array_keys($arguments))
            ));
        }

        return new $className(...$values);
    }
}
