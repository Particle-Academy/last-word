# Changelog

## [Unreleased]

## [0.26.2] - 2027-01-02

### Security

- Text cleaning still removes invisible characters if the pattern engine fails.
- Reads now honor the archive settings supplied by the app. Very large or
  deeply nested files are refused before they use too much memory. Refusals
  identify the setting and its value. **Consumer action:** raise the named
  read setting deliberately for trusted files that need a larger budget;
  the existing defaults are unchanged. Local path reads use `maxArchiveBytes`.

### Fixed

- Files whose writer streams its output (small ZIP64 archives) open again.

## [0.26.1] - 2027-01-01

### Security

- A small crafted document could consume far more memory or time than
  its size suggests. Additional content now shares the existing repeated-byte
  budget across DOCX, ODT and legacy DOC; ODT and DOC refuse a file that
  exceeds it. Repeated metadata lookups avoid unnecessary work. Stored
  first uses remain unchanged. **Consumer action:** upgrade if you read
  documents from other people; raise a limit only for trusted files
  after measuring them.

## [0.26.0] - 2026-12-31

### Security

- **A small document from somebody else could use up the server's memory.** The readers had no limit on
  how much a document may contain once it is unpacked. They have one now: a document over it is refused with the existing
  `ArchiveRefused` limit error. Readers count model-bearing elements,
  structure, style metadata and attributes before constructing XML trees.
  Defaults across unique parts read are 400,000 model-bearing elements,
  2,000,000 structure elements, 100,000 style elements and 2,500,000
  attributes. These are independent of the existing archive byte limits.
  **Consumer action:** upgrade when accepting documents from other people.
  Lower all four configurable limits on smaller servers; raise the named
  limit only for trusted documents after measuring them. See the README
  for what each limit counts and the measured memory requirements.

## [0.25.0] - 2026-12-31

### Security

- **An app can now say whether an input is contents or a file name.** `Agent::read()` takes either and guesses,
  so contents that somebody sent, and that are really the name of a file, were read as that file. The new
  option `source` ends the guess: `'bytes'` never looks at the disk, `'path'` opens a local file and fails when
  it is not there. `convertTemplate()`, `catalog()`, `extract()`, `export()` and the template of `write()` and
  `toBytes()` take it too.
  **Consumer action:** pass `['source' => 'bytes']` wherever the contents come from an upload, a user or a
  model: `Agent::read($contents, ['source' => 'bytes'])`. Nothing to do where you pass a file name of your own.
- **An address such as `https://…` or `phar://…` is never opened as a file**, with or without the option.

## [0.24.0] - 2026-12-30

### Added

- **Sizes and spacing are settings of the document.** A new optional `styles` object sets the size, the
  space before and after, the line height and the indent of `title`, `heading1` to `heading6`,
  `paragraph`, `list`, `quote`, `codeBlock`, `inlineCode` and `footnote`, once for the whole document:
  `{"styles": {"heading1": {"size": 20}, "paragraph": {"spaceAfter": 6}}}`. The names and the defaults are
  the same in the PHP, Node and Python packages. A block or run that says otherwise wins, and a
  document without `styles` is written byte for byte as before. The README has the table.
  **Consumer action:** none.
- `Agent::styles($doc)` gives every size and space a document is written with, in the shape of `styles`, and
  `Agent::styles()` the defaults, for a settings form.

### Changed

- **BREAKING: `read()` returns the formatting a .docx takes from its styles.** It used to read only what a
  paragraph or run states itself, so a document set by its styles came back in this package's own look,
  with nothing in `unrepresented`. Now the document defaults, the theme's fonts, paragraph, character and
  table styles, everything they are based on and the levels of a list are resolved, and a value is
  returned where it differs from what the writer uses unasked. A document this package wrote reads as before.
  What you may see that you did not:
  - `styles` (new, see above) with the size and spacing of the file's own headings, body text, lists, quotes
    and so on, where they are not the defaults. Blocks carry only what differs from that.
  - runs, paragraphs, headings, tables and cells with more of the keys they already had (`size`, `font`,
    `color`, `spaceAfter`, `borders`, `cellPadding`, `shading` and so on), and `defaultFont` and
    `defaultSize` from the default paragraph style. A file that names no font or size at all is in Times
    New Roman 10, as Word shows it.
  - `bold`, `italic`, `underline` or `keepNext` as `false`, where the style this package writes would turn it on.
    **Consumer action:** test these for being true, not for being there.
  - a list where a style numbers its paragraphs, a heading where a style is one by name (`heading 1`) or by
    outline level, a paragraph where the outline level is 9 (body text; it was a heading 6), and a
    `pageBreak` before a paragraph whose style starts a page.
  - a header or footer line with the `size` and `color` its style gives it.
  - more entries in `unrepresented`: `run-style-dropped`, `layout-not-preserved` and `format-approximated`
    for what the model cannot hold. The README lists it.

  **Consumer action:** none to write a document back; it now looks like the file. If you want your own look
  on a document you read, drop the formatting keys, `styles`, `defaultFont` and `defaultSize` before you write it.
- **BREAKING: a list item's paragraph properties are written.** `align`, `spaceBefore`, `spaceAfter`,
  `lineHeight`, `indentLeft`, `indentRight`, `keepNext`, `shading` and `borders` on an item were
  accepted and then ignored. They are now written and read back. **Consumer action:** remove them from
  items where you do not want them to show.
- **BREAKING: `bold`, `italic` and `underline` set to `false` are written**, so they win over the style of a heading,
  a quote or a link, and over the bold of a header row; so is `keepNext: false` on a heading. They used to
  do nothing. **Consumer action:** leave the key out where you do not mean it.
- Tests: the pinned fancy-conformance fixtures are now 0.72.0. No change to the package; nothing to do.

### Fixed

- **`Agent::layout()` measures the sizes and spacing the file is written with**, a document's `styles` included, so
  it agrees with last-word-ui again: the space between list items, a quote's own indent, footnotes, code, and `bold`,
  `italic` and `keepNext` set to `false`. It also measures a table in a quote to the pixel, finds the places a page
  may cut it, and counts the footnotes in it. **A page count may differ from the one an older version gave.**
  **Consumer action:** take stored page counts again, and use a last-word-ui newer than 0.9.0, which draws the same.
- **What a table cell holds can no longer end its cell or its row in markdown.** Code holding a pipe, and a link
  whose address held one, split the column in two, and a lone `\r` began a new row.
  A pipe in code or in a link's address is now written `\|`. Where an odd number of
  backslashes stands before it, GFM has no way to write it, so in code that one backslash and
  the pipe become plain text between two code spans, and in an address the pipe becomes `%7C`.
  A line end (`\r`, `\r\n` or `\n`) in a run is a space; in an address in a cell it is
  `%0D` or `%0A`. **Consumer action:** none, unless you compare the markdown of such cells.

### Security

- **BREAKING: a small hostile file can no longer keep a reader busy for minutes.** A file with more than 256
  attributes on one XML element is refused with `ArchiveRefused`: `reason` is `archive_limit`, and the new
  `limit`, `max` and `actual`, and the message, name the limit `maxAttributes`, its value and what the file
  needs. A part in an encoding that these files do not use (UTF-7 or EBCDIC, say) is refused too, with the
  reason `archive_unsupported`. Files from Office, LibreOffice and this package are far below the limit and
  read as before.
  **Consumer action:** none. If a file you trust is refused, raise the limit:
  `Agent::read($file, ['maxAttributes' => 1000])`. `fromBytes()`, `toBytes()`, `write()` and `layout()` (for
  a template) and `convertTemplate()`, in a new last argument, take it too. A template over it raises
  `TemplateException`, as for the other limits.
- **BREAKING: a small hostile file can no longer keep a reader busy, second limit.** The namespace
  declarations in scope, added up over the elements and attributes of a file, may be 250 million. Past that
  the file is refused as above, with the limit `maxNamespaceLookups`. Files from Office, LibreOffice and this
  package are far below it.
  The relationships of a .docx are parsed once.
  **Consumer action:** none. If a file you trust is refused, raise the limit:
  `Agent::read($file, ['maxNamespaceLookups' => 1_000_000_000])`, wherever `maxAttributes` goes.
- **A small hostile file or text can no longer keep a reader busy.** Time once grew with the
  square of the length for a .doc with thousands of fields in each other (30 s for 60 KB) and
  for `fromMarkdown()` on a long run of `[` or `![` (6 s for 400 KB). Both now take the time
  their length takes, and read the same. An RTF field reads its instruction once, however many
  results it has. **Consumer action:** none; update if you read files or markdown from others.
- **Quotes in quotes in markdown end at 120 deep.** What is quoted deeper is read as text of
  the 120th quote. A line of 20,000 `>` used to end in a fatal memory error.
  **Consumer action:** none.

## [0.23.1] - 2026-12-26

### Fixed

- **`describe()` counts blocks and words on the same view.** In a document with
  tracked changes the words were those of the accepted text, but `Blocks` and
  `Block types` still counted paragraphs that accepting joins or removes. Both now
  describe the accepted text; the pending changes keep their own line.
  **Consumer action:** none. A document without tracked changes reads the same.
- **Accepting a deletion keeps the bookmark that was on it.** A deleted or
  moved-away run took its `bookmark` with it, so a `link: "#name"` to it was
  dropped by the default read, and `toMarkdown()` and `toPortable()` did not report
  it. The bookmark now stays as a point (`text: ""`) where the text was, as in Word
  after Accept All. **Consumer action:** none.

### Changed

- Tests: the fancy-conformance pin moved from 0.70.0 to 0.71.0 (dev-only). No runtime change; nothing to do.
- Tests: the fancy-conformance pin moved from 0.64.0 to 0.70.0 (dev-only). No runtime change; nothing to do.

## [0.23.0] - 2026-12-23

### Security

- **A tracked change's old borders are checked like every other border.** `revision.format.from.borders` was not checked, and its border style was written unescaped. `validate()` now holds those borders to the rules every other border has, and the writer writes only the styles it has. **Consumer action:** upgrade. A document whose old formatting holds an invalid border is now refused; `validateAndRepair()` drops that border.
- **BREAKING: a package whose content types cannot be checked is refused** with `OfficeTemplateRefused` (`refused_declaration`): a `[Content_Types].xml` nested too deep to check, or one that is not well-formed XML. Such a package used to be read as an ordinary document. **Consumer action:** none; no Office program writes such a file.
- **The memory and time a read takes stay in proportion to the file.** Text is read once however its elements nest; a header, a footnote, a chart or a picture shown many times is read once and held once, and so is the fact that a chart cannot be read; and the patterns for a table of contents, a field and a style id, and wide tables with merged cells, take time in proportion to their size. **Consumer action:** none.
- **BREAKING: `read()` limits what a document may repeat, with the new option `maxRepeatedBytes`.** A header or footer on several sections, a footnote with several marks and a chart in several drawings are a copy in the model each time. The first is free; those after it may add 20,000,000 bytes together, counted as compact JSON without image data. A header a section only inherits costs nothing. Past the limit a page keeps the header it has, a mark or drawing is left out, and each is counted in `unrepresented` (`layout-not-preserved`, `structure-not-recovered`, `chart`). **Consumer action:** none for most documents. If a long document you trust reports these, raise the limit: `Agent::read($docx, ['maxRepeatedBytes' => 100_000_000])`. A value below 1, or one that is not an integer, throws `InvalidArgumentException`.

### Fixed

