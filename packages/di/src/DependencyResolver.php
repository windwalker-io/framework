<?php

declare(strict_types=1);

namespace Windwalker\DI;

use Closure;
use InvalidArgumentException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use Reflector;
use TypeError;
use UnexpectedValueException;
use Windwalker\DI\Attributes\Factory;
use Windwalker\DI\Attributes\Lazy;
use Windwalker\DI\Attributes\NoAutowire;
use Windwalker\DI\Attributes\Service;
use Windwalker\DI\Definition\DefinitionInterface;
use Windwalker\DI\Definition\ObjectBuilderDefinition;
use Windwalker\DI\Exception\DefinitionNotFoundException;
use Windwalker\DI\Exception\DefinitionResolveException;
use Windwalker\DI\Exception\DependencyResolutionException;
use Windwalker\Utilities\Reflection\ReflectionCallable;
use Windwalker\Utilities\Wrapper\RawWrapper;
use Windwalker\Utilities\Wrapper\ValueReference;

use function Windwalker\collect;
use function Windwalker\unwrap_lazy_object;

/**
 * The ObjectFactory class.
 */
class DependencyResolver
{
    protected Container $container;

    /**
     * DependencyResolver constructor.
     *
     * @param  Container  $container
     */
    public function __construct(Container $container)
    {
        $this->container = $container;
    }

    /**
     * @throws  ContainerExceptionInterface
     * @throws  DefinitionResolveException
     * @throws  DependencyResolutionException
     * @throws  DefinitionNotFoundException
     * @throws  NotFoundExceptionInterface
     * @throws  ReflectionException
     */
    public function newInstance(mixed $class, array $args = [], DIOptions|int $options = new DIOptions()): object
    {
        if ($class instanceof DefinitionInterface) {
            return $this->container->resolve($class);
        }

        if (!$options->containerMerged) {
            $options = $this->mergeOptionsDefaults($options);
            $options->containerMerged = true;
        }

        if (is_string($class)) {
            /** @var DIOptions $options */
            $builder = fn(array $args, DIOptions $options)
                => $this->resolveMembersAttributes(
                    $this->newInstanceByClassName($class, $args, $options),
                    $options,
                );

            if (!$options->ignoreAttributes) {
                $builder = $this->container
                    ->getAttributesResolver()
                    ->resolveClassCreate($class, $builder, $this->toAttributeOptions($options));
            }

            try {
                $instance = $builder($args, $options);
            } catch (ContainerExceptionInterface $e) {
                throw new DefinitionResolveException(
                    sprintf(
                        'Error when creating object %s: %s',
                        $class,
                        $e->getMessage(),
                    ),
                    $e->getCode(),
                    $e,
                );
            }
        } elseif (is_callable($class)) {
            $instance = $this->container->call($class, $args, null, $options);

            if (
                $instance instanceof Closure
                && new ReflectionFunction($instance)->getAttributes(Factory::class) !== []
            ) {
                return $this->container->resolve($instance, $args, $options);
            }

            if (!is_object($instance)) {
                throw new UnexpectedValueException(
                    sprintf(
                        'The callback for creating instance must return an object, got %s.',
                        get_debug_type($instance),
                    ),
                );
            }

            $instance = $this->resolveMembersAttributes($instance, $options);

            if (!$options->ignoreAttributes) {
                $instance = $this->container
                    ->getAttributesResolver()
                    ->decorateObject($instance, $this->toAttributeOptions($options));
            }

            // If is definition object, means this callable is a factory, let's resolve definition.
            if ($instance instanceof DefinitionInterface) {
                $instance = $this->container->resolve($instance, $args, $options);
            }

            return $instance;
        } else {
            throw new InvalidArgumentException(
                'New instance must get first argument as a class name, a callable or a DefinitionInterface object.',
            );
        }

        return $instance;
    }

    protected function resolveMembersAttributes(object $instance, DIOptions $options): object
    {
        if (!$options->ignoreAttributes) {
            $instance = $this->container
                ->getAttributesResolver()
                ->resolveObjectMembers($instance, $this->toAttributeOptions($options));
        }

        return $instance;
    }

