<?php

declare(strict_types=1);

namespace App\Pdf;

use App\Panel\PanelValidationException;
use App\Panel\Violation;

/**
 * Turns the SVG sent by the SPA into a safe one. Nothing of the input is trusted or kept: the
 * input is parsed (no DOCTYPE, no entities, no network, no huge-tree mode) and only allowlisted
 * SVG elements and attributes with valid values are copied into a NEW document. Comments,
 * processing instructions and everything else are dropped. A value that is not valid for an
 * allowlisted attribute rejects the whole drawing (`pdf.svg_invalid`): the SPA never produces one.
 * The result is shown through `<img>` only (defence in depth), at the size of the printable box.
 */
final readonly class SvgSanitizer
{
    public const int MAX_BYTES = 5 * 1024 * 1024;

    private const string SVG_NS = 'http://www.w3.org/2000/svg';
    private const int MAX_ELEMENTS = 100_000;
    /** Cheap pre-check margin: the '<' of the root, the XML declaration, comments, closing tags are not elements. */
    private const int ELEMENT_MARGIN = 1000;
    private const float MIN_DASH = 0.1;
    private const int MAX_DEPTH = 32;
    private const int MAX_LONG_ATTRIBUTE = 256 * 1024;
    private const int MAX_ATTRIBUTE = 256;
    private const string ID_PREFIX = 's-';

    private const array ELEMENTS = [
        'svg', 'g', 'defs', 'clipPath', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'text', 'tspan', 'title',
    ];
    private const array TEXT_ELEMENTS = ['text', 'tspan', 'title'];

    private const array NUMBER = ['x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'width', 'height',
        'stroke-width', 'stroke-opacity', 'fill-opacity', 'opacity', 'font-size', 'textLength'];
    private const array COLOUR = ['fill', 'stroke'];
    private const array ENUM = [
        'stroke-linecap' => ['butt', 'round', 'square'],
        'stroke-linejoin' => ['miter', 'round', 'bevel'],
        'font-weight' => ['normal', 'bold', '100', '200', '300', '400', '500', '600', '700', '800', '900'],
        'text-anchor' => ['start', 'middle', 'end'],
        'dominant-baseline' => ['auto', 'middle', 'central', 'hanging', 'alphabetic', 'ideographic', 'mathematical'],
        'lengthAdjust' => ['spacing', 'spacingAndGlyphs'],
    ];
    private const array NAMED_COLOURS = ['none', 'black', 'white', 'red', 'green', 'blue', 'yellow', 'gray', 'grey', 'transparent'];
    /** Other allowlisted attributes, each with its own check in valid(). */
    private const array SPECIAL = ['d', 'points', 'viewBox', 'transform', 'stroke-dasharray', 'font-family', 'clip-path', 'id'];

    private const string NUM = '[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?';

    /**
     * @param float $widthMm  width of the printable box the root is sized to
     * @param float $heightMm height of the printable box
     *
     * @throws PanelValidationException `pdf.svg_too_large` or `pdf.svg_invalid`
     */
    public function sanitize(string $svg, float $widthMm, float $heightMm): string
    {
        if (\strlen($svg) > self::MAX_BYTES) {
            throw new PanelValidationException([new Violation(
                'svg',
                'pdf.svg_too_large',
                \sprintf('The schematic is too large (at most %d bytes).', self::MAX_BYTES),
                ['max' => self::MAX_BYTES],
            )]);
        }

        $source = $this->parse($svg);
        $root = $source->documentElement;
        if (null === $root || !$this->isAllowed($root) || 'svg' !== $root->localName) {
            throw self::invalid();
        }

        $target = new \DOMDocument('1.0', 'UTF-8');
        $elements = 0;
        $copy = $this->copy($root, $target, 1, $elements);
        if (!$copy->hasAttribute('viewBox')) {
            throw self::invalid();
        }
        $copy->setAttribute('width', self::mm($widthMm));
        $copy->setAttribute('height', self::mm($heightMm));
        $target->appendChild($copy);

        return $target->saveXML($copy) ?: throw self::invalid();
    }

    private function parse(string $svg): \DOMDocument
    {
        // A DOCTYPE (internal subset, entities) is never legitimate in the SPA output.
        if ('' === $svg || 1 === preg_match('/<!(?:DOCTYPE|ENTITY)/i', $svg)) {
            throw self::invalid();
        }

        // Cheap checks before any DOM is built.
        if (
            !mb_check_encoding($svg, 'UTF-8')
            || str_contains($svg, "\0")
            || 1 === preg_match('/^\s*<\?xml[^>]*\sencoding\s*=\s*["\'](?!utf-8["\'])/i', $svg)
            || substr_count($svg, '<') > self::MAX_ELEMENTS + self::ELEMENT_MARGIN
        ) {
            throw self::invalid();
        }

        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            // No LIBXML_NOENT / DTDLOAD / PARSEHUGE: entities are not substituted, nothing external is
            // loaded and libxml keeps its own size and depth limits. NONET forbids any network access.
            $loaded = $document->loadXML($svg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } catch (\ValueError) {
            $loaded = false;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (!$loaded || null !== $document->doctype) {
            throw self::invalid();
        }

        return $document;
    }

    private function copy(\DOMElement $source, \DOMDocument $target, int $depth, int &$elements): \DOMElement
    {
        if ($depth > self::MAX_DEPTH || ++$elements > self::MAX_ELEMENTS) {
            throw self::invalid();
        }

        $name = $source->localName ?? throw self::invalid();
        $copy = $target->createElementNS(self::SVG_NS, $name);

        foreach ($source->attributes as $attribute) {
            // Namespaced attributes (xlink:href, xml:space, ...) are never copied.
            if (null !== $attribute->namespaceURI || !$this->isAttribute($attribute->name)) {
                continue;
            }
            $value = $this->valid($attribute->name, $attribute->value);
            if (null === $value) {
                throw self::invalid();
            }
            $copy->setAttribute($attribute->name, $value);
        }

        foreach ($source->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                if ($this->isAllowed($child)) {
                    $copy->appendChild($this->copy($child, $target, $depth + 1, $elements));
                }
            } elseif ($child instanceof \DOMText && \in_array($name, self::TEXT_ELEMENTS, true)) {
                // DOMText also covers CDATA; comments and processing instructions fall through.
                $copy->appendChild($target->createTextNode($child->data));
            }
        }

        return $copy;
    }

    private function isAllowed(\DOMElement $element): bool
    {
        return self::SVG_NS === $element->namespaceURI && \in_array($element->localName, self::ELEMENTS, true);
    }

    private function isAttribute(string $name): bool
    {
        return \in_array($name, self::NUMBER, true)
            || \in_array($name, self::COLOUR, true)
            || isset(self::ENUM[$name])
            || \in_array($name, self::SPECIAL, true);
    }

    /** @return string|null the value to write (ids and references are prefixed), null when it is not valid */
    private function valid(string $name, string $value): ?string
    {
        $limit = 'd' === $name || 'points' === $name ? self::MAX_LONG_ATTRIBUTE : self::MAX_ATTRIBUTE;
        if (\strlen($value) > $limit) {
            return null;
        }

        $ok = match (true) {
            \in_array($name, self::NUMBER, true) => 1 === preg_match('/^' . self::NUM . '(?:mm|px)?$/D', $value),
            \in_array($name, self::COLOUR, true) => 1 === preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/D', $value)
                || \in_array($value, self::NAMED_COLOURS, true),
            isset(self::ENUM[$name]) => \in_array($value, self::ENUM[$name], true),
            'd' === $name => 1 === preg_match('/^[MmLlHhVvCcSsQqTtAaZz0-9eE\s,.+-]*$/D', $value),
            'points' === $name => 1 === preg_match('/^[0-9eE\s,.+-]*$/D', $value),
            'viewBox' === $name => 1 === preg_match('/^\s*' . self::NUM . '(?:[\s,]+' . self::NUM . '){3}\s*$/D', $value),
            'transform' === $name => 1 === preg_match(
                '/^(?:\s*(?:translate|scale|rotate|matrix)\(\s*' . self::NUM . '(?:[\s,]+' . self::NUM . ')*\s*\)\s*)+$/D',
                $value,
            ),
            'stroke-dasharray' === $name => 'none' === $value || self::dashesValid($value),
            'font-family' === $name => \in_array($value, ['Noto Sans', '"Noto Sans"', "'Noto Sans'"], true),
            'clip-path' === $name => 1 === preg_match('/^url\(#([A-Za-z][\w-]{0,63})\)$/D', $value),
            'id' === $name => 1 === preg_match('/^[A-Za-z][\w-]{0,63}$/D', $value),
            default => false,
        };
        if (!$ok) {
            return null;
        }

        return match ($name) {
            'id' => self::ID_PREFIX . $value,
            'clip-path' => 'url(#' . self::ID_PREFIX . substr($value, 5, -1) . ')',
            default => $value,
        };
    }

    /** Each dash/gap is 0 or at least MIN_DASH (a hairline pattern would explode the renderer's path work). */
    private static function dashesValid(string $value): bool
    {
        if (1 !== preg_match('/^' . self::NUM . '(?:[\s,]+' . self::NUM . ')*$/D', $value)) {
            return false;
        }
        preg_match_all('/' . self::NUM . '/', $value, $matches);

        return array_all($matches[0], static fn(string $n): bool => 0.0 === (float) $n || (float) $n >= self::MIN_DASH);
    }

    private static function mm(float $value): string
    {
        return number_format($value, 3, '.', '') . 'mm';
    }

    private static function invalid(): PanelValidationException
    {
        return new PanelValidationException([new Violation('svg', 'pdf.svg_invalid', 'The schematic is not a valid SVG drawing.')]);
    }
}