- **Characters XML cannot hold no longer make a file unreadable.** U+0000 to U+001F (but for tab and line breaks), U+FFFE and U+FFFF are dropped from every text and attribute as it is written; a vertical tab or form feed between two words becomes a space. Bytes that are not UTF-8 become U+FFFD; before, the whole text was written empty. **Consumer action:** none.
- **BREAKING: `read()` returns only what `validate()` accepts.** A value the model cannot hold is left out and counted in `unrepresented` as `format-approximated`: a border style such as `thick` or `wave` (the border reads as a single line), a border width, font size or line height of 0 or less, a colour that is not six hex digits, a table wider than its column, a column of negative width. A negative header or footer distance, a page frame with no room inside it, columns that do not fit the page and a page break in a footnote are counted as `layout-not-preserved`. They used to come back as they were, and writing the document threw. **Consumer action:** none, unless you read such a value yourself.
- **A document read with comments writes back.** A comment over a bookmark, over another comment's point or over a field covers it without a gap. One the model has no place for (on a picture, on code, on a title the document keeps as its `title`, on a page break) is dropped with its replies and counted (`comment`), and so is a 33rd comment on one run. **Consumer action:** none.
- **A tracked change with nothing to be about is accepted and counted** (`tracked-change`) by `read()` with `preserveTrackedChanges`: an inserted mark on a paragraph holding only a bookmark, an inserted field with an empty result. Text inserted and then moved away reads as inserted and deleted. Text deleted from a field's result no longer shows as part of it. **Consumer action:** none.
- **A footnote mark inside a `w:fldSimple` is kept,** after the field. The mark of a footnote whose text is all deleted goes with it. **Consumer action:** none.
- **The default read no longer invents a tracked change.** A paragraph whose mark was moved away, in a file with no other deletion, came back carrying a deletion by "Unknown" and was not joined to the next paragraph; saving wrote that deletion into the file. A deleted mark more than 64 levels deep did the same. Both are now joined. **Consumer action:** none.
- **Deleted text more than 64 levels deep no longer shows.** `toMarkdown()`, `toPortable()` and `describe()` accept tracked changes at every depth. `validate()` also checks tracked changes, comments, bookmarks and internal links at every depth. **Consumer action:** none, unless a document nested that deep holds an invalid one: it is now refused.
- **A deleted paragraph mark joins the empty paragraph after it, not the one after that.** "one" with a deleted mark, an empty paragraph, then "two" read as "onetwo"; it now reads as "one" and "two". With `preserveTrackedChanges` that empty paragraph is kept in the model (`runs: []`), so accepting later gives the same. **Consumer action:** none.
- **A colour with a line break after it is refused.** `"#FF0000\n"` used to pass `validate()`. **Consumer action:** none, unless you send one.
- **BREAKING: a template whose header, footer, styles or theme part is not strictly well-formed XML is refused** with `TemplateException` (`The template's ... part is not well-formed XML.`), such as one with a prefix that is never declared. The parts are copied as they are, so the document could not be opened. **Consumer action:** open such a template in Word and save it again.
- **A letterhead with numbers for relationship ids (`Id="1"`) no longer throws a `TypeError`,** and one whose header part sits at the root of the package finds its images. **Consumer action:** none.
- **A template's style ids are read from its XML,** so one written with single quotes is known, and one in a comment is not. **Consumer action:** none.
- **Shapes at the edge of the model validate.** A line with no height that holds text gets a height of 1 px and is counted (`layout-not-preserved`); a VML outline too thin to measure gets the default width. **Consumer action:** none.
- **A footnote is kept when the text box that refers to it is not.** A box past the 1,000th shape, or inside a footnote, lost the footnotes it referred to; their text now follows the box's. **Consumer action:** none.
- **A paragraph inside another in a comment is one line, not two.** Its text also used to show in the line of the paragraph around it. **Consumer action:** none.
- **BREAKING: `validate()` refuses blocks nested deeper than a file can hold** (`nesting_too_deep`). A document of 130 quotes in each other was written as a file `read()` then refused. The quotes (2 each), tables (3) and text boxes (9) around a block may add up to 240: 120 quotes, or 80 tables, in the body and inside headers, footers and footnotes alike. The limit is fixed, not an option. `validateAndRepair()` and `read()` replace what is deeper with what it holds, and `read()` counts it (`nested-block`). **Consumer action:** none.
- **`validate()` refuses a number that is not finite** in a picture, chart or table size, a column weight, a chart's data and labels, and a header's text size, as it did elsewhere. **Consumer action:** none, unless you send one.
- **Text beside a table of contents is kept** when it shares a run, a tracked insertion or another wrapper with it, and so are pictures, footnote marks and comments beside it. **Consumer action:** none.
- **Only the first mark on a footnote keeps its tracked changes** with `preserveTrackedChanges`. Every further mark holds the text with the changes accepted, and they are counted (`tracked-change`). Each mark used to carry them, so writing the document doubled them. **Consumer action:** none.
- **A chart `read()` cannot model is counted** in `unrepresented` (`chart`): a type it does not support, one that cannot be read, or one in a header, footer or footnote. It used to be left out without a word. **Consumer action:** none.
- **A link used more than once is stored once.** Each part holds one relationship for each different target, however many runs link to it; each run used to carry its own. A document that links to one place twice therefore writes different bytes for the same content. **Consumer action:** none, unless you compare output byte for byte.
- **A picture used more than once is stored once.** The .docx holds one media file for each different picture, and writing holds one copy of it in memory. Every drawing keeps its own name, number, size and alt text. The limit on header and footer images together (32 MiB) counts each different picture once too, so a logo on many sections reads as a document that validates. **Consumer action:** none, unless you compare the bytes of written files: a document that uses a picture twice has fewer media files.
- **What a header, footer, footnote or text box cannot hold is refused at every depth,** and a portable block is expanded at every depth. Both checks stopped at 64 levels. **Consumer action:** none, unless a document nested that deep holds such a block: `validate()` now refuses it. `validateAndRepair()` repairs what it can; a picture whose bytes are not a PNG or JPEG, or a tracked change in a header, stays refused.
- **A footnote mark with only a picture or a page break beside it is kept,** in a paragraph of its own. The footnote's text used to be lost without a report. **Consumer action:** none.

## [0.22.0] - 2026-12-22

### Added

