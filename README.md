# LastWord

## Archive read settings

Small ZIP64 archives from streaming writers are supported. The same configurable
archive limits apply to their actual sizes; inconsistent metadata is refused.

`read()` and its bytes alias pass these existing archive budgets to the DOCX
and ODT readers. Defaults and document results are unchanged. Pass the settings
as read options (Python: keyword arguments):

| Setting | Default | What it limits |
| --- | ---: | --- |
| `maxArchiveBytes` | 67,108,864 | Input archive bytes; also local path bytes where supported. |
| `maxEntries` | 16,384 | ZIP members. |
| `maxPartBytes` | 67,108,864 | Uncompressed bytes in one member. |
| `maxExpandedBytes` | 268,435,456 | Uncompressed bytes across all members. |
| `maxCompressionRatio` | 1,000 | Uncompressed/compressed ratio of one member. |

All are positive integers. A refusal names the camelCase setting in `limit`,
its configured value in `max`, and the required value in `actual`. Increase
that setting only for a trusted file after measuring the app's memory budget.
Where the API accepts a local filename, `maxArchiveBytes` bounds the file before
it is loaded; raising it for a tiny file does not allocate that ceiling.

The Markdown reader keeps the format's existing ceiling of 120 nested quotes.
That follows the writable document format, rather than an app resource setting.