    /**
     * @throws  ReflectionException
     * @throws  DependencyResolutionException
     */
    public function newInstanceByClassName(
        string $class,
        array $args = [],
        DIOptions|int $options = new DIOptions(),
    ): object {
        if (!$options->containerMerged) {
            $options = $this->mergeOptionsDefaults($options);
            $options->containerMerged = true;
        }

        $reflection = new ReflectionClass($class);

        $constructor = $reflection->getConstructor();

        // If there are no parameters, just return a new object.
        if (null === $constructor) {
            return new $class();
        }

        // $parameters = $constructor->getParameters();
        //
        // if (array_diff(array_column($parameters, 'name'), array_keys($args)) === []) {
        //     return new $class(...$args);
        // }

        try {
            $args = array_merge($this->container->whenCreating($class)->resolveArguments($this->container), $args);

            $args = $this->getMethodArgs($constructor, $args, $options);
        } catch (ContainerExceptionInterface $e) {
            throw new DependencyResolutionException(
                $e->getMessage() . ' - Target class: ' . $class,
                $e->getCode(),
                $e,
            );
        }

        try {
            // Create a callable for the dataStore
            return $reflection->newInstanceArgs($args);
        } catch (TypeError $e) {
            throw new DependencyResolutionException($e->getMessage(), $e->getCode(), $e);
        }
    }

    /**
     * Build an array of constructor parameters.
     *
     * @param  ReflectionFunctionAbstract  $method   Method for which to build the argument array.
     * @param  array                       $args     The default args if class hint not provided.
     * @param  DIOptions|int               $options
     *
     * @return  array  Array of arguments to pass to the method.
     *
     * @throws  ContainerExceptionInterface
     * @throws  DefinitionResolveException
     * @throws  DependencyResolutionException
     * @throws  NotFoundExceptionInterface
     * @throws  ReflectionException
     * @since   2.0
     */
    protected function getMethodArgs(
        ReflectionFunctionAbstract $method,
        array $args = [],
        DIOptions|int $options = new DIOptions(),
    ): array {
        if (!$options->containerMerged) {
            $options = $this->mergeOptionsDefaults($options);
            $options->containerMerged = true;
        }

        $methodArgs = [];

        foreach ($method->getParameters() as $i => $param) {
            $dependencyVarName = $param->getName();

            // Prior (1): Handler ...$args
            if ($param->isVariadic()) {
                if ($param->getPosition() === 0) {
                    return $args;
                }

                $trailing = [];

                foreach ($args as $key => $v) {
                    if (is_numeric($key)) {
                        $trailing[] = &$this->resolveParameterValue(
                            $this->resolveParameterAttributes($v, $param),
                        );
                    }

                    unset($v);
                }

                $trailing = array_slice($trailing, $i);
                $methodArgs = static::merge($methodArgs, $trailing);
                continue;
            }

            // Prior (2): Argument with numeric keys.
            if (array_key_exists($i, $args)) {
                $methodArgs[$dependencyVarName] = &$this->resolveParameterValue(
                    $this->resolveParameterAttributes($args[$i], $param),
                );
                continue;
            }

            // Prior (3): Argument with named keys.
            if (array_key_exists($dependencyVarName, $args)) {
                $methodArgs[$dependencyVarName] = &$this->resolveParameterValue(
                    $this->resolveParameterAttributes($args[$dependencyVarName], $param),
                );
                continue;
            }

            // Prior (4): Argument with class type hints.
            $value = null;
            $value = &$this->resolveParameterAttributes($value, $param);

            if ($value !== null) {
                $value = &$this->resolveParameterValue($value);
            } else {
                // resolveParameterValue() will be called in resolveParameterDependency()
                $value = &$this->resolveParameterDependency($param, $args, $options);
            }

            if ($value !== null || $this->shouldSetNull($param)) {
                $methodArgs[$dependencyVarName] = &$value;

                unset($value);
                continue;
            }

            unset($value);

            if ($param->isOptional()) {
                // Finally, if there is a default parameter, use it.
                if ($param->isDefaultValueAvailable()) {
                    $methodArgs[$dependencyVarName] = $param->getDefaultValue();
                }

                continue;
            }

            throw new DependencyResolutionException(
                sprintf(
                    'Cannot resolve argument %s: $%s for %s%s()',
                    $i + 1,
                    $dependencyVarName,
                    $method instanceof ReflectionMethod ? $method->getDeclaringClass()->getName() . '::' : '',
                    $method->getShortName(),
                ),
            );
            // $methodArgs[$i] = null;
        }

        return $methodArgs;
    }

