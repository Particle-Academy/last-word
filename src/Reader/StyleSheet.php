<?php

declare(strict_types=1);

namespace LastWord\Reader;

use DOMElement;

/**
 * `word/styles.xml` as the formatting a paragraph or a run ends up with: the
 * document defaults, then the table style, then the paragraph style with
 * everything it is based on, then the character style, then what the paragraph
 * or run says itself.
 *
 * Properties are flat maps, so a later layer is one overlay on an earlier one.
 * Lengths are twips and sizes half-points, as in the file; nothing here is a
 * model value yet. The same class reads the writer's own styles, which is how
 * the reader knows what need not be said ({@see DocxReader}).
 *
 * The part is untrusted: a style is resolved once and without recursion, and a
 * `basedOn` that comes back to itself ends where it does.
 */
final class StyleSheet
{
    /** What Word uses when neither the defaults nor a style say. */
    public const FONT = 'Times New Roman';

    public const SIZE = 20;

    /** Longest font name taken from a style: one name is repeated on every run it reaches. */
    private const MAX_FONT = 255;

    private const EDGES = ['top', 'left', 'bottom', 'right'];

    /** The parts of a table a style can set, by `w:tblStylePr` type. */
    private const PARTS = ['firstRow', 'lastRow', 'firstCol', 'lastCol', 'band1Vert', 'band2Vert', 'band1Horz', 'band2Horz', 'neCell', 'nwCell', 'seCell', 'swCell'];

    private const NO_TABLE = ['id' => 't0', 'p' => [], 'r' => [], 'shd' => null, 'regions' => [], 'borders' => [], 'margins' => [], 'lines' => false, 'band' => 1];

    /** Run properties a second style layer flips rather than sets (ECMA-376 17.7.3). */
    private const TOGGLES = ['b', 'i', 'strike', 'smallCaps', 'caps', 'vanish'];

    /** By id; `n` stands for a style in the keys of what is kept, as an id may be of any length. @var array<string, array{n: int, type: string, name: string, base: ?string, link: ?string, r: array<string, mixed>, p: array<string, mixed>, el: DOMElement}> */
    private array $styles = [];

    /** @var array<int, array{r: array<string, mixed>, p: array<string, mixed>}> resolved chains, by the style's `n` */
    private array $chains = [];

    /** Used while the styles are linked. @var array<array-key, string> */
    private array $ids = [];

    /** @var array<string, mixed> */
    private array $baseR = [];

    /** @var array<string, mixed> */
    private array $baseP = [];

    private ?string $defaultStyle = null;

    private ?string $defaultTable = null;

    /** @var array<int, array<string, mixed>> resolved table styles, by the style's `n` */
    private array $tables = [];

    /** @var array<string, array<string, mixed>> */
    private array $runs = [];

    /** @param  array{minor: ?string, major: ?string}  $theme  the theme's Latin faces */
    public function __construct(DOMElement $root, private readonly array $theme = ['minor' => null, 'major' => null])
    {
        $n = 0;
        foreach ($root->childNodes as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            if ($node->localName === 'docDefaults') {
                $this->baseR = $this->rPr(self::child(self::child($node, 'rPrDefault'), 'rPr'));
                $this->baseP = self::pPr(self::child(self::child($node, 'pPrDefault'), 'pPr'));
            } elseif ($node->localName === 'style' && ($id = self::attr($node, 'styleId')) !== null) {
                $type = self::attr($node, 'type') ?? 'paragraph';
                $this->styles[$id] = [
                    'n' => ++$n,
                    'type' => $type,
                    'name' => self::val($node, 'name') ?? '',
                    'base' => self::val($node, 'basedOn'),
                    'link' => self::val($node, 'link'),
                    'r' => $this->rPr(self::child($node, 'rPr')),
                    'p' => self::pPr(self::child($node, 'pPr')),
                    'el' => $node,
                ];
                if (self::on(self::attr($node, 'default') ?? '0')) {
                    if ($type === 'paragraph') {
                        $this->defaultStyle = $id;
                    } elseif ($type === 'table') {
                        $this->defaultTable = $id;
                    }
                }
            }
        }
        // The one string an id is known by, so that looking a linked style up costs no more when the id is long.
        foreach ($this->styles as $id => $style) {
            $this->ids[$id] = (string) $id;
        }
        foreach ($this->styles as $id => $style) {
            $this->styles[$id]['link'] = $style['link'] !== null ? ($this->ids[$style['link']] ?? null) : null;
        }
        $this->ids = [];
    }

    /** The paragraph style that applies: the one named when it is one, else the default (null: none). */
    public function paragraphStyle(?string $id): ?string
    {
        return $id !== null && ($this->styles[$id]['type'] ?? null) === 'paragraph' ? $id : $this->defaultStyle;
    }

