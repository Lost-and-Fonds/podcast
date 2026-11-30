# Ticker Tape reader — YLNT comparison

The offline inspection command replaces the experimental DOM/XPath reader with
the published `lost-and-fonds/ticker-tape` **v0.1.0**. It passes the verified
capture bytes to `TickerTape\Feed::parse()` and records what the package
observed. The report is evidence for the experiment; it does not assign
preservation IDs, choose enclosures, verify media, or infer publisher fields.
Laminas Writer still powers Podcast Broadcast. Its read-back checks and the
[historical comparisons](comparison/RESULTS.md) remain available.

## Reproduce on the original capture

This uses the retained November 18, 2026 YLNT capture,
`experiments/feed/captures/ylnt-2026-11-18/`, with its original `capture.json` and
`source.xml`. The 259,999-byte response has SHA-256
`6cc1e9f9924221922e1b17c1dc76a933d50f615eb7193f217fa9129704751e89`.
The full capture, response headers, and derived report remain local and
gitignored. Reproduce with a copy you are authorized to use; a new network
fetch is a different dataset. The public test suite uses synthetic fixtures.

From the plugin checkout with development dependencies installed:

```sh
capture=experiments/feed/captures/ylnt-2026-11-18
output=experiments/feed/output/ticker-tape-recheck
sha256sum "$capture/source.xml"
composer feed:ticker-tape -- "$capture" "$output"
jq -cS '[.channel, .items]' "$output/ticker-tape.json" | sha256sum
jq -cS '.source' "$output/ticker-tape.json" | sha256sum
```

Use a new output directory each time. The last two commands fingerprint the
ordered observations and the parsed source tree, excluding the PHP/libxml
version strings. On v0.1.0 with PHP 8.5.12 and libxml 2.13.9, the expected
fingerprints are:

| Report section | SHA-256 |
| --- | --- |
| `[.channel, .items]` | `b4d7ef016551fada27b534a2345bcf66a391918e73db67d323ce80e73578fb23` |
| `.source` | `df26288dd274858d29ad3183420147dca7c77c8e13582c814f274891bb4dc569` |

