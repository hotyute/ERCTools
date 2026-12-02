<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;

final class DossierFields
{
    public const INPUT_TYPES = [
        'text' => 'Short text',
        'textarea' => 'Long text',
        'number' => 'Number',
        'date' => 'Date',
        'email' => 'Email',
        'tel' => 'Phone number',
        'url' => 'Web link',
        'select' => 'Dropdown',
        'checkbox' => 'Checkbox',
    ];
    public const MAX_FIELDS = 24;

    public static function schema(?string $json): array
    {
        return ($json === null ? [] : json_decode($json, true, flags: JSON_THROW_ON_ERROR))
            + ['title_label' => 'Title', 'fields' => []];
    }

    public static function configure(array $input, array $previous): array
    {
        $title = self::text($input['title_label'] ?? $previous['title_label'], 64, 'title field label') ?: 'Title';
        $fields = $input['fields'] ?? $previous['fields'];
        if (!is_array($fields) || !array_is_list($fields) || count($fields) > self::MAX_FIELDS) {
            throw new InvalidArgumentException('Add up to ' . self::MAX_FIELDS . ' custom fields.');
        }
        $existing = array_column($previous['fields'], null, 'id');
        $configured = [];
        $seen = [];
        foreach ($fields as $field) {
            if (!is_array($field) || !is_string($field['type'] ?? null) || !isset(self::INPUT_TYPES[$field['type']])) {
                throw new InvalidArgumentException('Choose an input type for each field.');
            }
            $label = self::text($field['label'] ?? '', 64, 'field label');
            if ($label === '') {
                throw new InvalidArgumentException('Enter a label for each field.');
            }
            $id = $field['id'] ?? '';
            if ($id !== '' && (!is_string($id) || !isset($existing[$id]) || isset($seen[$id]))) {
                throw new InvalidArgumentException('Refresh the entry type before editing its fields.');
            }
            if ($id !== '') $seen[$id] = true;
            $type = $field['type'];
            $required = $field['required'] ?? false;
            if (!is_bool($required)) {
                throw new InvalidArgumentException('Choose whether each field is required.');
            }
            $options = $type === 'select' ? self::options($field['options'] ?? null) : [];
            // A new input type gets a new ID so existing answers remain readable.
            if ($id === '' || $existing[$id]['type'] !== $type) {
                $id = 'field-' . bin2hex(random_bytes(8));
            }
            $configured[] = ['id' => $id, 'label' => $label, 'type' => $type, 'required' => $required, 'options' => $options];
        }
        return ['title_label' => $title, 'fields' => $configured];
    }

    private static function options(mixed $items): array
    {
        if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 50) {
            throw new InvalidArgumentException('Enter between 1 and 50 dropdown choices.');
        }
        $choices = [];
        foreach ($items as $item) {
            $choice = self::text($item, 100, 'dropdown choice');
            if ($choice === '' || in_array($choice, $choices, true)) {
                throw new InvalidArgumentException('Give each dropdown choice a different, non-empty label.');
            }
            $choices[] = $choice;
        }
        return $choices;
    }

    public static function answers(?string $json): array
    {
        return $json === null ? [] : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    public static function saveAnswers(array $fields, mixed $input, array $saved): array
    {
        $fieldsById = array_column($fields, null, 'id');
        if (!is_array($input) || array_diff_key($input, $fieldsById)) {
            throw new InvalidArgumentException('Use the fields defined for this entry type.');
        }
        foreach ($fields as $field) {
            $id = $field['id'];
            $previous = $saved[$id]['value'] ?? null;
            $value = array_key_exists($id, $input) ? self::validateAnswer($field, $input[$id], $previous) : $previous;
            if ($value === null || ($value === false && $field['required'])) {
                if ($field['required']) throw new InvalidArgumentException('Complete the required field “' . $field['label'] . '”.');
                unset($saved[$id]);
                continue;
            }
            $saved[$id] = ['label' => $field['label'], 'type' => $field['type'], 'value' => $value];
        }
        return $saved;
    }

    private static function validateAnswer(array $field, mixed $input, mixed $previous): string|bool|null
    {
        $type = $field['type'];
        if ($type === 'checkbox' && is_bool($input)) return $input;
        if ($type === 'checkbox' || !is_string($input)) {
            throw new InvalidArgumentException('Enter a valid answer for “' . $field['label'] . '”.');
        }
        $value = trim($input);
        if ($value === '') return null;
        $limit = match ($type) {
            'textarea' => 8000, 'url' => 2048, 'text' => 500, 'email' => 254,
            default => 100,
        };
        $valid = mb_strlen($value) <= $limit && ($type === 'textarea' || !preg_match('/[\x00-\x1f\x7f]/', $value)) && match ($type) {
            'number' => is_numeric($value) && is_finite((float) $value),
            'date' => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
                && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]),
            'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
            'url' => filter_var($value, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', $value),
            'select' => in_array($value, $field['options'], true) || $value === $previous,
            default => true,
        };
        if (!$valid) {
            throw new InvalidArgumentException('Enter a valid answer for “' . $field['label'] . '”.');
        }
        return $value;
    }

    public static function display(array $fields, array $saved): array
    {
        $ordered = [];
        foreach ($fields as $field) {
            $id = $field['id'];
            if (isset($saved[$id])) {
                $ordered[$id] = ['label' => $field['label']] + $saved[$id];
            }
        }
        return $ordered + $saved;
    }

    public static function searchText(array $saved): ?string
    {
        return $saved ? implode("\n", array_map(
            static fn (array $answer): string => is_bool($answer['value']) ? ($answer['value'] ? 'Yes' : 'No') : $answer['value'],
            $saved
        )) : null;
    }

    private static function text(mixed $value, int $limit, string $label): string
    {
        if (!is_string($value) || mb_strlen(trim($value)) > $limit || preg_match('/[\x00-\x1f\x7f]/', trim($value))) {
            throw new InvalidArgumentException('Enter a valid ' . $label . ' of up to ' . $limit . ' characters.');
        }
        return trim($value);
    }
}
