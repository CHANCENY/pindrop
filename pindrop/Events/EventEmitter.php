<?php

namespace Simp\Pindrop\Events;

class EventEmitter
{
    public array|self|null $raw = null;
    public array $options = [];

    public function &__get(string $name): mixed
    {
        if ($this->raw instanceof self) {
            return $this->raw->$name;
        }

        if (!is_array($this->raw)) {
            $this->raw = [];
        }

        if (!array_key_exists($name, $this->raw)) {
            $this->raw[$name] = null;
        }

        return $this->raw[$name];
    }

    public function __set(string $name, mixed $value): void
    {
        if ($this->raw instanceof self) {
            $this->raw->$name = $value;
            return;
        }

        if (!is_array($this->raw)) {
            $this->raw = [];
        }

        $this->raw[$name] = $value;
    }

    public function __isset(string $name): bool
    {
        if ($this->raw instanceof self) {
            return isset($this->raw->$name);
        }

        return is_array($this->raw) && isset($this->raw[$name]);
    }
}