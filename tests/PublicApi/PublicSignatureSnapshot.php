<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\PublicApi;

use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

final class PublicSignatureSnapshot
{
    /**
     * @return array<string, array{kind: string, methods: list<string>, properties: list<string>}>
     */
    public function capture(): array
    {
        $inventory = [];
        foreach (PublicSurface::CLASSES as $name => $_role) {
            $class = new ReflectionClass($name);
            $methods = [];
            foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() !== $name || str_starts_with($method->getName(), '__')) {
                    continue;
                }
                $methods[] = PublicSurface::signature($method);
            }
            sort($methods);
            $properties = [];
            foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
                if ($property->getDeclaringClass()->getName() !== $name) {
                    continue;
                }
                $properties[] = ($property->isStatic() ? 'static ' : '')
                    . ($property->isReadOnly() ? 'readonly ' : '')
                    . ($property->getType() === null ? '' : $property->getType() . ' ')
                    . '$' . $property->getName();
            }
            sort($properties);
            $inventory[$name] = [
                'kind' => $class->isInterface() ? 'interface' : ($class->isEnum() ? 'enum' : 'class'),
                'methods' => $methods,
                'properties' => $properties,
            ];
        }
        ksort($inventory);

        return $inventory;
    }

    public function render(): string
    {
        return json_encode($this->capture(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }
}
