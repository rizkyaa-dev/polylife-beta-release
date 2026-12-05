<?php

namespace App\Services\Ai\Providers;

final class LlmToolSchemaNormalizer
{
    /**
     * Ensure every object schema node contains a `properties` object for OpenAI-compatible APIs.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public static function forOpenAi(array $schema): array
    {
        if (($schema['type'] ?? null) === 'object') {
            $properties = $schema['properties'] ?? null;
            if (! is_array($properties) || $properties === []) {
                $schema['properties'] = (object) [];
            }
        }

        foreach ($schema as $key => $value) {
            if ($key === 'properties' && is_array($value)) {
                $normalizedProps = [];
                foreach ($value as $propName => $propSchema) {
                    $normalizedProps[$propName] = is_array($propSchema) ? self::forOpenAi($propSchema) : $propSchema;
                }
                $schema['properties'] = $normalizedProps === [] ? (object) [] : $normalizedProps;
            } elseif (is_array($value)) {
                $schema[$key] = self::forOpenAi($value);
            }
        }

        return $schema;
    }

    /**
     * Adapt lowercase JSON Schema to Gemini v1beta FunctionDeclaration constraints:
     * uppercase types, and omit empty `parameters` on parameterless tools.
     *
     * @param  array<string, mixed>  $tool
     * @return array<string, mixed>
     */
    public static function forGeminiTool(array $tool): array
    {
        $normalized = self::normalizeGeminiNode($tool);
        $params = $normalized['parameters'] ?? null;

        if (is_array($params) && strtoupper((string) ($params['type'] ?? '')) === 'OBJECT') {
            $props = $params['properties'] ?? null;
            if ($props === null || $props === [] || (is_object($props) && (array) $props === [])) {
                unset($normalized['parameters']);
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private static function normalizeGeminiNode(array $node): array
    {
        foreach ($node as $key => $item) {
            if ($key === 'type' && is_string($item)) {
                $node[$key] = strtoupper($item);
            } elseif (is_array($item)) {
                $node[$key] = self::normalizeGeminiNode($item);
            }
        }

        return $node;
    }
}
