<?php

use App\RichText\Document;
use App\RichText\InvalidDocument;
use App\RichText\MarkdownContext;
use App\RichText\RichTextNames;
use Tests\Support\RichTextFixtures as F;
use Tests\TestCase;

// the default captions and the lines of the mail come from the translations
pest()->extend(TestCase::class);

/*
 * The compare block (WEBU-269): two images, before and after, each with its caption. Markdown is a code block fenced
 * with the info `compare` of exactly two image lines; anything else stays a code block.
 */

$read = fn (string $markdown): Document => Document::fromMarkdown($markdown, new MarkdownContext);
$block = fn (string $before = 'Vorher', string $after = 'Nachher'): string => "```compare\n![{$before}](attachment:".F::IMAGE.")\n![{$after}](attachment:".F::AFTER.")\n```";
$reason = function (array $json): ?string {
    try {
        Document::fromJson($json);
    } catch (InvalidDocument $invalid) {
        return $invalid->reason;
    }

    return null;
};
$url = 'https://werkbuch.example.com';

it('reads the code block compare as the block and writes the same Markdown', function (string $markdown) use ($read) {
    expect($read($markdown)->toMarkdown())->toBe($markdown);
})->with([
    'alone' => fn () => $block(),
    'between paragraphs' => fn () => "Vorher und nachher:\n\n".$block()."\n\nSieht gut aus.",
    'in a list item' => fn () => "- Formular\n\n  ".str_replace("\n", "\n  ", $block()),
    'in a quote' => fn () => '> '.str_replace("\n", "\n> ", $block()),
    'captions with marks and brackets' => fn () => $block('Vorher \\*alt\\* \\[v1\\]', 'Nachher \\&amp; & neu'),
    'without captions' => fn () => $block('', ''),
]);

it('reads the block to its JSON and back', function () use ($read, $block) {
    $json = F::doc(F::compare(F::IMAGE, 'Vorher *alt*', F::AFTER, null));

    expect($read($block('Vorher \\*alt\\*', ''))->toJson())->toBe($json)
        ->and($read(Document::fromJson($json)->toMarkdown())->toJson())->toBe($json)
        // as commonmark reads an alt text: escapes and entities in one pass, the ULID in lower case
        ->and($read("```compare\n![a \\&amp; b &amp; c](attachment:".strtoupper(F::IMAGE).")\n  ![x](attachment:".F::AFTER.")  \n```")->toJson())
        ->toBe(F::doc(F::compare(F::IMAGE, 'a &amp; b & c', F::AFTER, 'x')));
});

it('leaves any other code block compare a code block', function (string $markdown) use ($read) {
    $json = $read($markdown)->toJson();

    expect($json['content'][0]['type'])->toBe('codeBlock')
        ->and($read($markdown)->toMarkdown())->toBe($markdown);
})->with([
    'one image' => "```compare\n![Vorher](attachment:".F::IMAGE.")\n```",
    'three images' => "```compare\n![a](attachment:".F::IMAGE.")\n![b](attachment:".F::AFTER.")\n![c](attachment:".F::IMAGE.")\n```",
    'an image from an address' => "```compare\n![a](attachment:".F::IMAGE.")\n![b](https://example.com/b.png)\n```",
    'a bad ULID' => "```compare\n![a](attachment:".F::IMAGE.")\n![b](attachment:01jcimage00000000000000000)\n```",
    'text after an image' => "```compare\n![a](attachment:".F::IMAGE.") ok\n![b](attachment:".F::AFTER.")\n```",
    'another info' => "```compare-x\n![a](attachment:".F::IMAGE.")\n![b](attachment:".F::AFTER.")\n```",
]);

it('refuses a block without both images', function (array $attrs) use ($reason) {
    expect($reason(F::doc(['type' => 'compare', 'attrs' => $attrs])))->toBe('shape');
})->with([
    'without the after' => [['beforeAttachmentId' => F::IMAGE, 'beforeAlt' => 'Vorher']],
    'without the before' => [['afterAttachmentId' => F::AFTER]],
    'a path as image' => [['beforeAttachmentId' => '../a.png', 'afterAttachmentId' => F::AFTER]],
    'a caption that is no text' => [['beforeAttachmentId' => F::IMAGE, 'afterAttachmentId' => F::AFTER, 'afterAlt' => ['x']]],
]);

