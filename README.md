# Stashd Podcast plugin

Podcast Broadcast plugin for Stashd. It publishes RSS 2.0 feeds with iTunes,
Atom, content, and Podcasting 2.0 metadata from Vault media.

Audio mode prefers original audio and derives MP3 from video through the
declared package helper when needed. Video mode publishes the video resource
directly. Matching captions are converted into durable plain-text transcript
artifacts and exposed through Podcasting 2.0. `funding_url` is emitted as
`podcast:funding`, with a supported funding link in feed or episode text as a
fallback.

Production installation uses Stashd's OCI installer (`stashd:plugin-install
ghcr.io/lost-and-fonds/podcast:<version>`). Composer is for local development
only. The package requires PHP 8.5, `stashd/php-sdk`, and FFmpeg available to
the plugin runtime through the declared helper. Run `composer test` for local
provider tests. The core application owns persistence, publication, activation,
and lifecycle orchestration.

## Release artifact

`stashd-plugin/helpers.lock.json` pins the GPL FFmpeg payload for linux/amd64
and linux/arm64. Core verifies and materializes that payload; host PATH is not
used.

## Feed parsing experiment

The isolated [feed experiment](experiments/feed/README.md) captures original RSS
and inspects retained bytes offline with Ticker Tape. It includes synthetic
feed tests and a [reproducible 52-item YLNT audit](experiments/feed/TICKER-TAPE.md).
The plugin ships Broadcast and OPML export; there is no production Podcast Input.

The [reader/writer comparison](experiments/feed/comparison/RESULTS.md) also evaluates
SimplePie, FeedIO, Poddle and CeusMedia/RSS against the preserved feed and fixtures.

The [historical DOM/XPath evaluation](experiments/feed/DOM-READER.md) records the
comparison that preceded Ticker Tape.