    protected function shouldSetNull(ReflectionParameter $param): bool
    {
        if (!$param->allowsNull()) {
            return false;
        }

        // If allow NULL but has default value, only set NULL when default is NULL.
        if ($param->isDefaultValueAvailable()) {
            return $param->getDefaultValue() === null;
        }

        return true;
    }

    /**
     * @throws  NotFoundExceptionInterface
     * @throws  DefinitionResolveException
     * @throws  ContainerExceptionInterface
     * @throws  ReflectionException
     */
    public function &resolveParameterDependency(
        ReflectionParameter $param,
        array $args = [],
        DIOptions|int $options = new DIOptions(),
    ): mixed {
        if (!$options->containerMerged) {
            $options = $this->mergeOptionsDefaults($options);
            $options->containerMerged = true;
        }

        $autowire = $options->autowire;
        $nope = null;

        $noAutowire = $param->getAttributes(NoAutowire::class) !== [];

        $type = $param->getType();
        // $dependencyVarName = $param->getName();

        // Currently we don't support IntersectionType
        if (!$type || $type instanceof ReflectionIntersectionType) {
            return $nope;
        }

        if ($type instanceof ReflectionUnionType) {
            $dependencies = $type->getTypes();
        } else {
            /** @var array<ReflectionNamedType> $dependencies */
            $dependencies = [$type];
        }

        foreach ($dependencies as $type) {
            // Currently we don't support IntersectionType
            if ($type instanceof ReflectionIntersectionType) {
                continue;
            }

            $depObject = null;
            $dependencyClassName = $type->getName();

            if (
                !class_exists($dependencyClassName)
                && !interface_exists($dependencyClassName)
                && !enum_exists($dependencyClassName)
            ) {
                // Next dependency
                continue;
            }

            $dependency = new ReflectionClass($dependencyClassName);

            if (array_key_exists($dependencyClassName, $args)) {
                // If an arg provided, use it.
                return $args[$dependencyClassName];
            }

            if ($noAutowire) {
                continue;
            }

            $create = function &() use (
                $options,
                $param,
                $dependency,
                $autowire,
                $dependencyClassName,
            ) {
                $depObject = null;

                if ($this->container->has($dependencyClassName)) {
                    // If the dependency class name is registered with this container or a parent, use it.
                    $depObject = $this->container->get($dependencyClassName);
                } elseif (
                    $autowire
                    && !$dependency->isAbstract()
                    && !$dependency->isInterface()
                    && !$dependency->isTrait()
                    && $dependency->isInstantiable()
                    && !$param->allowsNull()
                ) {
                    // Otherwise we create this object recursive

                    // Find child args if set
                    if (isset($args[$dependencyClassName]) && is_array($args[$dependencyClassName])) {
                        $childArgs = $args[$dependencyClassName];
                    } else {
                        $childArgs = [];
                    }

                    $dependencyClassAlias = $this->container->resolveAlias($dependencyClassName);

                    $depObject = $this->newInstance($dependencyClassAlias, $childArgs, $options);
                }

                return $depObject;
            };

            $ref = new ReflectionClass($dependencyClassName);

            if (
                static::isProxyable($ref)
                && ($this->canLazy($ref, $options) || $this->canLazy($param, $options))
                && ($this->container->has($dependencyClassName) || ($autowire && !$param->allowsNull()))
                && !$this->isCachedSubclassInstance($dependencyClassName, $ref)
            ) {
                $depObject = $ref->newLazyProxy(
                    function () use ($create, $ref) {
                        $value = $this->resolveParameterValue($create());

                        // Initialized proxies must also be unwrapped before returning from a lazy factory.
                        if (is_object($value)) {
                            $value = unwrap_lazy_object($value);
                        }

                        static::assertProxyCompatible($ref, $value);

                        return $value;
                    },
                );

                return $depObject;
            }

            $depObject = &$create();

            if ($depObject instanceof $dependencyClassName) {
                return $this->resolveParameterValue($depObject);
            }
        }

        if (isset($depObject)) {
            $types = collect($dependencies)
                ->map(fn(ReflectionType $dep) => $dep->getName())
                ->implode('|');

            throw new DefinitionResolveException(
                sprintf(
                    'Unable to resolve %s argument #%s type: %s with %s given',
                    $param->getDeclaringClass()?->getName() ?? '*UnknownClass*',
                    $param->getPosition(),
                    (string) $types,
                    get_debug_type($depObject),
                ),
            );
        }

        return $nope;
    }

