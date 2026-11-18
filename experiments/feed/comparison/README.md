# Feed library comparison

Developer-only evaluation of SimplePie, FeedIO, Poddle and CeusMedia/RSS, alongside
the earlier Laminas experiment. See [results and recommendations](RESULTS.md).

The libraries live in an isolated Composer project with its own committed lockfile.
Their vendor directory is ignored; no production dependency or plugin API changes
are involved. PHP 8.5 is used, with DOM, XMLReader and mbstring among the required
extensions. From the plugin repository root:

```sh
lerd composer install
lerd composer --working-dir=experiments/feed/comparison install
./bin/test.sh
lerd composer feed:compare -- experiments/feed/captures/ylnt-2026-11-18 experiments/feed/output/comparison-new
lerd composer analyse:comparison
```

Use the existing `feed:experiment fetch` command for a new capture if needed. The
comparison itself is offline. Destinations must be new and the capture must be
successful, complete and SHA-256 verified. Outside Lerd, omit `lerd` and use
`CI=1 ./bin/test.sh`. CI installs both lockfiles and tests only synthetic fixtures.

The completed four-library run is in ignored
`experiments/feed/output/comparison-ylnt/`. It produces:

- `ingestion.json`: versions, source digest, native observations, getter-versus-source
  audits for YLNT, and every fixture for every reader. Poddle's strict and lenient
  modes are separate observations. Vendor runtime diagnostics are retained.
- `publishing.json`: separate native/read→write and catalogue-driven output audits;
  unsupported publishing capabilities are explicit. It includes the digest and
  versions and evaluates FeedIO and CeusMedia against each usable fixture catalogue.
- `feedio-native-roundtrip.xml`: unadapted read→write, intentionally defective.
- `feedio-catalogue-raw.xml`: catalogue mapping with raw optional values, also
  intentionally defective on YLNT.
- `feedio-catalogue-escaped.xml`: explicit namespace registration, independent RSS
  description/full-content mapping and escaped optional values.
- `ceus-native-roundtrip.xml`: default parser/model/renderer path, with metadata loss.
- `ceus-catalogue.xml`: independent catalogue → native models/built-in extensions →
  renderer. No custom PodcastIndex extension or DOM patching is added.

No output is served or published. A completed comparison exits zero even when a
library produces invalid XML or loses metadata: those are recorded observations,
not harness failures. Inspect the result statuses and differences. Tests assert
known failures as well as successes; a green suite does not mean all libraries
are suitable.

Native ingestion does not reuse Laminas to extract each candidate's values.
SimplePie consumes raw data with caching disabled; default date ordering is recorded
before disabling it to retain source order. FeedIO uses its public `read` path with
only external HTTP replaced by an in-memory response; parsing, fixers and models
remain real. Poddle fully consumes its lazy episode collection. CeusMedia uses its
default RSS parser and extension registry. Original bytes remain independent of all
models, convenience getters, filters and adapters.

Publishing receives the existing source-aware catalogue, so reader losses are not
silently blamed on the writer. FeedIO's optional-field escaping is a small measured
adapter, not a vendor fix or XML-repair pass. CeusMedia receives extension records
through its own built-in extension API, so unsupported fields remain unsupported.
The comparison reuses Laminas to reparse publication output, plus independent XML
namespace checks and a few mandatory RSS/podcast checks. This is not a complete
validator or a podcast-client certification test. Multiple enclosures are flagged
as a podcast interoperability issue, not an unambiguous RSS syntax violation.

External DTD/entity input is blocked by the harness, explicitly distinguished from
native rejection. A safe internal-entity fixture tests native behaviour without
reading files or making network requests. This is not an XXE security audit.
Relative clock assertions detect libraries inventing current dates without pinning
volatile timestamps in golden files. Optional metadata subtree comparisons ignore
indentation in channel containers; prefix/lexical transformations can still appear
as extension differences and should be interpreted alongside native output.