    /** The style of a type with this name, whatever its id and its letters' case, else the one with this id; null for neither. */
    public function find(string $type, string $name, string $id): ?string
    {
        foreach ($this->styles as $key => $style) {
            if ($style['type'] === $type && strtolower($style['name']) === $name) {
                return (string) $key;
            }
        }

        return ($this->styles[$id]['type'] ?? null) === $type ? $id : null;
    }

    /** The heading level a style's name gives it ("heading 1", whatever its id), or null. */
    public function headingLevel(?string $id): ?int
    {
        return preg_match('/^heading ([1-9])$/Di', $this->styles[$id ?? '']['name'] ?? '', $m) === 1 ? (int) $m[1] : null;
    }

    /**
     * A paragraph's properties: `$numbering` is its list level's own, under what
     * the paragraph says and, when the list comes from the style, under that too.
     *
     * @param  array<string, mixed>  $table
     * @param  array<string, mixed>  $numbering
     * @param  array<string, mixed>  $direct
     * @return array<string, mixed>
     */
    public function paragraph(?string $id, array $table, array $direct, array $numbering = [], bool $fromStyle = false): array
    {
        $style = $this->chain($this->paragraphStyle($id), 'paragraph')['p'];

        return $fromStyle
            ? array_replace($this->baseP, $table, $numbering, $style, $direct)
            : array_replace($this->baseP, $table, $style, $numbering, $direct);
    }

    /**
     * A run's properties. `$key` names the table layer, for keeping the answer.
     *
     * @param  array<string, mixed>  $table
     * @param  array<string, mixed>  $direct
     * @return array<string, mixed>
     */
    public function run(?string $paragraph, ?string $character, array $table, string $key, array $direct): array
    {
        $paragraph = $this->paragraphStyle($paragraph);
        // A style named on a run that is a paragraph style stands for the character style linked to it.
        if ($character !== null && ($this->styles[$character]['type'] ?? null) === 'paragraph') {
            $character = $this->styles[$character]['link'];
        }
        if ($character !== null && ($this->styles[$character]['type'] ?? null) !== 'character') {
            $character = null;
        }
        $at = ($this->styles[$paragraph ?? '']['n'] ?? 0) . ' ' . ($this->styles[$character ?? '']['n'] ?? 0) . ' ' . $key;
        if (!isset($this->runs[$at])) {
            $layers = [$table, $this->chain($paragraph, 'paragraph')['r'], $this->chain($character, 'character')['r']];
            $out = array_replace($this->baseR, ...$layers);
            foreach (self::TOGGLES as $toggle) {
                $on = false;
                foreach ($layers as $layer) {
                    $on = $on !== ($layer[$toggle] ?? false);
                }
                $out[$toggle] = $on || ($this->baseR[$toggle] ?? false);
            }
            $this->runs[$at] = $out;
        }

        return array_replace($this->runs[$at], $direct);
    }

    /**
     * A table style's layers: `p`, `r`, `shd` for the whole table and under
     * `regions` for each part of it that has its own, `borders` and `margins` as
     * the elements that set them, and `lines` when a region draws borders. Each
     * style is resolved once, over the kept answer for the one it is based on.
     *
     * @return array{id: string, p: array<string, mixed>, r: array<string, mixed>, shd: ?string, regions: array<string, array{p: array<string, mixed>, r: array<string, mixed>, shd: ?string}>, borders: array<string, DOMElement>, margins: array<string, int>, lines: bool, band: int}
     */
    public function table(?string $id): array
    {
        $id = $id !== null && ($this->styles[$id]['type'] ?? null) === 'table' ? $id : ($this->defaultTable ?? '');
        $todo = [];
        $out = self::NO_TABLE;
        foreach ($this->ancestry($id, 'table', $this->tables) as $style) {
            $known = $this->tables[$this->styles[$style]['n']] ?? null;
            if ($known !== null) {
                $out = $known;

                break;
            }
            $todo[] = $style;
        }
        foreach (array_reverse($todo) as $style) {
            $out = $this->tableOver($out, $this->styles[$style]);
            $this->tables[$this->styles[$style]['n']] = $out;
        }

        return $out;
    }

