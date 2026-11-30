# Laminas Feed evaluation — 18 November 2026

> Historical evaluation. See the [Ticker Tape audit](TICKER-TAPE.md) for the
> current offline reader and comparison. Laminas Writer is still in use.

**Recommendation: retain Laminas Feed for reading and writing, with a small
source-aware adapter. Do not treat its convenience getters as a lossless source
model.** No new production interfaces or Core changes are needed for this result.

## Repository and compatibility

The confirmed repository is `Lost-and-Fonds/podcast`, formerly identified in the
request as `hipsterjazzbo/stashd-podcast-plugin` (that URL returned repository not
found). `vnext` starts at current remote `main`, `14fca9f`, rather than the local
`chore/testing-reset-zero` branch. Main already has PHP 8.5, Laminas Feed `^2.26`,
Pest, PHPStan and PER-CS3 formatting. No restart or SDK migration was necessary.

Existing `PodcastFeedBuilder` already demonstrates Writer, ITunes and PodcastIndex
extensions, plus a workaround for routed artwork URLs. Its production behaviour,
`PodcastBroadcast`, OPML exporter and transcript formatter were retained unchanged.
The current protocol was consulted in `plugin-api/wit/input.wit` (0.19.0): discovery
returns stable opaque IDs/references and metadata; Core owns preservation and the
Vault. This experiment deliberately does not bridge the older installed SDK to that
contract or establish another preservation lifecycle.

