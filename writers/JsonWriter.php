<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\writers;

use Generator;
use humhub\modules\file\models\File;

/**
 * JSON, see StructuredWriter. One content on each line, so that also a large
 * file can be looked at and compared.
 */
class JsonWriter extends StructuredWriter
{
    private const FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    private bool $firstSpace = true;
    private bool $firstContent = true;

    protected function begin(array $export): void
    {
        $this->put('{');
        $this->members($export);
        $this->put(',"spaces":[');
    }

    protected function beginSpace(array $space): void
    {
        $this->put(($this->firstSpace ? "\n" : ",\n") . '{');
        $this->members($space);
        $this->put(',"content":[');
        $this->firstSpace = false;
        $this->firstContent = true;
    }

    protected function content(array $tree): void
    {
        $this->put($this->firstContent ? "\n" : ",\n");
        $this->firstContent = false;
        $this->value($tree);
    }

    protected function endSpace(): void
    {
        $this->put("\n]}");
    }

    protected function end(): void
    {
        $this->put("\n]}\n");
    }

    private function members(array $members): void
    {
        $first = true;
        foreach ($members as $name => $value) {
            $bytes = null;
            if ($value instanceof File && ($bytes = $this->images->original($value)) === null) {
                continue;
            }
            $this->put(($first ? '' : ',') . json_encode((string)$name, self::FLAGS) . ':');
            $first = false;
            if ($bytes !== null) {
                $this->put('"');
                $this->base64($bytes);
                $this->put('"');
            } else {
                $this->value($value);
            }
        }
    }

    private function value(mixed $value): void
    {
        if ($value instanceof Generator) {
            $this->put('[');
            $first = true;
            foreach ($value as $item) {
                $this->put($first ? '' : ',');
                $first = false;
                $this->value($item);
            }
            $this->put(']');
        } elseif (!is_array($value)) {
            $this->put(json_encode($value, self::FLAGS));
        } elseif (array_is_list($value)) {
            $this->put('[');
            foreach ($value as $i => $item) {
                $this->put($i > 0 ? ',' : '');
                $this->value($item);
            }
            $this->put(']');
        } else {
            $this->put('{');
            $this->members($value);
            $this->put('}');
        }
    }
}