    /**
     * One table style over what it is based on. Only the parts and edges Word
     * has are kept, so an answer is no larger for what is under it.
     *
     * @param  array<string, mixed>  $out
     * @param  array<string, mixed>  $style
     * @return array<string, mixed>
     */
    private function tableOver(array $out, array $style): array
    {
        $el = $style['el'];
        $out['id'] = 't' . $style['n'];
        $out['p'] = array_replace($out['p'], $style['p']);
        $out['r'] = array_replace($out['r'], $style['r']);
        $out['shd'] = self::fill(self::child($el, 'tcPr')) ?? $out['shd'];
        $tblPr = self::child($el, 'tblPr');
        foreach (self::child($tblPr, 'tblBorders')?->childNodes ?? [] as $edge) {
            if ($edge instanceof DOMElement) {
                $side = ['start' => 'left', 'end' => 'right'][$edge->localName] ?? $edge->localName;
                if (in_array($side, [...self::EDGES, 'insideH', 'insideV'], true)) {
                    $out['borders'][$side] = $edge;
                }
            }
        }
        $out['margins'] = array_replace($out['margins'], self::margins(self::child($tblPr, 'tblCellMar')));
        $band = self::number(self::val($tblPr, 'tblStyleRowBandSize'));
        $out['band'] = $band !== null ? max(1, $band) : $out['band'];
        foreach ($el->childNodes as $node) {
            if (!$node instanceof DOMElement || $node->localName !== 'tblStylePr' || ($type = self::attr($node, 'type')) === null) {
                continue;
            }
            $tcPr = self::child($node, 'tcPr');
            $out['lines'] = $out['lines'] || self::child($tcPr, 'tcBorders') !== null;
            if (in_array($type, self::PARTS, true)) {
                $was = $out['regions'][$type] ?? ['p' => [], 'r' => [], 'shd' => null];
                $out['regions'][$type] = [
                    'p' => array_replace($was['p'], self::pPr(self::child($node, 'pPr'))),
                    'r' => array_replace($was['r'], $this->rPr(self::child($node, 'rPr'))),
                    'shd' => self::fill($tcPr) ?? $was['shd'],
                ];
            }
        }

        return $out;
    }

    /**
     * Cell margins in twips by side.
     *
     * @return array<string, int>
     */
    public static function margins(?DOMElement $el): array
    {
        $out = [];
        foreach (['top' => 'top', 'left' => 'left', 'start' => 'left', 'bottom' => 'bottom', 'end' => 'right', 'right' => 'right'] as $name => $side) {
            $w = self::number(self::attr(self::child($el, $name), 'w'));
            if ($w !== null) {
                $out[$side] = $w;
            }
        }

        return $out;
    }

    /**
     * A `w:rPr` as a flat map.
     *
     * @return array<string, mixed>
     */
    public function rPr(?DOMElement $rPr): array
    {
        $out = [];
        foreach ($rPr?->childNodes ?? [] as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $val = self::attr($node, 'val');
            switch ($node->localName) {
                case 'b': case 'i': case 'strike': case 'smallCaps': case 'caps': case 'vanish': case 'dstrike':
                    $out[$node->localName] = self::on($val);

                    break;
                case 'outline': case 'shadow': case 'emboss': case 'imprint':
                    $out['effect'] = self::on($val);

                    break;
                case 'u':
                    $out['u'] = $val === '0' ? 'none' : ($val ?? 'single');

                    break;
                case 'color':
                    $out['color'] = self::hex($val);

                    break;
                case 'highlight':
                    $out['hl'] = DocxReader::highlightHex($val);

                    break;
                case 'shd':
                    $out['shd'] = self::hex(self::attr($node, 'fill'));

                    break;
                case 'sz':
                    $n = self::number($val);
                    if ($n !== null && $n > 0) {
                        $out['sz'] = $n;
                    }

                    break;
                case 'spacing': case 'position': case 'w':
                    $n = self::number($val);
                    if ($n !== null) {
                        $out[$node->localName] = $n;
                    }

                    break;
                case 'vertAlign':
                    $out['vertAlign'] = $val ?? 'baseline';

                    break;
                case 'rFonts':
                    $theme = self::attr($node, 'asciiTheme');
                    $face = $theme !== null ? $this->theme[str_starts_with($theme, 'major') ? 'major' : 'minor'] : null;
                    $face ??= self::attr($node, 'ascii');
                    if ($face !== null && $face !== '' && strlen($face) <= 4 * self::MAX_FONT && mb_strlen($face, 'UTF-8') <= self::MAX_FONT) {
                        $out['font'] = $face;
                    }

                    break;
                default:
                    break;
            }
        }

        return $out;
    }

