<?php

declare(strict_types=1);

namespace ManasFresh\Core;

/**
 * Small input validator. Collects field errors and throws a 422 ApiException.
 */
final class Validator
{
    private array $errors = [];
    private array $clean = [];

    public function __construct(private array $input)
    {
    }

    public static function make(array $input): self
    {
        return new self($input);
    }

    /** Rejects any input key not in $allowed. */
    public function only(array $allowed): self
    {
        foreach (array_keys($this->input) as $key) {
            if (!in_array($key, $allowed, true)) {
                $this->errors[(string) $key] = 'This field is not accepted.';
            }
        }
        return $this;
    }

    public function has(string $field): bool
    {
        return array_key_exists($field, $this->input);
    }

    public function string(string $field, bool $required = true, int $max = 255, int $min = 0, ?string $pattern = null, string $label = 'This field'): self
    {
        $v = $this->input[$field] ?? null;
        if ($v === null || (is_string($v) && trim($v) === '')) {
            if ($required) {
                $this->errors[$field] = $label . ' is required.';
            } else {
                $this->clean[$field] = null;
            }
            return $this;
        }
        if (!is_string($v) && !is_int($v)) {
            $this->errors[$field] = $label . ' must be text.';
            return $this;
        }
        $v = trim((string) $v);
        if (!mb_check_encoding($v, 'UTF-8')) {
            $this->errors[$field] = $label . ' contains invalid characters.';
            return $this;
        }
        $len = mb_strlen($v);
        if ($len > $max) {
            $this->errors[$field] = $label . " must be at most $max characters.";
        } elseif ($len < $min) {
            $this->errors[$field] = $label . " must be at least $min characters.";
        } elseif ($pattern !== null && !preg_match($pattern, $v)) {
            $this->errors[$field] = $label . ' has an invalid format.';
        } else {
            $this->clean[$field] = $v;
        }
        return $this;
    }

    public function int(string $field, bool $required = true, int $min = PHP_INT_MIN, int $max = PHP_INT_MAX, string $label = 'This field'): self
    {
        $v = $this->input[$field] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                $this->errors[$field] = $label . ' is required.';
            } else {
                $this->clean[$field] = null;
            }
            return $this;
        }
        if (is_int($v) || (is_string($v) && preg_match('/^-?\d{1,18}$/', $v))) {
            $iv = (int) $v;
            if ($iv < $min || $iv > $max) {
                $this->errors[$field] = $label . " must be between $min and $max.";
            } else {
                $this->clean[$field] = $iv;
            }
        } else {
            $this->errors[$field] = $label . ' must be a whole number.';
        }
        return $this;
    }

    /** Decimal string with up to $scale places, returned normalized as string. */
    public function decimal(string $field, bool $required = true, string $min = '0', ?string $max = null, int $scale = 2, string $label = 'This field', bool $allowZero = true): self
    {
        $v = $this->input[$field] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                $this->errors[$field] = $label . ' is required.';
            } else {
                $this->clean[$field] = null;
            }
            return $this;
        }
        if (is_int($v)) {
            $v = (string) $v;
        }
        if (!is_string($v) || !preg_match('/^\d{1,10}(\.\d{1,' . $scale . '})?$/', trim($v))) {
            $this->errors[$field] = $label . " must be a non-negative number with at most $scale decimals.";
            return $this;
        }
        $v = trim($v);
        $f = (float) $v;
        if ((!$allowZero && $f <= 0) || $f < (float) $min || ($max !== null && $f > (float) $max)) {
            $this->errors[$field] = $label . ' is out of the allowed range.';
            return $this;
        }
        $this->clean[$field] = number_format($f, $scale, '.', '');
        return $this;
    }

    public function bool(string $field, bool $default = false): self
    {
        $v = $this->input[$field] ?? null;
        if ($v === null || $v === '') {
            $this->clean[$field] = $default;
            return $this;
        }
        if (is_bool($v)) {
            $this->clean[$field] = $v;
        } elseif (in_array($v, [1, '1', 'true', 'on', 'yes'], true)) {
            $this->clean[$field] = true;
        } elseif (in_array($v, [0, '0', 'false', 'off', 'no'], true)) {
            $this->clean[$field] = false;
        } else {
            $this->errors[$field] = 'Must be true or false.';
        }
        return $this;
    }

    public function enum(string $field, array $allowed, bool $required = true, ?string $default = null, string $label = 'This field'): self
    {
        $v = $this->input[$field] ?? null;
        if ($v === null || $v === '') {
            if ($required && $default === null) {
                $this->errors[$field] = $label . ' is required.';
            } else {
                $this->clean[$field] = $default;
            }
            return $this;
        }
        if (!is_string($v) || !in_array($v, $allowed, true)) {
            $this->errors[$field] = $label . ' must be one of: ' . implode(', ', $allowed) . '.';
        } else {
            $this->clean[$field] = $v;
        }
        return $this;
    }

    public function email(string $field, bool $required = true): self
    {
        $this->string($field, $required, 190, 0, null, 'Email');
        if (isset($this->clean[$field]) && $this->clean[$field] !== null) {
            $email = strtolower($this->clean[$field]);
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                unset($this->clean[$field]);
                $this->errors[$field] = 'Enter a valid email address.';
            } else {
                $this->clean[$field] = $email;
            }
        }
        return $this;
    }

    public function phone(string $field, bool $required = true): self
    {
        $v = $this->input[$field] ?? null;
        if ($v === null || $v === '') {
            if ($required) {
                $this->errors[$field] = 'Phone number is required.';
            } else {
                $this->clean[$field] = null;
            }
            return $this;
        }
        $n = is_string($v) ? Phone::normalize($v) : null;
        if ($n === null) {
            $this->errors[$field] = 'Enter a valid mobile number.';
        } else {
            $this->clean[$field] = $n;
        }
        return $this;
    }

    public function pincode(string $field, bool $required = true): self
    {
        return $this->string($field, $required, 6, 6, '/^[1-9][0-9]{5}$/', 'Pincode');
    }

    public function addError(string $field, string $message): self
    {
        $this->errors[$field] = $message;
        return $this;
    }

    public function fails(): bool
    {
        return $this->errors !== [];
    }

    public function errors(): array
    {
        return $this->errors;
    }

    /** Returns validated data or throws a 422. */
    public function validated(): array
    {
        if ($this->errors !== []) {
            throw ApiException::validation($this->errors);
        }
        return $this->clean;
    }
}