    /**
     * Extract wrapper, resolve reference or create object by builder definitions.
     *
     * @param  mixed  $value
     *
     * @return  mixed
     *
     * @since  3.5.1
     */
    public function &resolveParameterValue(mixed &$value): mixed
    {
        if ($value instanceof RawWrapper) {
            $value = $value();
        } else {
            if ($value instanceof ValueReference) {
                $v = $value($this->container->getParameters());

                if ($v === null && $this->container->getParent() instanceof Container) {
                    $v = $value($this->container->getParent()->getParameters());
                }

                $value = $v;
            }

            if ($value instanceof ObjectBuilderDefinition) {
                $value = $this->container->resolve($value);
            }
        }

        return $value;
    }

    public function &resolveParameterAttributes(
        mixed &$value,
        ReflectionParameter $param,
        DIOptions|int $options = new DIOptions(),
    ): mixed {
        if (!$options->containerMerged) {
            $options = $this->mergeOptionsDefaults($options);
            $options->containerMerged = true;
        }

        if (!$options->ignoreAttributes && $param->getAttributes()) {
            $value = &$this->container
                ->getAttributesResolver()
                ->resolveParameter($value, $param, $this->toAttributeOptions($options));
        }

        return $value;
    }

    /**
     * Execute a callable with dependencies.
     *
     * @param  mixed        $callable  Do not use callable hint, will check callable after context bounded.
     * @param  array        $args
     * @param  object|null  $context
     * @param  int          $options
     *
     * @return  mixed
     *
     * @throws  ContainerExceptionInterface
     * @throws  DefinitionResolveException
     * @throws  DependencyResolutionException
     * @throws  NotFoundExceptionInterface
     * @throws  ReflectionException
     */
    public function call(
        mixed $callable,
        array $args = [],
        ?object $context = null,
        DIOptions|int $options = new DIOptions(),
    ): mixed {
        $ref = new ReflectionCallable($callable);

        if (!$options->containerMerged) {
            $options = $this->mergeOptionsDefaults($options);
            $options->containerMerged = true;
        }

        $closure = function (array $args, DIOptions $options) use ($context, $callable, $ref) {
            $args = $this->getMethodArgs($ref->getReflector(), $args, $options);

            if (!$options->ignoreAttributes) {
                $callable = $this->container
                    ->getAttributesResolver()
                    ->resolveCallable($callable, $context, $this->toAttributeOptions($options));
            }

            return $callable(...$args);
        };

        return $closure($args, $options);
    }

    public static function merge(array ...$args): array
    {
        return array_merge(...$args);
    }

    /**
     * @param  ReflectionClass  $dependency
     *
     * @return  bool
     */
    protected static function isService(ReflectionClass $dependency): bool
    {
        return $dependency->getAttributes(Service::class, ReflectionAttribute::IS_INSTANCEOF) !== [];
    }

    public function mergeOptionsDefaults(int|DIOptions $options): DIOptions
    {
        return DIOptions::wrap($options)->withDefaults($this->container->options);
    }

    /**
     * Build the `$options` array expected by the base `AttributesResolver` methods from the given `DIOptions`.
     *
     * @param  DIOptions  $options
     *
     * @return  array{excludes: class-string[]}
     */
    protected function toAttributeOptions(DIOptions $options): array
    {
        return [
            'excludes' => $options->excludeAttributes ?? [],
        ];
    }

    /**
     * Whether a lazy proxy can be created. Classes that can not be proxied (interfaces, abstract classes,
     * internal classes...) always return false so callers fall back to the normal creating flow.
     */
    public function canLazy(
        string|ReflectionClass|ReflectionParameter|ReflectionProperty $classOrRef,
        DIOptions $options,
    ): bool {
        if (is_string($classOrRef)) {
            if (!class_exists($classOrRef)) {
                return false;
            }

            $classOrRef = new ReflectionClass($classOrRef);
        }

        if ($classOrRef instanceof ReflectionClass && !static::isProxyable($classOrRef)) {
            return false;
        }

        $lazy = $options->lazy ?? $this->container->options->lazy;

        return $lazy || static::getAttributeFromReflection($classOrRef, Lazy::class);
    }

