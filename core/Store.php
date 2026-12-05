<?php

namespace Simp\Core;

use Simp\Multiform\lib\wrapper\FormStateSessionStore;

class Store implements FormStateSessionStore
{
    public function load(string $key): array
    {
        return $_SESSION['multiform'][$key] ?? [];
    }

    public function save(string $key, array $values): void
    {
        $_SESSION['multiform'][$key] = $values;
    }

    public function clear(string $key): void
    {
        unset($_SESSION['multiform'][$key]);
    }
}