    /**
     * A `w:pPr` as a flat map; a border edge stays the element that draws it.
     *
     * @return array<string, mixed>
     */
    public static function pPr(?DOMElement $pPr): array
    {
        $out = [];
        foreach ($pPr?->childNodes ?? [] as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            switch ($node->localName) {
                case 'spacing':
                    foreach (['before', 'after', 'line'] as $key) {
                        $n = self::number(self::attr($node, $key));
                        if ($n !== null) {
                            $out[$key] = $n;
                            if ($key === 'line') {
                                $out['lineRule'] = 'auto';
                            } else {
                                $out[$key . 'Auto'] = false;
                            }
                        }
                    }
                    $out = array_replace($out, array_filter(['lineRule' => self::attr($node, 'lineRule')]));
                    foreach (['before', 'after'] as $key) {
                        $auto = self::attr($node, $key . 'Autospacing');
                        if ($auto !== null) {
                            $out[$key . 'Auto'] = self::on($auto);
                        }
                    }

                    break;
                case 'ind':
                    foreach (['left' => 'left', 'start' => 'left', 'right' => 'right', 'end' => 'right', 'firstLine' => 'first', 'hanging' => 'first'] as $name => $key) {
                        $n = self::number(self::attr($node, $name));
                        if ($n !== null) {
                            $out[$key] = $name === 'hanging' ? -$n : $n;
                        }
                    }

                    break;
                case 'keepNext': case 'contextualSpacing': case 'pageBreakBefore':
                    $out[$node->localName] = self::on(self::attr($node, 'val'));

                    break;
                case 'shd':
                    $out['shd'] = self::hex(self::attr($node, 'fill'));

                    break;
                case 'jc':
                    $out['jc'] = self::attr($node, 'val') ?? '';

                    break;
                case 'outlineLvl':
                    $n = self::number(self::attr($node, 'val'));
                    if ($n !== null) {
                        $out['outline'] = max(0, min(9, $n));
                    }

                    break;
                case 'numPr':
                    foreach (['numId', 'ilvl'] as $key) {
                        $n = self::number(self::val($node, $key));
                        if ($n !== null) {
                            $out[$key] = $n;
                        }
                    }

                    break;
                case 'tabs':
                    $out['tabs'] = true;

                    break;
                case 'pBdr':
                    foreach (self::EDGES as $edge) {
                        $el = self::child($node, $edge);
                        if ($el !== null) {
                            $out['edge.' . $edge] = $el;
                        }
                    }

                    break;
                default:
                    break;
            }
        }

        return $out;
    }

    /** A `w:val` or fill as RRGGBB; '' for none, `auto` and anything else. */
    private static function hex(?string $value): string
    {
        return $value !== null && preg_match('/^[0-9A-Fa-f]{6}$/D', $value) === 1 ? strtoupper($value) : '';
    }

    /** A container's shading; null when it has none, '' when it is clear. */
    private static function fill(?DOMElement $el): ?string
    {
        $shd = self::child($el, 'shd');

        return $shd !== null ? self::hex(self::attr($shd, 'fill')) : null;
    }

    /** A style's own chain, flattened: its ancestors under it. */
    private function chain(?string $id, string $type): array
    {
        if ($id === null) {
            return ['r' => [], 'p' => []];
        }
        $todo = [];
        $out = ['r' => [], 'p' => []];
        foreach ($this->ancestry($id, $type, $this->chains) as $style) {
            $n = $this->styles[$style]['n'];
            if (isset($this->chains[$n])) {
                $out = $this->chains[$n];

                break;
            }
            $todo[] = $style;
        }
        foreach (array_reverse($todo) as $style) {
            $out = [
                'r' => array_replace($out['r'], $this->styles[$style]['r']),
                'p' => array_replace($out['p'], $this->styles[$style]['p']),
            ];
            $this->chains[$this->styles[$style]['n']] = $out;
        }

        return $out;
    }

    /**
     * A style and what it is based on, nearest first, up to one already resolved,
     * one of another kind, one that is missing or one already met.
     *
     * @param  array<int, mixed>  $known
     * @return list<string>
     */
    private function ancestry(string $id, string $type, array $known = []): array
    {
        $out = [];
        $met = [];
        while ($id !== null && !isset($met[$id]) && ($this->styles[$id]['type'] ?? null) === $type) {
            $met[$id] = true;
            $out[] = (string) $id;
            if (isset($known[$this->styles[$id]['n']])) {
                break;
            }
            $id = $this->styles[$id]['base'];
        }

        return $out;
    }

    private static function child(?DOMElement $parent, string $name): ?DOMElement
    {
        foreach ($parent?->childNodes ?? [] as $node) {
            if ($node instanceof DOMElement && $node->localName === $name) {
                return $node;
            }
        }

        return null;
    }

    private static function attr(?DOMElement $el, string $name): ?string
    {
        foreach ($el?->attributes ?? [] as $attr) {
            if ($attr->localName === $name) {
                return $attr->value;
            }
        }

        return null;
    }

    /** The `w:val` of a named child. */
    private static function val(?DOMElement $parent, string $name): ?string
    {
        return self::attr(self::child($parent, $name), 'val');
    }

    private static function on(?string $val): bool
    {
        return $val === null || !in_array(strtolower($val), ['0', 'false', 'none', 'off'], true);
    }

    /** An attribute as a whole number, held to a range no document comes near the end of; null when it is not one. */
    public static function number(?string $value): ?int
    {
        if (!is_numeric($value) || !is_finite((float) $value)) {
            return null;
        }

        return (int) floor(max(-1e7, min(1e7, (float) $value)) + 0.5);
    }
}
