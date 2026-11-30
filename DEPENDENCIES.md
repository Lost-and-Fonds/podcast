# Dependency decisions

Podcast Broadcast uses Laminas Feed Writer to generate RSS. The offline feed
experiment uses the published `lost-and-fonds/ticker-tape` package to interpret
RSS 2.0. Ticker Tape is a development dependency until there is a production
Input. Laminas Reader remains in the historical comparisons and verifies the
regeneration experiment.

FFmpeg is an external helper payload owned by the release artifact, not a PHP
wrapper or a Core dependency.
