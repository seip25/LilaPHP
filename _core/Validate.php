<?php

declare(strict_types=1);

namespace Core;

/**
 * High-performance API Input Validation engine.
 *
 * Resolves validation messages using APP_LANG from .env and caches them in memory.
 *
 * @link https://seip25.github.io/LilaPHP/database.html#validacion
 */
class Validate
{
    private const SCALAR_RULES = [
        'email', 'url', 'ip', 'number', 'numeric', 'integer', 'int', 'float', 'boolean', 'bool', 'alpha', 'alphanumeric',
        'min_length', 'max_length', 'length', 'min', 'max', 'in', 'regex', 'date', 'unique', 'exists', 'uuid',
    ];

    private static array $messagesCache = [];

    /**
     * Resolves and loads validation messages for a requested language code.
     *
     * @param string|null $lang Requested language code (e.g., 'es', 'en', 'pt-br')
     * @return array<string, string>
     *
     * @link https://seip25.github.io/LilaPHP/database.html#validacion
     */
    public static function getMessages(?string $lang = null): array
    {
        $lang = $lang ?? Config::$APP_LANG;
        $lang = strtolower(trim($lang));

        if (!in_array($lang, ['en', 'es', 'pt-br', 'pt'], true)) {
            $lang = 'en';
        }
        if ($lang === 'pt') {
            $lang = 'pt-br';
        }

        if (!isset(self::$messagesCache[$lang])) {
            $file = __DIR__ . "/locales/validation_{$lang}.php";
            self::$messagesCache[$lang] = file_exists($file) ? require $file : require __DIR__ . "/locales/validation_en.php";
        }

        return self::$messagesCache[$lang];
    }

    /**
     * Validates a data map against defined rules.
     *
     * @param array $data Input payload dictionary
     * @param array<string, string|array> $rules Map of field names to validation rules
     * @param string|null $lang Language code override
     * @return array<string, array<int, string>> Map of errors per field (empty if valid)
     *
     * @example
     * ```php
     * $errors = Validate::check($row, ['email' => 'required|email|unique:users,email']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#validacion
     */
    public static function check(array $data, array $rules, ?string $lang = null): array
    {
        $messages = self::getMessages($lang);
        $errors = [];

        foreach ($rules as $field => $fieldRules) {
            $ruleList = is_string($fieldRules) ? explode('|', $fieldRules) : $fieldRules;
            $value = $data[$field] ?? null;

            foreach ($ruleList as $rule) {
                $ruleName = $rule;
                $parameter = null;

                if (str_contains($rule, ':')) {
                    [$ruleName, $parameter] = explode(':', $rule, 2);
                }

                $ruleName = trim($ruleName);
                $errorMsg = self::validateField($field, $value, $ruleName, $parameter, $messages, $data);

                if ($errorMsg !== null) {
                    $errors[$field][] = $errorMsg;
                    break;
                }
            }
        }

        return $errors;
    }

    /**
     * Validates inputs and halts execution with a 422/400 JSON error if validation fails.
     *
     * @param array $data Input payload dictionary
     * @param array<string, string|array> $rules Map of validation rules
     * @param string|null $lang Language code override
     * @return array Sanitized input data containing only the validated fields
     *
     * @example
     * ```php
     * $data = Validate::assert(Request::all(), ['name' => 'required|min_length:2']);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/database.html#validacion
     */
    public static function assert(array $data, array $rules, ?string $lang = null): array
    {
        $errors = self::check($data, $rules, $lang);

        if (!empty($errors)) {
            Response::error('Validation failed', 422, $errors);
        }

        return array_intersect_key($data, $rules);
    }

