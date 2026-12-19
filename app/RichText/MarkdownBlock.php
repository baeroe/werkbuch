<?php

namespace App\RichText;

use League\CommonMark\Node\Block\AbstractBlock;

/**
 * A block node that MentionsAndReferences found in Markdown (a compare block, WEBU-269), as commonmark holds it until it
 * renders the element tiptap-php reads: an empty element, the values only in its attributes, like MarkdownAtom.
 */
final class MarkdownBlock extends AbstractBlock
{
    /** @param array<string, string> $attributes */
    public function __construct(public readonly string $tag, public readonly array $attributes)
    {
        parent::__construct();
    }
}
