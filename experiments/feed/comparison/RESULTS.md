# Reader and publisher suitability — 18 November 2026

> Historical reader and writer comparison. See the [Ticker Tape audit](../TICKER-TAPE.md)
> for the current offline reader.

**Keep Laminas for the next Input experiment and for publishing.** SimplePie is a
credible ingestion alternative with careful API selection. CeusMedia is a useful
RSS/iTunes writer candidate, but neither it nor FeedIO currently reduces the work
needed for this preservation use case. Poddle's typed podcast model is appealing,
but observed metadata interpretation errors rule it out for adoption as-is.

| Library tested on PHP 8.5.12 | Ingestion recommendation | Publishing recommendation |
| --- | --- | --- |
| Laminas Feed 2.26.1; earlier isolated 2.27.0 check | Preferred foundation with the existing source-aware adapter | Preferred; strict Writer plus explicitly retained extension metadata |
| SimplePie 1.9.0 | Viable runner-up. Use raw namespace tags, source order and safer ID/date APIs | Not applicable: no feed writer |
| FeedIO 6.5.0 (`php-feed-io/feed-io`) | Do not adopt for this Input now: default corrections obscure missing/invalid source values | Capable with explicit mapping/escaping/validation; not preferred over Laminas |
| Poddle 1.2.6 | Do not adopt as-is: typed metadata errors and strict-or-drop behaviour | Not applicable: arrays/JSON serialization is not RSS generation |
| CeusMedia/RSS 0.5.0 | Reasonable RSS reader, but not preferred for preservation: last enclosure only, defaults and discarded extensions | Promising basic RSS/iTunes writer, not a replacement for the current metadata-preserving path |

## Evidence and comparison boundaries

All four return **52 YLNT items, with the same GUID sequence, dates, links, titles
and enclosure declarations** for the saved feed. Those matching GUIDs map to the
previously reconciled **51 episodes + 1 California King announcement**. We do not
force the count or ask each library to infer podcast identity from `episodeType`.
Poddle lenient mode also returns 52 on this well-formed live input.

The source remains the independent 259,999-byte Fireside capture, SHA-256
`6cc1e9f9924221922e1b17c1dc76a933d50f615eb7193f217fa9129704751e89`.
No feed refetch, episode/audio download, public publishing or Core change was
needed. The comparison uses the original 19 fixtures plus eight targeted variations:
separate description/full content, repeated extensions, embedded HTML entities,
missing date, safe internal entity, namespace alias, explicit-value spellings and
GUID default semantics. Every reader sees the same 27 XML fixtures; Poddle's
strict and lenient modes are recorded separately.

Full native observations, diagnostic locations and generated XML are retained in
ignored `experiments/feed/output/comparison-ylnt/`. The committed dependency
lock records the versions. The [repeatable command](README.md) regenerates the
separate `ingestion.json` and `publishing.json` files from preserved evidence.
Getter differences below are not automatically evidence loss: some values remain
accessible through lower-level APIs or the original XML.

## Ingestion results

### SimplePie