The initial audit compared the released API against the original XML using
PHP's modern DOM API as an independent test oracle. It also checked the
matching-digest [historical DOM results](DOM-READER.md#observed-results)
and [52-item reconciliation](YLNT-RECONCILIATION.md). The fingerprints let a
rerun detect changes without redistributing the XML or catalogue.

| Check | Result against the retained XML |
| --- | --- |
| Channel | Title, link, language (`en`) and description match. `pubDate` is valid (`2026-11-05T07:29:45-08:00`); `lastBuildDate` is absent. |
| Count and order | 52 items on each pass, including after interrupting a traversal. The historical title-and-link rule identifies the `/hol` announcement and 51 episodes in descending episode order. All 52 declare `itunes:episodeType=full`; the tag does not distinguish the announcement. |
| Titles, links, descriptions and full content | All 52 match. Description and `content:encoded` each have their own valid observation, including the original XML-decoded HTML strings. |
| Identity | 52 distinct opaque GUIDs in source order, all explicitly `isPermaLink="false"`. |
| Publication | All 52 instants match. Typed dates keep their interpreted source offsets; the old catalogue rendered UTC. |
| Enclosures | One per item; all 52 URL, length, and MIME declarations match. Length's typed value is an integer alongside the original string. These claims have not been checked against downloaded assets. |
| Extensions | The source tree matches the independent XML tree: namespace identities, child order, text/CDATA and attributes. It includes 162 `podcast:person` declarations, one `podcast:chapters` declaration, and two channel links under the publisher's `http://www.w3.org/2005/Atom/` URI (including the trailing slash). All 51 numbered episodes have an explicit `itunes:episode`; the announcement does not. |
| Diagnostics | No feed, item or checked field issues on this capture. The missing episode number is a finding from the domain comparison, outside the reader's typed scope. |

### Intentional differences and the diagnostic gap

- Missing GUIDs, dates, and optional content remain `Absent`. A repeated
  singleton, such as two GUIDs inside one item, yields `Ambiguous` with each
  occurrence available in the source tree; the old DOM reader selected the
  first and warned. A GUID reused by different items leaves both observations
  intact. Detecting identity conflicts or deduplicating belongs to the Input.
- Impossible calendar dates are `Invalid`; a missing zone is `Ambiguous`;
  ISO 8601 is `Unsupported` under the RSS reader's date rules. A contradictory
  weekday gives a valid instant with a warning. The DOM reader accepted zoned
  ISO dates and rejected wrong weekdays. Field issues do not discard items.
- All enclosures remain ordered. Missing attributes are reported independently.
  `text/html` is a valid MIME declaration even though it may be unsuitable
  as an audio acquisition. The old DOM reader flagged podcast suitability.
  Native Laminas getters select the first enclosure and can supply fallback
  identity or content.
- Malformed XML, unsupported feed formats, and disallowed DTDs fail with
  `ParseException`; a genuinely empty RSS channel succeeds. The Ticker Tape
  inspection command exits nonzero for a document failure and records its
  issue codes and coordinates without writing a successful empty result.
- A well-formed `channel/items/item` fixture currently yields zero items and
  no structural issue, but the nested source is still accessible. The DOM
  experiment rejected that shape and Laminas returned the wrapped record.
  See [Ticker Tape #4](https://github.com/Lost-and-Fonds/ticker-tape/issues/4).

## Upstream enhancement proposals, in order of need

1. **Report a wrapped-item structural diagnostic.** In RSS 2.0, `item` must be
   a direct child of `channel`. The synthetic
   [`wrapped-items.xml`](../../tests/Fixtures/feed/wrapped-items.xml) has an
   unqualified `<items><item>…</item></items>` wrapper. A consumer needs to
   distinguish this from a genuinely empty feed when deciding coverage.
   Emit a stable code and source location without promoting those items or
   scanning arbitrary extension subtrees. Generic source access is sufficient
   for manual investigation; document structure belongs in Ticker Tape.
2. **Add observed Apple Podcasts episode fields when the Input needs them.**
   The URI is `http://www.itunes.com/dtds/podcast-1.0.dtd`; YLNT supplies
   `episode=51`, `episodeType=full`, and `duration=11:51`.
   Under [Apple's podcast tag requirements](https://help.apple.com/itc/podcasts_connect/#/itcb54353390),
   a catalogue could use a declared episode number, episode-type token and
   duration in seconds. Keep absence distinct from duplicate singletons,
   unrecognized type tokens, impossible durations, and malformed numbers.
   Source text is sufficient for comparison and inspection today. Portable
   spelling, range and unit interpretation belongs upstream; inferred
   numbering, episode classification and measured duration belong to the
   consumer.
3. **Add an observed `podcast:chapters` declaration when supplemental
   acquisition needs it.** The URI is `https://podcastindex.org/namespace/1.0`.
   One YLNT entry declares a Fireside HTTPS chapters endpoint with
   `type="application/json"`. The
   [Podcasting 2.0 chapters spec](https://github.com/Podcastindex-org/podcast-namespace/blob/main/docs/tags/chapters.md)
   defines the singleton and its attributes. Expose the declared URI and media
   type independently, including missing or invalid attributes and repeated
   declarations. Generic attribute access suffices today. Namespace aliases,
   cardinality and syntax are reusable parser semantics; whether to fetch,
   validate, and preserve the chapters file is the Input's decision.

No typed addition is needed for other observed fields now. `podcast:person`
records repeat (YLNT includes empty optional `email` attributes), and
`podcast:locked`, `podcast:podping`, Fireside player metadata, artwork and nested
iTunes categories can all remain accessible through the source view.

## Before a production Podcast Input

`stashd-plugin/plugin.json` and `PodcastPluginEntrypoint` register a Broadcast
and an OPML exporter. The offline inspection command is the only new consumer.
Core `dev` at `a587e40` proves generic Input discovery through
`App\Integration\InputDiscovery` (acknowledged batches) and
`App\Integration\InputAcquisition` (staged byte receipt). Registration and
acquisition dispatch in that checkout still select the in-process Filesystem
integration. A real Podcast Input needs the external runtime wired to those
generic duties, including adoption of the canonical staged-artifact result.
The plugin currently pins SDK 0.3.4/API 0.2 for its published interfaces.
Use a released SDK that implements the matching external host contract before
registering a production Input; the workspace's SDK `rewrite/0.4.x` targets
[`stashd:plugin@0.19.0`](https://github.com/Lost-and-Fonds/plugin-api/blob/585e4a377935d9ec46b38572f65e6ec72983860b/wit/input.wit).

The Input design needs these decisions before implementation:

- **Source and identity.** Resolve an authorized HTTP(S) feed through the
  host capability. Agree what counts as the same feed after redirects, how to
  scope valid publisher GUIDs, and how to handle missing, ambiguous or reused
  GUIDs. Preserve publisher observations separately from any derived opaque
  IDs. The discovered reference must support later acquisition in a fresh
  process without containing credentials.
- **Discovery and failure.** Send bounded batches within both the host's item
  and RPC frame limits; acknowledge each batch with its restart position, then
  finish with coverage of the observed feed revision. Decide how a resumed scan
  identifies the same revision and what `complete` means for a publisher's
  rolling window. Exhaustive coverage of one snapshot is not exhaustive show
  history. Decide which field or structural issues limit coverage and surface
  them as existing partial/indeterminate diagnostics. A failed fetch or
  malformed document must not advance the last successful refresh baseline.
- **Acquisition.** Decide how to select or preserve multiple enclosures and
  whether to delegate references or stream them through the host into staged
  artifacts. Apply transport, redirect, credential and media policy separately
  from RSS validity. Commit accepted artifacts through the existing
  preservation path with complete or partial outcomes; declared MIME/length
  remain separate from verified file measurements.
- **Original response retention.** The experiment's capture directory is
  local evidence; a parsed source view cannot recover the response bytes.
  Decide whether to retain response bodies (including failed or changed
  revisions), what provenance to bind to feed and episode records, and who can
  read that evidence. If required, use the existing Asset/Vault path for the
  bytes; an RSS-specific Core store is outside this integration.
