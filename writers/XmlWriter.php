<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace humhub\modules\spaceScribe\writers;

use Generator;
use humhub\modules\file\models\File;

/**
 * XML, see StructuredWriter: an element for each name, and for each item of a
 * list one with the name in the singular. What is not known has no element.
 */
class XmlWriter extends StructuredWriter
{
    private const ITEMS = ['files' => 'file', 'comments' => 'comment'];

    protected function begin(array $export): void
    {
        $this->put('<?xml version="1.0" encoding="UTF-8"?>' . "\n<export>\n");
        $this->elements($export);
        $this->put("<spaces>\n");
    }

    protected function beginSpace(array $space): void
    {
        $this->put("<space>\n");
        $this->elements($space);
        $this->put("<contents>\n");
    }

    protected function content(array $tree): void
    {
        $this->element('content', $tree);
    }

    protected function endSpace(): void
    {
        $this->put("</contents>\n</space>\n");
    }

    protected function end(): void
    {
        $this->put("</spaces>\n</export>\n");
    }

    private function elements(array $elements): void
    {
        foreach ($elements as $name => $value) {
            $this->element((string)$name, $value);
        }
    }

    private function element(string $name, mixed $value): void
    {
        if ($value === null) {
            return;
        }
        if ($value instanceof File) {
            $bytes = $this->images->original($value);
            if ($bytes !== null) {
                $this->put('<' . $name . ' encoding="base64">');
                $this->base64($bytes);
                $this->put('</' . $name . ">\n");
            }

            return;
        }
        $this->put('<' . $name . '>');
        if (is_array($value) || $value instanceof Generator) {
            $this->put("\n");
            if ($value instanceof Generator || array_is_list($value)) {
                foreach ($value as $item) {
                    $this->element(self::ITEMS[$name] ?? 'item', $item);
                }
            } else {
                $this->elements($value);
            }
        } else {
            $this->put(is_bool($value) ? ($value ? 'true' : 'false') : self::xml((string)$value));
        }
        $this->put('</' . $name . ">\n");
    }
}