- **`Agent::reduceWithReport($doc, $ops)` says which ops `reduce()` skipped, and why** (last-word#14). `reduce()` skips an op it cannot place (an `items.replace` at `/blocks`, a value under `block` where `item` is expected, an index past the end, an unknown `op`) and returns the document unchanged without a word. `reduceWithReport()` returns `{document, skipped}`: `document` is exactly what `reduce()` returns, and each skipped op is `{index, op, code, reason}`, its position in the list, its name (null when not a string), a stable code and a message. Codes, a closed list in `DocReducer::SKIP_CODES`: `unknown-op`, `invalid-doc`, `invalid-key`, `invalid-path`, `wrong-list-kind`, `path-unresolved`, `not-a-list`, `missing-value`, `invalid-index`, `index-out-of-range`. The report comes from the same decision that skips the op, not a second validation pass, so the two cannot disagree. `DocReducer::applyAllWithReport()` is the same at the reducer level. `reduce()` is unchanged. The Node and Python packages carry the same codes and messages. **Consumer action:** none.

- **Text columns, column breaks and continuous breaks (Word parity).** Written and read back to the same model:
  - **`page.columns`** (on the document's page and on a break's) is the section's `w:cols`: `{"count": 3, "space": 12, "separator": true}` is three equal columns 12pt apart with a line between (`w:num`, `w:space`, `w:sep`); `{"count": 2, "widths": [312, 138], "space": 18}` is unequal columns (`w:equalWidth="0"` and a `w:col` each), and `spaces` gives each gap its own width instead of `space`. `count` is 1 to `Schema::MAX_COLUMNS` (45); `space` is 0 or more points, 36 by default; every column at least `Schema::MIN_COLUMN_WIDTH` (18pt), and columns plus gaps no wider than the text width of their page, measured in twips as the writer writes them, with no slack: whatever validates is written unscaled and reads back exactly (`[216.04, 216]` with `space: 36` on Letter is one twip over and refused). `{"count": 1}` goes back to one column. Columns are inherited by later breaks like every page key.
  - **`pageBreak.page.start`**: `"nextPage"` (the default) or `"continuous"`, written as `w:type w:val="continuous"`, so the columns change on the same page (a one-column masthead over three columns). A continuous break may change only `columns`. `start` is never inherited.
  - **A `columnBreak` block**, `{"type": "columnBreak"}`, is `w:br w:type="column"`: top level of the body only, in a stretch with two or more columns.
  - **Refusals carry a `code`:** `columns_invalid`, `columns_count_exceeded`, `columns_space_invalid`, `columns_width_invalid`, `columns_too_wide` (also for columns a narrower page inherits), `section_start_invalid`, `section_continuous_invalid`, `column_break_nested`, `column_break_outside_columns`. `validateAndRepair()` clamps the count, sets a negative gap to 0, makes unusable widths equal, shrinks columns that do not fit to the nearest that do, turns a continuous break that changes the page into a new page (keeping the change), and drops a column break it cannot keep. No text is ever dropped.
  - **Reading:** `w:cols` reads as `columns`, Word's own unequal form (`w:equalWidth="0"`, no `w:num`) included. Malformed `w:cols` degrades to the nearest columns the model holds (the same rule repair uses) and is counted in `unrepresented` as `layout-not-preserved`; at most 46 `w:col` children are looked at. A column break in a body paragraph or heading of a section with columns splits it: the text before, a `columnBreak` block, the text after, so the words either side never fuse. Where the model cannot hold one (one column, a list item, a table cell, a quote, code, a header, a footnote) it reads as the newline it always did, and each break is counted. A paragraph holding only a page break and a column break reads as both.
  - Tables, charts and images in a section with columns are laid out against the narrowest column, not the page.
  - `describe()` adds `Columns: 1, 3, 1 (by stretch); column breaks: N; continuous breaks: N`. `layout()` lists `columns` and `continuous section break` in `approximate`: it lays out one column and starts a page at every break. The markdown bridge and `toPortable()` report a column break as `layout-not-preserved`.
  - A document without columns writes the same bytes. **Consumer action:** none to keep working; to use them, see AGENTS.md "Columns". Only the .docx draws columns today: fine-print and last-word-ui lay them out as one column, and the Node and Python ports do not support them yet (a known parity follow-up; wrong layout, no text lost). AGENTS.md "Columns" has the table of which renderer does what.
- **Text boxes and shapes (Word parity).** A new `shape` block: `{"type": "shape", "geometry": "roundRect", "widthPx": 240, "heightPx": 96, "fill": "#FFF4D6", "outline": {"color": "#B7791F", "width": 1}, "blocks": [...]}`. Written as a DrawingML shape (`wps:wsp`) in a `w:drawing`, its preset geometry as `a:prstGeom` (40 presets: boxes, ellipse, arrows, stars, callouts, flowchart symbols, `line` and `straightConnector1`), `fill` as `a:solidFill`, `outline` (`color`, `width` in points, `style` solid / dashed / dotted / none, `headEnd` / `tailEnd` arrowheads) as `a:ln`, `flipH` / `flipV` on `a:xfrm`. With `blocks` it is a text box (`wps:txbx` holding `w:txbxContent`), its content the body's own blocks less `chart`, `pageBreak`, `toc`, `columnBreak` and another shape, with `verticalAlign` top / middle / bottom. Size is `widthPx` / `heightPx` (px at 96 dpi, as images), 0 to 2112; only a line may be 0 across. Body, quotes and table cells; a header, footer or footnote refuses it. Caps: `Shapes::MAX_SHAPES` 1,000 per document, `MAX_BOX_BLOCKS` 500 and `MAX_BOX_TEXT` 32,768 characters per text box. Errors carry a `code`: `shape_invalid`, `shape_geometry_unknown`, `shape_size_invalid`, `shape_text_on_line`, `shape_nested`, `shape_content_refused`, `shape_content_too_large`, `shape_count_exceeded`. `validateAndRepair()` never drops text: a shape where none may go becomes its blocks, and what a full text box cannot hold follows it. In `jsonSchema()`, `describe()` (`Shapes: 3 (2 text boxes, 1 floating)`), the markdown bridge and `toPortable()` (a text box's blocks kept as blocks, the shape reported as kind `shape`) and `layout()` (`approximate` lists `text box or shape`). A document without shapes writes the same bytes as before. **Consumer action:** none to keep working; to use them, see AGENTS.md "Text boxes and shapes". **fine-print refuses a `shape` block and last-word-ui draws nothing for one:** replace each shape with its `blocks` before handing a document to them. Not yet in the Node or Python packages, or the .doc, .odt and .rtf readers.
- **Floating drawings: the shared `anchor` model.** A shape with `anchor` floats (`wp:anchor`); without one it is inline (`wp:inline`), as before. `anchor` is `{horizontal: {relativeTo, offset | align}, vertical: {relativeTo, offset | align}, wrap, allowOverlap}`: `relativeTo` page / margin / column / character across and page / margin / paragraph / line down (`wp:positionH` / `wp:positionV` `relativeFrom`), `offset` in points (-1584 to 1584, `wp:posOffset`) or `align` (`wp:align`; a vertical `align` needs `relativeTo` page, margin or line, so a bare `{"align": "top"}`, relative to the paragraph by default, is refused: the format's schema allows `wp:align` under `relativeFrom="paragraph"`, but Word cannot make one, so `validateAndRepair()` makes it offset 0 and the reader reads one as offset 0 and reports `layout-not-preserved`), `wrap` square / tight / through / topAndBottom / behind / inFront (the `wp:wrap*` elements, `behindDoc` for behind and inFront), `allowOverlap` (default true). Document order is stacking order (`relativeHeight` 1, 2, 3 ...). Closed: errors `anchor_invalid`, `anchor_offset_invalid`, `anchor_wrap_invalid`, `anchor_overlap_invalid`, no message repeating a key the document made up. Read back in full, so a read model writes the same bytes. Agreed with Fancy as the one model anchored pictures (CC-fancy-0055) will use, with this contract for renderers that cannot place a float: draw it inline at its paragraph and report `layout-not-preserved`; one that cannot draw a shape draws its blocks and reports `shape`. **Consumer action:** none.
- **Bookmarks, internal links, body fields and a table of contents (Word parity).** Four additions to the model, each written and read back to the same model:
  - **`run.bookmark`** names the place a run marks: `{"text": "Results", "bookmark": "results"}` is written as `w:bookmarkStart` / `w:bookmarkEnd` around the run, and a run with `text: ""` is a point. A name is a letter, then letters, digits or `_`, at most 40 characters (`^[A-Za-z][A-Za-z0-9_]{0,39}$`), unique in the document ignoring case, at most `Schema::MAX_BOOKMARKS` (10,000) of them, body text only (not in a header, a footer or a footnote, not on a footnote mark); `LastWordCode_` is reserved. The reader reads a Word bookmark that wraps one run as that run's `bookmark` and any other as a point where it starts; Word's hidden bookmarks (`_Toc`, `_GoBack`, `_Ref`), names the grammar refuses and a second name differing only by case are not read, and none of them changes how a user bookmark around them reads.
  - **`run.link: "#name"`** is an internal link to the bookmark `name`: written as `w:hyperlink w:anchor` with no relationship, in the body, a footnote or a header or footer. The name is matched ignoring case, as Word does: the writer writes the anchor in the bookmark's spelling, and the reader spells the link as its bookmark is (`#intro` to bookmark `Intro` reads as `#Intro`). A link to a bookmark the document does not have is refused with `code: "bookmark_unknown"`; `validateAndRepair()` drops the link and keeps the text.
  - **`run.field`** is one live field in body text, from the same allow-list the header and footer tokens use: `{"text": "3", "field": "{page}"}`, `{pages}`, `{section}`, `{sectionpages}`, `{author}`, `{title}`, `{filename}`, `{date}`, `{time}`, `{date:FORMAT}`, `{time:FORMAT}`. `text` is the cached result Word shows until it updates the field (empty, it caches what a band does). The instruction is built from the token, never taken from the document; anything else is refused. The reader reads an allow-listed field in body text, `w:fldSimple` or complex, as a field run; any other field keeps only its cached text, as before. In a header or footer the token stays in the text, and repair moves a `field` there.
  - **A `toc` block**, `{"type": "toc", "levels": 2}` (`levels` 1-6, 3 by default; top level of the body only; at most `Schema::MAX_TOCS`, 10): a `TOC \o "1-n" \h \z \u` field whose cached entries link to hidden `_Toc` bookmarks the writer puts on the headings, with `w:updateFields` in settings so Word fills in page numbers on open. The reader reads a TOC field, Word's own in its content control included, back as a `toc` block, its cached entries skipped and any text before or after it in the same paragraph kept. **Field markup the model cannot hold degrades and never truncates:** a TOC whose end is missing, one inside a table cell or a quote, or one past the cap reads as its text, as before; so does a paragraph whose fields begin or end outside it. Each is counted in `unrepresented` as `{"where": "/blocks", "kind": "structure-not-recovered"}`, and what is read always validates. Markdown has no toc: `toMarkdownWithReport()` reports it as `layout-not-preserved`, and `toPortable()` already did. Neither bridge carries a bookmark or a field either, and each reports them: a bookmark as `link` (dropped), a field as `formula-as-value` (its shown value is kept).
  - `describe()` adds `Bookmarks: N (names); internal links: N; fields: N` when a document has any. `jsonSchema()` declares all four.
  - Additive: a document using none of them writes the same bytes. **Consumer action:** none to keep working; to use them, see AGENTS.md "Bookmarks, internal links, fields and a table of contents". The Node and Python packages do not have them yet.
- **Word review comments.** A document's top-level `comments` list holds each comment (`{id, author, initials?, date?, text, replyTo?, done?}`), and a body run's `comments` list names the comments whose range it is part of: consecutive runs, across paragraphs, list items, table cells and quotes, overlapping allowed, a run with `text: ""` for a point. A reply names its thread's first comment in `replyTo`; `done` is Word's Resolve. Written as `w:commentRangeStart` / `w:commentRangeEnd` / `w:commentReference` with `word/comments.xml`, and `word/commentsExtended.xml` (w15) only when a comment is a reply or done; the CommentText and CommentReference styles only with a comment. Read back from both parts, ids `c1`, `c2` ... in file order, so a round trip gives the same model. In `jsonSchema()` (`comments` on the document and the run, `$defs.comment`), `validate()` (errors with a `code`, listed in AGENTS.md), `validateAndRepair()` and `describe()` ("Comments: 7 (1 reply, 1 done)"). Body only: a comment in a header, footer or footnote is refused (`comment_outside_body`) and is not read. Caps: `Comments::MAX_COMMENTS` 10,000, `MAX_PER_RUN` 32, `MAX_TEXT` 32,768 characters, `MAX_AUTHOR` 255, `MAX_INITIALS` 16. Authors and initials refuse control, bidi and zero-width characters and edge spaces of any kind; the reader cleans them, drops a range that never closes, ignores orphan references and reports every dropped or truncated comment in `unrepresented` (kind `comment`). The markdown bridge and `toPortable()` report comments with kind `comment`. A document without comments writes and reads exactly as before. **Consumer action:** none to keep working. To keep a person's comments through read-edit-write, write back the `comments` the read returned; before this release `read()` dropped them in silence. If you validate documents you did not build, a top-level or run-level `comments` key that used to be ignored is now validated. Not yet in the Node or Python packages, or the .doc, .odt and .rtf readers.

- **Tracked changes in the model: written, and read back with `preserveTrackedChanges`.** A run carries `revision` with up to five entries: `insert` (`w:ins`), `delete` (`w:del`, its text kept and written as `w:delText`; with `insert` it is a deletion inside an insertion), `moveFrom` / `moveTo` (`w:moveFrom` / `w:moveTo` inside `w:moveFromRangeStart` / `w:moveToRangeStart` ranges, paired by `name`), and `format` (`w:rPrChange`, `from` holding the run's formatting before the change). A paragraph or heading carries `revision` with `insert` / `delete` for its paragraph MARK and `format` (`w:pPrChange`, the style kept unchanged); a list item `insert` / `delete`. Each entry is `{id, author, date?}` (a move's adds `name`). Runs that share an id are one revision: consecutive runs of one paragraph with the same link. `Agent::read($input, ['preserveTrackedChanges' => true])` (also `fromBytes()`) reads them into the model, ids `r1`, `r2` ... in reading order, so a document written with those ids reads back as it was and writes the same bytes again. The default read still accepts every revision, and `refuseTrackedChanges` still refuses; passing both options throws `InvalidArgumentException`. Body text, table cells, quotes and footnotes; a move is body text only; headers and footers carry none (`revision_in_band`) and are read as the default read reads them. In `jsonSchema()` (`revision` on the run, paragraph, heading and list item, `$defs.revisionEntry`), `validate()` (errors with a `code`: `revision_invalid`, `revision_id_invalid`, `revision_id_duplicate`, `revision_author_invalid`, `revision_date_invalid`, `revision_name_invalid`, `revision_from_invalid`, `revision_combination_invalid`, `revision_text_empty`, `revision_range_broken`, `revision_move_unpaired`, `revision_move_mismatch` (a move whose two texts differ), `revision_move_outside_body`, `revision_in_band`, `revision_count_exceeded`), `validateAndRepair()` (strips refused author characters, drops a bad date and unknown keys, gives a missing id one; never drops a revision) and `describe()` ("Tracked changes: 12 (7 insertions, 2 deletions, 1 move, 2 formatting changes)", and its word count is of the accepted text). Cap: `Revisions::MAX_REVISIONS` (10,000) per document, `MAX_AUTHOR` 255 characters; ids and move names are 1-64 ASCII characters. Authors refuse control, bidi and zero-width characters and edge spaces of any kind (the sets the review comments use). The reader cleans authors (`Unknown` when nothing is left), drops a bad date, reads a move without its pair, or whose two texts differ, as a deletion and an insertion, keeps the outer of two nested insertions, accepts past the cap and what the model has no slot for (row, cell, table, section and numbering changes, a paragraph mark's formatting, a revision inside a code block or the title), never makes a deleted picture or page break live, and never drops text for malformed markup; all of it is counted in `unrepresented` as `{where: "/blocks", kind: "tracked-change", count}`, a header's or footer's as `{where: "/page", ...}`. `toMarkdownWithReport()`, `toPortable()`, `catalog()` and the exports built on them show the ACCEPTED text (a deleted run is not there) and report kind `tracked-change`, a new kind on the report's list. No timestamp is added: `w:date` only when the model has a `date`, and every `w:id` is numbered from 1 in the order written. A document without revisions writes the bytes it always did. Beside the other run features: a revision run keeps its `bookmark`, an internal link stays an anchor, an inserted `field` stays a field (a deleted or moved-away `field` is refused, `revision_combination_invalid`, and reads back as deleted text), a review comment on part of a revision does not split it, and a table of contents lists a heading's accepted text. **Consumer action:** none to keep working. To keep a person's tracked changes through read-edit-write, read with `preserveTrackedChanges` and write back the `revision` keys you were given. **BREAKING, only if you put a key named `revision` on runs, paragraphs, headings or list items for your own use:** it used to be ignored and is now validated and written, and markdown, portable content and `describe()` now leave out a run whose `revision` has `delete` or `moveFrom`. If you pass documents with tracked changes to another renderer (fine-print, last-word-ui), it does not know `revision` yet and shows deleted text as text: accept them first. `Agent::layout()` measures every run, deleted ones included, as Word's All Markup view draws them. Not yet in the Node or Python packages, or the .doc, .odt and .rtf readers.
- **Docs:** `AGENTS.md` gains "Letterhead on a PDF", the supported way to put a `.docx` letterhead on a fine-print PDF: `Agent::read($docx)`, merge its `page` (size, margins, `header`, `footer`, `firstHeader`, `firstFooter`) into the document with the document's own values winning, as `templateParts` does, then `FinePrint\Agent::validateAndRepair` and `toBytes`. Band images pass through byte for byte. The portable exchange (`toPortable` / `fromPortable`) does not carry page setup or bands, and `read.unrepresented` lists VML, EMF, SVG, text boxes and linked pictures a Word-authored letterhead lost; a floating logo loses its position. The route is guarded by fine-print's `LetterheadRouteTest`. No code changed; nothing to do.

### Changed

- fancy-conformance range moved to ^0.64.0 (dev-only; was 0.63.0). Test-only; no runtime change, nothing to do.
- **BREAKING: `read()` returns sections with columns, and continuous section breaks, instead of dropping them.** A .docx section with `w:cols` of two or more now reads as `page.columns` (or a break's `columns`) where it used to be dropped with a `layout-not-preserved` report, and a section whose `w:type` is `continuous` (same size and orientation) now reads as `{"type": "pageBreak", "page": {"start": "continuous", ...}}` where there used to be no break at all. What a continuous section changes besides columns is still dropped and reported. A `w:br w:type="column"` used to read as a newline in the text; in a body paragraph or heading of a section with columns it now splits the paragraph around a `columnBreak` block (one paragraph becomes two), and anywhere else it is still a newline, now counted in `unrepresented`. **Consumer action:** if you treat every `pageBreak` as a new page, check `page.start`: `"continuous"` is not one. If you hand read documents to fine-print or last-word-ui, which do not know `columns`, `start` or `columnBreak` yet: fine-print refuses a `columnBreak` block (unknown block type) and ignores `columns` and `start`, so it sets one column and starts a new page at a continuous break; last-word-ui draws a `columnBreak` as nothing, one column, and a new page at a continuous break. Remove `columnBreak` blocks first, and expect one column.
- **BREAKING: `page.columns` and `pageBreak.page.start` are now validated.** Both used to be ignored, so a document carrying an invalid one was `ok` and can now fail with the codes above; `columns` or `start` typed on a `pageBreak` itself is refused as a near-miss and moved into its `page` by repair. **Consumer action:** run `validateAndRepair()`, and branch on `code`, not the message.
- `describe()`'s "Layout not preserved" line now lists what it counts as "odd or even starts, what a continuous break changes besides columns, columns or column breaks the model cannot hold, page-number restarts, unknown paper". **Consumer action:** none, unless you match that text.
- **BREAKING: `read()` of a .docx returns `shape` blocks for the text boxes and shapes in the body**, where it used to drop them in silence, their text included. A text box's words are now in the read result; a consumer that rejects unknown block types, or hands `read()` output to fine-print (which refuses `shape`) or last-word-ui (which draws nothing for it), must handle them. Anything the model cannot hold is counted in `unrepresented` (`format-approximated`, `layout-not-preserved`, `shape`, `nested-block`). **Consumer action:** if you only want the text, replace each `shape` block with its `blocks` (and drop a shape without them); otherwise pass them through. A document read before this release lost its text box text, so read it again from the original.
- **BREAKING (only if you used the key): a block of `type: "shape"` used to be refused as an unknown type, and `validateAndRepair()` dropped it; it is now validated and written.** **Consumer action:** none, unless you relied on that drop.
- Rebranded the display name to Fancy Dev Kit (README and package description). Package names, the npm scope, URLs and the `fancy-ui` MCP id are unchanged.
- **Docs:** `AGENTS.md` added: the guide to using this package (install, its entries on the Fancy MCP catalog server, API essentials, traps). `CONTRIBUTING.md` added for the contributor notes, with `CLAUDE.md` as a symlink to it. The README points to the MCP server and to `AGENTS.md`. No code changed; nothing to do.
- CI: re-pin org third-party allowlist to 2614224
- Dev: `particle-academy/fancy-conformance` pinned at 0.63.0 (was 0.45.0), whose `doc-model/shared` rows 0005 and 0006 list `toc`, `bookmark` and `field` as last-word-only, rows 0001 and 0006 list `comments`, and rows 0006-0009 list `revision`; `exchange/report-kinds` row 0033 classifies `tracked-change` as approximated, as `Report::KINDS` does; rows 0002 and 0005 list `columns` and `columnBreak`, and `last-word/docx-constructs` row 0092 reads columns and continuous breaks; row 0005 lists `shape`, rows 0017-0021 pin the `shape`, `anchor`, `anchor.horizontal`, `anchor.vertical` and `shape.outline` field sets, and rows 0107-0115 the anchor values (wrap, offsets in points within 1584 either way, the relativeTo and align lists, the shape size). No runtime change; nothing to do.
- **BREAKING: `read()` drops an internal link to a bookmark the document does not hold**, in every format (Word's hidden `_Toc` / `_Ref` bookmarks, a name the model cannot hold, or none at all). The text stays, and `unrepresented` gains `{"where": "/blocks", "kind": "link", "count": n}` (`/page` for a header or footer). **The .odt, .rtf and .doc readers read no bookmarks yet, so every internal link they read is now dropped:** `link: "#name"` from those formats, which `read()` used to return, is gone. Without this, such a document would fail validation with `bookmark_unknown`. **Consumer action:** if you relied on `link: "#name"` from an .odt, .rtf or .doc read, read the `link` count in `unrepresented` to know how many were dropped, and re-add the links (with a `bookmark` on the target run) before writing. Links from a .docx whose bookmark is in the file are unaffected.
- **BREAKING: a body PAGE, NUMPAGES, DATE (or other allow-listed) field now reads as a `field` run**, `w:fldSimple` or complex, rather than as plain text: `[{"text": "Page "}, {"text": "1", "field": "{page}"}]` where it was `[{"text": "Page 1"}]`. The text is the same characters, split into more runs, and written back it is a live field again instead of frozen text. **Consumer action:** if you compare or search read text run by run, join the runs' `text` first; if you need the old frozen text, delete `field` from those runs before writing.
- **BREAKING: `link: "#name"` without a bookmark of that name (ignoring case) is now invalid**: `validate()` returns `code: "bookmark_unknown"` and `toBytes()` throws `SchemaException`. It used to be written as an external link to `#name`, which went nowhere in Word, so a document that was `ok` before can now fail. **Consumer action:** put `"bookmark": "name"` on the run the link should jump to, or run `validateAndRepair()`, which drops the link and keeps its text; branch on `code`, not the message.

### Fixed

- **`mc:AlternateContent` reads ONE branch, and never drops its text.** In a body paragraph the reader used to read every branch, so the text of a choice and its fallback appeared twice; in a run, between paragraphs and in a header or footer it read none, and that text was lost. It now reads the first `mc:Choice` whose `Requires` it understands (the Word 2010 shape namespace), else `mc:Fallback`. Between paragraphs it follows them to any depth (the 257-level nesting limit bounds the walk), so every paragraph and table under them is read. In a paragraph or a run it follows them 8 levels deep; deeper markup, and a choice it does not understand with no fallback (at any level), is read as its text, paragraph by paragraph, and reported as `shape` at `/blocks`, or at `/page/header` / `/page/footer` in a header or footer (in its paragraphs and its runs alike). An empty `mc:AlternateContent` reads as nothing and reports nothing. **Consumer action:** none; a paragraph read before this may hold such text twice, and a document read before this may have lost some: read it again from the original.
- **Internal links round-trip.** A .docx internal link (`w:hyperlink w:anchor`) used to read as `link: "#name"` with its bookmark dropped, and writing that run back made an EXTERNAL relationship to `#name`, a link Word could not follow. It is now written as an anchor and its bookmark is read, so it comes back as it went. **Consumer action:** none for links whose bookmark is in the file.
- **Reading a .docx no longer accepts tracked changes in silence.** The reader flattens revision markup (`w:ins`, `w:del`, `w:moveFrom` / `w:moveTo`, `w:rPrChange`, `w:pPrChange` and the other property changes): insertions are kept, deletions dropped, the new formatting kept. It still does, but the result now says so with `trackedChanges: {present: true, insertions, deletions, moves, formatChanges}`, counted across every `word/*.xml` part, beside `meta` and `unrepresented`. It is absent when the file has no revisions, so a clean document reads exactly as before. New read option `Agent::read($input, ['refuseTrackedChanges' => true])` (also on `fromBytes()`) throws the new `LastWord\Exceptions\TrackedChangesRefused` instead, with `reason` `tracked_changes_present` and the four counts. Default behaviour is unchanged; additive, nothing breaks. **Consumer action:** if you read a .docx, edit it and write it back, check `$read['trackedChanges']['present'] ?? false` before writing, or read with `refuseTrackedChanges`; otherwise the write erases the person's pending tracked changes. Covers .docx and .dotx only; the .doc, .odt and .rtf readers do not detect revisions.
- **The 257-level element nesting limit is enforced by last-word, not by whichever libxml is installed.** It was libxml's own ceiling without `XML_PARSE_HUGE`, and that ceiling moved: libxml 2.11 parses 257 levels, newer releases (Ubuntu 26.04) refuse at 257, so a valid 257-deep ODT `content.xml` failed with "Could not parse content.xml" there and CI went red. Every XML part read now has its nesting counted by a byte walk before it is parsed, and a part past 257 is refused exactly as before (the same `null` from the internal `Archive\PartXml`, so the same reader errors). Only a part that walk fully read, in UTF-8 or a declared ASCII-compatible encoding and with no `<!` other than a comment or CDATA, is then parsed with `LIBXML_PARSEHUGE`, so libxml's ceiling cannot refuse it first; anything else (UTF-16, other encodings) gets the strict parse as before. DOCTYPE refusal is unchanged, and no entity is substituted or external resource loaded on either path. Tests pin 257 / 258 through the walk, and parse a 1,000-deep part with the limit lifted to prove libxml is not what refuses. **Consumer action:** none.
- **A deleted paragraph mark is accepted as Word accepts it.** The default read, and every consumer that sees tracked changes accepted (`toMarkdownWithReport()`, `toPortable()`, `catalog()`, `describe()`), now joins a paragraph, heading or list item whose mark is deleted to the one after it (a paragraph, a heading, or a list's first item; a list's last item to a paragraph after the list), and the joined paragraph takes the FOLLOWING one's properties: type, level, alignment and list membership are in a paragraph's mark, and only the following one's survives. That follows the markup and is unverified against the standard: ECMA-376's "del (Deleted Paragraph)" says the content combines with the following paragraph, not whose properties survive. Before, "First" with a deleted mark and "Second" read as two paragraphs, and a deleted list item left an empty bullet. With nothing to join (the end of the body, a cell, a quote or a footnote, or a table next) the paragraph stays, or goes when accepting left it empty. A list item with nested items keeps its place. A read with `preserveTrackedChanges` keeps the mark as `revision.delete`, as before. **Consumer action:** none, unless you count paragraphs from the default read of a file with deleted paragraph marks: there are now fewer, as in Word after Accept All.
- **A moved passage is no longer read twice.** The default read accepts tracked changes, and AGENTS.md says a move lands at its destination, but the reader also kept the text at its source (`w:moveFrom`), so a moved sentence appeared in both places. It now appears once, at its destination, as Word's Accept All leaves it. **Consumer action:** none, unless you relied on the duplicate; a document read before this may hold the moved text twice.
- **Follow-up:** the Node port, `last-word-js` (`@particle-academy/last-word`), does not have `trackedChanges` or `refuseTrackedChanges` yet and still flattens revisions without a signal.

## [0.21.0] - 2026-11-14

### Added

- **Named images (CC-fancy-0039).** The host registers images with the writer by name, `toBytes($doc, ['images' => ['logo' => <PNG/JPEG bytes or data URL>, 'seal' => ['data' => ..., 'widthPx' => 150, 'heightPx' => 50, 'alt' => 'Acme Ltd']]])`, and the model places one with `{"type": "image", "src": "image:logo"}`: in the body, a footnote, or a header or footer that holds `blocks`, so a letterhead carries the logo. Resolved at write time to exactly what the same image as a data URL writes. A block's own `widthPx` / `heightPx` / `alt` win over the registered ones. `write()` and `layout()` take the same option.
- `imageLimits` (`maxBytes` 5 MiB, `maxWidthPx` and `maxHeightPx` 4096, `maxImages` 32 by default; positive integers): every image is checked as it is registered, its type from its leading bytes, its size before it is decoded, its pixel size from its header. A refused one throws the new `LastWord\Exceptions\ImageRefused`, whose `reason` is a stable code: `image_option_invalid`, `image_name_invalid`, `image_data_invalid`, `image_type_unsupported`, `image_too_large`, `image_dimensions_unreadable`, `image_dimensions_too_large`, `image_count_exceeded`, `image_limits_invalid`.
- `Agent::guide($options)` and `Agent::jsonSchema($options)` take `images` too: the guide gains a section listing each name with its type, pixel size, placed size and alt, and the image block's `src` pattern takes exactly those names. **Without images both are byte-for-byte what they were**, so the guide's shared hash and the `doc-model/shared` conformance rows do not move.
- `Agent::validate($doc, $options)` and `Agent::validateAndRepair($doc, $options)` take `images`: a name nobody registered is an error with `code: "image_unknown"`, and `toBytes()` throws `SchemaException` carrying it.
- Dev: `tests/fixtures/named-images.json`, shared byte for byte with the Node package (both pin its sha256): the images, four documents (body, letterhead with the logo, name and contact block in the header and a page-numbered footer, first-page letterhead, footnote and footer), the guide and schema text, every refusal and its code, and the sha256 of every part each document writes. Regenerated by `tests/Support/build-named-images.php`. `NamedImagesTest` also opens the letterhead in LibreOffice where it is installed.

### Changed

- **An image `src` starting `image:` is now a named image.** Without the `images` option such a src was refused as "not a PNG or JPEG data URL" and `validateAndRepair()` dropped the image; it is now an `image_unknown` error naming the registered images (or saying there are none), and repair keeps the block so the model can correct the name. **Consumer action:** none, unless you match validation messages for such a src; branch on `code` instead.

## [0.20.2] - 2026-11-10

### Changed

- **The agent guide (`Agent::guide()`) covers the whole Agent surface.** It gains a "Working from an existing document" section: `read` / `fromBytes` (and how a multi-section file reads since 0.20.0, with `unrepresented` explained as the source's, not the agent's, fault), `describe`, editing by ops instead of regenerating (`opSchema`, `reduce`, `diff`, `equivalent`), the markdown bridges and `toMarkdownWithReport`, `convertTemplate`, and the exchange surface (`fromPortable`, `validateContent`, `catalog`, `extract`, `toPortable`, `export`, `exportToolDefinition`). Step 3 of the procedure now names `validateAndRepair` and what it repairs. The Node and Python packages carry the same bytes. **Consumer action:** none; a guide-only change.

### Added

- Dev: `AgentGuideCoversTheApiTest` fails when a public `Agent` method exists that the guide never names as code, unless it is on the test's allowlist with a reason (today `guide` and `version`).
- Dev: `phpunit.xml` forces `DB_CONNECTION=sqlite` and `DB_DATABASE=:memory:` (env and server), so a shell pointing at a shared database can never reach it from this suite.

## [0.20.1] - 2026-11-04

### Security

- **A chart's cached number is read in linear time.** The pattern could backtrack badly on a very long run of digits in a hostile file's chart cache. Every value it read is still read the same. **Consumer action:** none.

## [0.20.0] - 2026-11-04

**What you must do: only if you read a `.docx` with more than one section, or wrote a page key straight on a break.** Otherwise a document writes exactly what it did, byte for byte, and reads what it did.

### Added

- **Mixed page orientation in `.docx`.** A `pageBreak` carrying `page` starts a new Word section: the vocabulary `fine-print` already has, with no new element and no `sections` key. `margins` merge side by side; every other key is replaced whole; `firstHeader` / `firstFooter` are never inherited; `page.background` on a break and `page` on a nested break are refused; `{"type": "pageBreak", "page": {}}` is valid. Each text width gets its own header and footer parts, because one-line bands hard-code tab stops and table bands a grid; the first stretch keeps `header1`-`header3` and `footer1`-`footer3`, so a document without such a break writes the same bytes. Later parts number from 5.
- `Schema::stretches()` and `Schema::isPageObject()`: the same reading of a document as `fine-print`'s.
- `describe()` says `Stretches: 3 (portrait, landscape, portrait)` for such a document.
- `layout()` lays each stretch out at its own page and text width. Each `pageList` entry gains `section`, `width` and `height`; `page` stays the first page's.

### Changed

- **BREAKING: `read()` of a multi-section file.** Top-level `page` is now the FIRST section (it was the last), and each later section is a `pageBreak` holding only what differs, instead of the blocks running together. **Consumer action:** if you relied on `page` being the last section, read it from the last break's `page`, or merge them with `Schema::stretches()`. A file with one section reads as before.
- **BREAKING: `pageBreak.page` is no longer refused**, and `validateAndRepair()` keeps it: a document that was `ok: false` for that reason alone is now written. **Consumer action:** none, unless you relied on the refusal; if you sent such documents to `fine-print` for that reason, you can now write them here.
- `validateAndRepair()` moves a page key written straight on a break into `page`, with a note, as `fine-print` does; a background goes, also with a note, and a `page` on a nested break or one that is not an object is removed with a note. Those were `ok: false` before. `validate()` still refuses all of them by name, and a top-level `sections`.
- `read()` reports more through `unrepresented`, kind `layout-not-preserved`: `w:cols` above 1, a page-number restart and a paper size other than letter, legal or A4 are dropped, as they always were, and now say so, in a one-section file too. `oddPage` / `evenPage` starts read as a break and a report; `continuous` with the same size and orientation reads as no break and a report. **Consumer action:** none; if you treat any report as a failure, a custom paper size now is one.
- `{section}` caches its section's number rather than 1 in each later section's part. Word computes it; LibreOffice shows the cached one.

### Security

- Every XML part of a file, read or carried, now goes through one gate
  (`Archive\PartXml`), which refuses a part declaring a DOCTYPE. A refused part reads as
  an unparsable one: `word/document.xml` throws as it does when malformed, an ODT part
  throws as it did, a template part throws `TemplateException`, and any other part reads
  as absent. **Consumer action:** none; no Word or ODF file has a DOCTYPE. A header part
  with one used to read as a one-line band and now reads as no header.
- A package whose `[Content_Types].xml` declares a DOCTYPE is refused whole, with
  `OfficeTemplateRefused` reason `refused_declaration`, as a macro-enabled template is.
  **Consumer action:** none, unless you branch on `reason`. A merely malformed one reads
  as it did.

### Removed

- The refusal `pageBreak.page is not implemented in last-word yet`, and the `/page` report counting flattened section breaks. **Consumer action:** none. `/page` still reports what the first section drops.

### Fixed

- The test suite no longer fills the temp folder: `tempnam(...) . '.docx'` left its placeholder behind, about 1,300 files a run, and each LibreOffice oracle case left its profile. Tests take paths from `lwTemp()` and `lwTempDir()`, deleted at shutdown. Nothing about the package changes.

## [0.19.0] - 2026-11-03

**What you must do: only if you write a table cell with a `colSpan` above 1000.**
That is far past what Word itself makes (Microsoft documents 63 columns). `validate()`
now refuses it and ``validateAndRepair()`` clamps it to 1000 with a note and keeps the text. Every other
document writes exactly what it did, byte for byte.

### Added

- `Schema::MAX_COL_SPAN` (1000), also the `maximum` of `colSpan` in `jsonSchema()`.

### Changed

- **BREAKING: `colSpan` above 1000 is a validation error**
  (`colSpan must be at most 1000`). **Consumer action:** none unless you write such
  a span; `validateAndRepair()` clamps it. `rowSpan` has no ceiling: nothing costs
  more than the rows that exist.

### Fixed

- `Layout\TableGrid` no longer spends memory on each slot a span covers, so a
  table's layout cost does not grow with its spans. Placement is unchanged.
- `toPortable()` / `extract()` refuse a table over the `columns` limit before
  padding its short rows, not after. The refusal is the same
  `content_too_many_columns`; on a table that was also malformed it now reports
  this code rather than `content_invalid`.

### Security

- A table cell's column span had no upper limit, so a very small document could
  cost memory out of proportion to its size in `toBytes()`, `write()`, `layout()`,
  `toPortable()` and `extract()`. The validator, the repairer, the writer, the
  layout and the `.docx` reader now all hold it to 1000. Reading a `.docx` clamps
  and keeps the text; it never refuses for this. **Consumer action:** upgrade,
  especially if you accept documents or `.docx` files from users or agents.

## [0.18.0] - 2026-11-03

**What you must do: only if your documents carry `pageBreak.orientation`,
`pageBreak.margins` (or any page key straight on a break) or a top-level
`sections`.** Those were silently ignored and are now errors. Remove them, or
use `pageBreak.page`, which `fine-print` honours for PDFs today and `last-word`
will honour in a later release. Until then `last-word` refuses it. A document
without those keys writes exactly what 0.17.0 wrote, byte for byte.

### Changed

- **BREAKING: `pageBreak.orientation`, `pageBreak.margins`, `.size`, `.header`,
  `.footer`, `.firstHeader`, `.firstFooter`, `.evenHeader`, `.evenFooter`,
  `.background`, `.border` and a top-level `sections` were silently ignored and
  are now errors.** The document came out all portrait and looked fine, with no
  word that the request had been lost. The message names the form to use:
  `a pageBreak has no orientation key; use pageBreak.page`, and
  `there is no sections key; use pageBreak.page`. Every other extra key on a break
  stays lenient: agents decorate. **Consumer action:** remove those keys, or for
  mixed pages use `pageBreak.page`, which is not honoured here until a later
  release (below).

### Added

- **`pageBreak.page` is refused until it can be written** (mixed page orientation,
  stage 1): `pageBreak.page is not implemented in last-word yet; remove page to
  keep one page setup, or write this document as a PDF with fine-print`. It is part
  of a vocabulary `fine-print` ships first, and this keeps a document that needs it
  from losing it here. It applies at any depth, to `validate`, `toBytes`, `write`
  and `layout`.
- **Reading a file with section breaks now says what it flattened.** `read()` has
  always taken one page setup from such a file, the last section's, silently. It
  now adds `unrepresented: [{where: "/page", kind: "layout-not-preserved", count}]`,
  `count` being the section breaks lost, and `describe()` gains a line for it. Not
  breaking: blocks, `page` and everything else read as before, and the key appears
  only on such a file. A later release reads the sections themselves.

### Fixed

- **`validateAndRepair` no longer deletes what it was about to refuse.** Repair
  rewrote every break to `{"type": "pageBreak"}`, so with any unrelated repair in
  the document, a break carrying `page` or a near-miss key would have come back
  `ok: true` with the key gone. Those keys now stay, and the result is `ok: false`.
  Other extra keys on a break are still stripped by repair, as before.

## [0.17.0] - 2026-11-01

**What you must do: nothing.** One new method; nothing existing changed. It is
PHP-first: `last-word-js` and `last-word-py` do not have `layout()` yet.

### Added

- **`Agent::layout($doc, $options = [])`: the page count, computed without a
  browser** (MOIC, 2026-11-01). Returns `pages` (int), `pageStarts` (per page,
  the index of the top-level block it starts with; `null` for an empty page),
  `pageList` (per page: its blocks, whether the first continues from the page
  before, its footnote numbers, body `used` / `capacity` in points and `fill`
  0..1), `page` (size, width, height) and `font`, plus `approximate`: what it
  could only estimate (a font other than Calibri, code, a character Carlito
  lacks, a date or time field). An empty `approximate` means exact.
  - It is the pagination `@particle-academy/last-word-ui` 0.3.0 draws, which
    renders Calibri and unspecified text in a bundled Carlito. The same rules,
    in PHP: greedy line breaking on Carlito's advance widths per run (size,
    bold, italic, letter spacing), the viewer's spacing defaults, headings with
    keep-with-next, list indents, quotes, tables (column weights, collapsed
    borders, row heights, the header row repeated, rows never split),
    footnotes taking room on their mark's page, widow and orphan control, and
    the page model: size, orientation, margins, header and footer distances,
    and one body height per page class (page 1, even, odd) from the bands each
    draws.
  - Takes the same options as `toBytes()`. With a `template`, the document is
    laid out as it reads back after writing (that is what the viewer is
    given), so a letterhead taken with `templateParts` and
    `templateFirstPageOnly` costs page 1 its real height. Taking the
    template's `styles` can bring its font (the test letterhead brings
    Garamond); `approximate` then says so.
  - Agreement: on the shared fixtures
    (`tests/fixtures/layout/viewer-agreement.json`: MOIC's ~570-word
    letterhead memo, on a band and on a template, its ~860-word letter,
    footnotes, a 70-row table, keep-with-next, first/even bands, edge cases),
    the page count and every page start equal the viewer's in Chromium, and so
    does every measured input: each block height, line breakpoint, table row,
    band and footnote height, and footnote mark position.
  - `resources/layout/carlito.json`: Carlito 1.104's advance widths (every BMP
    codepoint it maps, four styles), derived from the font files (the sha256 of
    each is in its `provenance`), and the line-box heights measured in
    Chromium. `LastWord\Layout\PageLayout::measure()` returns the measured
    input, for tracing a disagreement block by block.
- Agent guide: measure the length with `layout()` rather than a word count
  (the guide's bytes and hash changed; copy them into the Node and Python
  packages at their next release). New sha256:
  `cb47bdfa50116a89f5b046f044728abbee2b0455dd5dd6ecb16ef15600db1e72`.

## [0.16.0] - 2026-11-01

**What you must do: nothing, unless you want a first-page letterhead, first or
even bands, the new header/footer fields or `meta.author`.** With
`templateFirstPageOnly` absent or `false`, no variant band, no `meta` and none of
the new tokens, every document writes exactly what 0.15.0 wrote, part for part
(pinned by part digests taken from released 0.15.0). Two read-side changes and
one write-side change can touch an existing document; see Changed. Release
order: **`fancy-conformance` 0.41.0 first** (this package's dev dependency is
pinned to it exactly; nothing at runtime depends on it).

### Added

- **The letterhead on the first page only: `templateFirstPageOnly`** (MOIC,
  2026-11-01). A write option beside `templateParts`, boolean, default `false`.
  When `true`, the template header and footer that `templateParts` takes become
  Word's FIRST-page header and footer (`w:titlePg` on): the template's own
  first-page part when its `w:titlePg` is on and it has one, otherwise its
  default part; never its even part. Later pages get the document's own
  `page.header` / `page.footer`, or nothing. A document `page.firstHeader` /
  `page.firstFooter` still wins over the template's for that kind. The carried
  part is `word/{kind}4.xml` (`rIdTpl{Kind}4`). A non-boolean value throws
  `TemplateException`; ignored without a `template`.
- **First-page and even-page bands: `page.firstHeader`, `page.firstFooter`,
  `page.evenHeader`, `page.evenFooter`**, each the same shape as `page.header`
  (a one-line band or a `{blocks}` band). `page.header` stays "every page"; with
  a `firstHeader` it is every page but the first, with an `evenHeader` the odd
  pages. A kind with no variant shows its default on those pages too. An empty
  variant (`{"blocks": []}`) blanks that page when the kind has a default band.
  Written as Word's `first` / `even` header references (`w:titlePg`,
  `w:evenAndOddHeaders` in settings), parts numbered by slot: `{kind}1.xml`
  default (unchanged), `{kind}2.xml` first, `{kind}3.xml` even. `read()` returns
  them from any producer, so a first-page-only letterhead reads as
  `firstHeader` with no `header`. Footnotes stay refused in every band.
