<?php

namespace App\Services\Mcp;

use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Enum;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Stringable;
use Throwable;
use UnitEnum;

/**
 * Explains an admin action to Claude: what it is for, and which fields it
 * accepts, read from the FormRequest that validates the panel's own form.
 */
class AdminActionDescriber
{
    public function __construct(private readonly Application $app) {}

    /**
     * The first sentence or two of the controller method's docblock.
     */
    public function summary(Route $route): ?string
    {
        $docblock = $this->method($route)?->getDocComment();

        if (! is_string($docblock)) {
            return null;
        }

        $text = Str::of($docblock)
            ->replaceMatches('/^\s*\/?\*+\/?[ \t]?/m', '')
            ->trim()
            ->explode("\n\n")
            ->first();

        $text = Str::squish((string) $text);

        return $text === '' || str_starts_with($text, '@') ? null : Str::limit($text, 300);
    }

    /**
     * Field name => rules in words, or null when the action has no form.
     *
     * @return array<string, list<string>>|null
     */
    public function fields(Route $route): ?array
    {
        $class = $this->formRequestClass($route);

        if ($class === null) {
            return null;
        }

        try {
            /** @var FormRequest $form */
            $form = new $class;
            $form->setContainer($this->app);
            // Unbound copy: every form treats a missing record as "create".
            $form->setRouteResolver(fn (): object => new class
            {
                public function parameter(string $name, mixed $default = null): mixed
                {
                    return $default;
                }
            });

            $rules = method_exists($form, 'rules') ? $this->app->call([$form, 'rules']) : [];
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return array_map(
            fn (mixed $fieldRules): array => array_values(array_filter(array_map(
                $this->ruleInWords(...),
                is_string($fieldRules) ? explode('|', $fieldRules) : (array) $fieldRules,
            ))),
            $rules,
        );
    }

    private function ruleInWords(mixed $rule): ?string
    {
        return match (true) {
            is_string($rule) => $rule,
            $rule instanceof Enum => 'one of: '.implode(', ', $this->enumValues($rule)),
            $rule instanceof Closure => null,
            $rule instanceof Stringable => (string) $rule,
            is_object($rule) => 'custom check: '.Str::headline(class_basename($rule)),
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    private function enumValues(Enum $rule): array
    {
        /** @var class-string<UnitEnum> $enum */
        $enum = (new ReflectionClass($rule))->getProperty('type')->getValue($rule);

        return array_map(fn (UnitEnum $case): string => (string) ($case->value ?? $case->name), $enum::cases());
    }

    /**
     * @return class-string<FormRequest>|null
     */
    private function formRequestClass(Route $route): ?string
    {
        foreach ($this->method($route)?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && is_subclass_of($type->getName(), FormRequest::class)) {
                return $type->getName();
            }
        }

        return null;
    }

    private function method(Route $route): ?ReflectionMethod
    {
        $class = $route->getControllerClass();

        if ($class === null) {
            return null;
        }

        $method = $route->getActionMethod();

        return new ReflectionMethod($class, method_exists($class, $method) ? $method : '__invoke');
    }
}