[SimplePie](https://github.com/simplepie/simplepie/tree/1.9.0) is a reader with useful
podcast enclosure handling. It exposes **both enclosures** in the multi-enclosure
fixture, with MIME, length and duration. Its namespace-URI keyed `get_item_tags`
retains GUID attributes, raw publication-date text, iTunes values, repeated people,
unknown nested elements and artwork attributes. Namespace aliasing works here.

The convenience layer needs deliberate handling:

- Missing GUID generates an MD5 ID by default. `get_id(false, false)` avoids that
  fallback; raw GUID tags still distinguish source fields from other ID schemes.
- Malformed date produces `null` from `get_date('U')`, but `get_date(DATE_ATOM)`
  formats that null as **the current time** in this version. Use the nullable
  timestamp plus original date, never blindly trust the formatted getter.
- Items sort newest-first by default. We record that order, then call
  `enable_order_by_date(false)` to expose source order.
- `get_enclosures()` can return an object with **no URL** for an item with no
  enclosure but podcast duration metadata. Nonempty results do not prove media
  exists. Missing enclosure length remains null; incorrect MIME remains visible.
- Convenience description/content getters trim and sanitize. All 52 YLNT strings
  differ lexically; after ignoring outer whitespace, 2 descriptions and 3 contents
  still differ. Raw tags retain the source representation needed for preservation.
- The wrapped-items fixture is accepted with **zero items**; malformed XML is
  rejected. Duplicate GUIDs remain duplicated. The safe internal DTD is accepted.

The real run captures six PHP 8.5 deprecations in `SimplePie/src/IRI.php:626` about
null array offsets. We record rather than patch or hide these. They do not prevent
parsing, but merit upstream/runtime compatibility attention before adoption.

**Recommendation:** acceptable ingestion alternative, especially for multiple
media enclosures, with a thin source-aware adapter and strict choice of getters.
It does not eliminate the need for preservation checks, and the runtime diagnostics
plus convenience-layer transformations give no reason to switch from Laminas yet.

### FeedIO

The maintained project is [php-feed-io/feed-io](https://github.com/php-feed-io/feed-io/tree/v6.5.0),
not the archived `alexdebril` repository. It exposes multiple media objects and
preserves repeated/unknown extension trees through `getAllElements()`, including
attributes and nested children. Native XML ingestion produced no runtime warnings
on YLNT.

Its aggregation-oriented defaults are problematic for evidence-driven ingestion:

- Public `read()` fixes missing IDs from links. The result does not distinguish
  that inferred ID from an original GUID without consulting source evidence.
- [DateTimeBuilder](https://github.com/php-feed-io/feed-io/blob/v6.5.0/src/FeedIo/Rule/DateTimeBuilder.php)
  substitutes **current time** for an unparseable date. Missing dates can also be
  supplied from an HTTP Last-Modified header through default fixers. A deterministic
  fixture proves that path; this is not an original item publication date.
- A missing enclosure length becomes string **`"0"`**, while absent MIME stays null.
  Both enclosure URLs remain available in the multiple-enclosure fixture.
- The RSS description goes into `getContent()`, not `getSummary()`. Distinct full
  `content:encoded` remains an optional element. On YLNT, summaries are null for all
  52 items; content differs from the catalogue in 9 items due to entity/HTML
  processing. Do not mistake those getters for separate preserved RSS fields.
- `toArray()['elements']` collapses repeated names to the last value: two
  `podcast:person` values become just Bob in the fixture. Full element iteration
  retains both and must be used instead.
- Optional names are prefix strings, while the parsed feed's namespace registry is
  empty. `apple:episode` remains that name rather than a namespace-URI based
  podcast field. Source namespace bindings require separate retention.
- Wrapped items yield zero; invalid XML is rejected; duplicates are not flagged or
  removed. Safe internal DTD input is accepted.

**Recommendation:** useful for ordinary feed aggregation, but do not adopt it for
this Input. Avoiding default fixers, supplying stricter date handling, retaining
namespace bindings and separating content representations would add more policy
and adapter work than the existing Laminas path.

### Poddle

[Poddle](https://github.com/phanan/poddle/tree/v1.2.6) has podcast-specific episode,
GUID, enclosure and metadata types, plus original XML and a public XmlWrangler
reader. `xml` retains exactly the provided bytes; the low-level reader can recover
full `content:encoded` even though it is not exposed in the episode metadata model.
Normal YLNT descriptions remain distinct and intact. It parses wrapped items that
SimplePie, FeedIO and CeusMedia omit in their default paths.

The typed model is currently unsafe as the sole interpretation layer:

- The actual YLNT channel says `<itunes:explicit>true</itunes:explicit>`; Poddle
  reports **false**, because its channel check recognises `yes` instead. Conversely,
  item explicit `yes` reports false because the episode path checks for `true`.
  Both spellings are covered by a fixture.
- An omitted `guid@isPermaLink` is interpreted as false, contrary to the RSS default
  of true. Absent optional explicit/block values also become false rather than
  remaining unknown.
- Changing the iTunes prefix to `apple` while keeping the same URI loses typed
  episode/season/image/duration metadata. The original XML remains available.
- Strict lazy iteration rejects a feed when one episode lacks a GUID/enclosure,
  has malformed/ISO-style date text, lacks enclosure metadata or has multiple
  enclosures. It does not expose a useful partial catalogue through that call.
- `getEpisodes(true)` silently drops those invalid episodes. The affected one-item
  fixtures become **zero items**, not recoverable entries with deficiencies.
- Invalid calendar dates can still normalise (31 February becomes 3 March), while
  ISO dates accepted by the other readers are rejected by this strict date path.
- Missing iTunes optional fields are accepted, wrong MIME strings are not validated,
  and duplicates remain duplicated. Full `content:encoded`, people and chapters
  need low-level XML access, not the typed episode model.

It also brings Illuminate collections/http/support, Guzzle and XML-Wrangler and
their dependencies. That is a materially larger dependency footprint for a parser
than Laminas, without solving source fidelity here.

**Recommendation:** do not adopt as-is. Its typed values are a useful design
reference, but the observed boolean/GUID/prefix issues and strict-or-silent-drop
choice need fixes and a source-aware integration before it could drive preservation.
No fork or patch to Poddle was made in this experiment.

### CeusMedia/RSS

[CeusMedia/RSS](https://github.com/CeusMedia/RSS/tree/0.5.0) 0.5 has typed core models
and built-in Atom, Content, Dublin Core and iTunes extensions. Both descriptions and
full content survive YLNT ingestion except for outer whitespace trimming; ignoring
that whitespace, none of those strings differ. Invalid dates become **null**, not
current time, and iTunes namespace aliases and both explicit spellings work.

Important limits:

- There is a single enclosure field. **The last enclosure wins** in the two-media
  fixture, rather than exposing both or reporting ambiguity.
- Missing enclosure length and MIME become **0** and **application/octet-stream**.
  These are useful display defaults but not original source declarations.
- Unknown extensions, PodcastIndex people/chapters and unsupported iTunes fields
  are ignored rather than retained in a generic extension collection.
- Wrapped items yield zero; missing GUID stays null; invalid XML is rejected.
  Invalid calendar dates can normalise despite outright malformed dates becoming
  null. Safe internal DTD input is accepted.

**Recommendation:** a reasonable RSS parser with better missing-date behaviour
than FeedIO, but not preferable for this preservation Input. We would still need
independent source inspection for multiple enclosures and discarded metadata.
Laminas already exposes its DOM for that adapter.

## Publishing results

### SimplePie and Poddle

Neither supplies a podcast RSS writer. Poddle's `toArray`/`toJson`/`fromArray`
facilities serialize its own values, not a standards-compliant feed. Their ingestion
results must not be reported as publishing success. Either could be paired with
Laminas Writer, but that is still Laminas publishing.

**Recommendation for each:** no standalone publishing role.

### FeedIO

Publishing was exercised separately from ingestion, with three profiles:

| Profile | YLNT result |
| --- | --- |
| Native `read()` → `toRss()` | Invalid namespace bindings and unescaped embedded HTML entities |
| Shared catalogue → native models/generic optional fields, raw optional values | Invalid XML: undeclared `mdash` entity |
| Same mapping with explicit namespaces and XML escaping of optional values | 52 items, well-formed namespace-correct XML; no compared retained-field differences |

The successful adapter maps RSS description and full content separately, registers
namespace prefixes and escapes optional values before FeedIO's nodeValue-based
writer. Repeated people, chapter metadata, artwork (including query strings),
iTunes metadata, GUID flags and enclosure declarations then survive. Only
indentation in nested channel metadata differs; the audit reports that separately.
This is a small adapter, not a claim that native read→write is safe or lossless.

The fixture publishing checks expose further policy needs: missing dates become
current dates; missing enclosure length becomes zero; empty channel models are
serialized despite missing required title/description. Duplicate/missing identities
and missing enclosures require checks outside the writer. Multiple enclosures can
be emitted losslessly, but that is a podcast interoperability concern, not proof
of publishability: the [RSS best-practices profile](https://www.rssboard.org/rss-profile#element-channel-item-enclosure)
recommends at most one for broad client support and notes the specification's
ambiguity. The comparison flags this separately from XML/RSS structural errors.

**Recommendation:** capable if explicitly adapted and validated, but not a better
publishing foundation than Laminas. The escaping, namespace and validation work
cancels the apparent convenience of reusing the ingestion model.

### CeusMedia/RSS

The native renderer correctly escapes HTML entities, declares supported namespaces
and rejects an empty channel. Catalogue-driven generation preserves all 52 GUIDs
and flags, titles, links, dates, RSS descriptions, full content, declared enclosures
and artwork. Both catalogue-driven and native round-trip samples are saved.

It is **not metadata-complete** with its default extensions. The catalogue-driven
sample loses 162 `podcast:person` elements, one chapters element, 52 each of item
`itunes:author`, `itunes:subtitle` and `itunes:summary`, and one item keywords field.
Channel subtitle/summary/keywords and PodcastIndex metadata are also unsupported.
Some supported values, such as duration spelling, are normalised. Thus the audit
reports channel metadata differences and extension differences on every item,
while core-field checks succeed. A custom extension could add support; we did not
build one or patch the generated DOM to conceal that cost.

Its single-enclosure model requires an explicit selection policy. Our publishing
mapping refuses multiple or incompletely declared enclosures rather than choosing
one or inventing values. This refusal is harness policy, distinct from its native
reader's last-value/default behaviour.

The package declares **GPL-3.0-or-later**, whereas this plugin declares MIT. That
is an additional adoption decision to resolve before making it a shipped dependency;
this experiment keeps it isolated and does not change the plugin's license.

**Recommendation:** worth considering for straightforward RSS/iTunes publishing,
but do not replace Laminas for this catalogue. Custom Podcasting 2.0/extra metadata
support and the licensing decision would be additional work with no demonstrated
preservation benefit over what already works.

## Checks, limitations and next action

The shared tests exercise native APIs, retained metadata and known failure cases,
then the real comparison CLI using fixture capture files. Only FeedIO's external
HTTP boundary is faked; no parser, model or writer is mocked. A deliberate wrong
SimplePie ID made the CLI regression test fail on identity comparison; restoration
passed. A second mutation omitted CeusMedia enclosure generation; the same CLI
test failed on the missing output enclosure, then passed after restoration. The
CLI also checks Poddle/Ceus identity retention.

The combined suite passed **199 tests / 646 assertions**. Formatting, lint, the
production maximum-level analysis, both experiment level-6 analyses and both
Composer validations passed. CI configuration installs the separate lockfile;
remote GitHub Actions was not run. No environment checks were blocked.

All runs are offline apart from installing libraries and consulting their official
APIs. There is no performance benchmark, retrieval/cache comparison, external feed
validator submission, security certification or podcast-client acceptance test.
External DTD/entity fixtures are labelled **blocked by harness**, not claimed as
native rejections. The safe internal-entity fixture is a behavioural check, not an
XXE verdict. Original XML is preserved regardless of how a library handles it.

Keep the existing Laminas source-aware boundary and make the next small real Input
path exercise Core-mediated retrieval, stable identities, declared enclosures and
reported deficiencies. Do not add any of these experimental dependencies to the
production plugin yet.

The later [standalone DOM/XPath experiment](../DOM-READER.md) revisits ingestion for
a deliberately RSS 2.0-only Input. It supports explicit DOM extraction as the
preservation boundary while keeping the publishing recommendation unchanged.
