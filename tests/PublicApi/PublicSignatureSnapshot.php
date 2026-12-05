<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use BackedEnum;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionEnum;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use UnitEnum;

final class PublicSignatureSnapshot
{
    /**
     * @return array<string, array{
     *     kind: string, modifiers: list<string>, parent: ?string, interfaces: list<string>,
     *     traits: list<string>, backing: ?string, constants: list<string>, methods: list<string>, properties: list<string>
     * }>
     */
    public function capture(): array
    {
        $inventory = [];
        foreach (PublicSurface::CLASSES as $name => $_role) {
            $class = new ReflectionClass($name);
            $parent = $class->getParentClass();
            $interfaces = $class->getInterfaceNames();
            $traits = $class->getTraitNames();
            sort($interfaces);
            sort($traits);
            $modifiers = [];
            $flags = ['final' => $class->isFinal(), 'abstract' => $class->isAbstract(), 'readonly' => $class->isReadOnly()];
            foreach ($flags as $modifier => $enabled) {
                if ($enabled) {
                    $modifiers[] = $modifier;
                }
            }
            $inventory[$name] = [
                'kind' => $class->isInterface() ? 'interface' : ($class->isEnum() ? 'enum' : 'class'),
                'modifiers' => $modifiers,
                'parent' => $parent === false ? null : $parent->getName(),
                'interfaces' => $interfaces,
                'traits' => $traits,
                'backing' => enum_exists($name) ? (new ReflectionEnum($name))->getBackingType()?->getName() : null,
                'constants' => $this->constants($name),
                'methods' => $this->methods($name),
                'properties' => $this->properties($name),
            ];
        }
        ksort($inventory);

        return $inventory;
    }

    public function render(): string
    {
        return json_encode($this->capture(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * @param class-string $className
     *
     * @return list<string>
     */
    private function constants(string $className): array
    {
        $constants = [];
        $class = new ReflectionClass($className);
        foreach ($class->getReflectionConstants(ReflectionClassConstant::IS_PUBLIC) as $constant) {
            if ($constant->getDeclaringClass()->getName() !== $className) {
                continue;
            }
            $value = $constant->getValue();
            if ($value instanceof BackedEnum) {
                $value = $value->value;
            } elseif ($value instanceof UnitEnum) {
                $value = $value->name;
            }
            $kind = $constant->isEnumCase() ? 'case ' : 'const ';
            $constants[] = ($constant->isFinal() ? 'final ' : '') . $kind . $constant->getName() . ' = '
                . json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        }
        sort($constants);

        return $constants;
    }

    /**
     * @param class-string $className
     *
     * @return list<string>
     */
    private function methods(string $className): array
    {
        $methods = [];
        $class = new ReflectionClass($className);
        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() === $className) {
                $methods[] = $this->methodSignature($method, $className);
            }
        }
        sort($methods);

        return $methods;
    }

    /**
     * @param class-string $className
     *
     * @return list<string>
     */
    private function properties(string $className): array
    {
        $properties = [];
        $class = new ReflectionClass($className);
        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->getDeclaringClass()->getName() !== $className) {
                continue;
            }
            $type = $property->getType();
            $text = ($property->isStatic() ? 'static ' : '') . ($property->isReadOnly() ? 'readonly ' : '')
                . ($type === null ? '' : $this->typeName($type, $className) . ' ') . '$' . $property->getName();
            if ($property->hasDefaultValue()) {
                $text .= ' = ' . var_export($property->getDefaultValue(), true);
            }
            $properties[] = $text;
        }
        sort($properties);

        return $properties;
    }

    /**
     * @param \ReflectionMethod $method
     * @param class-string $className
     */
    private function methodSignature(ReflectionMethod $method, string $className): string
    {
        $parameters = [];
        foreach ($method->getParameters() as $parameter) {
            $parameters[] = $this->parameterSignature($parameter, $className);
        }
        $prefix = ($method->isFinal() ? 'final ' : '') . ($method->isAbstract() ? 'abstract ' : '')
            . ($method->isStatic() ? 'static ' : '');
        $return = $method->getReturnType();

        return $prefix . ($method->returnsReference() ? '&' : '') . $method->getName() . '(' . implode(', ', $parameters) . ')'
            . ($return === null ? '' : ': ' . $this->typeName($return, $className));
    }

    /**
     * @param \ReflectionParameter $parameter
     * @param class-string $className
     */
    private function parameterSignature(ReflectionParameter $parameter, string $className): string
    {
        $type = $parameter->getType();
        $text = ($type === null ? '' : $this->typeName($type, $className) . ' ')
            . ($parameter->isPassedByReference() ? '&' : '')
            . ($parameter->isVariadic() ? '...' : '') . '$' . $parameter->getName();
        if ($parameter->isDefaultValueAvailable()) {
            $default = $parameter->isDefaultValueConstant()
                ? $parameter->getDefaultValueConstantName() : var_export($parameter->getDefaultValue(), true);
            $text .= ' = ' . $default;
        }

        return $text;
    }

    /**
     * @param \ReflectionType $type
     * @param class-string $className
     */
    private function typeName(ReflectionType $type, string $className): string
    {
        $text = (string)preg_replace('~\bself\b~', $className, (string)$type);
        $parent = (new ReflectionClass($className))->getParentClass();
        if ($parent !== false) {
            $text = (string)preg_replace('~\bparent\b~', $parent->getName(), $text);
        }

        return $text;
    }
}