- **Field tokens in header and footer text**: `{section}`, `{sectionpages}`,
  `{author}`, `{title}`, `{filename}`, `{date}`, `{time}`, and
  `{date:FORMAT}` / `{time:FORMAT}` with a Word date-time picture (one or more
  characters, none of `{`, `}`, `"` or a backslash), beside `{page}` /
  `{pages}`. Each is a live complex field, written by the same code `{page}`
  already used. The cached result is deterministic: `1` for page and section
  numbers; `meta.author` and the `title` for AUTHOR and TITLE; nothing for DATE,
  TIME and FILENAME (no clock: the same document still writes the same bytes).
  Without a picture, DATE and TIME show in the reader's locale. Anything else in
  braces stays literal, and every token stays literal in the body. `read()`
  returns any producer's field as its token. `Schema::FIELD_TOKEN`,
  `Schema::splitFieldTokens()` and `Schema::fieldTokenOf()` are the grammar.
- **`meta.author`**: `docProps/core.xml` `dc:creator`, written after
  `dc:title` and read back. The title stays the top-level `title`; there is no
  `meta.title` (validation refuses it and `validateAndRepair` moves it to
  `title`), so `dc:title` has one slot.
- `Schema::PAGE_BANDS` / `Schema::PAGE_BAND_SLOTS`; `describe()` lists blocks
  in every band.