it('refuses a block with content or marks, or in a paragraph', function (array $json) use ($reason) {
    expect($reason($json))->toBe('shape');
})->with([
    'content' => [F::doc(F::compare(F::IMAGE, null, F::AFTER, null) + ['content' => [F::p('x')]])],
    'marks' => [F::doc(F::compare(F::IMAGE, null, F::AFTER, null) + ['marks' => [['type' => 'bold']]])],
    'in a paragraph' => [F::doc(F::p('Bild: ', F::compare(F::IMAGE, null, F::AFTER, null)))],
]);

it('names both images, counts as content and gives its captions as text', function () {
    $doc = Document::fromJson(F::doc(F::image(F::AFTER, 'Erst'), F::compare(F::IMAGE, 'Vorher', F::AFTER, null)));

    expect($doc->attachmentIds())->toBe([F::AFTER, F::IMAGE])
        ->and($doc->toText())->toBe("Erst\nVorher")
        ->and(Document::fromJson(F::doc(F::compare(F::IMAGE, null, F::AFTER, null)))->isEmpty())->toBeFalse();
});

it('hands the map both sides as images and keeps the block only with both', function () {
    $doc = Document::fromJson(F::doc(F::compare(F::IMAGE, 'Vorher', F::AFTER, 'Nachher')));
    $copy = '01jcc0p7000000000000000000';

    expect($doc->withNodes(fn (array $image) => $image['attrs']['attachmentId'] === F::IMAGE ? ['attrs' => ['attachmentId' => $copy] + $image['attrs']] + $image : $image)->toJson())
        ->toBe(F::doc(F::compare($copy, 'Vorher', F::AFTER, 'Nachher')))
        ->and($doc->withNodes(fn (array $image) => $image['attrs']['attachmentId'] === F::IMAGE ? null : $image)->toJson())
        ->toBe(F::doc(F::image(F::AFTER, 'Nachher')))
        ->and($doc->withNodes(fn (array $image) => $image['attrs']['alt'])->toJson())
        ->toBe(F::doc(F::p('Vorher'), F::p('Nachher')));
});

it('writes a mail with a link to each image, captioned', function () use ($url) {
    app()->setLocale('de');

    $html = Document::fromJson(F::doc(F::compare(F::IMAGE, null, F::AFTER, 'Neu')))->toMailHtml(new RichTextNames, $url);

    expect($html)->toBe(
        '<p><a target="_blank" rel="noopener noreferrer nofollow" href="'.$url.'/attachments/'.F::IMAGE.'">Bild: Vorher</a></p>'
        .'<p><a target="_blank" rel="noopener noreferrer nofollow" href="'.$url.'/attachments/'.F::AFTER.'">Bild: Neu</a></p>'
    );
});

it('prints both pictures side by side with their captions', function () use ($url) {
    app()->setLocale('en');
    $doc = Document::fromJson(F::doc(F::compare(F::IMAGE, 'Alt <a>', F::AFTER, null)));

    $html = $doc->toPrintHtml(new RichTextNames, $url, [F::IMAGE => 'data:image/png;base64,AAA', F::AFTER => 'data:image/png;base64,BBB']);

    expect($html)->toBe('<table><tbody><tr>'
        .'<td rowspan="1" colspan="1"><img src="data:image/png;base64,AAA" data-attachment-id="'.F::IMAGE.'" alt="Alt &lt;a&gt;"><p>Alt &lt;a&gt;</p></td>'
        .'<td rowspan="1" colspan="1"><img src="data:image/png;base64,BBB" data-attachment-id="'.F::AFTER.'" alt="After"><p>After</p></td>'
        .'</tr></tbody></table>')
        // a picture without a data URL is the line of the mail in its cell
        ->and($doc->toPrintHtml(new RichTextNames, $url, [F::IMAGE => 'data:image/png;base64,AAA']))
        ->toContain('<td rowspan="1" colspan="1"><p><a target="_blank" rel="noopener noreferrer nofollow" href="'.$url.'/attachments/'.F::AFTER.'">Image: After</a></p></td>');
});
