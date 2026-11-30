# Podcast feed experiment

An isolated RSS 2.0 retrieval → parsing/normalisation → generation experiment.
Nothing here implements an Input, writes to the Vault, downloads media or serves a feed.
The existing Broadcast implementation is unchanged.

Run from the repository root with PHP 8.5, DOM, libxml and cURL. Install the locked
Composer dependencies first. Locally, use Lerd:

```sh
lerd composer install
lerd composer --working-dir=experiments/feed/comparison install
lerd composer feed:experiment -- fetch experiments/feed/captures/ylnt-new
lerd composer feed:ticker-tape -- experiments/feed/captures/ylnt-new experiments/feed/output/ylnt-new
./bin/test.sh
lerd composer lint
lerd composer test:static
lerd composer analyse:experiment
```

In CI or another PHP environment, use `composer` without `lerd` and
`CI=1 ./bin/test.sh`. CI uses fixtures and a loopback HTTP server, never Fireside.
`fetch NEW_DIRECTORY [URL]` accepts another HTTP(S) feed. `feed:ticker-tape --
CAPTURE_DIRECTORY NEW_DIRECTORY` works entirely offline. Each destination must be
new: a rerun cannot replace source evidence or leave stale output looking like a
successful run.

`fetch` saves `source.xml`, `headers.txt` (including redirect response headers), and
`capture.json` (requested/final URLs, UTC completion timestamp, status, redirect
count, content type, byte count, completion/error state and SHA-256). The XML is
the response body after HTTP transfer framing, without character decoding,
pretty-printing or content decompression. `Accept-Encoding: identity` is requested.
Timeouts are 10 seconds to connect and 60 seconds overall, with five redirects and
an 8 MiB body limit. An error exits nonzero and preserves the received body and
metadata, marked incomplete for transport errors. A failed or digest-mismatched
capture cannot be derived. There are no automatic retries or conditional requests.

`feed:ticker-tape` consumes the released reader directly. It writes
`ticker-tape.json` with separate raw and interpreted values, validity, diagnostic
codes and source locations. Its read-only source tree keeps unknown namespaces
and repeated elements accessible. A document failure writes a rejected report
and exits nonzero; an accepted document can still carry field or item issues.
The JSON is an experiment artifact and may contain publisher content and URLs.
The original `source.xml` remains the byte-level reference.

The historical Laminas-based `feed:experiment -- derive` command still exercises
regeneration and saves:

- `catalogue.json`: source fields and attributes/XML, normalised values, Laminas
  interpretations, explicitly labelled inferences and anomalies. Each item's
  position is its source order, not its identity. GUIDs stay null when absent.
  Enclosure lengths remain the publisher's declared strings, never measured sizes.
- `reconciliation.md`: classification rules, observed counts, every item, anomaly
  totals and missing/duplicate numbers. The 51 + 1 expectation is only a check.
- `regenerated.xml`: strict Laminas Writer RSS, followed by the documented metadata
  reconstruction. Unsafe items fail generation rather than disappearing. The JSON
  and report remain available when generation fails.
- `verification.json`: a second real Laminas parse compared with the catalogue.
  A semantic difference exits nonzero. This checks retained catalogue fields, not
  byte equivalence, an external validator or actual podcast client behaviour.

Captures, output and scratch builds are gitignored. Small synthetic fixtures and
[the observed reconciliation](YLNT-RECONCILIATION.md) are committed; full live data
is local evidence, not a new archival store. The completed run is in
`captures/ylnt-2026-11-18/` and `output/ylnt/` relative to this directory.
See [the evaluation](EVALUATION.md) for findings and limits.

The experiment has its own PHPStan level 6 check because its deliberately temporary
JSON arrays contain mixed external metadata. Production `src/` retains the existing
maximum-level check. Formatting covers the experiment and tests. The test wrapper
selects the repository's Lerd/CI runtime; `composer test` remains available for the
wrapper to invoke.

## Comparing other libraries

The [library comparison](comparison/README.md) runs SimplePie, FeedIO, Poddle and
CeusMedia/RSS through the same preserved input and hostile fixtures. Ingestion and
publishing have separate results and [recommendations](comparison/RESULTS.md).
Comparison dependencies are an isolated Composer project; CI installs both projects
before running the combined test suite. Production dependencies remain unchanged.

## Reader evidence

The [Ticker Tape audit](TICKER-TAPE.md) describes how to reproduce the results
on the original YLNT capture. It needs only the plugin's main Composer project
with development dependencies. The [historical DOM/XPath evaluation](DOM-READER.md)
retains the prior reader comparison.
