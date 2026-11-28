<?php

declare(strict_types=1);

namespace App\Tests\Unit\Pdf;

use App\Panel\PanelValidationException;
use App\Pdf\SvgSanitizer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SvgSanitizer::class)]
final class SvgSanitizerTest extends TestCase
{
    private const string NS = 'xmlns="http://www.w3.org/2000/svg"';

    private static function svg(string $inner, string $rootAttributes = 'viewBox="0 0 100 50"'): string
    {
        return '<svg ' . self::NS . ' ' . $rootAttributes . '>' . $inner . '</svg>';
    }

    private function sanitize(string $svg): string
    {
        return new SvgSanitizer()->sanitize($svg, 190.0, 269.0);
    }

    private function rejectionCode(string $svg): string
    {
        try {
            $this->sanitize($svg);
        } catch (PanelValidationException $e) {
            self::assertCount(1, $e->violations);

            return $e->violations[0]->code;
        }

        self::fail('The drawing was accepted.');
    }

    private function assertInvalid(string $svg): void
    {
        self::assertSame('pdf.svg_invalid', $this->rejectionCode($svg));
    }

    private function load(string $output): \DOMXPath
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($output), 'The output is well-formed XML.');
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('s', 'http://www.w3.org/2000/svg');

        return $xpath;
    }

    // ---- hostile corpus: rejected ----

    /** @return iterable<string, array{string}> */
    public static function rejectedDocuments(): iterable
    {
        $xxe = '<!DOCTYPE svg [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>';
        $laughs = '<!DOCTYPE lolz [<!ENTITY lol "lol"><!ENTITY lol2 "&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;">'
            . '<!ENTITY lol3 "&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;">]>';

        yield 'DOCTYPE only' => ['<!DOCTYPE svg>' . self::svg('')];
        yield 'DOCTYPE with a public id' => ['<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">' . self::svg('')];
        yield 'lowercase doctype' => ['<!doctype svg>' . self::svg('')];
        yield 'internal entity' => ['<!DOCTYPE svg [<!ENTITY a "b">]>' . self::svg('<text>&a;</text>')];
        yield 'XXE file' => [$xxe . self::svg('<text>&xxe;</text>')];
        yield 'XXE http' => ['<!DOCTYPE svg [<!ENTITY xxe SYSTEM "http://169.254.169.254/latest/meta-data/">]>' . self::svg('<text>&xxe;</text>')];
        yield 'XXE php filter' => ['<!DOCTYPE svg [<!ENTITY xxe SYSTEM "php://filter/convert.base64-encode/resource=/etc/passwd">]>' . self::svg('<text>&xxe;</text>')];
        yield 'parameter entity' => ['<!DOCTYPE svg [<!ENTITY % p SYSTEM "http://evil.test/x.dtd"> %p;]>' . self::svg('')];
        yield 'external DTD' => ['<!DOCTYPE svg SYSTEM "http://evil.test/x.dtd">' . self::svg('')];
        yield 'billion laughs' => [$laughs . self::svg('<text>&lol3;</text>')];
        yield 'entity reference without a declaration' => [self::svg('<text>&xxe;</text>')];
        yield 'doctype after an XML declaration' => ['<?xml version="1.0"?>' . $xxe . self::svg('')];
        yield 'empty string' => [''];
        yield 'plain text' => ['hello'];
        yield 'not closed' => ['<svg ' . self::NS . ' viewBox="0 0 1 1"><g>'];
        yield 'mismatched tags' => [self::svg('<g></rect>')];
        yield 'two roots' => [self::svg('') . self::svg('')];
        yield 'NUL byte' => [self::svg("<text>a\0b</text>")];
        yield 'HTML document' => ['<html><body><svg></svg></body></html>'];
        yield 'root without a namespace' => ['<svg viewBox="0 0 1 1"></svg>'];
        yield 'root in another namespace' => ['<svg xmlns="http://www.w3.org/1999/xhtml" viewBox="0 0 1 1"></svg>'];
        yield 'root with an evil prefix namespace' => ['<x:svg xmlns:x="http://evil.test" viewBox="0 0 1 1"></x:svg>'];
        yield 'root is a group' => ['<g ' . self::NS . ' viewBox="0 0 1 1"></g>'];
        yield 'root is a script' => ['<script ' . self::NS . ' viewBox="0 0 1 1">alert(1)</script>'];
        yield 'root without a viewBox' => [self::svg('', 'width="10" height="10"')];
        yield 'lowercase viewbox is not a viewBox' => [self::svg('', 'viewbox="0 0 1 1"')];
        yield 'viewBox with three numbers' => [self::svg('', 'viewBox="0 0 1"')];
        yield 'viewBox with text' => [self::svg('', 'viewBox="0 0 a b"')];
    }

    #[DataProvider('rejectedDocuments')]
    public function testHostileOrMalformedDocumentIsRejectedError(string $svg): void
    {
        $this->assertInvalid($svg);
    }

    // ---- limits ----

    public function testTooLargeIsReportedBeforeParsingError(): void
    {
        self::assertSame('pdf.svg_too_large', $this->rejectionCode(str_repeat('a', SvgSanitizer::MAX_BYTES + 1)));
    }

    public function testExactlyTheSizeLimitIsParsedSuccess(): void
    {
        $svg = self::svg('') . str_repeat(' ', SvgSanitizer::MAX_BYTES - \strlen(self::svg('')));
        self::assertSame(SvgSanitizer::MAX_BYTES, \strlen($svg));

        self::assertStringContainsString('<svg', $this->sanitize($svg));
    }

    public function testDepthOfThirtyTwoIsAcceptedSuccess(): void
    {
        $svg = self::svg(str_repeat('<g>', 30) . '<rect x="1"/>' . str_repeat('</g>', 30));

        self::assertSame(1.0, $this->load($this->sanitize($svg))->evaluate('count(//s:rect)'));
    }

    public function testDepthOfThirtyThreeIsRejectedError(): void
    {
        // The root is level 1: 31 groups and the rect make 33 levels.
        $this->assertInvalid(self::svg(str_repeat('<g>', 31) . '<rect x="1"/>' . str_repeat('</g>', 31)));
    }

    public function testOneHundredThousandElementsAreAcceptedSuccess(): void
    {
        $svg = self::svg(str_repeat('<rect/>', 99_999));

        self::assertSame(99_999.0, $this->load($this->sanitize($svg))->evaluate('count(//s:rect)'));
    }

    public function testOneHundredThousandAndOneElementsAreRejectedError(): void
    {
        $this->assertInvalid(self::svg(str_repeat('<rect/>', 100_000)));
    }

    public function testDroppedElementsAreNotCountedSuccess(): void
    {
        $svg = self::svg('<script>' . str_repeat('<b/>', 100_500) . '</script><rect/>');

        self::assertSame(1.0, $this->load($this->sanitize($svg))->evaluate('count(//s:rect)'));
    }

    public function testPathDataUpToTwoHundredFiftySixKibIsAcceptedSuccess(): void
    {
        $d = 'M' . str_repeat('1', 256 * 1024 - 1);

        self::assertStringContainsString($d, $this->sanitize(self::svg('<path d="' . $d . '"/>')));
    }

    public function testPathDataOverTwoHundredFiftySixKibIsRejectedError(): void
    {
        $this->assertInvalid(self::svg('<path d="M' . str_repeat('1', 256 * 1024) . '"/>'));
    }

    public function testPointsOverTwoHundredFiftySixKibAreRejectedError(): void
    {
        $this->assertInvalid(self::svg('<polyline points="' . str_repeat('1', 256 * 1024 + 1) . '"/>'));
    }

    public function testPointsUpToTwoHundredFiftySixKibAreAcceptedSuccess(): void
    {
        $points = str_repeat('1', 256 * 1024);

        self::assertStringContainsString($points, $this->sanitize(self::svg('<polyline points="' . $points . '"/>')));
    }

    public function testOtherAttributeOf256BytesIsAcceptedSuccess(): void
    {
        self::assertStringContainsString('x="' . str_repeat('0', 256) . '"', $this->sanitize(self::svg('<rect x="' . str_repeat('0', 256) . '"/>')));
    }

    public function testOtherAttributeOf257BytesIsRejectedError(): void
    {
        $this->assertInvalid(self::svg('<rect x="' . str_repeat('0', 257) . '"/>'));
    }

    public function testLongViewBoxIsRejectedError(): void
    {
        $this->assertInvalid(self::svg('', 'viewBox="0 0 ' . str_repeat('1', 300) . ' 5"'));
    }

    // ---- hostile corpus: invalid values of allowlisted attributes ----

    /** @return iterable<string, array{string, string}> attribute, value */
    public static function invalidValues(): iterable
    {
        foreach (['red-ish', 'Red', '#12', '#12345', '#1234567', '#ff0000ff', '#gggggg', 'rgb(0,0,0)', 'rgba(0,0,0,.5)', 'hsl(0,0%,0%)', 'currentColor', 'inherit', 'javascript:alert(1)', 'url(#a)', 'url(http://evil.test/x.svg#a)', 'expression(alert(1))', '', ' #fff', 'var(--x)'] as $colour) {
            yield "fill $colour" => ['fill', $colour];
        }
        yield 'stroke url' => ['stroke', 'url(#a)'];
        yield 'stroke bad hex' => ['stroke', '#zzz'];

        foreach (['abc', '', '1e', '10%', '1em', 'calc(1+1)', 'NaN', 'Infinity', '1 2', '1,2', 'url(#a)', '--1', '0x10', '1;2', 'javascript:1'] as $number) {
            yield "x $number" => ['x', $number];
        }
        yield 'width negative text' => ['width', '-'];
        yield 'stroke-width expression' => ['stroke-width', 'expression(1)'];
        yield 'opacity percent' => ['opacity', '50%'];
        yield 'font-size em' => ['font-size', '2em'];
        yield 'textLength text' => ['textLength', 'auto'];

        foreach (['Arial', 'Noto Sans, serif', 'noto sans', 'Noto Sans;color:red', 'url(x)', '', 'serif', '"Noto Sans", Arial'] as $family) {
            yield "font-family $family" => ['font-family', $family];
        }

        foreach (['1abc', 'a b', 'a:b', 'a.b', '', '-a', '_a', 'a#b', 'a(b)', str_repeat('a', 65), 'щ'] as $id) {
            yield "id $id" => ['id', $id];
        }

        foreach (['url(http://evil.test/x.svg#a)', 'url(#a) url(#b)', 'none', 'url("#a")', "url('#a')", 'url(#1a)', 'url(#a)x', 'URL(#a)', 'url( #a)', 'url(#a b)', 'url(#' . str_repeat('a', 65) . ')', 'url(data:image/svg+xml;base64,AAAA)', '#a', 'url()'] as $ref) {
            yield "clip-path $ref" => ['clip-path', $ref];
        }

        foreach (['translate(1 2) foo', 'rotate(a)', 'translate(1,2);', 'url(#a)', 'skewX(10)', 'translate(1 2', '', 'javascript:alert(1)', 'matrix()'] as $transform) {
            yield "transform $transform" => ['transform', $transform];
        }

        foreach (['3 3 x', 'a', '3;3', 'url(#a)', ''] as $dash) {
            yield "stroke-dasharray $dash" => ['stroke-dasharray', $dash];
        }

        foreach (['inherit', 'start;x', 'MIDDLE', 'url(#a)'] as $anchor) {
            yield "text-anchor $anchor" => ['text-anchor', $anchor];
        }
        yield 'linecap' => ['stroke-linecap', 'inherit'];
        yield 'linejoin' => ['stroke-linejoin', 'arcs'];
        yield 'weight' => ['font-weight', '450'];
        yield 'baseline' => ['dominant-baseline', 'text-after-edge'];
        yield 'lengthAdjust' => ['lengthAdjust', 'stretch'];

        foreach (['M 0 0 L url(', 'M0 0 javascript', 'M0 0 #', 'M0 0 "', 'M0 0 ;'] as $d) {
            yield "d $d" => ['d', $d];
        }
        yield 'points letters' => ['points', 'a,b'];
        yield 'points url' => ['points', 'url(#a)'];
    }

    #[DataProvider('invalidValues')]
    public function testInvalidValueOfAnAllowlistedAttributeRejectsTheDrawingError(string $attribute, string $value): void
    {
        $this->assertInvalid(self::svg('<rect ' . $attribute . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_XML1) . '"/>'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function validValues(): iterable
    {
        foreach (['none', '#fff', '#FFF', '#1a2B3c', 'black', 'white', 'red', 'green', 'blue', 'yellow', 'gray', 'grey', 'transparent'] as $colour) {
            yield "fill $colour" => ['fill', $colour];
        }
        yield 'stroke hex' => ['stroke', '#d32f2f'];
        foreach (['0', '10', '-5', '+5', '.5', '1.', '1.5', '1e3', '1E-3', '12.5mm', '3px', '-0.25'] as $number) {
            yield "x $number" => ['x', $number];
        }
        foreach (['Noto Sans', '"Noto Sans"', "'Noto Sans'"] as $family) {
            yield "font-family $family" => ['font-family', $family];
        }
        yield 'transform translate' => ['transform', 'translate(1.5 2)'];
        yield 'transform chain' => ['transform', 'translate(1 2) rotate(-90) scale(2)'];
        yield 'transform matrix' => ['transform', 'matrix(1 0 0 1 5 5)'];
        yield 'transform rotate around a point' => ['transform', 'rotate(45, 10, 10)'];
        yield 'dasharray' => ['stroke-dasharray', '3 3'];
        yield 'dasharray commas' => ['stroke-dasharray', '3,3,1'];
        yield 'dasharray none' => ['stroke-dasharray', 'none'];
        yield 'linecap' => ['stroke-linecap', 'round'];
        yield 'linejoin' => ['stroke-linejoin', 'bevel'];
        yield 'weight' => ['font-weight', '700'];
        yield 'anchor' => ['text-anchor', 'middle'];
        yield 'baseline' => ['dominant-baseline', 'central'];
        yield 'lengthAdjust' => ['lengthAdjust', 'spacingAndGlyphs'];
        yield 'path data' => ['d', 'M 0,0 L10 10.5 C 1e1 2 3 4 5 6 A 3 3 0 0 1 9 9 Z'];
        yield 'empty path data' => ['d', ''];
        yield 'points' => ['points', '0,0 10,10 -5.5,3e2'];
    }

    #[DataProvider('validValues')]
    public function testValidValueIsKeptVerbatimSuccess(string $attribute, string $value): void
    {
        $xpath = $this->load($this->sanitize(self::svg('<path ' . $attribute . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_XML1) . '"/>')));

        self::assertSame($value, $xpath->evaluate('string(//s:path/@' . $attribute . ')'));
        self::assertSame(1.0, $xpath->evaluate('count(//s:path/@' . $attribute . ')'));
    }

    // ---- hostile corpus: dropped, drawing accepted ----

    /** @return iterable<string, array{string, list<string>}> inner markup, strings that must not survive */
    public static function droppedContent(): iterable
    {
        yield 'script element' => ['<script>alert(1)</script><rect/>', ['script', 'alert']];
        yield 'script with a CDATA body' => ['<script><![CDATA[alert(1)]]></script><rect/>', ['script', 'alert']];
        yield 'script nested in an allowed group' => ['<g><script>alert(1)</script><rect/></g>', ['script', 'alert']];
        yield 'script in the XHTML namespace' => ['<script xmlns="http://www.w3.org/1999/xhtml">alert(1)</script><rect/>', ['script', 'alert', 'xhtml']];
        yield 'prefixed SVG-namespace script' => ['<x:script xmlns:x="http://www.w3.org/2000/svg">alert(1)</x:script><rect/>', ['script', 'alert', 'x:']];
        yield 'prefixed script in another namespace' => ['<x:script xmlns:x="http://evil.test">alert(1)</x:script><rect/>', ['script', 'alert', 'evil']];
        yield 'foreignObject with HTML' => ['<foreignObject width="10" height="10"><div xmlns="http://www.w3.org/1999/xhtml"><img src="http://evil.test/x"/>pwned</div></foreignObject><rect/>', ['foreignObject', 'pwned', 'evil', 'div']];
        yield 'foreignObject with a prefixed child' => ['<foreignObject><h:iframe xmlns:h="http://www.w3.org/1999/xhtml" src="javascript:alert(1)"/></foreignObject><rect/>', ['foreignObject', 'iframe', 'javascript']];
        yield 'style element' => ['<style>rect { fill: url(http://evil.test/x) }</style><rect/>', ['style', 'evil']];
        yield 'image element' => ['<image href="http://evil.test/x.png" width="1" height="1"/><rect/>', ['image', 'evil']];
        yield 'image with xlink:href' => ['<image xmlns:xlink="http://www.w3.org/1999/xlink" xlink:href="data:text/html;base64,AAAA"/><rect/>', ['image', 'xlink', 'data:']];
        yield 'use element' => ['<use href="#a"/><rect/>', ['use', 'href']];
        yield 'anchor element' => ['<a href="javascript:alert(1)"><text>click</text></a><rect/>', ['javascript', 'click']];
        yield 'animate element' => ['<animate attributeName="href" values="javascript:alert(1)"/><rect/>', ['animate', 'javascript']];
        yield 'set element' => ['<set attributeName="onload" to="alert(1)"/><rect/>', ['set', 'alert']];
        yield 'iframe element' => ['<iframe src="http://evil.test"/><rect/>', ['iframe', 'evil']];
        yield 'pattern element' => ['<pattern id="p"><rect/></pattern><rect/>', ['pattern']];
        yield 'filter element' => ['<filter id="f"><feImage href="http://evil.test"/></filter><rect/>', ['filter', 'feImage', 'evil']];
        yield 'mask and marker' => ['<mask id="m"/><marker id="k"/><rect/>', ['mask', 'marker']];
        yield 'uppercase element names' => ['<RECT x="1"/><Script>alert(1)</Script><CLIPPATH/><rect/>', ['x="1"', 'script', 'clippath', 'alert']];
        yield 'nested svg is kept but its script is dropped' => ['<svg><script>alert(1)</script></svg><rect/>', ['script', 'alert']];

        yield 'onload on the root-level group' => ['<g onload="alert(1)"><rect/></g>', ['onload', 'alert']];
        yield 'onclick' => ['<rect onclick="alert(1)"/>', ['onclick', 'alert']];
        yield 'onmouseover' => ['<rect onmouseover="alert(1)"/>', ['onmouseover', 'alert']];
        yield 'onfocus on text' => ['<text onfocus="alert(1)" x="1">a</text><rect/>', ['onfocus', 'alert']];
        yield 'uppercase handler' => ['<rect ONCLICK="alert(1)" OnLoad="alert(2)"/>', ['onclick', 'onload', 'alert']];
        yield 'href attribute' => ['<rect href="http://evil.test"/>', ['href', 'evil']];
        yield 'uppercase href' => ['<rect HREF="javascript:alert(1)"/>', ['href', 'javascript']];
        yield 'xlink:href attribute' => ['<rect xmlns:xlink="http://www.w3.org/1999/xlink" xlink:href="javascript:alert(1)"/>', ['xlink', 'href', 'javascript']];
        yield 'style attribute' => ['<rect style="fill:url(http://evil.test/x);background:url(javascript:1)"/>', ['style', 'evil', 'javascript']];
        yield 'class attribute' => ['<rect class="evil"/>', ['class', 'evil']];
        yield 'filter attribute' => ['<rect filter="url(#f)"/>', ['filter']];
        yield 'mask attribute' => ['<rect mask="url(#m)"/>', ['mask']];
        yield 'marker-end attribute' => ['<path marker-end="url(#m)"/>', ['marker']];
        yield 'preserveAspectRatio attribute' => ['<rect preserveAspectRatio="none"/>', ['preserveAspectRatio']];
        yield 'data attribute' => ['<rect data-x="1" data="2"/>', ['data']];
        yield 'xml:base' => ['<rect xml:base="http://evil.test/"/>', ['xml:base', 'evil']];
        yield 'xml:space and xml:lang' => ['<text xml:space="preserve" xml:lang="uk">a</text>', ['xml:', 'preserve']];
        yield 'xml:base on a group' => ['<g xml:base="file:///etc/"><rect/></g>', ['xml:base', 'file:']];
        yield 'prefixed attribute in the SVG namespace' => ['<rect xmlns:x="http://www.w3.org/2000/svg" x:fill="#ff0000" x:width="5"/>', ['x:fill', 'x:width', 'fill=']];
        yield 'prefixed attribute in another namespace' => ['<rect xmlns:x="http://evil.test" x:y="5"/>', ['evil', 'x:y']];
        yield 'lowercase textlength' => ['<text textlength="5">a</text>', ['textlength']];
        yield 'xmlns declarations' => ['<g xmlns:xlink="http://www.w3.org/1999/xlink" xmlns:ev="http://www.w3.org/2001/xml-events"><rect/></g>', ['xlink', 'xml-events', 'ev:']];

        yield 'comment' => ['<!-- secret comment --><rect/>', ['secret', '<!--']];
        yield 'comment inside text' => ['<text>a<!-- secret comment -->b</text>', ['secret', '<!--']];
        yield 'comment with a script' => ['<!--<script>alert(1)</script>--><rect/>', ['script', 'alert']];
        yield 'processing instruction' => ['<?xml-stylesheet href="http://evil.test/x.css"?><rect/>', ['xml-stylesheet', 'evil']];
        yield 'processing instruction in text' => ['<text>a<?php echo 1; ?>b</text>', ['php', '<?']];
        yield 'text outside text elements' => ['<g>loose text<rect/></g>', ['loose']];
        yield 'text in a rect' => ['<rect>hidden<script>x</script></rect>', ['hidden', 'script']];
        yield 'text under defs' => ['<defs>defs text</defs><rect/>', ['defs text']];
    }

    /** @param list<string> $absent */
    #[DataProvider('droppedContent')]
    public function testDangerousContentIsDroppedSuccess(string $inner, array $absent): void
    {
        $output = $this->sanitize(self::svg($inner));

        foreach ($absent as $needle) {
            self::assertStringNotContainsStringIgnoringCase($needle, $output, "\"$needle\" survived: $output");
        }
        $this->load($output);
        self::assertStringStartsWith('<svg xmlns="http://www.w3.org/2000/svg"', $output);
    }

    public function testDangerousAttributesOnTheRootAreDroppedSuccess(): void
    {
        $svg = '<svg ' . self::NS . ' xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 100 50" onload="alert(1)" xlink:href="x" style="x:y" id="root" xml:base="http://evil.test"/>';

        $output = $this->sanitize($svg);

        self::assertStringNotContainsString('onload', $output);
        self::assertStringNotContainsString('xlink', $output);
        self::assertStringNotContainsString('style', $output);
        self::assertStringNotContainsString('evil', $output);
        self::assertStringContainsString('id="s-root"', $output);
    }

    public function testElementInAnotherNamespaceDropsItsWholeSubtreeSuccess(): void
    {
        $output = $this->sanitize(self::svg('<g xmlns="http://evil.test"><rect x="1"/><text>kept?</text></g><circle r="2"/>'));
        $xpath = $this->load($output);

        self::assertSame(0.0, $xpath->evaluate('count(//s:rect)'));
        self::assertStringNotContainsString('kept?', $output);
        self::assertSame(1.0, $xpath->evaluate('count(//s:circle)'));
    }

    public function testDroppedParentDropsAllowedChildrenSuccess(): void
    {
        $output = $this->sanitize(self::svg('<foreignObject><rect x="1"/><g><circle r="2"/></g></foreignObject><line x1="1"/>'));
        $xpath = $this->load($output);

        self::assertSame(0.0, $xpath->evaluate('count(//s:rect | //s:circle)'));
        self::assertSame(1.0, $xpath->evaluate('count(//s:line)'));
    }

    public function testPrefixedSvgElementsAreCopiedWithoutThePrefixSuccess(): void
    {
        $svg = '<s:svg xmlns:s="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><s:g><s:rect x="1"/></s:g></s:svg>';

        $output = $this->sanitize($svg);

        self::assertStringStartsWith('<svg xmlns="http://www.w3.org/2000/svg"', $output);
        self::assertStringNotContainsString('s:', $output);
        self::assertSame(1.0, $this->load($output)->evaluate('count(//s:svg/s:g/s:rect)'));
    }

    public function testTextMarkupIsEscapedNotInterpretedSuccess(): void
    {
        $output = $this->sanitize(self::svg('<text><![CDATA[<script>alert(1)</script>]]></text><text>&lt;b&gt;x&#x3c;/b&#x3e;</text><title>&lt;i&gt;</title>'));

        self::assertStringNotContainsString('<script', $output);
        self::assertStringNotContainsString('<b>', $output);
        self::assertStringNotContainsString('<i>', $output);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $output);
        self::assertStringContainsString('&lt;i&gt;', $output);
        self::assertSame(0.0, $this->load($output)->evaluate('count(//*[local-name() = "script" or local-name() = "b" or local-name() = "i"])'));
    }

    public function testTspanInsideTextKeepsItsTextSuccess(): void
    {
        $xpath = $this->load($this->sanitize(self::svg('<text x="1">A<tspan font-weight="bold">B</tspan><tspan>Щ</tspan></text>')));

        self::assertSame('ABЩ', $xpath->evaluate('string(//s:text)'));
    }

    public function testCommentsAndProcessingInstructionsAreDroppedFromTheOutputSuccess(): void
    {
        $svg = '<?xml version="1.0" encoding="UTF-8"?><?pi top?><!-- before -->' . self::svg('<!-- a --><?pi inner?><g/>') . '<!-- after -->';

        $output = $this->sanitize($svg);

        self::assertStringNotContainsString('<!--', $output);
        self::assertStringNotContainsString('<?', $output);
        self::assertSame(0.0, $this->load($output)->evaluate('count(//comment() | //processing-instruction())'));
    }

    // ---- ids and references ----

    public function testIdsArePrefixedAndClipPathReferencesRewrittenSuccess(): void
    {
        $svg = self::svg('<defs><clipPath id="clip-1"><rect id="r_1" width="5" height="5"/></clipPath></defs><g clip-path="url(#clip-1)" id="Main"><path clip-path="url(#missing)" d="M0 0"/></g>');

        $xpath = $this->load($this->sanitize($svg));

        self::assertSame('s-clip-1', $xpath->evaluate('string(//s:clipPath/@id)'));
        self::assertSame('s-r_1', $xpath->evaluate('string(//s:clipPath/s:rect/@id)'));
        self::assertSame('s-Main', $xpath->evaluate('string(//s:g/@id)'));
        self::assertSame('url(#s-clip-1)', $xpath->evaluate('string(//s:g/@clip-path)'));
        self::assertSame('url(#s-missing)', $xpath->evaluate('string(//s:path/@clip-path)'), 'A reference stays inside the s- namespace even when its target is absent.');
    }

    public function testLongestIdIsAcceptedSuccess(): void
    {
        $id = 'a' . str_repeat('b', 63);

        self::assertSame('s-' . $id, $this->load($this->sanitize(self::svg('<g id="' . $id . '"/>')))->evaluate('string(//s:g/@id)'));
    }

    public function testEveryIdAndReferenceCarriesThePrefixSuccess(): void
    {
        $output = $this->sanitize(self::svg(str_repeat('<g id="x" clip-path="url(#y)"/>', 5)));
        $xpath = $this->load($output);

        foreach ($xpath->query('//@id') ?: [] as $id) {
            self::assertStringStartsWith('s-', $id->nodeValue ?? '');
        }
        foreach ($xpath->query('//@clip-path') ?: [] as $reference) {
            self::assertSame('url(#s-y)', $reference->nodeValue);
        }
    }

    // ---- output shape and a valid drawing ----

    public function testRootIsSizedToThePrintableBoxSuccess(): void
    {
        $xpath = $this->load($this->sanitize(self::svg('', 'viewBox="0 0 100 50" width="1" height="1"')));

        self::assertSame('190.000mm', $xpath->evaluate('string(/s:svg/@width)'));
        self::assertSame('269.000mm', $xpath->evaluate('string(/s:svg/@height)'));
        self::assertSame('0 0 100 50', $xpath->evaluate('string(/s:svg/@viewBox)'));
    }

    public function testPrintableBoxFormatsDecimalsWithADotSuccess(): void
    {
        $output = new SvgSanitizer()->sanitize(self::svg(''), 277.5, 181.9999);

        self::assertStringContainsString('width="277.500mm"', $output);
        self::assertStringContainsString('height="182.000mm"', $output);
    }

    public function testValidDrawingIsPreservedSuccess(): void
    {
        $svg = <<<'SVG'
            <?xml version="1.0" encoding="UTF-8"?>
            <svg xmlns="http://www.w3.org/2000/svg" viewBox="-5 -5 300.5 200">
              <title>Щит</title>
              <defs><clipPath id="sheet"><rect x="0" y="0" width="290" height="190"/></clipPath></defs>
              <g clip-path="url(#sheet)" id="drawing" transform="translate(1 2)" opacity="1">
                <rect x="10" y="10" width="20" height="30" rx="1" ry="1" fill="#ffffff" stroke="#1a1a1a" stroke-width="0.3"/>
                <circle cx="5" cy="5" r="2" fill="none" stroke="#d32f2f" stroke-opacity="0.5" fill-opacity="1"/>
                <ellipse cx="5" cy="5" rx="3" ry="2"/>
                <line x1="0" y1="0" x2="10" y2="10" stroke="#7b4a1e" stroke-linecap="round" stroke-dasharray="3 3"/>
                <polyline points="0,0 5,5 10,0" fill="none" stroke="#1e5bd6" stroke-linejoin="round"/>
                <polygon points="0,0 5,5 10,0"/>
                <path d="M 0 0 L 10 0 A 3 3 0 0 1 13 3" stroke="#ff00ff" stroke-width="3.8" opacity="0.5"/>
                <text x="5" y="5" font-family="Noto Sans" font-size="3.5" font-weight="bold" text-anchor="middle" dominant-baseline="central" textLength="20" lengthAdjust="spacingAndGlyphs">Q1 <tspan>Автомат</tspan></text>
              </g>
            </svg>
            SVG;

        $xpath = $this->load($this->sanitize($svg));

        foreach (['title' => 1, 'defs' => 1, 'clipPath' => 1, 'g' => 1, 'rect' => 2, 'circle' => 1, 'ellipse' => 1, 'line' => 1, 'polyline' => 1, 'polygon' => 1, 'path' => 1, 'text' => 1, 'tspan' => 1] as $name => $count) {
            self::assertSame((float) $count, $xpath->evaluate('count(//s:' . $name . ')'), $name);
        }
        self::assertSame('-5 -5 300.5 200', $xpath->evaluate('string(/s:svg/@viewBox)'));
        self::assertSame('Щит', $xpath->evaluate('string(//s:title)'));
        self::assertSame('Q1 Автомат', $xpath->evaluate('string(//s:text)'));
        self::assertSame('#ffffff', $xpath->evaluate('string(//s:g/s:rect/@fill)'));
        self::assertSame('0.3', $xpath->evaluate('string(//s:g/s:rect/@stroke-width)'));
        self::assertSame('M 0 0 L 10 0 A 3 3 0 0 1 13 3', $xpath->evaluate('string(//s:path/@d)'));
        self::assertSame('0,0 5,5 10,0', $xpath->evaluate('string(//s:polyline/@points)'));
        self::assertSame('Noto Sans', $xpath->evaluate('string(//s:text/@font-family)'));
        self::assertSame('translate(1 2)', $xpath->evaluate('string(//s:g/@transform)'));
        self::assertSame('url(#s-sheet)', $xpath->evaluate('string(//s:g/@clip-path)'));
        self::assertSame('s-sheet', $xpath->evaluate('string(//s:clipPath/@id)'));
        self::assertSame('s-drawing', $xpath->evaluate('string(//s:g/@id)'));
    }

    public function testOutputHasNoXmlDeclarationOrDoctypeSuccess(): void
    {
        $output = $this->sanitize('<?xml version="1.0"?>' . self::svg('<rect/>'));

        self::assertStringStartsWith('<svg', $output);
        self::assertStringNotContainsString('<!DOCTYPE', $output);
        self::assertStringNotContainsString('<?xml', $output);
    }

    public function testSanitizingDoesNotTouchTheFilesystemOrNetworkSuccess(): void
    {
        $marker = sys_get_temp_dir() . '/svg-sanitizer-xxe-' . bin2hex(random_bytes(4));
        file_put_contents($marker, 'SECRET-CONTENT');
        try {
            $this->assertInvalid('<!DOCTYPE svg [<!ENTITY xxe SYSTEM "file://' . $marker . '">]>' . self::svg('<text>&xxe;</text>'));
            $this->assertInvalid('<!DOCTYPE svg [<!ENTITY xxe SYSTEM "file://' . $marker . '">]><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><text>&xxe;</text></svg>');
        } finally {
            unlink($marker);
        }
    }

    // ---- cheap pre-checks (before any DOM is built) ----

    /** @return iterable<string, array{string}> */
    public static function undecodableInput(): iterable
    {
        yield 'invalid UTF-8 byte' => [self::svg("<text>a\xffb</text>")];
        yield 'truncated UTF-8 sequence' => [self::svg("<text>a\xd1</text>")];
        yield 'NUL byte inside an attribute' => [self::svg('<rect x="1' . "\0" . '"/>')];
        yield 'ISO-8859-1 declaration' => ['<?xml version="1.0" encoding="ISO-8859-1"?>' . self::svg('')];
        yield 'UTF-16 declaration' => ['<?xml version="1.0" encoding="UTF-16"?>' . self::svg('')];
        yield 'single-quoted ISO declaration' => ["<?xml version='1.0' encoding='ISO-8859-1'?>" . self::svg('')];
        yield 'near-miss UTF-8 label' => ['<?xml version="1.0" encoding="UTF-8x"?>' . self::svg('')];
    }

    #[DataProvider('undecodableInput')]
    public function testUndecodableInputIsRejectedError(string $svg): void
    {
        $this->assertInvalid($svg);
    }

    /** @return iterable<string, array{string}> */
    public static function utf8Declarations(): iterable
    {
        yield 'UTF-8' => ['<?xml version="1.0" encoding="UTF-8"?>'];
        yield 'utf-8' => ['<?xml version="1.0" encoding="utf-8"?>'];
        yield 'single quotes' => ["<?xml version='1.0' encoding='utf-8'?>"];
        yield 'no encoding' => ['<?xml version="1.0"?>'];
    }

    #[DataProvider('utf8Declarations')]
    public function testUtf8DeclarationIsAcceptedSuccess(string $declaration): void
    {
        $output = $this->sanitize($declaration . self::svg('<text>Щит</text>'));

        self::assertSame('Щит', $this->load($output)->evaluate('string(//s:text)'));
    }

    /**
     * A dropped (non-SVG) element is not counted by the element limit, so a document whose `<` count is
     * within the margin parses and is accepted; one `<` more is rejected although it holds only dropped
     * elements. That can only be the pre-check: a DOM build would have accepted it.
     */
    public function testLessThanCountAtTheMarginIsParsedSuccess(): void
    {
        // '<' count = <svg + <script> + n * <b/> + </script> + <rect/> + </svg> = n + 5.
        $svg = self::svg('<script>' . str_repeat('<b/>', 101_000 - 5) . '</script><rect/>');
        self::assertSame(101_000, substr_count($svg, '<'));

        self::assertSame(1.0, $this->load($this->sanitize($svg))->evaluate('count(//s:rect)'));
    }

    public function testLessThanCountOverTheMarginIsRejectedWithoutParsingError(): void
    {
        $svg = self::svg('<script>' . str_repeat('<b/>', 101_000 - 3) . '</script>');
        self::assertSame(101_001, substr_count($svg, '<'));

        $this->assertInvalid($svg);
    }

    public function testLessThanFloodIsRejectedQuicklyError(): void
    {
        $svg = str_repeat('<', 4 * 1024 * 1024);

        $start = hrtime(true);
        $this->assertInvalid($svg);
        $milliseconds = (hrtime(true) - $start) / 1e6;

        self::assertLessThan(250.0, $milliseconds, 'Oversized input must be rejected by the cheap pre-check.');
    }

    // ---- stroke-dasharray: no hairline patterns ----

    /** @return iterable<string, array{string}> */
    public static function hairlineDashes(): iterable
    {
        yield '0.05 1' => ['0.05 1'];
        yield '1 0.05' => ['1 0.05'];
        yield '0.099 3' => ['0.099 3'];
        yield 'commas' => ['0.01,0.01'];
        yield 'exponent' => ['1e-3 1'];
    }

    #[DataProvider('hairlineDashes')]
    public function testHairlineDashPatternIsRejectedError(string $dashes): void
    {
        $this->assertInvalid(self::svg('<line stroke-dasharray="' . $dashes . '"/>'));
    }

    /** @return iterable<string, array{string}> */
    public static function usableDashes(): iterable
    {
        yield '0 3' => ['0 3'];
        yield '0.1 0.1' => ['0.1 0.1'];
        yield '3 3' => ['3 3'];
        yield '0' => ['0'];
        yield '0.1' => ['0.1'];
    }

    #[DataProvider('usableDashes')]
    public function testUsableDashPatternIsAcceptedSuccess(string $dashes): void
    {
        $output = $this->sanitize(self::svg('<line stroke-dasharray="' . $dashes . '"/>'));

        self::assertSame($dashes, $this->load($output)->evaluate('string(//s:line/@stroke-dasharray)'));
    }

    // ---- cross-check with the SPA print renderer ----

    public function testSpaPrintSchematicSurvivesSanitizingSuccess(): void
    {
        $path = \dirname(__DIR__, 4) . '/shared/fixtures/print-schematic.svg';
        if (!is_file($path)) {
            self::markTestSkipped('shared/fixtures/print-schematic.svg does not exist yet (frontend-test-writer generates it from the SPA print renderer).');
        }
        $svg = (string) file_get_contents($path);

        $before = new \DOMDocument();
        self::assertTrue($before->loadXML($svg), 'The fixture is well-formed XML.');
        $source = new \DOMXPath($before);
        $source->registerNamespace('s', 'http://www.w3.org/2000/svg');

        $after = $this->load($this->sanitize($svg));

        foreach (['path', 'rect', 'text'] as $element) {
            self::assertGreaterThan(0.0, $source->evaluate("count(//s:$element)"), "The fixture has no <$element>.");
            self::assertSame($source->evaluate("count(//s:$element)"), $after->evaluate("count(//s:$element)"), "<$element> count");
        }
    }
}