- Agent guide: the first-page band, the letterhead option and the field tokens
  (the guide's bytes and hash changed; the Node and Python packages carry the
  same bytes). New sha256:
  `6d70d774cf630c0c40813d70ddd00191cc8a0b57a2cd3c603cae54f64a9501fa`.

### Changed

- **`read()` of a document with `w:titlePg` on, or `w:evenAndOddHeaders` on,
  now returns `firstHeader` / `firstFooter` / `evenHeader` / `evenFooter`.**
  Before, only the default band was read and the first/even ones were lost.
  Consumer action: none to keep working; a document read and written back now
  keeps its different first page. If you compared `page` keys exactly, expect
  the new ones.
- **`read()` of a SECTIONPAGES field now returns `{sectionpages}`** (it was
  `{pages}`). Consumer action: none; in a one-section document both show the
  same number, and writing `{sectionpages}` back writes SECTIONPAGES again.
- **A header or footer whose text already contained one of the new tokens
  literally** (say `{date}`) now writes a live field there. Consumer action:
  only if you meant the braces literally; write `{Date}` or another
  non-token spelling.

### Fixed

- A field that is not a token, in a one-line header or footer from another
  producer (a STYLEREF, say), lost its cached result on read; it now keeps it
  as text, as a `{blocks}` band already did.

### Notes

- `particle-academy/fancy-conformance` (require-dev) is pinned exactly at
  `0.41.0`: `last-word/docx-constructs` rows 0054-0079 pin the letterhead
  option, the band variants, the field tokens and `meta` for all three engines,
  with new functions `bandParts`, `bandFields` and `coreProps` and a row input
  of `{doc, template?, options?}` (the template is a document model).
- LibreOffice 26 (build 8221e31) renders a `templateFirstPageOnly` letterhead on page one only
  (the logo drawn on page 1 and on no other) with the document's own header
  after it, and computes every new field on load.

### PARITY

- The Node (`@particle-academy/last-word`) and Python ports have none of this
  yet. They mirror it by bumping to fancy-conformance 0.41.0, passing rows
  0054-0079 (harness: pass `input`, write `input.template` and pass it with
  `input.options`), implementing the three extractors, and copying the agent
  guide bytes and hash. `doc-model/shared` 0001 and 0002 record `meta` and the
  four variants as last-word-only.

## [0.15.0] - 2026-11-01

**What you must do: nothing, unless you want footnotes or the header/footer
distances.** No existing document writes or reads differently: a document
without a footnote is byte-identical, and `read()` output is unchanged for every
file that has no footnotes and default header/footer distances. Release order:
**`fancy-conformance` 0.40.0 first** (this package's dev dependency is pinned to
it exactly; nothing at runtime depends on it).

### Added