    /**
     * Evaluates a single rule on a specific value and formats the error message.
     *
     * @param string $field Field name
     * @param mixed $value Field value
     * @param string $rule Validation rule name
     * @param string|null $parameter Rule parameter (if applicable)
     * @param array $messages Translation dictionary
     * @param array $data Full dataset context
     * @return string|null Error message or null if valid
     */
    private static function validateField(string $field, mixed $value, string $rule, ?string $parameter, array $messages, array $data = []): ?string
    {
        if ($rule === 'required') {
            if ($value === null || $value === '' || (is_array($value) && empty($value))) {
                return self::formatMessage($messages['required'] ?? "Field ':field' is required", $field);
            }
            return null;
        }

        if ($value === null || $value === '') {
            return null;
        }

        // `name[]=x` where a single value is expected: a validation error, never a PHP warning.
        if (!is_scalar($value) && in_array($rule, self::SCALAR_RULES, true)) {
            $key = ['numeric' => 'number', 'int' => 'integer', 'bool' => 'boolean'][$rule] ?? $rule;
            return self::formatMessage($messages[$key] ?? 'Invalid format', $field, [$key => (string) $parameter, 'values' => (string) $parameter]);
        }

        return match ($rule) {
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) === false ? self::formatMessage($messages['email'] ?? "Invalid email", $field) : null,
            'url' => filter_var($value, FILTER_VALIDATE_URL) === false ? self::formatMessage($messages['url'] ?? "Invalid URL", $field) : null,
            'ip' => filter_var($value, FILTER_VALIDATE_IP) === false ? self::formatMessage($messages['ip'] ?? "Invalid IP", $field) : null,
            'number', 'numeric' => !is_numeric($value) ? self::formatMessage($messages['number'] ?? "Must be numeric", $field) : null,
            'integer', 'int' => filter_var($value, FILTER_VALIDATE_INT) === false ? self::formatMessage($messages['integer'] ?? "Must be an integer", $field) : null,
            'float' => filter_var($value, FILTER_VALIDATE_FLOAT) === false ? self::formatMessage($messages['float'] ?? "Must be a float", $field) : null,
            'boolean', 'bool' => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === null ? self::formatMessage($messages['boolean'] ?? "Must be boolean", $field) : null,
            'alpha' => preg_match('/^[\p{L}\p{M}\s]+$/u', (string)$value) !== 1 ? self::formatMessage($messages['alpha'] ?? "Only letters allowed", $field) : null,
            'alphanumeric' => preg_match('/^[\p{L}\p{M}\p{N}\s]+$/u', (string)$value) !== 1 ? self::formatMessage($messages['alphanumeric'] ?? "Only alphanumeric allowed", $field) : null,
            'min_length' => mb_strlen((string)$value) < (int)$parameter ? self::formatMessage($messages['min_length'] ?? "Minimum length :min_length", $field, ['min_length' => $parameter]) : null,
            'max_length' => mb_strlen((string)$value) > (int)$parameter ? self::formatMessage($messages['max_length'] ?? "Maximum length :max_length", $field, ['max_length' => $parameter]) : null,
            'length' => mb_strlen((string)$value) !== (int)$parameter ? self::formatMessage($messages['length'] ?? "Exact length :length required", $field, ['length' => $parameter]) : null,
            'min' => (is_numeric($value) ? (float)$value : mb_strlen((string)$value)) < (float)$parameter ? self::formatMessage($messages['min'] ?? "Minimum value :min", $field, ['min' => $parameter]) : null,
            'max' => (is_numeric($value) ? (float)$value : mb_strlen((string)$value)) > (float)$parameter ? self::formatMessage($messages['max'] ?? "Maximum value :max", $field, ['max' => $parameter]) : null,
            'in' => !in_array((string)$value, explode(',', (string)$parameter), true) ? self::formatMessage($messages['in'] ?? "Field ':field' must be one of: :values", $field, ['values' => (string) $parameter]) : null,
            'regex' => preg_match((string)$parameter, (string)$value) !== 1 ? self::formatMessage($messages['regex'] ?? "Invalid format", $field) : null,
            'json' => !is_string($value) || (function_exists('json_validate') ? !json_validate($value) : (json_decode($value) === null && json_last_error() !== JSON_ERROR_NONE)) ? self::formatMessage($messages['json'] ?? "Invalid JSON", $field) : null,
            'date' => strtotime((string)$value) === false ? self::formatMessage($messages['date'] ?? "Invalid date", $field) : null,
            'same' => $value !== ($data[(string)$parameter] ?? null) ? self::formatMessage($messages['confirmed'] ?? "Field ':field' does not match", $field) : null,
            'accepted' => !in_array($value, ['1', 1, true, 'on', 'yes', 'true'], true) ? self::formatMessage($messages['required'] ?? "Field ':field' must be accepted", $field) : null,
            'unique' => self::existsInDb((string)$parameter, $field, $value) ? self::formatMessage($messages['unique'] ?? "The ':field' is already taken", $field) : null,
            'exists' => !self::existsInDb((string)$parameter, $field, $value) ? self::formatMessage($messages['exists'] ?? "The selected ':field' is invalid", $field) : null,
            'uuid' => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string)$value) !== 1 ? self::formatMessage($messages['uuid'] ?? "Invalid UUID", $field) : null,
            'confirmed' => (function() use ($field, $value, $parameter, $data, $messages) {
                $confirmField = $parameter ?? "{$field}_confirmation";
                $confirmValue = $data[$confirmField] ?? null;
                return $value !== $confirmValue ? self::formatMessage($messages['confirmed'] ?? "Field ':field' confirmation does not match", $field) : null;
            })(),
            default => null
        };
    }

    /**
     * DB lookup for `unique:table,column,exceptId` and `exists:table,column`.
     *
     * @param string $parameter
     * @param string $field
     * @param mixed $value
     * @return bool
     */
    private static function existsInDb(string $parameter, string $field, mixed $value): bool
    {
        $parts = array_map('trim', explode(',', $parameter));
        $table = $parts[0] ?? '';
        $column = ($parts[1] ?? '') !== '' ? $parts[1] : $field;
        $except = $parts[2] ?? null;

        $sql = 'SELECT 1 FROM ' . Database::ident($table) . ' WHERE ' . Database::ident($column) . ' = ?';
        $params = [$value];
        if ($except !== null && $except !== '') {
            $sql .= ' AND ' . Database::ident($parts[3] ?? 'id') . ' <> ?';
            $params[] = $except;
        }
        return Database::fetch($sql . ' LIMIT 1', $params) !== null;
    }

    /**
     * Replaces placeholder tokens in a message template.
     *
     * @param string $template Message string template
     * @param string $field Target field name
     * @param array<string, string> $params Replacement tokens map
     * @return string
     */
    private static function formatMessage(string $template, string $field, array $params = []): string
    {
        $formatted = str_replace(':field', $field, $template);
        foreach ($params as $key => $val) {
            $formatted = str_replace(":{$key}", (string) $val, $formatted);
        }
        return $formatted;
    }
}
