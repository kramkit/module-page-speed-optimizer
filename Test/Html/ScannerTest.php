<?php
declare(strict_types=1);

namespace KramKit\PageSpeedOptimizer\Test\Html;

use KramKit\PageSpeedOptimizer\Model\Html\Hero;
use KramKit\PageSpeedOptimizer\Model\Html\Scanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScannerTest extends TestCase
{
    public function testFilteredImageTokensKeepSourceSpansAndAttributes(): void
    {
        $html = <<<'HTML'
<!doctype html><!-- <img src="/comment.jpg"> --><?instruction?>
<TeMplate><div><template><img src="/nested.jpg"></template></div></TeMplate>
<script>const text = '<img src="/script.jpg">';</script >
<svg aria-label="Menu"><path d="M1 1L4 4"/><foreignObject><img src="/svg.jpg"></foreignObject></svg>
<math/><unknown-tag alt="<img src='/attribute.jpg'>"/><img data-src="/dynamic.jpg">
<IMG src="" alt='Café &amp; 東京 >' WIDTH=320 hidden SRC = '/last.jpg' />
HTML;
        $scanner = new Scanner();
        $all = iterator_to_array($scanner->tokens($html));
        $images = iterator_to_array($scanner->tokens($html, 'img'));
        self::assertSame(
            ['template', 'script', 'svg', 'math', 'unknown-tag', 'img', 'img'],
            array_column($all, 'name')
        );
        self::assertSame(array_slice($all, -2), $images);
        self::assertSame([
            'src' => '/last.jpg', 'alt' => 'Café & 東京 >', 'width' => '320', 'hidden' => ''
        ], $images[1]['attrs']);
        self::assertTrue($images[1]['duplicate']);
        self::assertSame($images[1]['raw'], substr($html, $images[1]['start'], $images[1]['length']));
        [$start, $length] = $images[1]['srcSpan'];
        self::assertSame(" SRC = '/last.jpg'", substr($images[1]['raw'], $start, $length));
    }

    #[DataProvider('malformedMarkup')]
    public function testFilteringStillRejectsMalformedMarkup(string $html, string $message): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage($message);
        iterator_to_array((new Scanner())->tokens('<img src="/visible.jpg">' . $html, 'img'));
    }

    public static function malformedMarkup(): array
    {
        return [
            'comment' => ['<!-- <img src="/hidden.jpg">', 'Unclosed HTML comment.'],
            'declaration' => ['<!doctype html', 'Unclosed HTML declaration.'],
            'raw text' => ['<iframe><img src="/hidden.jpg">', 'Unclosed raw text element.'],
            'protected element' => ['<template><img src="/hidden.jpg">', 'Unclosed protected HTML element.'],
            'discarded attributes' => ['<template><div id="unfinished></template>', 'Ambiguous HTML attributes.'],
            'plain text' => ['<plaintext>text', 'Plain text document.'],
        ];
    }

    public function testHeroReportsEligibleImagesEvenWithoutAPriorityCandidate(): void
    {
        $scanner = new Scanner();
        $hasImage = true;
        $protected = '<template><img src="/hidden.jpg"></template><img data-kk-skip src="/skipped.jpg">'
            . '<img data-src="/dynamic.jpg" src="/placeholder.jpg"><img src="/excluded.jpg">';
        self::assertNull(Hero::choose($scanner, $protected, ['excluded'], $hasImage));
        self::assertFalse($hasImage);
        self::assertNull(Hero::choose(
            $scanner,
            $protected . '<img src="/lazy.jpg" loading="lazy">',
            ['excluded'],
            $hasImage
        ));
        self::assertTrue($hasImage);
    }
}