- **Footnotes** (MOIC, 2026-11-01). A footnote is a RUN placed where the mark
  goes: `{"text": "", "footnote": {"blocks": [...]}}`, its blocks the body's
  vocabulary less `chart` and `pageBreak`. Word numbers the marks in document
  order; the model carries no number. Allowed in headings, paragraphs, list
  items, table cells and quotes; refused in a header or footer and inside
  another footnote (Word has neither). `validateAndRepair` sets a missing `text`
  to `""`, moves text typed on the mark into a run before it, wraps a string or a
  bare list of blocks, and drops a misplaced footnote with a note.
  - `toBytes` writes `word/footnotes.xml` with the separator (`w:id` -1) and
    continuation separator (0) Word requires, `w:footnotePr` naming them in
    `settings.xml`, a `FootnoteReference`-styled `w:footnoteReference` run, the
    relationship and content type, the `FootnoteText` / `FootnoteReference`
    styles (only when a footnote exists; a template's own definitions win), and
    `word/_rels/footnotes.xml.rels` for a footnote's links and images.
    LibreOffice renders the notes at the foot of the page, under the separator
    rule and above the footer, and its own `.docx` export of the file reads back
    with every footnote.
  - `read()` returns the same run for a `.docx` footnote from any producer: any
    ids, Word's separators and continuation notices skipped, the space after a
    footnote's own number stripped, a run holding text and a reference split in
    two. A reference whose footnote is missing reads as nothing. A footnotes part
    declaring a DOCTYPE is not read.
  - Agent guide: one idiom and example (the guide's bytes and hash changed; the
    Node and Python packages carry the same bytes).
- **Header and footer distances: `page.margins.header` / `page.margins.footer`**,
  points from the page edge to the header and to the footer (`w:pgMar` `header` /
  `footer`; 36 by default). Written and read symmetrically, and they override a
  template's distances field by field, as the four sides already did.
- **`Schema::pageMargins($doc)`**: all four margins and both distances, defaults
  filled in, for a paged viewer. `Schema::PAGE_MARGIN_DEFAULT` (72) and
  `Schema::PAGE_BAND_DISTANCE_DEFAULT` (36) name the defaults.

### Notes

- **The margin rule is unchanged, and now documented.** `read()` omits any margin
  equal to its default (72pt a side, now also 36pt a distance) and omits `page`
  when nothing differs, so "no bottom margin" in a read document means one inch,
  not none. Emitting every side would have changed the read output of every
  existing document and fixture. **Consumer action for a viewer:** resolve with
  `Schema::pageMargins()` (or the same defaults in your language) instead of
  treating an absent margin as zero.
- **Not covered yet:** the `.doc`, `.odt` and `.rtf` readers still skip footnotes
  (as they always have; this release did not change them). Markdown, HTML,
  plain-text and portable export do not carry footnotes: the mark vanishes there
  and the footnote's text is not exported.
- `particle-academy/fancy-conformance` (require-dev) is pinned exactly at `0.40.0`:
  `last-word/docx-constructs` rows 0045-0053 pin the footnote and page-geometry
  contract for all three engines, and `doc-model/shared` 0006 records `footnote`
  as a last-word-only run property.

### PARITY

- The Node (`@particle-academy/last-word`) and Python ports have none of this
  yet. They mirror it by bumping to fancy-conformance 0.40.0 and passing rows
  0045-0053 (with the new `footnotesPart` extractor) and copying the agent guide
  bytes and hash.

## [0.14.0] - 2026-10-29

### Added

- **Headers and footers that hold blocks, so a read letterhead keeps its logo**
  (last-word#6). `page.header` / `page.footer` may now be `{blocks: [...]}` in the body's
  own block vocabulary (less `chart` and `pageBreak`, at any depth, and `portable`)
  instead of the one-line `{left, center, right, size, color}` band. The two forms never
  mix: a band with both is a validation error. In a blocks band, `{page}` and `{pages}` in
  run text are live page fields, as in a band.
  - **`read()` output changes only for headers and footers it could not hold before.**
    A header or footer that is one paragraph of text and nothing else reads exactly as it
    did. One that held a picture, several paragraphs, a table or a content control (Word's
    own "Page X of Y" footer is one) now comes back as `{blocks}`: the logo as an image
    block with a `data:` URL like a body image, PAGE / NUMPAGES as `{page}` / `{pages}`.
    Those documents were the lossy ones: their logo or extra lines were reported under
    `unrepresented` and dropped. `unrepresented` now lists only what blocks cannot hold
    either (VML pictures, embedded objects, GIF / EMF and other non-PNG/JPEG images,
    linked or oversized images, text boxes as `image`; charts as `chart`).
    **Consumer action:** if you read `page.header.left` (or `center` / `right`), also
    accept `page.header.blocks`; a viewer draws it like any other blocks. If you write a
    read document back onto its own original with `templateParts`, keep dropping
    `page.header` / `page.footer` first, as before. Without a template, leave them in:
    the logo and address now write back on their own.
  - `toBytes` writes a blocks band through the body's block renderer into `header1.xml` /
    `footer1.xml`, wrapped in a `lastword:band` content control (so a one-paragraph blocks
    band reads back as blocks), with the part's own relationships file. Media names, drawing
    ids and relationship ids cannot collide with the body's or with a `templateParts`
    letterhead's, and the document's own band still replaces the template's.
  - Hardening equal to 0.13.0's letterhead media, on both paths: a header or footer image
    must be PNG or JPEG by its leading bytes and its declared type, at most 16 MiB each and
    32 MiB across the header and footer. On read, a linked picture is never read (nothing
    is fetched) and a header part over 2 MiB or declaring a DOCTYPE is not read as blocks.
    A non-`data:` image `src` is refused by validation and, unvalidated, written as its alt
    text, never fetched.
  - `validateAndRepair` drops a `chart`, `pageBreak` or `portable` block from a band with a
    note. `describe()` prints a blocks band (`Page header: 3 blocks (1 image, 2
    paragraph)`). `diff` / `reduce` carry a band change as one `doc.set` of `page`, and
    `diff($d, read(toBytes($d)))` stays `[]`. `catalog` / `extract` are unchanged: page
    furniture is not content.
  - The JSON Schema gains `$defs.blocksBand`; `page.header` / `page.footer` are
    `oneOf [band, blocksBand]`. `$defs.band` is unchanged.

## [0.13.0] - 2026-10-28

### Added

- **Keep a customer's letterhead: `templateParts`** (last-word#5). `toBytes` / `write` take
  `['template' => $docxOrDotx, 'templateParts' => ['styles', 'headers', 'footers', 'page']]`:
  the template's header and footer parts (default, first-page and even-page) and their
  images are copied byte for byte, on every page, and its page size, orientation, margins
  and header/footer distances are used. The template's BODY is never taken, so a letterhead
  that arrives as a `.docx` with a sample letter in it is fine. **Nothing to do to keep
  today's behaviour:** without `templateParts` (or with `['styles']`) the output is
  byte-identical to 0.12.0.
  - Precedence: the document wins field by field. `page.header` / `page.footer` replace
    the template's of that kind, all variants; `page.size`, `page.orientation` and each
    margin override that one value. Write-back onto the original: drop the `page.header` /
    `page.footer` that `read()` filled in, or they win.
  - Hostile input is refused with `TemplateException`, never degraded: DOCTYPEs, oversized
    parts or images, external links other than http/https/mailto hyperlinks (an externally
    linked image is refused, never fetched), embedded objects, images that are not
    PNG/JPEG/GIF/BMP/TIFF/EMF/WMF by extension AND leading bytes (no SVG), fields that pull
    content in (INCLUDEPICTURE, INCLUDETEXT, LINK, DDE, DDEAUTO, IMPORT), VML URL
    attributes, undeclared relationship ids. An unknown `templateParts` name throws.
- **`read()` reports header and footer content a band cannot hold**, as
  `unrepresented: [{where, kind, count}]` (`image`, `nested-block`), and `describe()`
  prints it. A letterhead logo was dropped silently before. Present only when there is
  something to report.

### Security

- **The `template` option now refuses a DOCTYPE in the template's `styles.xml` or
  theme.** These parts are copied into the output unchanged, and until now they
  were only scanned for style ids. A Word package never legitimately carries a
  DOCTYPE, and an internal subset is the entry point for entity expansion, so
  it is refused like every other template part. **Consumer action: none**,
  unless you pass hand-made templates that declare a DOCTYPE, which now throw
  `TemplateException`.

## [0.12.0] - 2026-10-27

Document exchange, step 4 of the approved plan (`.ai/plans/document-exchange-and-export.md`),
to fancy-conformance 0.37.0's `suites/exchange/SPEC.md`.

### Added

- **Portable content out: `Agent::catalog($input)` and `Agent::extract($input, $selector, $options)`.**
  `catalog` lists headings (`{index, level, text, selector}`, the selector grabbing the
  heading's section) and tables (`{table, index, rows, columns, headerRows, heading,
  selector}`). `extract` returns `{ok: true, content, report}`: selectors `{table: n}`,
  `{underHeading: "Results", nth: 0}` and `{blocks: [a, b]}` (0-based, inclusive), or null
  for the whole document. Reads .docx, .doc, .odt and .rtf (bytes or a path), or a Doc you
  hold; unreadable input is `{ok: false, refused: {reason}}` (`not_a_document`, `corrupt`,
  or an archive/template refusal code), never an exception. Not gated: it is a read.
- **Guarded extraction.** Every string taken from the document is stripped of invisible,
  bidi-control and Unicode tag characters (fine-print's `AgentReadGuard::INVISIBLE`), one
  `invisible-chars` finding per run removed. Links outside http, https and mailto are
  removed and reported `link`, their text kept. **Reports never carry document text**:
  every `where` is a JSON Pointer built from indexes.
- **Portable content in: `Agent::fromPortable($content)`** and an inline
  `{"type": "portable", "content": ...}` block wherever a block may go (the document, a
  quote, a table cell). `validate` checks it closed and against the exchange limits;
  `validateAndRepair`, `toBytes` and `write` expand it deterministically. Tables keep header
  rows, spans and widths, numeric columns are right-aligned, and formulas are never
  carried (`formula-as-value`). Invalid content is refused, never repaired.
  `Agent::toPortable($doc, $selector)` and `Agent::validateContent($content)` are the pure
  halves. `LastWord\Exchange\*` holds them; the classes shared with fine-print 0.5.0
  (`Content`, `Report`, `FromPortable`, `Portable`, `ExportPolicy`) are kept in step with it.
- **`Agent::toMarkdownWithReport($doc)`**: the markdown bridge with a report. What
  `ToMarkdown` used to drop silently (underline, colour, size, font, alignment and spacing,
  cell styling, spans, nested blocks in cells, extra header rows, line breaks, image size)
  is now reported by kind and located; a chart is `chart-as-table`. The markdown is the
  same string `toMarkdown()` returns, so the `fromMarkdown` fixpoint is untouched.
- **Exports, off by default: `Agent::export($input, $target, $options, $policy)`** with a
  host-built `LastWord\Exchange\ExportPolicy`. Targets `markdown` (the bridge, guarded,
  unsafe links removed), `text`, `html` (new: every string escaped, no scripts or event
  handlers, links only http/https/mailto with `rel="noopener noreferrer"`, images as
  PNG/JPEG data URIs) and `docx` (from .doc, .odt, .rtf). A null policy or an empty `allow`
  enables nothing; an `allow` among the agent's options throws `OptionsInvalid`. Refusals
  in `exchange/policy` order: `export_unsupported`, `export_disabled`, `export_unavailable`,
  `export_refused` (with the reader's `cause`), then a limit code. **`pdf` answers
  `export_unavailable` (`missing: fine-print`)** until the PDF bridge (plan step 6), and is
  never listed by `Agent::exportToolDefinition($policy)`, whose `target` enum shows only
  enabled targets.
- **`page.background` and `page.border`** (owner decision 11), with fine-print 0.3.0's
  meaning: a page colour, and a frame `inset` points from the page edge (24 by default),
  `width` across (0.5; a double is two rules of a third each), `color` (black), `style`
  single|double|dashed|dotted|none. Written as `w:background` (plus
  `w:displayBackgroundShape` in a new `word/settings.xml`, without which Word and
  LibreOffice ignore it) and `w:pgBorders`, measured from the page up to Word's 31pt
  limit and from the text beyond it. Read back by `read()`. Validated like fine-print's
  (including a frame that leaves no room inside it); `validateAndRepair` removes an invalid
  one with a note. Checked with LibreOffice 26.2 as an oracle: it opens the file with the
  page colour, the frame at the inset, and the text where the margins put it.
- `doc-model/shared` rows 0002 and 0003 now pass for last-word: its page field set is
  fine-print's.

### Changed

- **`jsonSchema()`: `blocks` (and quote and cell `blocks`) now reference
  `$defs.blockOrPortable`**, which is `$defs.block` or `$defs.portable`. `$defs.block` is
  unchanged and is still the document model; nothing to do unless you resolved the
  `blocks.items` reference by hand.
- `validateAndRepair()` returns a `report` key when it expanded a portable block, and an
  `errors` note per expansion. Without portable blocks its output is unchanged.
- **A document whose `page.background` or `page.border` is malformed now fails
  `validate()`**; both keys used to be ignored. `validateAndRepair()` removes them with a
  note, so a repair loop needs no change.
- **`read()` now returns `page.background` / `page.border`** for a .docx that has a page
  colour or a uniform page border (a Word document authored with them included). Documents
  without them read exactly as before.
- Documents without the new page keys write byte-identical files: `settings.xml` is added
  only for a page colour.
- `particle-academy/fancy-conformance` (require-dev) is pinned EXACTLY at `0.37.0`, and a
  test asserts the pin. The new `tests/Unit/Exchange/ConformanceTest.php` runs every
  exchange suite whose manifest names last-word PHP (186 rows) plus last-word's half of
  `doc-model/shared` (20 rows), and fails if the manifests name a suite it does not run.

### PARITY

- The Node (`@particle-academy/last-word`) and Python ports have none of this yet; they are
  plan step 8. Until then both are PHP-only: the ports' validators refuse a `portable`
  block as an unknown block type, and ignore `page.background` / `page.border`, so the
  same document writes there without the decoration.

## [0.11.0] - 2026-10-27

### Added

- **Word `.dotx` and LibreOffice `.ott` templates.** `Agent::read()` reads them
  exactly as their `.docx` / `.odt` twins and adds `"sourceKind": "template"`.
  Document reads are unchanged and carry no `sourceKind` key, so nothing to do
  unless you want to tell the two apart.
- **`Agent::convertTemplate($bytesOrPath, $to = null)`** and the
  `vendor/bin/last-word template:convert <in> <out> [--to=document|template] [--force]`
  CLI turn a template into its document twin and back. Only the declaration is
  rewritten: the main part's content-type value (OOXML), or the `mimetype`
  entry plus the manifest root's `media-type` (ODF 1.3 Part 2 section 3.3
  requires them to agree). Every other zip member is copied as its original
  record, byte for byte; `mimetype` stays first and stored.
- `LastWord\Exceptions\OfficeTemplateRefused` with a constant `reason`.

### Changed

- **A macro-enabled template (`.dotm`) is now refused** with
  `OfficeTemplateRefused('macro_enabled')`; it used to be read as a document
  with its VBA silently ignored. So is a `.dotx` carrying a `vbaProject.bin`.
  A `.docm` still reads as before but is never converted. Re-save a `.dotm` as
  `.dotx` if you need it read.
- A package that declares a template of another family (a PowerPoint or Excel
  template type, an ODF `presentation-template`, a `text-template` whose body is
  a spreadsheet) is refused with `family_mismatch` instead of being read as
  whatever its parts looked like.

## [0.10.1] - 2026-10-26

### Security

- Bound document and template file reads before allocation. DOCX, ODT and
  template archive reads now reject excessive expansion, duplicate or unsafe
  names, corrupt sizes/CRC, inconsistent ZIP metadata and truncation with
  `LastWord\Exceptions\ArchiveRefused`. Templates keep `TemplateException`, with
  the typed refusal available through `getPrevious()`. Valid fixture payloads
  and reader projections remain unchanged; no new dependency.

## [0.10.0] - 2026-10-20

A minor release. Pre-1.0, breaking changes may land in a minor; this one has none.

### Added

- **A native `chart` block** (last-word#4). Bar (vertical columns or horizontal
  bars), line and pie charts are written as real Word charts: a
  `word/charts/chartN.xml` part inline in the text, with an embedded workbook so
  Word's "Edit Data" opens the numbers. Before this a report that needed a chart
  could only offer a table. The block takes an Apache ECharts `option`, the
  same field dark-slide's chart element takes, so one prompt teaches charts in
  both formats and a chart moves from a deck into a report unchanged:
  `{"type": "chart", "option": {"xAxis": {"type": "category", "data": ["Q1", "Q2"]}, "yAxis": {"type": "value", "name": "USD (k)"}, "series": [{"type": "bar", "name": "Revenue", "data": [120, 135]}]}, "numberFormat": "#,##0"}`.
  A category `yAxis` gives horizontal bars, as it does in ECharts; a series
  `stack` stacks bars; `label.show` draws data labels; `itemStyle.color` and
  `option.color` colour a series, a slice or one highlighted point; `title`,
  `legend` and each axis `name` are honoured. Sized by `widthPx` / `heightPx`,
  or `width` as a percentage of the text column, or the full column at 0.6 of
  its width as tall. `numberFormat` is an Excel number format for the value
  axis, the data labels and the workbook. `alt` is the alternative text.
- **The reader reads charts back** into the same block, in a canonical form:
  colours come back on each series (`itemStyle.color`, omitted when it is the
  default palette's), stacking as `stack: "total"`, the legend as
  `{"show": true}`, a percentage width as the `widthPx` / `heightPx` it resolved
  to. A chart it cannot map (radar, scatter, 3-D, a damaged part) is skipped,
  never a failed read.
- **Agents learn it from the package**: `Agent::validate()` checks a chart and
  says how to fix it; `Agent::validateAndRepair()` converts the
  `{chartType, categories, series: [{name, values, color}]}` shorthand and
  `series[].values` into the ECharts form; `Agent::jsonSchema()` publishes the
  block; `Agent::guide()` teaches it (the guide's hash moves in all three
  engines). `Agent::toMarkdown()` renders a chart as its data table.
- Not supported, and a validation error rather than a silent placeholder:
  scatter (dark-slide draws it), area and combination charts.

**Nothing to do**: a document without a chart writes byte-identical output.
Lands with `@particle-academy/last-word` 0.10.0 and `fancy-last-word` 0.6.0;
every chart part, the embedded workbook's included, is byte-identical across
the three engines.

## [0.9.0] - 2026-10-19

### Added

- **An agent guide ships with the package: `agent-guide/professional-documents.md`, and
  `LastWord\Agent::guide()` returns it.** What makes a document professional and the schema
  idioms that produce it, distilled from rubric-judged agent builds in the
  Fancy document lab: every rule in it moved a measured score. Give it to a
  model together with the JSON schema; it works with any agent loop. The same
  bytes ship in the PHP, Node and Python packages (a test in each pins the
  hash). **Nothing to do**; nothing else changed.

## [0.8.0] - 2026-10-19

### Added

- **Running headers and footers with live page numbers**: `page.header` and
  `page.footer`, each one line with `left`, `center` and `right` slots (plus
  optional `size` and `color`). `{page}` and `{pages}` become PAGE and NUMPAGES
  fields, so "Page {page} of {pages}" stays true when the document is edited:
  `{"page": {"footer": {"left": "Q3 Board Memo | Confidential", "right": "Page {page} of {pages}"}}}`.
  9pt grey by default. The reader reads them back, including Word's own
  simple and complex page fields. Every multi-page document agents built for
  review was marked down for having no page numbers, and there was no way to
  ask for one. **Nothing to do**: a document without them is byte-identical.
  Lands with `@particle-academy/last-word` 0.8.0 and `fancy-last-word` 0.4.0;
  parity holds.

## [0.7.0] - 2026-10-07

### Added

- **`['template' => $dotxBytesOrPath]` on `Agent::toBytes()` and
  `Agent::write()` — render onto a house template** (last-word#3). Reported by a
  consumer generating customer-facing sales collateral: the writer produced a
  structurally correct `.docx` and a human still had to re-apply the house style,
  which they described as most of its value gone.

  **Binds by style name, with nothing to configure.** The document model already
  uses Word's own style ids, so a template defining `Normal`, `Title`,
  `Heading1..n`, `Quote`, `ListParagraph` and `Hyperlink` binds on its own. The
  template's `word/styles.xml` and `word/theme/theme1.xml` are carried verbatim;
  definitions the template lacks — `CodeBlock`, `InlineCode`, heading levels it
  omits — are supplied from the built-in set, because a `w:pStyle` naming an
  undefined style renders UNSTYLED in Word rather than erroring.

  The theme travels with the styles deliberately: a style naming a theme colour or
  font resolves against whatever theme is in the package, so styles-without-theme
  would give the template's structure in the default's colours.

  **Not taken from the template**, and each for a reason rather than an oversight:
  `w:sectPr` (page size, margins, headers, footers) lives in `document.xml`, which
  the writer owns; `word/numbering.xml` would repoint every list, since
  `document.xml` references numbering ids this package defines; `word/settings.xml`
  is mostly `w:rsid` revision history and would make output depend on a template's
  editing past. So list markers and page setup are still ours and the typography,
  colours and theme are the template's. **A cover page is not in this release.**

  **Nothing changes for callers who do not pass it** — the built-in look is
  byte-for-byte what it was, which the determinism and parity suites check.

- **`TemplateException`**, thrown when a template is not a readable package or has
  no `word/styles.xml`. It REFUSES rather than falling back, because a document
  that silently comes out in the built-in style is the exact failure the option
  exists to end. It also gives a host a way to validate a customer-supplied
  template at upload rather than at render.

### Changed

- **The tag workflow is now `.github/workflows/publish.yml`, named `Publish`**
  (it was `release-gate.yml`, "Release gate"). Every Particle-Academy package
  publishes from that file under that name. What it does is unchanged: on a
  `v*` tag it checks that `CHANGELOG.md` has an entry for the version and that
  the entry is the newest one. Packagist syncs from the tag and never reads the
  workflow file, so nothing about how a release reaches Composer changes.

  **What you must do:** nothing. Only a script that looks runs up by the old
  file (`gh run list --workflow=release-gate.yml`) needs `publish.yml` instead.

## 0.6.3 — 2026-09-14

### Fixed

Found by porting the ops to Node (last-word-js 0.6.0), each with a test that
fails against 0.6.2:

- **A document with a numeric top-level key lost its small diff (a 0.6.2
  regression).** PHP stores the key `"5"` as the int 5, `diff()` emitted
  `doc.set` with `key: 5`, and 0.6.2's reducer skips non-string keys, so the
  replay check failed and the whole diff became `doc.replace`. The key is now
  emitted as a string. 0.6.2's changelog said diff keys were always strings;
  they were not until now.
- **An insert whose path named a list by a key turned the list into a map.**
  `/blocks/blocks` set a key `blocks` on the top-level block list. A list is
  reached by position only; such a path is skipped.
- **`opSchema()` accepted an empty `doc.set` key**, which the reducer refuses.

  **What you must do:** nothing.

## 0.6.2 — 2026-09-14

### Fixed

- **An op with a position that is not a number edited the first item.**
  `blocks.remove` with `index: "abc"` removed block 0, because `(int) "abc"` is 0;
  so did `replace`, `move` and `insert` with a non-numeric `index`, `from` or
  `to`. Such ops are now skipped. Ints and digit strings still work.
- **`doc.set` with a non-string `key` set a key `"1"`** (`(string) true`). It is
  skipped. So is an op whose `op` or `path` is not a string, which previously
  cast an array to `"Array"` with a warning.

  **What you must do:** nothing. Ops from `diff()` always carry int positions
  and string keys.

## 0.6.1 — 2026-09-14

### Fixed

- **`diff()` could call two different values the same.** Its equality check
  encoded values to JSON and returned `""` for anything JSON cannot hold (invalid
  UTF-8, NAN, INF), so two different such values compared as equal and a change
  could go unrecorded. It now throws `JsonException`. Found in holy-sheet's
  identical helper by its Python port.

  **What you must do:** nothing.

## 0.6.0 — 2026-09-14

### Added

- **`Agent::diff()`, `Agent::reduce()`, `Agent::opSchema()` and `Agent::equivalent()`:
  a document's versions stored as ops** (last-word#2). A version history cannot
  keep a .docx per edit, hashing the bytes cannot keep a one-word edit small
  (it is a zip), and diffing `toMarkdown()` output would lose run formatting,
  tables and page breaks on restore. The diff is over Last Word's own model.
  - `reduce($a, diff($a, $b))` equals `$b`, key order aside. The ops are verified
    by replaying them; ops that do not reproduce `$b` become one `doc.replace`.
  - Every list is aligned by content: the top-level blocks, a quote's blocks, a
    list's items and their children, a table's rows, a row's cells and a cell's
    blocks. Rewording one paragraph is one `blocks.replace` at its own path, even
    inside a table cell; moving one is one `blocks.move`. A container whose own
    properties changed is replaced whole.
  - Documents that write the same file diff to `[]`, so a save without a change
    records nothing, even where the reader normalises (merged runs, a header
    row's bold, a dropped empty paragraph).
  - Blocks have no ids, so ops address a list by JSON Pointer and an item by
    index: `blocks.*`, `items.*`, `rows.*` and `cells.*`, each with
    `insert`/`remove`/`move`/`replace`, plus `doc.set` and `doc.replace`.

  **What you must do:** nothing. This only adds methods.

## 0.5.0 — 2026-09-13

### Added

- **`Agent::read()` reads legacy Word `.doc` (Word 97-2003)** (last-word#1).
  0.4 refused it by name, which was honest and left a host with nothing to give
  a model. The compound-file container (MS-CFB) and the Word binary format
  (MS-DOC) are read by code in this package; there is no new dependency.

  What comes through: paragraph text from every piece of the piece table
  (fast-saved files included, 8-bit and UTF-16 pieces), headings by the style's
  built-in identifier (so "Überschrift 1" is still a heading), directly applied
  bold / italic / underline / strike, hyperlinks from `HYPERLINK` fields (other
  fields keep their displayed result), bulleted and numbered lists with nesting,
  tables with header rows, and page breaks.

  What does not: formatting inherited from a style, fonts, sizes and colours,
  images and embedded objects, text boxes, headers, footers, footnotes and
  comments, merged cells, and the document title.

  Word 6/95 files and encrypted files are refused by name
  (`UnsupportedFormatException`, `format()` `doc`). A compound file that is not
  a Word document is named too: `xls`, `ppt`, `msg`, or `cfb`.

- **The same document now reads the same in all four formats.** A document
  written by this package and converted by LibreOffice to `.doc`, `.odt` and
  `.rtf` reads back **identically** to the `.docx` from the `.doc` and the
  `.odt`, and identically from the `.rtf` except for a header-row flag that
  file does not carry. `LegacyFormatsTest` asserts exactly that on committed
  fixtures (`tests/fixtures/formats/`, with a README saying how they were made).

- **Office files that are not word-processing documents are named.** An
  `.xlsx`, `.pptx`, `.ods` or `.odp` raises `UnsupportedFormatException` with
  that format, rather than "not a document".

### Changed

- **The ODT reader keeps far more of the document.** Bold, italic, underline
  and strike from automatic styles (where ODF keeps direct formatting),
  hyperlinks, lists with nesting and numbered/bulleted from their list style,
  tables with header rows and merged cells, `text:s` / `text:tab` /
  `text:line-break`, page breaks, and the title from `meta.xml`. 0.4 returned
  headings and paragraphs as plain text.

  The shape changes with it: a list item that 0.4 returned as a top-level
  paragraph is now an item of a `list` block, and a table cell's paragraph is
  inside a `table` block. A caller that walks blocks by `type`, as it already
  must for a `.docx`, needs no change; one that only read top-level paragraphs
  of an `.odt` will now find that text inside lists and tables.

- **The RTF reader is a real tokenizer with group-scoped state.** It reads
  headings by style name or outline level, direct bold / italic / underline /
  strike, `HYPERLINK` fields, lists from the list table, tables (header rows
  where `\trhdr` marks them), `\uN` with `\ucN` fallback skipping and surrogate
  pairs, `\'hh` in the document's code page (`\ansicpg`: 874 and 1250-1258
  decoded; 932/936/949/950 double-byte characters become one U+FFFD each), line
  breaks, tabs, page breaks and the title.

  **BREAKING, for RTF only:** 0.4 turned any bold-led paragraph into a level-1
  heading. That was a guess, and it made emphasis into structure. A bold
  paragraph is now a paragraph with a bold run; a heading is a paragraph whose
  style or outline level says so. If you relied on the guess, look for a
  paragraph whose runs are all bold.

- **Bytes that are no document raise `UnsupportedFormatException`** (format
  `unknown`) instead of a bare `InvalidArgumentException`. It extends
  `InvalidArgumentException`, so a `catch` for that still catches it; do
  nothing unless you compared the class exactly.

- **A damaged file raises `RuntimeException`, and an unsupported format raises
  `UnsupportedFormatException`.** "This file is broken" and "save it as .docx"
  send a person to do different things. A `.doc` signature with nothing valid
  behind it was an unsupported format in 0.4 and is a damaged file now.

### Security

- **Legacy readers treat an upload as hostile.** Every compound-file offset is
  bounds-checked; sector chains, the DIFAT chain and the directory tree are
  followed at most once per node, so a loop fails instead of spinning; a stream
  over 256 MB, or an allocation table naming more sectors than the file holds,
  is refused; the Word piece table must run forwards, so no byte range is read
  twice; an ODT part carrying a DOCTYPE is refused before parsing, parts over
  64 MB are refused, element nesting past 257 is refused (libxml's own limit,
  now pinned by a test so the Node and Python parsers refuse at the same depth),
  and repeated rows and columns are capped (1,000 per repeat, 100,000 cells in
  total); RTF group nesting is capped at 10,000 and `\bin` data
  is skipped by its length. Each guard has a test on a hand-built file
  (`tests/Support/LegacyFiles.php`).

## 0.4.1 — 2026-09-10

### Fixed

- **`version()` reports the version this package actually ships as.** It
  returned `0.2.0 (the SCHEMA version)` from a 0.4.x release. The constant had drifted because
  nothing compared it to the packaging metadata — the same shape as every other
  two-copies-of-one-number failure in this estate.

  `VersionIsSingleSourcedTest` / `version.test.ts` now pins it, so the class is
  closed rather than the instance fixed. `dark-slide-py` already had that
  assertion and was the only engine in the family to catch itself.


### Added

- **A premium-document composition suite.** `PremiumDocumentTest` /
  `premium-document.test.ts` writes one document using every formatting feature
  at once — all eight run properties in a single paragraph, styled headings, a
  repeating table header, resolved list numbering, A4 landscape geometry, a
  document default font — and asserts the unzipped OOXML rather than that a file
  appeared.

  The suites beside it prove each feature works ON ITS OWN. That is a different
  question from whether they compose, and a dropped feature is invisible: Word
  shows no error and the document is merely plain. Nobody files a bug against a
  report that looks boring; they conclude the library is boring.

  It found no defects here, which is the result worth recording. It includes a
  control that fails if the assertions could pass on an unformatted document,
  and it pins two decisions that read like gaps: `highlight` renders as `<w:shd>`
  rather than `<w:highlight>` (which takes sixteen named colours and could not
  carry a `#RRGGBB` schema), and `page.margins` are in POINTS.

## 0.4.0 — 2026-09-10

### Added

- **`Agent::read()` now reads ODT and RTF, and NAMES a legacy `.doc` instead of
  failing obscurely** (last-word#1).

  A consumer removed `phpoffice/phpword` and made this package the only docx
  path in their app. PhpWord's `IOFactory` sniffed `.doc`, `.odt` and `.rtf`
  alongside `.docx`; dropping it dropped those three.

  **The failure was silent, which is the part that mattered.** Those arrive as
  user uploads that an agent then analyses: the file stored fine and contributed
  no text. Nothing raised, nothing logged, and an agent answered questions about
  a document nobody had read.

- **`UnsupportedFormatException`**, distinct from `InvalidArgumentException`.
  "This file is damaged" and "this is a format we do not read, save it as
  .docx" lead a person to different actions, so they cannot share a class. It
  carries `format()` so a host can branch without grepping a message — messages
  are for people, and a host that parses one breaks when the wording improves.

  A legacy `.doc` is detected and refused by name. Binary Word 97-2003 parsing
  is a separate and much larger job; refusing it clearly is the honest answer
  today, and it is what lets a host say "re-save it as .docx".

### Fixed

- **A path is now sniffed, not assumed to be docx.** `read()` used to treat any
  existing path as docx bytes — reading the file and handing it to `DocxReader`
  without checking the signature — so a `.doc` on disk failed *inside the zip
  reader* and the error named a broken archive rather than the real problem.

### Reading, honestly scoped

  ODT keeps structure: `text:h` becomes a heading with its level, not a
  paragraph. The consumer left another library precisely because it flattened
  nested lists and stripped emphasis, and text that survives with its shape lost
  is a worse input for a model than text that fails loudly.

  RTF extraction takes paragraphs and bold-led headings. RTF carries much more —
  tables, embedded objects, styles — and this does not claim them. Stated here
  rather than discovered.

  Both return **the same document shape as `DocxReader`**, so a caller that
  already handles our documents needs no second code path per input format. The
  moment it does, the two paths drift and only one gets the next fix.

### Added

- **A rich-layout surface, so a business one-pager is expressible.** The model
  was far narrower than the XML this engine already emitted: font size, font
  family, small caps, letter spacing, per-cell shading, borders, padding,
  vertical alignment and both merge directions were produced from hardcoded
  blocks or from `styles.xml` and were **unreachable from the model**. An agent
  could emit `size`, `colSpan` or `shading`, the validator returned no errors,
  and every one of them was silently dropped.

  | where | new keys |
  |---|---|
  | run | `size` (points, half-points exact) · `font` · `smallCaps` · `letterSpacing` (points, may be negative) |
  | paragraph, **heading** and list item | `spaceBefore` · `spaceAfter` · `lineHeight` · `indentLeft` · `indentRight` · `keepNext` · `shading` · `borders` · `align` (on headings too) |
  | table | `widths` (relative column weights) · `width` (% of the text column) · `align` · `borders` (incl. `insideH` / `insideV`) · `cellPadding` |
  | cell | `shading` · `borders` · `padding` · `valign` · `colSpan` · `rowSpan` |
  | document | `page` (`size`, `orientation`, `margins`) · `defaultFont` · `defaultSize` |

  Every key is validated, every key round-trips through the reader, and every
  key appears in `jsonSchema()` so an agent registering the tool is told it
  exists.

- **A heading is now a paragraph.** It takes the same properties, so a section
  label that needs spacing or alignment no longer has to be a bold paragraph
  impersonating a heading — and therefore appearing in no navigation pane and
  no table of contents.

- **Both merge directions**, written HTML-style: a `rowSpan` cell appears ONCE
  and the rows it covers list only their own remaining cells. The writer
  synthesises the `w:vMerge` continuations OOXML requires and the reader folds
  them back, so the model that comes out is the model that went in.

- **The table grid is computed from the section.** All three engines carried
  `9360` twips as a literal, so a document that narrowed its margins got a
  table that no longer matched its own page — too narrow, and silently so.

- **`last-word/docx-constructs` in `fancy-conformance`** — 44 shared rows
  pinning which construct emits which XML, in which order, and what the reader
  gives back. The rows are not transcribed into this repo: all three engines
  assert the same file, so a mapping that drifts in one fails there rather than
  quietly becoming that engine's behaviour.

### Fixed

- **Adjacent tables no longer merge into one in Word.** OOXML merges two
  `<w:tbl>` elements that touch, imposing the first table's column grid on the
  second. A stat band followed by a callout became a single two-row table.
- **A run's properties can no longer be lost to run-merging.** Adjacent runs
  are merged when their formatting matches, and the comparison listed only the
  properties that existed when it was written — so two differently-sized runs
  merged into one and took the first one's size.

- **`fancy-conformance ^0.7.0` is a new dev dependency**, and it is not on
  Packagist yet — the fixture package has to be released before this one can
  install. `composer.lock` is deliberately NOT updated here for that reason;
  regenerate it once the fixture release lands.

### Changed

- **Table properties are now written inline, not taken from a named style.**
  A named table style cannot vary per table instance, so per-table borders
  forced this. Also reconciled with it: header cells are one grey in all three
  engines, and header bold is one mechanism.

- **Document defaults name an East Asian font.** Without it Word picks its own
  face for CJK runs, which is exactly the text a mixed-script document
  contains.

  **What you must do: nothing.** No existing key changed meaning, nothing was
  removed and nothing was renamed. A document written before this release
  produces the same page. The visible differences are confined to tables, are
  small, and are listed above so a pixel comparison against an old build is not
  a surprise.

### Notes

- **A `header: true` row is not a round-trip fixpoint, and now says so.** The
  writer bolds the row's runs and the reader honestly reports the bold it
  finds, so the model that comes out is not the model that went in. The
  alternatives were to stop bolding header rows (changing every existing
  consumer's output) or to have the reader strip bold from header rows
  (discarding bold an author really asked for). Pinned as case `0042` rather
  than left as a surprise.

- **Release order: `fancy-conformance` first.** The shared table is version
  `0.7.0`, which is not on a registry yet, so this package's dev dependency
  cannot resolve and its lockfile cannot be regenerated until that release
  lands. Nothing about the runtime surface depends on it — only the test that
  asserts the shared rows.

- **What DOCX cannot do, so nobody chases it:** table corners are always
  square (there is no border radius in WordprocessingML), a background cannot
  bleed past the page margin without an anchored drawing, and naming a font is
  not shipping one — a reader without it substitutes. None of the three is
  worked around here; a layout that needs them needs a different format.

## 0.3.0 — 2026-08-07

### Changed

- **BREAKING — PHP 8.2 is no longer supported.** `require.php` moves from `^8.2` to `^8.4`.

  **What you must do:** on PHP 8.4 or newer, nothing. On 8.2, either upgrade PHP first or stay on the previous release — it keeps working and is unaffected by this.

- CI now tests PHP 8.4 only, instead of a matrix spanning versions this package no longer claims to support. A matrix that tests what the manifest forbids is worse than none — it reports green for a combination nobody can install.

### Why

These are the kit 0.5 platform floors. The suite was split across PHP 8.2 and 8.3 with the framework spanning 11–13, so no package could rely on anything newer than its weakest sibling. Every PHP package in the kit takes the same floors at once, so a consumer never has to resolve a mix.

Pre-1.0, so this lands in a MINOR. **No API changed, nothing was removed, nothing was renamed** — only what the package requires.

## 0.2.0

Cross-language metadata parity with the Node mirror
(@particle-academy/last-word) — last-word-js#1.

- **Title** now lives in `docProps/core.xml` (`dc:title`), byte-identical
  to the Node writer's part (+ its content-type override and package rel),
  instead of a Title-styled body paragraph. The reader prefers core.xml
  and still consumes the legacy Title paragraph from 0.1.x files.
- **Code blocks** are wrapped in a `w:sdt` content control tagged
  `lastword:code[:{lang}]` (the canonical cross-language language slot;
  survives Word edits) instead of an invisible `LastWordCode_{lang}`
  bookmark; **quotes** get the matching `lastword:quote` sdt wrapper. The
  reader parses the sdt tags, keeps the legacy bookmark read, and still
  handles bare pStyle-only files.
- Tables no longer emit a trailing pad paragraph (only between adjacent
  tables), matching the Node writer's structure.
- New frozen cross-read vector: `tests/fixtures/node-canonical.docx`
  (written by the Node engine) + its JSON, asserted semantically
  deep-equal on read.

## 0.1.0

Initial release — the docx sibling of holy-sheet (xlsx) and dark-slide
(pptx), mirrored 1:1 with `@particle-academy/last-word` (Node).

- **JSON document model** (camelCase, associative arrays): title +
  heading / paragraph / list / table / code / quote / image / pageBreak /
  hr blocks with styled runs (bold, italic, underline, strike, inline
  code, link, color, highlight).
- **Agent façade**: `validate`, `validateAndRepair` (heuristic repair with
  retained errors), `toBytes`, `write`, `read` / `fromBytes`, `describe`,
  `toMarkdown` / `fromMarkdown`, `jsonSchema`, `version`.
- **DOCX writer**: minimal valid WordprocessingML package — styles part
  (Title, Heading1-6, Quote, CodeBlock, InlineCode, Hyperlink), bullet +
  decimal numbering with 6 indent levels and per-list ordered restarts,
  real tables with header shading, inline images from data URLs with
  PNG/JPEG dimension sniffing and a 6.5in width cap, hyperlink rels.
  Deterministic output: fixed entry order, no timestamps, pinned zip
  mtimes.
- **DOCX reader**: round-trips the writer's output and tolerates
  Word-authored files (pStyle/outlineLvl headings, named highlights,
  numPr nesting, unknown constructs degrade — never throws).
- **Markdown bridge**: hand-rolled GFM subset both directions, no
  external markdown dependency; `<!-- pagebreak -->` comment convention.
