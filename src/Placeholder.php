<?php

namespace Dinubo\Mailer;

use Closure;
use Illuminate\Database\Eloquent\Model;

class Placeholder
{
    public string $id;

    public string|Closure $closure;

    public string|Closure|null $preview = null;

    public static function make(string $id, string|Closure $closure, string|Closure|null $preview = null): self
    {
        return (new self())->id($id)->closure($closure)->preview($preview);
    }

    public function id(string $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function closure(string|Closure $closure): self
    {
        $this->closure = $closure;

        return $this;
    }

    public function preview(string|Closure|null $preview): self
    {
        $this->preview = $preview;

        return $this;
    }

    public function build(Model $recipient, array $args = [], bool $preview = false): string
    {
        $value = $preview && $this->preview !== null ? $this->preview : $this->closure;

        if ($value instanceof Closure) {
            // Cast to string: placeholders substitute into text, and a closure may
            // legitimately return a non-string (int, null, ...).
            return (string) $value($recipient, ...$args);
        }

        return $value;
    }
}