The project lock installs **2.26.1**; all normal checks and live results use it on
PHP **8.5.12**. The current [2.27.0 release](https://github.com/laminas/laminas-feed/releases/tag/2.27.0)
is dated 9 November 2026. Its package supports PHP 8.3–8.6 and requires DOM, filter
and libxml; its Reader still exposes one enclosure. The existing `^2.26` constraint
allows it. A targeted Composer update could not authenticate against GitHub while
resolving existing Stashd VCS repositories. Rather than change SDK dependencies, a
scratch project in ignored `build/feed-latest/` installed only Laminas 2.27.0.
The same live catalogue/generation comparison and deterministic parser/generator
suite passed there. No production lockfile change was made.

## Feed identity and evidence

The [publisher's Fireside page](https://youlooknicetoday.fireside.fm/) returned 200
and advertises `https://feeds.fireside.fm/youlooknicetoday/rss` both as the Podcast
RSS alternate link and the PodcastSeries `webFeed`. Its separate `/articles/rss`
is a blog feed, not the episode catalogue.

The candidate [podcast feed](https://feeds.fireside.fm/youlooknicetoday/rss) returned
**200 with no redirects**, `application/xml; charset=utf-8`, at
**2026-11-18T05:30:07+00:00**. The 259,999 response bytes have SHA-256:

```text
6cc1e9f9924221922e1b17c1dc76a933d50f615eb7193f217fa9129704751e89
```

Exact XML, all response headers (including cache metadata) and the acquisition
record remain independently in ignored `experiments/feed/captures/ylnt-2026-11-18/`.
The historical `https://feeds.feedburner.com/YouLookNiceToday` also returned 200,
without redirects, and contained 52 items headed by the same announcement. It was
only an identity cross-check, not the catalogue source. The attempted historical
`https://youlooknicetoday.com/rss` failed DNS resolution here; no historical chain
or completeness of older versions is claimed. Podchaser counts were not used.

## Reconciliation

See [the complete item report](YLNT-RECONCILIATION.md).

| Observation | Result |
| --- | --- |
| Items exposed by Laminas / source item nodes | 52 / 52 |
| YLNT episode candidates | 51 |
| Title numbers | 1–51, no missing or duplicate numbers |
| Explicit iTunes episode fields on those episodes | 51, consistent with titles |
| California King announcement | 1 |
| Ambiguous items | 0 |
| Missing / duplicate GUIDs | 0 / 0 |
| Invalid or unexpected item dates | 0 |
| Missing, multiple or suspicious enclosures | 0 |
| Explicit episode number absent | Announcement only |

The classifier uses an `Episode N:` title and a YLNT Fireside item URL for episodes;
its number is labelled a title-derived inference, separate from the source iTunes
number. The announcement is the exact title `California King: "What is HØL?"`
and `/hol` item URL. Everything else remains ambiguous. These are case-study rules,
not general podcast semantics. The announcement's notes describe the new show and
link to California King; its `itunes:episodeType` is nevertheless **full**. Trusting
that field alone would misclassify the catalogue. Neither feed position, GUID
allowlists nor the expected count drives the classification.

This reconciles the *current feed* with 51 + 1, not proof of completeness of media
assets, historical edits, deleted entries or the wider YLNT archive. Enclosure URLs
and declared lengths were read only; availability, MIME headers and actual audio
sizes were not checked.

## Parsing boundaries

[Reader](https://docs.laminas.dev/laminas-feed/reader/) handles RSS/Atom variations
and exposes the underlying DOM. `Reader::importString` keeps networking separate
from interpretation and does not require an additional HTTP-client dependency.
Only RSS 2.0 is accepted by this harness; other formats are outside its evaluation.

| Fixture / boundary | Observed behaviour and experiment policy |
| --- | --- |
| Missing GUID | Reader falls back to link/title. Source GUID remains null; anomaly, generation refused. |
| Duplicate GUID | Reader returns both; adapter flags duplicates, never deduplicates silently; generation refused. |
| No enclosure / missing attributes / wrong MIME | Reader accepts metadata. Adapter retains absent attributes as null, flags URL, MIME and length problems; generation refused. |
| Multiple enclosures | Reader `getEnclosure()` returns only the first; DOM adapter retains all, marks ambiguity; generation refused until a selection policy exists. |
| Malformed date | Reader can fail or return no useful date. Getter failures are recorded, original spelling remains; generation refused. |
| Invalid calendar date / non-RFC date | PHP/Laminas can normalise or accept it. Adapter records warnings or unexpected spelling; generation refused. No date repair. |
| Unknown namespace | Reader can ignore it through normal getters. Adapter records namespace, attributes, text and standalone XML and flags unmapped namespace. |
| Missing optional iTunes data | Accepted and left absent; no invented season, number or artwork. |
| Invalid XML / DTD | Fatal; Laminas rejects malformed XML and disallows a doctype. Harness also rejects declarations, without repair. Captured source remains. |
| Unusual valid RSS | CDATA titles and wrapped items work in Laminas. Source-vs-reader item counts are checked; unsupported silent item loss is fatal. |
| Inconsistent ordering | Preserved in source order, flagged when not newest-first. No sorting, identity changes or count adjustments. |

The live catalogue retains all enclosure attributes and direct item/channel fields,
including iTunes metadata, PodcastIndex people and chapters, artwork, and Fireside
player metadata. Extension records include namespace URI, attributes and standalone
XML for nested data. This is derived DOM serialization, **not exact original XML**.
Whitespace/CDATA, entity spelling, XML declaration, namespace placement, processing
instructions and comments need the independent source document. Raw HTML in show
notes is data, not safe UI markup.

## Generation and losses

[Writer](https://docs.laminas.dev/laminas-feed/writer/) generates RSS 2.0 elements,
escapes data, validates required values and supports extensions. This experiment
uses strict `export('rss')`; `export('rss', true)` would suppress exceptions. Native
setters generate IDs, titles, links, descriptions/content, dates, enclosures and
explicit iTunes episode, season and type. GUID `isPermaLink` is restored explicitly.

Other extension subtrees and selected RSS metadata are reconstructed from catalogue
metadata using DOM after Writer output. This retains feed author, owner, categories,
explicit status and artwork; item duration, authors, summary, artwork; PodcastIndex
people/chapters; and unknown extensions. The library also offers native ITunes and
PodcastIndex APIs; this does **not** claim every extension was understood or emitted
natively. The native iTunes artwork setter's JPG/PNG URL restrictions are why the
existing builder has a DOM workaround; query-string artwork in our fixture and
live feed survives reconstruction. Arbitrary extension passthrough is only an
experiment, not a reviewed publication/security policy for a real Broadcast.

The saved `verification.json` reparses generated RSS and compares all 52 normalised
items (including GUID flags, authors, dates, descriptions/content, all enclosure
attributes, artwork, explicit episode metadata and retained extensions), plus feed
basics and retained channel metadata. **No semantic differences** were found with
2.26.1 or 2.27.0. Extension ordering and XML formatting are not compared. Writer's
synthetic `slash:comments=0` is removed rather than inventing a comment count.

Known omissions/changes are deliberate and independent of that comparison:

- Original Atom self/hub links are omitted, so the sample does not advertise itself
  as the publisher's feed or send clients to the original hub.
- Fireside operational/player extensions are omitted from regeneration but kept in
  the source and catalogue. They are not independent publication metadata.
- Original channel generator and channel pubDate are not reused; item date instants
  survive with normalised timezone spelling. No current publication time is invented.
- Unknown unnamespaced RSS elements, XML comments and processing instructions are
  source evidence only unless explicitly modelled. The unusual fixture covers this.
- Missing identity/date/enclosure data cannot be made publishable by Writer alone.
  The experiment refuses generation instead of inventing values or omitting items.

Strict Writer export, well-formed XML, correct namespaces, mandatory channel/item
fields and semantic reparsing are useful validity evidence. They do not establish
Apple/Spotify/client acceptance or external validator certification. No feed was
published, submitted to a validator service or fetched by a podcast client.

## Checks and proof

The final project suite passes via `./bin/test.sh`, including the existing Broadcast
contract test. Fixtures exercise real Reader/Writer and the public CLI with actual
temporary files; only remote HTTP is replaced by a loopback fixture server. The HTTP
check covers acquisition → derive → regeneration as well as redirects, 503,
redirect exhaustion, connection refusal and preventing capture overwrite. Separate
offline checks catch source-digest tampering. CI never depends on Fireside.

To prove the end-to-end test detects failure, the Writer identity assignment was
temporarily changed to a fixed incorrect ID. The public derive test failed with
`Regenerated feed differs; inspect verification.json`. Restoring the implementation
made it pass. Intentional breakage is not committed.

Formatting, lint, Composer validation, existing maximum-level static analysis and
the additional level-6 experiment analysis pass. Initially `composer format` failed
because its strict-types fixer requires `--allow-risky=yes`; the script now includes
the flag already used by lint. Experiment arrays intentionally remain temporary
mixed JSON metadata, rather than introducing domain types to satisfy maximum-level
analysis. The lockfile update was the only blocked operation and was unnecessary
for the completed checks; latest-release testing used the isolated install above.

The follow-up [four-library comparison](comparison/RESULTS.md) separately evaluates
ingestion and publishing alternatives against this evidence and the same fixtures.

## Smallest next step

Implement one real Input discovery path against the current protocol: accept a feed
URL, use Core's host-mediated HTTP/preservation facilities to keep raw feed evidence,
and emit stable discovered items with source references, enclosure declarations
and deficiencies. Reuse this parsing adapter, with an explicit missing/duplicate-ID
policy before persistence and a documented multi-enclosure policy before acquiring
media. Keep Core authoritative for retries, durable evidence and the Vault.

Retrieval, parsing, normalisation and generation are useful boundaries demonstrated
here, not permanent interfaces. SDK migration, audio acquisition, publishing,
Tumblr, Twitter/X and a crawler remain separate work.
