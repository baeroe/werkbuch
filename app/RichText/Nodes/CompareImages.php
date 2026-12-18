<?php

namespace App\RichText\Nodes;

use Tiptap\Core\Node;

/**
 * Two uploaded images to compare in tiptap-php (WEBU-269): `<div data-type="compare" data-before-attachment-id
 * data-before-alt data-after-attachment-id data-after-alt></div>`, an empty element with everything in its attributes
 * (escaped there), like the image without a `src`.
 */
final class CompareImages extends Node
{
    /** @var string */
    public static $name = 'compare';

    private const ATTRIBUTES = [
        'beforeAttachmentId' => 'data-before-attachment-id',
        'beforeAlt' => 'data-before-alt',
        'afterAttachmentId' => 'data-after-attachment-id',
        'afterAlt' => 'data-after-alt',
    ];

    /** @return list<array<string, mixed>> */
    public function parseHTML(): array
    {
        return [['tag' => 'div[data-type="compare"]']];
    }

    /** @return array<string, array<string, mixed>> */
    public function addAttributes(): array
    {
        $attributes = [];
        foreach (self::ATTRIBUTES as $name => $html) {
            $attributes[$name] = [
                'parseHTML' => fn (\DOMElement $element) => Attribute::of($element, $html),
                'renderHTML' => fn (object $attributes) => [$html => $attributes->{$name} ?? null],
            ];
        }

        return $attributes;
    }

    public function renderText(mixed $node): string
    {
        return '';
    }

    /**
     * @param  array<string, mixed>  $HTMLAttributes
     * @return array{0: string, 1: array<string, mixed>, 2: int}
     */
    public function renderHTML(mixed $node, mixed $HTMLAttributes = []): array
    {
        return ['div', ['data-type' => 'compare', ...$HTMLAttributes], 0];
    }
}
