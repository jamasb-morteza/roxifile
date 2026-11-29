<?php

namespace App\Domains\Files\Rules;

use App\Domains\Files\Data\FileConditionTree;
use App\Domains\Files\Enums\FileStatus;
use App\Domains\Files\Enums\FileType;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class SavedFileConditions implements ValidationRule
{
    public const OPERATORS = [
        'name' => ['contains', 'not_contains', 'equals', 'not_equals'],
        'description' => ['contains', 'not_contains'],
        'extension' => ['equals', 'not_equals'],
        'file_type' => ['equals', 'not_equals'],
        'mime_type' => ['equals', 'not_equals'],
        'size' => ['gte', 'lte'],
        'created_at' => ['after', 'before', 'last_days'],
        'updated_at' => ['after', 'before', 'last_days'],
        'tag' => ['equals', 'not_equals'],
        'tagged' => ['equals'],
        'telegram_connection_id' => ['equals', 'not_equals'],
        'status' => ['equals', 'not_equals'],
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $remaining = FileConditionTree::MAX_NODES;
        $this->validateGroup($value, 0, $remaining, $fail);
    }

    private function validateGroup(mixed $nodes, int $depth, int &$remaining, Closure $fail): void
    {
        if (! is_array($nodes) || ! array_is_list($nodes) || ($depth > 0 && $nodes === [])) {
            $fail(__('Condition groups must contain at least one condition.'));

            return;
        }
        foreach ($nodes as $node) {
            if (--$remaining < 0) {
                $fail(__('A saved view supports up to 20 conditions and groups in total.'));

                return;
            }
            if (is_array($node) && array_key_exists('conditions', $node)) {
                if (count($node) !== 2 || ! in_array($node['mode'] ?? null, ['all', 'any'], true)) {
                    $fail(__('Invalid condition group.'));

                    return;
                }
                if ($depth >= FileConditionTree::MAX_GROUP_DEPTH) {
                    $fail(__('Condition groups can be nested up to three levels.'));

                    return;
                }
                $this->validateGroup($node['conditions'], $depth + 1, $remaining, $fail);
                if ($remaining < 0) {
                    return;
                }
            } else {
                $this->validateLeaf($node, $fail);
            }
        }
    }

    private function validateLeaf(mixed $value, Closure $fail): void
    {
        if (! is_array($value) || count($value) !== 3
            || ! is_string($value['field'] ?? null) || ! is_string($value['operator'] ?? null)
            || ! array_key_exists('value', $value)
            || ! in_array($value['operator'], self::OPERATORS[$value['field']] ?? [], true)) {
            $fail(__('Invalid file condition.'));

            return;
        }

        $field = $value['field'];
        $operator = $value['operator'];
        $input = $value['value'];
        $integer = is_int($input) || (is_string($input) && preg_match('/^[0-9]+$/D', $input));
        $text = is_string($input) && trim($input) !== '' && mb_strlen($input) <= 255;
        $valid = match ($field) {
            'size' => $integer && $input >= 0 && $input <= 9007199254740991,
            'tag', 'telegram_connection_id' => $integer && $input >= 1 && $input <= 9007199254740991,
            'tagged' => is_bool($input),
            'file_type' => $text && FileType::tryFrom($input) !== null,
            'status' => $text && FileStatus::tryFrom($input) !== null,
            'extension' => $text && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._+-]{0,31}$/D', $input),
            'created_at', 'updated_at' => $operator === 'last_days'
                ? $integer && $input >= 1 && $input <= 3650
                : $text && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $input)
                    && checkdate((int) substr($input, 5, 2), (int) substr($input, 8, 2), (int) substr($input, 0, 4)),
            default => $text,
        };

        if (! $valid) {
            $fail(__('Invalid file condition value.'));
        }
    }
}