[![Fancified](art/fancified.svg)](https://particle.academy)

PHP package for reading and writing word-processing documents (`.docx`)
from a JSON-friendly document model, with markdown bridges. Framework-
agnostic, zero runtime dependencies (just `ext-zip` + `ext-dom`). Designed
so WYSIWYG editors — react-fancy's `Editor` in particular — round-trip
real Word files without a converter sandwich (mammoth → turndown → docx):
one model, one engine, both directions.

Mirror package: [`@particle-academy/last-word`](https://github.com/Particle-Academy/last-word-js)
(Node/TS) implements the exact same JSON model and Agent API, so a doc
emitted by an agent works verbatim on either backend.

<!-- fancy-agents-note:start -->
> **For agents.** This package is listed on the Fancy MCP catalog server at
> `https://ui.particle.academy/mcp` (streamable HTTP, no API key; MCP id `fancy-ui`),
> with install commands and docs, alongside the rest of the kit. How an agent
> installs and uses this package is in [AGENTS.md](https://github.com/Particle-Academy/last-word/blob/main/AGENTS.md).
<!-- fancy-agents-note:end -->

## Source selection belongs to the host

For PHP's `read`, `fromBytes`, template conversion/styling and exchange, the app must pin `{"source":"bytes"}`
when it passes user-supplied contents. A trusted local file may use
`{"source":"path"}`; a missing explicit path is an error. Omission keeps legacy
local guessing, but never selects a `scheme://` URL as a path. An upload or the
model must never choose this setting. APIs that distinguish bytes from a path
by their input type already avoid this guessing: pass bytes for contents.

## Why

DOCX, ODT and template archives enforce limits of 64 MiB input/part, 256 MiB
expanded data, 16,384 members, 1000:1 expansion, 256 attributes on one XML
element and 250 million namespace lookups (the namespace declarations in scope,
added up over the elements and attributes of a file; files from Office and
LibreOffice take a few for each byte of XML at most). Corrupt, duplicate, unsafe
or unsupported entries raise `LastWord\Exceptions\ArchiveRefused` with a constant
`reason`. The options `maxAttributes` and `maxNamespaceLookups` raise the last two
for a file you trust: `Agent::read($file, ['maxAttributes' => 1000])`; `toBytes()`,
`write()`, `layout()` and `convertTemplate()` take them too. `catalog()`, `extract()`
and `export()` do not: read the file first and pass on the document,
`Agent::catalog(Agent::read($file, ['maxAttributes' => 1000]))`. In place of the
command `template:convert`, call `convertTemplate()`. Templates wrap the refusal in
`TemplateException` (`getPrevious()` retains the cause). Local document/template file input is bounded to 64 MiB too. Archive
checks do not promise support for every document XML construct.

### XML and model budgets

Before constructing an XML tree, reads and template operations count the unique
parts they read. All four limits are configurable positive integers:

| Option | Default | What counts |
| --- | ---: | --- |
| `maxModelElements` | 400,000 | Model-bearing paragraphs, runs and cells outside style metadata (`p`, `r`, `tc`; also `h`, `span`, `table-cell`, `a` in ODT `content.xml`). This is an input count, not an exact returned-object count. |
| `maxStructureElements` | 2,000,000 | All XML elements outside style metadata, including the model-bearing elements above. |
| `maxStyles` | 100,000 | All elements in styles, numbering, font tables and themes, and in inline styles/automatic-styles scopes; not just style definitions. |
| `maxTotalAttributes` | 2,500,000 | All attributes, including namespace declarations, in every part read. |

These budgets overlap: a paragraph counts toward both the model-bearing and
structure budgets. Cached parts count once; each archive starts new counts.
Malformed markup is counted conservatively. The existing archive byte, per-tag,
namespace, depth and repeated-output limits remain separate.

Exceeding one raises `ArchiveRefused` with reason `archive_limit`; `limit`,
`max` and `actual` identify the budget (the limit names are camelCase in all
runtimes). Pass options to `read()`, `fromBytes()`, `toBytes()`, `write()`
or `convertTemplate()` (also `layout()`).

### Repeated content

The existing repeated-byte budget defaults to 20,000,000 bytes across one read
(`maxRepeatedBytes` in PHP/Node, `max_repeated_bytes` in Python). Stored first
uses are free; only additional uses count. For DOCX, repeated model content is
counted as compact JSON without image data, and derived chart text beyond that
series' stored text shares the budget. Content past it is left out and counted
in `unrepresented`, as before.

For ODT, extra row/cell copies count as compact JSON and additional explicit
spaces count as UTF-8 bytes. For legacy DOC, repeated readable source bytes and
the shells of additional records share the budget. Exceeding it refuses the
file with `ArchiveRefused`, reason `archive_limit`, limit `maxRepeatedBytes`.
Existing cell, per-repeat and depth bounds still apply. Metadata caches and
budgets reset for each read. This bounds repeated work rather than promising a
universal memory or time ceiling; the XML budgets above remain independent.

Lower **all four options** above for a server with less memory. Read large
documents in a background job with an app-owned time and memory limit. Raise a
named limit only for a document you trust and after measuring it. These counts
are not a universal memory or time guarantee: strings, images, runtime and
model shape still matter.

A fresh 8.4.29 process on Windows reading a 6,200,374-byte
DOCX near all four defaults measured **1,313,800,192 bytes private peak** and
**1,282,138,112 bytes working-set peak** (decimal GB: 1.314 /
1.282), in 25.249 seconds. This is one
stress measurement, not a bound for every accepted file. A large document
can still need substantially more RAM than its compressed size.


Sister project to [`holy-sheet`](https://github.com/Particle-Academy/holy-sheet)
(XLSX) and [`dark-slide`](https://github.com/Particle-Academy/dark-slide)
(PPTX). The three share an "agent emits JSON, PHP writes a real Office
document" pattern:

| Document type | Node mirror | PHP package |
|---|---|---|
| Spreadsheets | holy-sheet-js | holy-sheet |
| Presentations | dark-slide-js | dark-slide |
| Documents | last-word-js | **last-word** |

## Quickstart

```php
use LastWord\Agent;

$doc = [
    'title' => 'Quarterly Notes',
    'blocks' => [
        ['type' => 'heading', 'level' => 1, 'runs' => [['text' => 'Summary']]],
        ['type' => 'paragraph', 'runs' => [
            ['text' => 'Revenue was '],
            ['text' => 'up 12%', 'bold' => true],
            ['text' => ' — details in the '],
            ['text' => 'appendix', 'link' => 'https://example.com/appendix'],
            ['text' => '.'],
        ]],
        ['type' => 'list', 'items' => [
            ['runs' => [['text' => 'Ship the docx engine']], 'children' => [
                ['runs' => [['text' => 'Reader + writer']]],
            ]],
            ['runs' => [['text' => 'Wire the Editor bridge']]],
        ]],
    ],
];

// Validate before writing — catches malformed agent output
$errors = Agent::validate($doc);   // [] when valid: [{path, message}, …] otherwise

// Write to disk (synchronous)
$result = Agent::write($doc, storage_path('app/notes.docx'));
// ['path' => …, 'bytes' => 4151, 'blocks' => 3]

// Or keep it in memory
$bytes = Agent::toBytes($doc);

// And read any .docx back into the same model — including Word-authored files
$model = Agent::read($bytes, ['source' => 'bytes']);
// An authorized local file: Agent::read($path, ['source' => 'path'])
```

## The Editor round-trip

The whole point: an agent (or a human in a WYSIWYG editor) works in
markdown or the JSON model, and `.docx` is just a serialization at the
edges.

```php
use LastWord\Agent;

// Inbound: a Word file arrives → markdown for the Editor
$doc = Agent::read($uploadedBytes, ['source' => 'bytes']);
$markdown = Agent::toMarkdown($doc);

// … the Editor (or an agent) edits the markdown …

// Outbound: markdown → model → a real .docx
$doc = Agent::fromMarkdown($markdown);
$bytes = Agent::toBytes($doc);
```

The bridge is hand-rolled GFM (no external markdown dependency): headings,
`**bold**` / `*italic*` / `~~strike~~` / `` `code` ``, links, ordered +
unordered nested lists, tables, fenced code blocks, blockquotes,
`![alt](src)` images, `---` rules — plus an `<!-- pagebreak -->` comment
convention so page breaks survive the trip. Underline / colors / alignment
have no markdown slot and drop on that path (they round-trip fine through
`.docx` itself).

## Document model

A `Doc` is a title plus a flat list of blocks; camelCase keys, plain
associative arrays, identical in the Node mirror:

```jsonc
{ "title": "Optional title", "blocks": [ /* Block[] */ ] }
```

Runs (inline text spans) carry the formatting:

```jsonc
{ "text": "Hello", "bold": true, "italic": true, "underline": true,
  "strike": true, "code": true, "link": "https://…",
  "color": "#RRGGBB", "highlight": "#RRGGBB" }

// A footnote: the mark, with the note's own blocks (see Footnotes below).
{ "text": "", "footnote": { "blocks": [ /* Block[] */ ] } }
```

Blocks, discriminated by `type`:

| Type | Shape |
|---|---|
| `heading` | `{ level: 1-6, runs }` |
| `paragraph` | `{ runs, align?: "left"\|"center"\|"right"\|"justify" }` |
| `list` | `{ ordered?, items: [{ runs, children? }] }` — nesting to 6 levels |
| `table` | `{ rows: [{ header?, cells: [{ blocks }] }] }` |
| `code` | `{ language?, text }` — multiline, monospace, shaded |
| `quote` | `{ blocks }` |
| `image` | `{ src: "data:image/png;base64,…", widthPx?, heightPx?, alt? }` |
| `chart` | `{ option: <ECharts option>, widthPx?, heightPx?, width? (% of column), numberFormat?, alt? }` — a native, editable Word chart (bar / column / line / pie) with an embedded workbook; `option` is the same field dark-slide's chart takes |
| `pageBreak` | `{ page? }` — with `page`, the page changes from here on (see [Mixed pages](#mixed-pages)) |
| `hr` | `{ }` |

Image dimensions are optional — the writer sniffs intrinsic size straight
from the PNG IHDR / JPEG SOF bytes and caps at 6.5in page width keeping
aspect.

### Footnotes

A footnote is a run with `text: ""` and a `footnote`, placed where the
reference mark goes:

```jsonc
{ "type": "paragraph", "runs": [
  { "text": "Revenue grew 18%" },
  { "text": "", "footnote": { "blocks": [
    { "type": "paragraph", "runs": [{ "text": "Audited figures, FY2026." }] }
  ] } },
  { "text": " on the prior year." }
] }
```

The model carries no number: Word numbers the marks 1, 2, 3 in document order
and sets each footnote at the foot of the page its mark is on, under a short
rule and above the footer. A footnote's `blocks` are the body's vocabulary less
`chart` and `pageBreak` (at any depth); a footnote may sit in a heading, a
paragraph, a list item, a table cell or a quote, but not inside another
footnote and not in a header or footer (validation refuses both;
`validateAndRepair` drops them with a note, and moves text typed on the mark
into a run of its own before it).

The writer emits `word/footnotes.xml` with the separator (`w:id` -1) and
continuation separator (0) Word requires, `w:footnotePr` in settings, the
`FootnoteText` / `FootnoteReference` styles, and the footnotes part's own
relationships for its links and images. A document without a footnote is
byte-identical to before. `read()` returns the same run for a `.docx`
footnote from any producer; the `.doc`, `.odt` and `.rtf` readers still skip
footnotes. Markdown, HTML, plain-text and portable export do not carry them
yet: the mark vanishes there and the footnote's text is not exported.

### Page geometry

`page.margins` takes `top`, `right`, `bottom`, `left` and the header and
footer **distances**, `header` / `footer`: points from the top edge of the page
to the header and from the bottom edge to the footer (Word's `w:pgMar`
`header` / `footer`). Defaults: 72 a side, 36 a distance.

`read()` returns only the values that differ from those defaults, and no `page`
at all when nothing does, so an absent margin means the default, not "none". A
viewer gets all six numbers from `Schema::pageMargins($doc)`. Where Word puts
things: the header at `header` from the top, the body from `top`, the footer's
last line at `footer` from the bottom, footnotes at the foot of the body (above
`bottom`); Word pushes the body down when a header is taller than `top - header`
leaves room for, and up when a footer is.

`page` takes `size`, `orientation`, `margins`, `header`, `footer`, and the
same page decoration fine-print draws: `background` (`#RRGGBB`) and `border`
(`{style, width, color, inset}`: a frame `inset` points from the page edge,
`width` across, single by default; a double is two rules of a third each).
They are written as Word's `w:background` and `w:pgBorders`. The field set is
pinned against fine-print's by fancy-conformance `doc-model/shared`.

### Headers and footers: a band, or blocks

`page.header` / `page.footer` is one of two forms, never both at once:

```jsonc
// A band: one line, three slots, 9pt grey unless size / color say otherwise.
{ "footer": { "left": "Q3 Board Memo", "right": "Page {page} of {pages}" } }

// Blocks: the body's own block vocabulary, for what one line cannot hold.
{ "header": { "blocks": [
  { "type": "image", "src": "data:image/png;base64,…", "widthPx": 144, "heightPx": 48 },
  { "type": "paragraph", "align": "right", "runs": [{ "text": "Acme Ltd", "size": 9 }] },
  { "type": "paragraph", "align": "right", "runs": [{ "text": "1 Example Street", "size": 9 }] }
] } }
```

A blocks header takes every block type except `chart` and `pageBreak`, at any
depth (a table cell in a header cannot hold one either), and not `portable`. In
run text `{page}` and `{pages}` are live page fields, as in a band; in the body
they stay literal. An empty `blocks` list asks for nothing, like an empty band.

**Reading.** `read()` returns the band form for a header or footer that is one
paragraph of text and nothing else, exactly as it always has. A header that
held a picture, several paragraphs, a table or a content control (Word's own
page-number footer is one) comes back as blocks: the logo as an image block with
a `data:` URL, the same as a body image; PAGE and NUMPAGES fields as `{page}` /
`{pages}`; and a picture that sits before a paragraph's text in front of that
paragraph. `unrepresented` then lists only what blocks cannot hold either:
VML pictures, embedded objects, GIF / EMF and other formats outside the image
block, linked or oversized images, text boxes (`image`), and charts (`chart`).
Blocks this package writes are wrapped in a `lastword:band` content control, so
a one-paragraph blocks band reads back as blocks rather than as a band.

**Writing.** A blocks band goes through the body's block renderer into
`header1.xml` / `footer1.xml` with its **own** relationships file, so its image
and link relationship ids are scoped to that part. Images share the document's
`media/image{n}` numbering and drawing ids, so nothing collides with the body,
the other band, or a letterhead carried by `templateParts` (`template{n}`
media, drawing ids below ours). The document's own header still replaces the
template's.

**Hardening** is the letterhead's. A header or footer image, whether an agent
wrote it or `read()` took it from an upload, must be PNG or JPEG by its leading
bytes as well as its type, at most 16 MiB, and at most 32 MiB across the header
and footer. A `src` that is not a `data:` URL fails validation, and if it
reaches the writer anyway it is written as its alt text: nothing is fetched. On
read, a linked (external) picture, a header part over 2 MiB or one declaring a
DOCTYPE is never read as blocks (the part falls back to the band reading and
the report).

### Named images: the host's logo, placed by name

The host registers images by name; the model places them by name, in the body,
a footnote or a header or footer, and never carries the bytes or invents one:

```php
$images = [
    'logo' => ['data' => file_get_contents('logo.png'), 'widthPx' => 150, 'heightPx' => 50, 'alt' => 'Acme Ltd'],
    'seal' => 'data:image/jpeg;base64,...',
];

Agent::guide(['images' => $images]);      // the guide, plus a section listing image:logo and image:seal
Agent::jsonSchema(['images' => $images]); // the image src takes exactly those names, or a data URL
Agent::toBytes([
    'page' => ['header' => ['blocks' => [['type' => 'image', 'src' => 'image:logo']]]],
    'blocks' => $blocks,
], ['images' => $images]);
```

Each image is PNG or JPEG bytes, a data URL, or `{data, widthPx?, heightPx?,
alt?}`, checked as it is registered against `imageLimits` (`maxBytes` 5 MiB,
`maxWidthPx` and `maxHeightPx` 4096, `maxImages` 32 by default, each a host
setting); a refused one throws `ImageRefused` with a stable `reason`. A block's
own `widthPx` / `heightPx` / `alt` win over the registered ones. An `image:`
name nobody registered is a validation error with `code: "image_unknown"`, from
`validate()`, `validateAndRepair()` and `toBytes()` alike. A named image writes
exactly what the same image as a data URL writes, and the Node package does the
same thing byte for byte. Without `images`, the guide and the schema are exactly
what they were.

### First page and even pages (0.16.0)

`page.firstHeader` / `page.firstFooter` replace `header` / `footer` on the first
page only (Word's "Different first page"); `page.evenHeader` / `page.evenFooter`
replace them on even pages (Word's "Different odd and even pages"). Each takes
either form above. Nothing existing changes: `page.header` is still every page,
and with a `firstHeader` it is every page but the first.

```jsonc
{ "page": {
    "firstHeader": { "blocks": [ { "type": "image", "src": "data:image/png;base64,...", "widthPx": 140 },
                                 { "type": "paragraph", "runs": [ { "text": "1 Example Street" } ] } ] },
    "header": { "left": "Acme | Proposal 42", "right": "Page {page} of {pages}" },
    "footer": { "center": "Confidential" } } }      // on page one too: no firstFooter
```

- A kind with a default band and no variant shows its default on those pages
  too, so adding a `firstHeader` never removes the footer from page one.
- `{"blocks": []}` as a variant blanks that page (an empty part) when the kind
  has a default band; with no default band it asks for nothing.
- Parts are numbered by slot: `header1.xml` default, `header2.xml` first,
  `header3.xml` even (and the same for footers).
- **Why siblings and not `header.first`:** the variants are the same two shapes
  `header` already takes, so nesting them would make every band shape recursive
  and break `additionalProperties: false` on both; Word models them as three
  peer references (`default`, `first`, `even`), and a viewer resolves "the band
  for page n" with one lookup. No existing document changes shape.

`read()` returns the variants a document has in force: `firstHeader` only while
`w:titlePg` is on, `evenHeader` only while `w:evenAndOddHeaders` is, never a
variant that names the same part as the default, and `{"blocks": []}` for a page
that shows no header while the default does. Footnotes stay refused in every
band.

### Fields in header and footer text (0.16.0)

| token | Word field | cached result written |
|---|---|---|
| `{page}` / `{pages}` | `PAGE` / `NUMPAGES` | `1` |
| `{section}` / `{sectionpages}` | `SECTION` / `SECTIONPAGES` | the section's number / `1` |
| `{author}` | `AUTHOR` | `meta.author`, or nothing |
| `{title}` | `TITLE` | the document `title`, or nothing |
| `{filename}` | `FILENAME` | nothing |
| `{date}` / `{time}` | `DATE` / `TIME` | nothing |
| `{date:FORMAT}` / `{time:FORMAT}` | `DATE \@ "FORMAT"` / `TIME \@ "FORMAT"` | nothing |

`FORMAT` is a Word date-time picture (`yyyy-MM-dd`, `d MMMM yyyy`, `HH:mm`): one
or more characters, none of `{`, `}`, `"` or a backslash. Without one, the date
and time show in the reader's locale. Names are lower-case and exact; anything
else in braces (`{Date}`, `{foo}`, `{date:}`, `{page:x}`) stays literal text, and
in the body every token is literal text.

Each is a live complex field in the band's formatting, the same mechanism
`{page}` already used. The **cached result** is what a viewer, and Word until
its fields update, shows: it is the value when the writer knows it and nothing
when it does not, because writing the clock would make the same document write
different bytes. LibreOffice computes all of them on load (checked: the date,
the time, the author, the title, the file name, page and section numbers).
`read()` maps any producer's field back to its token by its first word; a
`\@` picture the grammar can hold is kept and every other switch is dropped.

### Document properties: `meta`

`meta.author` is Word's Author property (`docProps/core.xml` `dc:creator`) and
what `{author}` shows. The title is the existing top-level `title` (`dc:title`),
deliberately not `meta.title`: one slot, so the two can never disagree.
`validateAndRepair` moves a `meta.title` to `title`.

## Exchange: portable content and exports

last-word reads and writes **portable content** (`fancyContent: 1`), the
plain-JSON format the document packages use to move content between each
other (normative text: fancy-conformance `suites/exchange/SPEC.md`):

```php
$cat = Agent::catalog($docx);                       // headings + tables, each with its selector
$x   = Agent::extract($docx, ['underHeading' => 'Results', 'nth' => 0]);
// {ok: true, content: {fancyContent: 1, ...}, report}  or  {ok: false, refused: {reason}}

$doc['blocks'][] = ['type' => 'portable', 'content' => $sheetRange];  // e.g. from holy-sheet extract()
Agent::toBytes(Agent::validateAndRepair($doc)['schema']);
```

- **Selectors:** `{table: n}`, `{underHeading, nth}`, `{blocks: [a, b]}`;
  0-based, inclusive. `null` is the whole document.
- **Guarded:** invisible, bidi-control and Unicode tag characters are stripped
  and counted; links outside http, https and mailto are removed (text kept).
  The report locates every loss by JSON Pointer and never carries document text.
- **`fromPortable($content)`** and the inline `{"type": "portable"}` block
  (expanded by `validateAndRepair` and the write path; invalid content is
  refused, never repaired).
- **`toMarkdownWithReport($doc)`**: the markdown bridge plus what it lost.

**Exports are off by default.** The host enables targets with an
`ExportPolicy`; nothing an agent passes can enable one:

```php
use LastWord\Exchange\ExportPolicy;

$policy = new ExportPolicy(['allow' => ['markdown', 'html']]);
Agent::export($bytes, 'html', ['selector' => ['table' => 0]], $policy);
// {ok: true, target, mime, text|bytes, report}  or  {ok: false, refused: {reason, target, message, ...}}
Agent::exportToolDefinition($policy);   // the tool an agent sees: only enabled targets
```

Targets: `markdown`, `text`, `html` (escaped, no scripts, links only
http/https/mailto, images as data URIs), `docx` (from .doc, .odt, .rtf).
`pdf` answers `export_unavailable` until the fine-print bridge ships.

## Page count

`Agent::layout()` lays a document out the way the
[`@particle-academy/last-word-ui`](https://www.npmjs.com/package/@particle-academy/last-word-ui)
viewer does, without a browser. That viewer draws Calibri and
unspecified text in a bundled Carlito (metric-compatible with Calibri), so its
pages are the same on every machine, and this matches them: on the shared
fixtures, the page count, every page start and every measured line agree
exactly.

A document's `styles` are measured as the viewer draws them. That needs a viewer newer than 0.9.0: 0.9.0
and older draw their own sizes and spacing and ignore `styles`, so their page count can differ.

```php
$l = Agent::layout($doc);                       // or Agent::layout($doc, $writeOptions)
// MOIC's letterhead memo (tests/fixtures/layout/viewer-agreement.json, "memo-letterhead"):
$l['pages'];                                    // 2
$l['pageStarts'];                               // [0, 9]: block 9 (the table) starts page 2
$l['pageList'][1];                              // ['page' => 2, 'blocks' => [9, ..., 20], 'continued' => true,
                                                //  'footnotes' => [], 'used' => 588.9, 'capacity' => 648, 'fill' => 0.909]
                                                // continued: the table split, its header row repeated
$l['approximate'];                              // [] = exact; else e.g. ['font:Garamond', 'code']
```

Pass the options you write with: with a `template`, the document is laid out
as it reads back (a first-page letterhead from `templateFirstPageOnly` takes
its real height on page 1). Text in another font, code and band date fields
are estimates, and `approximate` says so. PHP-first: the Node and Python
packages do not have it yet.

## API

Everything is on one static façade, `LastWord\Agent`, mirrored exactly in the
Node package: validate (with heuristic repair), write and read, the markdown
bridge, a JSON Schema for LLM tool registration, diffs, portable content and
host-gated exports. The full method table is in [AGENTS.md](./AGENTS.md).

## Rendering onto a house template

Every document used to come out in the built-in look, so an automation that
produced a structurally correct `.docx` still needed a human to re-apply the
house style. Pass a `.dotx` (or `.docx`) and it renders onto that template's
typography instead:

```php
Agent::toBytes($doc, ['template' => $dotxBytesOrPath]);
Agent::write($doc, $path, ['template' => '/templates/house.dotx']);
```

It **binds by style name**, with nothing to configure. The document model already
uses Word's own style ids, so a template that defines `Normal`, `Title`,
`Heading1..n`, `Quote`, `ListParagraph` and `Hyperlink` binds on its own. The
template's `word/styles.xml` and `word/theme/theme1.xml` are carried through
verbatim; definitions it does not have (`CodeBlock` and `InlineCode`, or heading
levels it omits) are supplied from the built-in set.

The theme travels **with** the styles deliberately. A style that names a theme
colour or font resolves against whatever theme is in the package, so taking
styles alone would give you the template's structure in the default's colours — a
wrong answer that looks deliberate.

**What the template does NOT bring:**

| | |
|---|---|
| its body | a letterhead often arrives as a `.docx` with a sample letter in it; none of its text or images is taken |
| `word/numbering.xml` | your lists reference numbering ids defined by this package; a template's would repoint them |
| `word/settings.xml` | mostly `w:rsid` revision history, which would make output depend on a template's editing past (only `w:evenAndOddHeaders` is carried, when a carried even-page header needs it) |

So list markers are still ours; the typography, colours and theme are the
template's. The page setup is ours too, unless you ask for the letterhead.

### Keeping a letterhead: `templateParts`

A customer's letterhead — a logo and address in the page header, a footer line,
its own page size and margins — is the template's **section**. Name the parts to
take:

```php
Agent::toBytes($doc, [
    'template' => $letterheadDocxOrDotx,
    'templateParts' => ['styles', 'headers', 'footers', 'page'],
]);
```

| part | takes |
|---|---|
| `styles` | `word/styles.xml` + the theme, as above. **The default** when `templateParts` is absent, so `template` alone does exactly what it always did |
| `headers` | every header part the template's section references (default, first-page, even-page), byte for byte, with its images |
| `footers` | the same for footers |
| `page` | page size and orientation, the four margins, header/footer distances and gutter |

The header and footer XML and their images are copied **byte for byte**; what is
renamed is everything that could collide (parts become `header{n}.xml` /
`footer{n}.xml`, images `media/template{n}.{ext}`, document relationship ids
`rIdTplHeader{n}`), and drawing ids in your body start above the largest the
letterhead uses. A first-page header carries `w:titlePg` with it; an even-page
one carries `w:evenAndOddHeaders`.

**Your document's own settings win, field by field.** A `page.header` replaces
the template's headers (all of them, first and even included); `page.footer`
the same for footers; `page.size`, `page.orientation` and each of
`page.margins` override that one value. Anything you leave unset is the
template's. When the template has a first-page or even-page part and you set
your own band for the other kind, your band is referenced for those pages too,
so it is still on every page.

**The letterhead on the first page only: `templateFirstPageOnly`.**

```php
Agent::toBytes($doc, [
    'template' => $letterhead,
    'templateParts' => ['styles', 'headers', 'footers', 'page'],
    'templateFirstPageOnly' => true,
]);
```

The template's header and footer become Word's FIRST-page header and footer
(`w:titlePg` on): the template's own first-page part when it has one in force,
which is what it shows on page one, otherwise its default part. Its even part is
not carried. Later pages get your `page.header` / `page.footer`, and nothing
when you set none. A `page.firstHeader` of your own still wins over the
template's. `false` or absent is the behaviour before the option existed, byte
for byte; anything but a boolean throws `TemplateException`. The carried parts
are `header4.xml` / `footer4.xml` (1-3 are your own bands by slot). `read()`
returns such a letterhead as `firstHeader` / `firstFooter`, never `header`.

To write a read document back onto its own original, drop `page.header` and
`page.footer` first: `read()` fills them (as a band or as blocks), and left in
they are your own and win. Without a template, leave them in: the blocks form
writes the logo and address back on its own.

**A letterhead is a customer upload, so it is read as hostile.** Anything that
cannot be carried safely is refused with `TemplateException` rather than
dropped (dropping a relationship would leave the part pointing at nothing, which
Word reports as an unreadable file): a DOCTYPE in any part read; a header/footer
part over 2 MiB, an image over 16 MiB or 32 MiB in all; any external link that
is not an http, https or mailto hyperlink — **an externally linked image is
refused, never fetched and never copied**, because Word would fetch it every time
the document opens; an embedded object that is not an image; an image that is
not PNG, JPEG, GIF, BMP, TIFF, EMF or WMF by both extension and leading bytes (so
SVG is not carried); a field that pulls content in (INCLUDEPICTURE, INCLUDETEXT,
LINK, DDE, DDEAUTO, IMPORT); a VML `src` / `href` URL. Nothing is fetched, ever.
A section that is not asked for is not read, so it cannot fail a `styles`-only
render.

Only the template's body-level (last) section is taken. Numbering inside a
header (a list in the letterhead) resolves against this package's numbering.

`read()` reports what a header or footer holds that even the blocks form
cannot (see above): a GIF logo comes back as `"unrepresented": [{"where":
"/page/header", "kind": "image", "count": 1}]`, and `describe()` says so.
Locations and counts only, never text.

**An unusable template throws `TemplateException` rather than falling back.** A
document that silently comes out in the wrong style is the failure this option
exists to end — and it gives a host a way to validate a customer-supplied
template at upload time rather than at render time:

```php
try {
    Agent::toBytes($probeDoc, ['template' => $uploaded]);
} catch (TemplateException $e) {
    // reject the upload, with $e->getMessage() explaining why
}
```

Output stays deterministic: the same document and the same template always
produce the same bytes.

## Versions as diffs

Keep the current document as a real .docx and each older version as the ops
that restore it:

```php
$old = Agent::read($currentBytes, ['source' => 'bytes']);
$ops = Agent::diff($edited, $old);   // store these with the version

Agent::reduce($edited, $ops);        // equals $old
```

- **Exact:** `reduce($a, diff($a, $b))` equals `$b`, key order aside.
- **Small:** every list (blocks, a quote's blocks, list items and children,
  table rows, cells, a cell's blocks) is aligned by content. Rewording one
  paragraph is one `blocks.replace`, wherever it sits; moving one is one
  `blocks.move`.
- **Nothing for no change:** documents that write the same file diff to `[]`,
  so `diff($d, read(toBytes($d)))` is `[]` even when the reader merges runs or
  reads a header row back bold.

`reduce()` skips an op it cannot place and says nothing. To learn which ops
were skipped and why, use `reduceWithReport()`: the same document, plus one
entry per skipped op.

```php
$result = Agent::reduceWithReport($doc, $ops);
$result['document'];   // exactly what Agent::reduce($doc, $ops) returns
$result['skipped'];    // [['index' => 2, 'op' => 'items.replace',
                       //   'code' => 'wrong-list-kind',
                       //   'reason' => 'items ops edit a list whose path ends in /items or /children.']]
```

`index` is the op's position in the list (0 for a single op). The codes are a
closed list, `DocReducer::SKIP_CODES`: `unknown-op`, `invalid-doc`,
`invalid-key`, `invalid-path`, `wrong-list-kind`, `path-unresolved`,
`not-a-list`, `missing-value`, `invalid-index` and `index-out-of-range`. The
Node and Python packages report the same codes and messages.

The document model has no ids, so an op names the list it edits by JSON Pointer
and the item by index: `{"op": "blocks.replace", "path": "/blocks/4/rows/1/cells/0/blocks", "index": 0, "block": {…}}`.
The kinds are `blocks`, `items`, `rows` and `cells`, each with `insert`,
`remove`, `move` and `replace`, plus `doc.set` for top-level properties and
`doc.replace`. `Agent::opSchema()` has them all.

## Reading Word-authored files

`Agent::read()` handles more than its own writer output: headings via
`Heading1-9` styles or `outlineLvl`, run formatting including named
highlight colors, hyperlinks through the rels part, `numPr` lists with
`ilvl` nesting (unknown numbering buckets as unordered), tables, inline
images (returned as data URLs), page breaks and border-only paragraphs,
and footnotes (any ids; Word's own separators skipped).
Unknown constructs degrade to plain paragraphs — the reader never throws
on strange XML.

### Sizes and spacing

A document's `styles` set the size and spacing of each kind of text once, instead of on every block:

```json
{
  "defaultSize": 11,
  "styles": {
    "heading1": { "size": 20, "spaceBefore": 18, "spaceAfter": 9 },
    "paragraph": { "spaceAfter": 6, "lineHeight": 1.15 },
    "list": { "spaceAfter": 3, "indentLeft": 18 }
  },
  "blocks": []
}
```

In points; `lineHeight` is a multiple. What you leave out keeps its default, and these defaults are the
same in the PHP, Node and Python packages:

| Key | `size` | `spaceBefore` | `spaceAfter` | `lineHeight` | `indentLeft` | `indentRight` |
|---|---|---|---|---|---|---|
| `title` | 28 | 0 | 12 | 1.079 | | |
| `heading1` to `heading6` | 18, 16, 14, 13, 12, 11 | 12 | 6 | 1.079 | | |
| `paragraph` | `defaultSize` (11) | 0 | 8 | 1.079 | | |
| `list` | `defaultSize` | 0 | 0 | the paragraph's | 36 a level | |
| `quote` | `defaultSize` | the paragraph's | the paragraph's | the paragraph's | 36 | 0 |
| `codeBlock` | 10 | 0 | 0 | 1 | 0 | 0 |
| `inlineCode` | 10 | | | | | |
| `footnote` | 10 | 0 | 0 | 1 | | |

`Agent::styles($doc)` answers with every one of these values as the document is written, and `Agent::styles()` with the
defaults. The answer has the shape of `styles`: show it in a settings form, change a value, set it back.

- **A block or a run wins over `styles`, and `styles` win over the default.**
- Body text has no `size` here: `defaultSize` is that setting. `paragraph` also covers table cells and
  the text of headers and footers that hold blocks.
- List items touch, and the space after the last one is the paragraph's, until the list's `spaceBefore` or
  `spaceAfter` is more than 0. Then every item has both.
- `title` changes the Title style in the file. No title is put on the page by itself, so nothing else shows it.
- An unknown key or a value Word does not take (a size outside 1 to 1638, a space or indent outside 0 to
  1584, a line outside 0.06 to 132) is refused, and dropped by repair.
- **With a `template`, its own styles win where `styles` say nothing.** What `styles` do say is written on the
  paragraphs and runs themselves, because the template's styles are copied byte for byte. Such a file reads
  back with the values on its blocks, not in `styles`.
- `read()` returns the sizes and spacing of a file's own styles here, once, where they are not the defaults.
- Page margins are set in `page.margins`.

### Formatting that comes from styles

Most Word documents are set by their styles. `read()` works out what each paragraph and run ends
up with: the document defaults, the theme's fonts, the table style, the paragraph style and
everything it is based on, the list level, the character style, then what the text states itself. A
value is returned only where it differs from what the writer would use unasked, so a plain document
stays short. The size and spacing of the file's own styles come back once, in `styles`. Written back, the
document looks like the file.

`false` is a real value for `bold`, `italic`, `underline` and `keepNext`: a heading that is not bold
reads as `bold: false`, because the writer's headings are bold.

What is still lost, and reported in `unrepresented`:

| Lost | Kind |
|---|---|
| all caps, hidden text, super- and subscript, raised or stretched text, double strike, outline and shadow, any underline but a single one; in a one-line header or footer, everything but its size and colour | `run-style-dropped` |
| first-line and hanging indents, tab stops, the numbers of numbered headings, a page break set by a style where the model has none, exact line heights and automatic spacing (the nearest value is used) | `layout-not-preserved` |
| lines that only a part of a table style draws (under its header row, say); a header row without shading, which is written grey | `format-approximated` |
| a title typed in the text, where the file has no title property: it becomes the document's `title` and is no longer on the page | `layout-not-preserved` |

What is still lost without a report:

- empty paragraphs, and with them the height of an empty table cell;
- the gap between a paragraph's border and its text;
- the font and colours of code blocks: only their size and spacing are kept, in `styles`;
- the bullet characters and number formats of a list;
- a table no wider than what it holds: it is written as wide as the text column;
- frames.

Styles of the file's own making are not kept by name: their look is on the text itself. To keep a house
style as styles, write onto it as a `template`.

### Mixed pages

A `pageBreak` carrying `page` changes the page from there on. It is the same
vocabulary as `fine-print`, and there is no other element and no `sections` key.

```json
{"type": "pageBreak", "page": {"orientation": "landscape", "margins": {"left": 28.8, "right": 28.8}}}
```

- `page` uses the page object's own keys. Pages after the break keep every setting
  until another break names a change: portrait does not return by itself.
- `margins` merge side by side. Every other key, such as a band or `border`, is
  replaced whole.
- `firstHeader` and `firstFooter` are never inherited. At the top level they mean page
  1; on a break they mean the first page after it. `evenHeader` and `evenFooter` follow
  the page number, which runs through the whole document, and inherit like `header`.
- `{"type": "pageBreak", "page": {}}` starts a new stretch with nothing changed.
- `page.background` on a break is refused: Word has one page colour per document. So is
  `page` on a break in a quote or a table cell. So are page keys written straight on a
  break (`pageBreak.orientation`, `.margins`, ...) and a top-level `sections`; repair
  moves the first into `page`, with a note.
- `{section}` counts the stretches and `{sectionpages}` is the page count of the current
  one.

In the file each stretch is a Word section. Reading works the other way round:
top-level `page` is the **first** section, and each later one a break holding only what
differs from the page before it. (Before 0.20.0, `page` was the last section's.)

| The file has | `read()` gives |
|---|---|
| a `nextPage` section (the default) | `pageBreak` with `page` |
| `oddPage` or `evenPage` | `pageBreak` with `page`, and a report |
| `continuous`, same size and orientation | no break, and a report |
| `continuous`, other size or orientation | `pageBreak` with `page`: Word has to start a page |
| `w:cols` above 1, a page-number restart | dropped, and a report |
| a paper size other than letter, legal or A4 | dropped, and a report |

A report is `"unrepresented": [{"where": "/blocks/2", "kind": "layout-not-preserved",
"count": 1}]`, at `/page` for the first section. Reading a section's type comes from
checking files against LibreOffice; Word itself was not available to check against.
A section break inside a code or quote block is not read, and reported at `/page`.

## Reading .doc, .odt and .rtf

`Agent::read()` decides the format from the bytes, never the file name, and
returns the same document shape for all four:

| Format | Comes through | Does not |
|---|---|---|
| `.docx` | everything above | — |
| `.doc` (Word 97-2003) | paragraphs, headings (by built-in style, so localised names work), direct bold / italic / underline / strike, hyperlinks, nested bulleted and numbered lists, tables with header rows, page breaks | style-inherited formatting, fonts / sizes / colours, images, text boxes, headers / footers / footnotes / comments, merged cells, title |
| `.odt` | headings, paragraphs, bold / italic / underline / strike, hyperlinks, nested lists, tables with header rows and merged cells, spaces / tabs / line breaks, page breaks, title | images and frames, footnotes, comments, tracked deletions, fonts / sizes / colours |
| `.rtf` | headings (style name or outline level), direct bold / italic / underline / strike, hyperlinks, nested lists, tables (header rows where `\trhdr` marks them), Unicode, `\ansicpg` code pages, title | images and objects, footnotes, headers / footers, fonts / sizes / colours, merged cells, double-byte code pages written as raw bytes |

The `.doc` reader is this package's own MS-CFB and MS-DOC code, with no
dependency. A document converted from `.docx` to `.doc` and `.odt` by
LibreOffice reads back identical to the `.docx`; the `.rtf` differs only in a
header-row flag LibreOffice does not write (`tests/fixtures/formats/`).

What it cannot read it refuses with `UnsupportedFormatException`, whose
`format()` names what the bytes are: `doc` for a Word 6/95 or encrypted file,
`xls`, `ppt`, `msg` or `cfb` for another compound file, `xlsx`, `pptx`, `ods`,
`odp`, or `unknown`. A damaged file in a supported format raises
`RuntimeException` instead — "this file is broken" and "save it as .docx" send a
person to do different things.

## Word and LibreOffice templates (.dotx, .ott)

A `.dotx` is a `.docx` whose main part is declared a template; an `.ott` is an
`.odt` whose `mimetype` (and manifest root entry) says `text-template`.
`Agent::read()` reads both exactly as it reads their twins and adds
`"sourceKind": "template"` to the result. A document read has no `sourceKind`
key, as before.

```php
Agent::read('letterhead.dotx');            // [..., 'sourceKind' => 'template']
Agent::convertTemplate('letterhead.dotx'); // .docx bytes ('document' | 'template' | null = flip)
```

```
vendor/bin/last-word template:convert letterhead.dotx letterhead.docx
vendor/bin/last-word template:convert memo.odt memo.ott --to=template
```

Conversion rewrites only the declaration: the content-type value in
`[Content_Types].xml`, or the ODF `mimetype` entry plus the manifest's root
`media-type` (ODF 1.3 requires the two to match). Every other member is copied
as its original zip record, byte for byte, and `mimetype` stays first and
stored. No reader or writer is in the path.

Refused with `LastWord\Exceptions\OfficeTemplateRefused` (a constant `reason`):
macro-enabled templates `.dotm` (`macro_enabled`; never read, never converted,
and a `.docm` is not converted either), a package declaring a template of
another family or whose parts disagree with its declaration
(`family_mismatch`). The archive guards above apply first, so bombs and unsafe
names raise `ArchiveRefused` as for any document.

## Determinism

`toBytes()` is reproducible: no timestamps in any XML part, fixed zip
entry order, and every entry's mtime pinned. The same document yields the
same bytes on every call — diff-able artifacts, cache-friendly outputs.

## Cross-language parity

As of 0.2.0 the metadata slots match the Node mirror exactly: the title is
carried in `docProps/core.xml` (`dc:title`) and the code block `language`
in a `lastword:code:{lang}` content-control tag (quotes use
`lastword:quote`), so the **same file opens in either engine** — title and
code language round-trip PHP ↔ Node in both directions. Files written by
0.1.x (Title-styled paragraph, `LastWordCode_{lang}` bookmark) still read
fine; the sibling repo's canonical fixture is frozen into each test suite
as a cross-read vector.

## Testing

```bash
composer install
composer test
```

## License

MIT