    /**
     * PHP only accepts a real instance for a lazy proxy if the proxy class is the same class as the real
     * instance, or a sub-class of it that adds no properties and overrides neither __destruct nor __clone.
     * Check it ourselves, so we can throw an explainable exception instead of a bare TypeError.
     *
     * @throws  DefinitionResolveException
     */
    public static function assertProxyCompatible(ReflectionClass $proxyRef, mixed $real): void
    {
        if (!is_object($real)) {
            throw new DefinitionResolveException(
                sprintf(
                    'Unable to initialize lazy object %s: the resolved value is %s, an object is required. '
                    . 'Disable lazy for this dependency, see %s::$lazy.',
                    $proxyRef->getName(),
                    get_debug_type($real),
                    DIOptions::class,
                ),
            );
        }

        $realClass = $real::class;

        if ($realClass === $proxyRef->getName()) {
            return;
        }

        $reason = null;

        if (!$proxyRef->isSubclassOf($realClass)) {
            $reason = 'it is not the same class nor a parent class of the declared type';
        } else {
            for ($ref = $proxyRef; $ref && $ref->getName() !== $realClass; $ref = $ref->getParentClass()) {
                foreach ($ref->getProperties() as $property) {
                    if (!$property->isStatic() && $property->getDeclaringClass()->getName() === $ref->getName()) {
                        $reason = sprintf(
                            '%s declares additional property $%s',
                            $ref->getName(),
                            $property->getName(),
                        );
                        break 2;
                    }
                }

                foreach (['__destruct', '__clone'] as $method) {
                    if (
                        $ref->hasMethod($method)
                        && $ref->getMethod($method)->getDeclaringClass()->getName() === $ref->getName()
                    ) {
                        $reason = sprintf('%s overrides %s()', $ref->getName(), $method);
                        break 2;
                    }
                }
            }
        }

        if ($reason !== null) {
            throw new DefinitionResolveException(
                sprintf(
                    'Unable to initialize lazy object %s with a real instance of %s: %s. '
                    . 'PHP lazy proxy requires the real instance to be the same class, or the proxy class to be a '
                    . 'sub-class that adds no properties and overrides neither __destruct nor __clone. '
                    . 'Disable lazy for this dependency (DIOptions lazy: false) or type-hint the concrete class.',
                    $proxyRef->getName(),
                    $realClass,
                    $reason,
                ),
            );
        }
    }

    /**
     * A proxy of the declared class can't wrap a cached instance of a different (sub)class.
     */
    protected function isCachedSubclassInstance(string $id, ReflectionClass $ref): bool
    {
        if (!$this->container->hasCached($id)) {
            return false;
        }

        return $this->container->get($id)::class !== $ref->getName();
    }

    /**
     * Whether a lazy proxy can be created for the class. Interfaces, abstract classes and internal classes
     * can not be proxied. Classes with attributes other than Lazy are resolved eagerly because attributes
     * may replace the instance with an incompatible type.
     */
    public static function isProxyable(ReflectionClass $ref): bool
    {
        if (!$ref->isInstantiable() || static::isInternal($ref)) {
            return false;
        }

        foreach ($ref->getAttributes() as $attribute) {
            if ($attribute->getName() !== Lazy::class) {
                return false;
            }
        }

        return true;
    }

    public static function isInternal(string|Reflector $class): bool
    {
        $ref = is_string($class) ? new ReflectionClass($class) : $class;

        if (!$ref instanceof ReflectionClass) {
            return false;
        }

        while (!$ref->isInternal()) {
            $ref = $ref->getParentClass();

            if (!$ref) {
                return false;
            }

            if ($ref->isInternal()) {
                return true;
            }
        }

        return true;
    }

    /**
     * @template T
     *
     * @param  ReflectionClass|ReflectionParameter|ReflectionProperty  $ref
     * @param  class-string<T>                                         $attr
     *
     * @return  object|null
     */
    public static function getAttributeFromReflection(
        ReflectionClass|ReflectionParameter|ReflectionProperty $ref,
        string $attr,
    ): ?object {
        $attrs = $ref->getAttributes($attr, ReflectionAttribute::IS_INSTANCEOF);

        if ($attrs === []) {
            return null;
        }

        return $attrs[0]->newInstance();
    }
}
