# DOM/XPath reader versus Laminas

> Historical evaluation. The reader and its CLI were retired in favor of
> [Ticker Tape](TICKER-TAPE.md). The commands below describe the original
> experiment at [commit `f6cbc4f`](https://github.com/Lost-and-Fonds/podcast/tree/f6cbc4ffa4fa526c0038a03ca5e2532e46899099).

**For a deliberately RSS 2.0-only podcast Input, direct DOM/XPath extraction is a
credible next implementation choice. Keep Laminas Writer for publishing.** The
library remains useful for broader RSS/Atom support; this experiment does not
justify building a universal feed parser or removing a dependency still used by
the writer.

The useful distinction is explicit preservation policy. DOM does not provide that
policy for free: this experiment implements and tests it. The existing Laminas
source-aware adapter already recovers most of the same source information through
Laminas' exposed DOM. Native convenience getters alone are not an equivalent
preservation reader.

## Reproduce

From the plugin repository root, after the usual locked Composer installation:

```sh
lerd composer feed:dom -- experiments/feed/captures/ylnt-2026-11-18 experiments/feed/output/dom-comparison-new
./bin/test.sh tests/Feature/DomFeedReaderTest.php
lerd composer analyse:experiment
lerd composer analyse:comparison
```

The command itself needs the main Composer installation (for the Laminas
comparison), not the four optional comparison libraries. The full project suite
still uses the separate comparison dependencies documented in the main README.
`DomReader.php` can be required and called by itself: a subprocess test runs it
without Composer or a feed library loaded. Outside Lerd, omit `lerd` and use
`CI=1 ./bin/test.sh` for tests.

The input capture must be complete, successful and digest-matched. The destination
must be new. The saved run is in ignored `experiments/feed/output/dom-vs-laminas/`:

- `dom.json`: the standalone reader's useful item catalogue, original field records,
  original dates, parsed dates, all enclosures, namespace metadata and anomalies.
- `laminas.json`: unmodified native Reader getter results; failures in a date getter
  are recorded without dropping the item.
- `laminas-adapted.json`: the previous source-aware catalogue, kept as a separate
  comparison reference rather than silently attributing its adapters to Laminas.
- `comparison.json`: source digest, capture metadata, runtime/library versions,
  field audits for YLNT and both readers against all 27 existing fixtures, plus the
  existing adapter's fixture acceptance/anomalies.

The DOM reader calls no feed library, retrieval code or writer. The harness reuses
existing capture verification, JSON output and comparison utilities. The original
XML remains independent, unchanged evidence. DOM fragment XML is a derived
representation, not the original bytes.

## Observed results

Tested on PHP 8.5.12 against locked Laminas Feed 2.26.1. The input is the same
259,999-byte YLNT source with SHA-256
`6cc1e9f9924221922e1b17c1dc76a933d50f615eb7193f217fa9129704751e89`.

Both readers return **52 items** with the same GUID order, titles, URLs, publication
instants, descriptions, full content and enclosure declarations as the existing
catalogue. Matching those GUIDs links to the previously reviewed **51 YLNT episodes
and one announcement**; the DOM parser has no target count or YLNT classifier.
The retained raw channel/item field records also match the existing adapter
exactly for this feed. The only item anomaly is the announcement's absent explicit
episode number. Neither implementation was timed or benchmarked.

| Input / behaviour | Standalone DOM/XPath reader | Native Laminas getters |
| --- | --- | --- |
| Missing GUID | Null, flagged; never manufactures an identity | Can return a link/title fallback |
| Duplicate GUIDs | All retained; later occurrence flagged | Both returned without duplicate diagnostics |
| Multiple enclosures | All retained and flagged | Conventional getter returns only the first |
| Missing enclosure attributes | Null/empty distinctions retained and flagged | Getter exposes missing attributes as empty strings |
| Wrong declared MIME | Retained with a podcast-media anomaly | Retained without media-suitability validation |
| Missing/invalid date | Null plus original text/anomaly | Null or a getter error for malformed input |
| 31 February | Null and invalid-date issue; no calendar rollover | Normalises to 3 March; existing adapter separately flags the warning |
| ISO date | Accepted, flagged as non-RSS spelling | Accepted |
| Wrong weekday | Rejected as a date value; the item/source remain | Convenience parsing may reinterpret the date |
| Namespace aliases | Matched by URI, even with a conflicting local prefix binding | Standard extensions also support URI matching; arbitrary fields need the DOM/extension API |
| Unknown/repeated extension metadata | Namespace URI, attributes, text and standalone XML retained | Not exposed by these getters; accessible through the library's DOM |
| No `content:encoded` | Content stays null; description remains separate | `getContent()` can fall back to description |
| Wrapped item | Explicit structure error, rather than silent item loss | Reader exposes the nested item; existing adapter accepts it |
| Invalid XML / unbound prefix | Fatal with libxml diagnostics | Invalid XML rejected; no repair attempted |
| DTD / entities | DTD rejected, including UTF-16 input | DTD rejected |

The shared comparison harness blocks external DTD/entity cases before candidate
parsers and labels those observations accordingly. Direct reader tests additionally
exercise its own DTD rejection, XML failures and size limit. This is not a security
certification or a claim that every hostile XML construction has been tested.

## What the custom reader owns

The 228-line reader implements more than XPath selectors: XML diagnostics,
non-network parsing, an 8 MiB input limit, RSS 2.0/channel validation, item placement
checks, namespace bindings, field retention, singleton ambiguity warnings, identity
and enclosure anomalies, source ordering and conservative date parsing. It does
not repair XML, choose media, infer episode numbers, interpret raw HTML for display,
fetch media or create a second archive.

Absent and empty fields stay distinguishable. If a nominally single field appears
more than once, its first value is the convenience value, all originals remain in
field records, and the ambiguity is flagged. Multiple enclosure elements are never
collapsed. iTunes text such as `yes`/`true` is kept as declared rather than coerced
into misleading defaults.

Date parsing uses explicit `DateTimeImmutable::createFromFormat` formats with reset
fields, checks warnings/errors and verifies an optional weekday separately. Numeric
and named RSS timezones, two-digit years and zoned ISO timestamps are covered;
output dates are UTC. Relative dates, missing timezone components, calendar
rollovers and unsupported spellings are not guessed. Original spelling remains
available even when normalisation fails. PHP itself is permissive about overflows,
so these checks are application policy, not automatic benefits of using DOM.
See the PHP manuals for [XML loading](https://www.php.net/manual/en/domdocument.loadxml.php),
[namespace binding](https://www.php.net/manual/en/domxpath.registernamespace.php) and
[date-format parsing](https://www.php.net/manual/en/datetimeimmutable.createfromformat.php).

This is comparable in size to the existing source-aware reader/validation code,
not a replacement consisting of three XPath expressions. Laminas' own parsing is
also DOM/XPath-based; the meaningful tradeoff is who owns feed-format interpretation
and normalisation. With Laminas Writer retained, direct DOM ingestion does not
remove the production dependency or prove a performance advantage.

## Recommendation and checks

Use explicit DOM/XPath extraction as the preservation-facing RSS 2.0 boundary;
this standalone prototype demonstrates that it can be independent of a feed
reader library. Prefer it over relying on convenience getters that collapse or
synthesise evidence. Keep Laminas Writer and the earlier publishing evaluation.
If the Input must also accept RSS 1.0/RDF/Atom or undocumented RSS variants, retain
Laminas Reader for format handling rather than extending this into a generic feed
framework.

Before production, exercise more independent real feeds and consolidate the
prototype and existing adapter into one chosen extraction/validation path. Do not
ship two diverging sets of date and anomaly rules. No production reader, writer,
Core contract or dependency was changed here.

The new tests include the complete fixture matrix, independent expected values,
namespace-prefix rebinding, duplicate singleton fields, invalid calendar/weekday
checks, source integrity, libxml-mode restoration, size/DTD limits and a standalone
no-Composer invocation. A real CLI test crosses capture files → both readers →
separate JSON artifacts. Deliberately replacing the DOM GUID with a fixed wrong
value made that test fail; restoration passed.

The full project suite passes **265 tests / 883 assertions**. Formatting, lint,
production maximum-level analysis, both experiment level-6 analyses and Composer
validation pass. No external network, audio retrieval, public publishing, performance
benchmark, podcast-client test or remote CI run forms part of this comparison.
