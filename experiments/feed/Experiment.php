<?php

declare(strict_types=1);

namespace Podcast\Experiment;

use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use Laminas\Feed\Reader\Reader;
use Laminas\Feed\Writer\Feed;
use RuntimeException;
use Throwable;

/** Developer-only RSS 2.0 experiment; these arrays are not plugin contracts. */
final class Experiment
{
    public const YLNT = 'https://feeds.fireside.fm/youlooknicetoday/rss';
    public const ITUNES = 'http://www.itunes.com/dtds/podcast-1.0.dtd';

    public static function write(string $path, string $bytes): void
    {
        if (file_put_contents($path, $bytes, LOCK_EX) !== strlen($bytes)) {
            throw new RuntimeException("Cannot write $path");
        }
    }

    public static function read(string $path): string
    {
        $bytes = file_get_contents($path);

        if ($bytes === false) {
            throw new RuntimeException("Cannot read $path");
        }

        return $bytes;
    }

    public static function directory(string $path): void
    {
        if (file_exists($path) || ! mkdir($path, 0755, true)) {
            throw new RuntimeException("Use a new output directory: $path");
        }
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /** Preserve response body bytes (after HTTP transfer framing), including unsuccessful bodies. */
    public static function fetch(string $url, string $directory): void
    {
        if (! in_array(parse_url($url, PHP_URL_SCHEME), ['https', 'http'], true)) {
            throw new RuntimeException('Only HTTP(S) feed URLs are supported.');
        }
        self::directory($directory);
        $headers = [];
        $body = '';
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_USERAGENT => 'Stashd-podcast-feed-experiment/1',
            CURLOPT_HTTPHEADER => ['Accept: application/rss+xml, application/xml, text/xml', 'Accept-Encoding: identity'],
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
                $headers[] = $line;

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 8 * 1024 * 1024) {
                    return 0;
                }
                $body .= $chunk;

                return strlen($chunk);
            },
        ]);
        $success = curl_exec($curl);
        $info = curl_getinfo($curl);
        $error = curl_error($curl);
        self::write($directory . '/source.xml', $body);
        self::write($directory . '/headers.txt', implode('', $headers));
        self::write($directory . '/capture.json', self::json([
            'requested_url' => $url,
            'final_url' => $info['url'],
            'fetched_at' => gmdate(DATE_ATOM),
            'status' => $info['http_code'],
            'redirect_count' => $info['redirect_count'],
            'content_type' => $info['content_type'],
            'bytes' => strlen($body),
            'sha256' => hash('sha256', $body),
            'complete' => $success !== false,
            'error' => $error === '' ? null : $error,
            'headers_file' => 'headers.txt',
        ]));

        if ($success === false || $info['http_code'] < 200 || $info['http_code'] >= 300) {
            throw new RuntimeException("Feed acquisition failed (HTTP {$info['http_code']}): $error; evidence saved in $directory");
        }
    }

    /** @return list<array{name: string, namespace: string, value: string, attributes: array<string, string>, xml: string}> */
    private static function fields(DOMElement $node): array
    {
        $fields = [];

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName !== 'item') {
                $fragment = new DOMDocument();
                $fragment->appendChild($fragment->importNode($child, true));
                $attributes = [];

                foreach ($child->attributes as $attribute) {
                    $attributes[$attribute->nodeName] = $attribute->nodeValue;
                }
                $fields[] = ['name' => $child->localName, 'namespace' => $child->namespaceURI ?? '', 'value' => $child->textContent, 'attributes' => $attributes, 'xml' => $fragment->saveXML($fragment->documentElement)];
            }
        }

        return $fields;
    }

    private static function value(DOMElement $node, string $name, string $namespace = ''): ?string
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $name && ($child->namespaceURI ?? '') === $namespace) {
                return $child->textContent;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public static function parse(string $xml): array
    {
        // No DTDs, entity expansion or XML repair at this external trust boundary.
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            throw new RuntimeException('DTDs and entity declarations are unsupported.');
        }
        $previous = libxml_use_internal_errors(true);

        try {
            $reader = Reader::importString($xml);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (! $reader instanceof \Laminas\Feed\Reader\Feed\Rss) {
            throw new RuntimeException('This experiment supports RSS 2.0 only.');
        }
        $channel = $reader->getDomDocument()->getElementsByTagName('channel')->item(0);

        if ($reader->getType() !== Reader::TYPE_RSS_20 || ! $channel instanceof DOMElement) {
            throw new RuntimeException('This experiment supports RSS 2.0 channels only.');
        }

        if ($reader->getDomDocument()->getElementsByTagName('item')->length !== count($reader)) {
            throw new RuntimeException('Unsupported nested items: Laminas did not expose every source item.');
        }
        $items = [];
        $seen = [];
        $lastDate = null;

        foreach ($reader as $index => $entry) {
            $node = $entry->getElement();
            $issues = [];
            $guid = self::value($node, 'guid');
            $rawDate = self::value($node, 'pubDate');
            $date = null;

            try {
                $parsedDate = $entry->getDateCreated();
                $date = $parsedDate ? $parsedDate->format(DATE_ATOM) : null;
            } catch (Throwable $error) {
                $issues[] = 'laminas_date_error: ' . $error->getMessage();
            }

            if ($rawDate === null || trim($rawDate) === '' || strtotime($rawDate) === false || $date === null) {
                $issues[] = 'missing_or_invalid_date';
            } elseif (date_parse($rawDate)['warning_count'] > 0 || date_parse($rawDate)['error_count'] > 0) {
                $issues[] = 'date_normalized_with_warnings';
            }

            if ($rawDate !== null && ! preg_match('/^(?:[A-Za-z]{3},\s*)?[0-9]{1,2} [A-Za-z]{3} [0-9]{2,4} [0-9]{2}:[0-9]{2}(?::[0-9]{2})? (?:[+-][0-9]{4}|[A-Za-z]{1,5})$/D', trim($rawDate))) {
                $issues[] = 'unexpected_date_format';
            }

            if ($date !== null && $lastDate !== null && strtotime($date) > strtotime($lastDate)) {
                $issues[] = 'not_newest_first';
            }
            $lastDate = $date ?? $lastDate;

            if ($guid === null || trim($guid) === '') {
                $issues[] = 'missing_guid';
            } elseif (isset($seen[$guid])) {
                $issues[] = 'duplicate_guid: first item ' . $seen[$guid];
            } else {
                $seen[$guid] = $index + 1;
            }
            $enclosures = [];

            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && $child->tagName === 'enclosure') {
                    $enclosure = [];

                    foreach (['url', 'type', 'length'] as $attribute) {
                        $enclosure[$attribute] = $child->hasAttribute($attribute) ? $child->getAttribute($attribute) : null;
                    }
                    $enclosures[] = $enclosure;

                    if (! filter_var($enclosure['url'], FILTER_VALIDATE_URL) || ! in_array(parse_url($enclosure['url'] ?? '', PHP_URL_SCHEME), ['https', 'http'], true)) {
                        $issues[] = 'missing_or_invalid_enclosure_url';
                    }

                    if (! preg_match('~^(audio|video)/[a-z0-9.+-]+$~i', $enclosure['type'] ?? '')) {
                        $issues[] = 'missing_or_unexpected_enclosure_mime';
                    }

                    if (! preg_match('/^[0-9]+$/D', $enclosure['length'] ?? '') || (int) $enclosure['length'] <= 0) {
                        $issues[] = 'missing_or_suspicious_enclosure_length';
                    }
                }
            }

            if (count($enclosures) !== 1) {
                $issues[] = count($enclosures) === 0 ? 'missing_enclosure' : 'multiple_enclosures';
            }
            $podcast = $entry->getExtension('Podcast');
            $episode = self::value($node, 'episode', self::ITUNES);

            if ($episode === null) {
                $issues[] = 'missing_explicit_episode_number';
            }
            $title = $entry->getTitle();
            $link = $entry->getLink();
            $classification = 'ambiguous';
            $reason = 'No YLNT-specific classification rule matched.';

            // A case-study rule, not a general podcast classifier; never use position or expected count.
            if (trim($title) === 'California King: "What is HØL?"' && $link === 'https://youlooknicetoday.fireside.fm/hol') {
                $classification = 'california_king_announcement';
                $reason = 'Exact title and /hol link; classification is a reviewable case-study inference.';
            } elseif (preg_match('/^Episode ([1-9][0-9]*): .+/u', $title, $match) && preg_match('~^https://youlooknicetoday\.fireside\.fm/[^/?#]+$~', $link)) {
                $classification = 'ylnt_episode';
                $reason = 'Explicit Episode N: title on the YLNT Fireside site; title number is not an iTunes episode field.';
            }

            if ($episode !== null && (! ctype_digit($episode) || (isset($match[1]) && $classification === 'ylnt_episode' && (int) $episode !== (int) $match[1]))) {
                $issues[] = 'invalid_or_conflicting_episode_number';
            }
            $fields = self::fields($node);

            foreach ($fields as $field) {
                if ($field['namespace'] !== '' && ! in_array($field['namespace'], [self::ITUNES, 'https://podcastindex.org/namespace/1.0', 'https://fireside.fm/modules/rss/fireside', 'http://purl.org/rss/1.0/modules/content/', 'http://purl.org/dc/elements/1.1/', 'http://www.w3.org/2005/Atom', 'http://purl.org/rss/1.0/modules/slash/', 'http://www.google.com/schemas/play-podcasts/1.0'], true)) {
                    $issues[] = 'unmapped_namespace: ' . $field['namespace'];
                }
            }
            $items[] = [
                'position' => $index + 1,
                'source' => ['guid' => $guid, 'pubDate' => $rawDate, 'fields' => $fields],
                'normalized' => [
                    'guid' => $guid,
                    'guid_is_permalink' => $node->getElementsByTagName('guid')->item(0)?->getAttribute('isPermaLink') ?: 'true',
                    'rss_fields' => array_values(array_filter($fields, static fn(array $field): bool => $field['namespace'] === '' && in_array($field['name'], ['author', 'category', 'source'], true))),
                    'title' => $title,
                    'url' => $link,
                    'description' => $entry->getDescription(),
                    'content' => $entry->getContent(),
                    'published_at' => $date,
                    'authors' => $entry->getAuthors() ? iterator_to_array($entry->getAuthors()) : [],
                    'enclosures' => $enclosures,
                    'artwork' => $node->getElementsByTagNameNS(self::ITUNES, 'image')->item(0)?->getAttribute('href') ?: null,
                    'episode' => $episode,
                    'season' => self::value($node, 'season', self::ITUNES),
                    'episode_type' => self::value($node, 'episodeType', self::ITUNES),
                    'extensions' => array_values(array_filter($fields, static fn(array $field): bool => $field['namespace'] !== '' && $field['name'] !== 'encoded')),
                ],
                'laminas' => ['id' => $entry->getId(), 'enclosure' => $entry->getEnclosure(), 'podcast_episode' => $podcast instanceof \Laminas\Feed\Reader\Extension\Podcast\Entry ? $podcast->getEpisode() : null, 'podcast_duration' => $podcast instanceof \Laminas\Feed\Reader\Extension\Podcast\Entry ? $podcast->getDuration() : null],
                'inferred' => ['classification' => $classification, 'reason' => $reason, 'title_episode_number' => isset($match[1]) && $classification === 'ylnt_episode' ? (int) $match[1] : null],
                'issues' => array_values(array_unique($issues)),
            ];
        }

        return [
            'schema' => 'feed-experiment/1',
            'source_sha256' => hash('sha256', $xml),
            'parser' => ['library' => 'laminas/laminas-feed', 'version' => \Composer\InstalledVersions::getPrettyVersion('laminas/laminas-feed'), 'php' => PHP_VERSION],
            'feed' => ['title' => $reader->getTitle(), 'url' => $reader->getLink(), 'description' => $reader->getDescription(), 'language' => $reader->getLanguage(), 'source_fields' => self::fields($channel), 'metadata_fields' => array_values(array_filter(self::fields($channel), static fn(array $field): bool => $field['namespace'] !== '' || in_array($field['name'], ['copyright', 'image', 'category', 'managingEditor', 'webMaster'], true)))],
            'items' => $items,
        ];
    }

    /** @param array<string, mixed> $catalogue */
    public static function generate(array $catalogue): string
    {
        $feed = new Feed();
        $feed->setTitle($catalogue['feed']['title'])->setLink($catalogue['feed']['url'])->setDescription($catalogue['feed']['description']);

        if ($catalogue['feed']['language']) {
            $feed->setLanguage($catalogue['feed']['language']);
        }

        foreach ($catalogue['items'] as $item) {
            $data = $item['normalized'];

            if (count(array_filter($item['issues'], static fn(string $issue): bool => str_starts_with($issue, 'duplicate_guid:'))) > 0 || ($data['guid'] === null || trim($data['guid']) === '') || ! $data['published_at'] || count($data['enclosures']) !== 1 || array_intersect($item['issues'], ['missing_or_invalid_date', 'unexpected_date_format', 'date_normalized_with_warnings', 'missing_or_invalid_enclosure_url', 'missing_or_unexpected_enclosure_mime', 'missing_or_suspicious_enclosure_length'])) {
                throw new RuntimeException('Cannot safely regenerate item ' . $item['position'] . '; review its issues.');
            }
            $entry = $feed->createEntry();
            $entry->setId($data['guid'])->setTitle($data['title'])->setLink($data['url']);
            $entry->setDescription($data['description'])->setContent($data['content']);
            $entry->setDateCreated(new DateTimeImmutable($data['published_at']));
            $enclosure = $data['enclosures'][0];
            $entry->setEnclosure(['uri' => $enclosure['url'], 'type' => $enclosure['type'], 'length' => $enclosure['length']]);
            $itunes = $entry->getExtension('ITunes');

            foreach (['episode' => 'setItunesEpisode', 'season' => 'setItunesSeason', 'episode_type' => 'setItunesEpisodeType'] as $key => $method) {
                if ($data[$key] !== null) {
                    $itunes->{$method}($data[$key]);
                }
            }
            $feed->addEntry($entry);
        }
        $xml = $feed->export('rss');
        $document = new DOMDocument();
        $document->loadXML($xml, LIBXML_NONET);
        $channel = $document->getElementsByTagName('channel')->item(0);
        self::restoreFields($document, $channel, $catalogue['feed']['metadata_fields'], ['copyright', 'image', 'category', 'managingEditor', 'webMaster']);

        foreach ($document->getElementsByTagName('item') as $index => $node) {
            $item = $catalogue['items'][$index];

            // Writer emits slash:comments=0 without source evidence.
            foreach (iterator_to_array($node->getElementsByTagNameNS('http://purl.org/rss/1.0/modules/slash/', 'comments')) as $comments) {
                $comments->parentNode->removeChild($comments);
            }
            self::restoreFields($document, $node, $item['normalized']['extensions'], []);
            self::restoreFields($document, $node, $item['normalized']['rss_fields'], ['author', 'category', 'source']);
            $guid = $node->getElementsByTagName('guid')->item(0);

            $guid->setAttribute('isPermaLink', $item['normalized']['guid_is_permalink']);
        }

        return $document->saveXML();
    }

    /** @param list<array{name: string, namespace: string, value: string, attributes: array<string, string>, xml: string}> $fields
     * @param list<string> $rssNames
     */
    private static function restoreFields(DOMDocument $document, DOMElement $parent, array $fields, array $rssNames): void
    {
        foreach ($fields as $field) {
            // Do not advertise the original publisher's self/hub URLs or operational Fireside fields.
            if ($field['namespace'] === 'http://www.w3.org/2005/Atom' || $field['namespace'] === 'https://fireside.fm/modules/rss/fireside') {
                continue;
            }

            if ($field['namespace'] === '' && ! in_array($field['name'], $rssNames, true)) {
                continue;
            }

            if ($field['namespace'] === self::ITUNES && in_array($field['name'], ['episode', 'season', 'episodeType'], true) && $parent->localName === 'item') {
                continue;
            }
            $fragment = new DOMDocument();
            $fragment->loadXML($field['xml'], LIBXML_NONET);
            $parent->appendChild($document->importNode($fragment->documentElement, true));
        }
    }

    /**
     * Compare semantic catalogue fields, without claiming byte or full XML round-tripping.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<string, mixed>
     */
    public static function compare(array $before, array $after): array
    {
        $differences = [];

        foreach (['title', 'url', 'description', 'language'] as $field) {
            if ($before['feed'][$field] !== $after['feed'][$field]) {
                $differences[] = 'feed.' . $field;
            }
        }

        if (self::comparableExtensions($before['feed']['metadata_fields']) !== self::comparableExtensions($after['feed']['metadata_fields'])) {
            $differences[] = 'feed.metadata_fields';
        }

        if (count($before['items']) !== count($after['items'])) {
            $differences[] = 'item_count';
        }

        foreach ($before['items'] as $index => $item) {
            $expected = $item['normalized'];
            $actual = $after['items'][$index]['normalized'] ?? [];

            foreach ($expected as $field => $value) {
                if ($field === 'extensions') {
                    $value = self::comparableExtensions($value);
                    $actual[$field] = self::comparableExtensions($actual[$field] ?? []);
                }

                if ($value !== ($actual[$field] ?? null)) {
                    $differences[] = 'item.' . ($index + 1) . '.' . $field;
                }
            }
        }

        return ['compared_items' => count($before['items']), 'semantic_differences' => $differences, 'scope' => 'Normalised feed basics, retained channel metadata and item fields, excluding Fireside operational extensions and Atom self/hub links. XML formatting and source date spelling are not compared.'];
    }

    /**
     * @param list<array{name: string, namespace: string, value: string, attributes: array<string, string>, xml: string}> $fields
     * @return list<string>
     */
    private static function comparableExtensions(array $fields): array
    {
        $values = [];

        foreach ($fields as $field) {
            if (in_array($field['namespace'], ['http://www.w3.org/2005/Atom', 'https://fireside.fm/modules/rss/fireside'], true)) {
                continue;
            }
            $document = new DOMDocument();
            $document->loadXML($field['xml'], LIBXML_NONET);
            $values[] = $document->C14N();
        }
        sort($values);

        return $values;
    }

    /** @param array<string, mixed> $catalogue */
    public static function report(array $catalogue): string
    {
        $counts = array_count_values(array_column(array_column($catalogue['items'], 'inferred'), 'classification'));
        $lines = ['# Feed reconciliation', '', 'Source SHA-256: `' . $catalogue['source_sha256'] . '`', '', 'Parsed items: ' . count($catalogue['items']), 'YLNT episodes: ' . ($counts['ylnt_episode'] ?? 0), 'California King announcements: ' . ($counts['california_king_announcement'] ?? 0), 'Ambiguous: ' . ($counts['ambiguous'] ?? 0), '', 'Expectation: 51 episodes + 1 announcement. Counts are observations, never parser input.', '', 'Rules: an exact California King title plus /hol link identifies the announcement; Episode N: titles with a YLNT Fireside item link identify episode candidates. All others remain ambiguous. Source itunes:episodeType is not used for this distinction.', '', '| Item | Classification | Title | Issues |', '| --- | --- | --- | --- |'];
        $issueCounts = array_count_values(array_merge([], ...array_column($catalogue['items'], 'issues')));
        $allIssues = array_merge([], ...array_column($catalogue['items'], 'issues'));
        $summary = [];

        foreach (['GUID problems' => '/^(missing_guid|duplicate_guid)/', 'Date problems' => '/date/', 'Enclosure problems' => '/enclosure/', 'Missing explicit episode numbers' => '/^missing_explicit_episode_number$/'] as $label => $pattern) {
            $summary[] = $label . ': ' . count(preg_grep($pattern, $allIssues));
        }
        array_splice($lines, count($lines) - 2, 0, [...$summary, '']);
        array_splice($lines, count($lines) - 2, 0, ['Issue totals: ' . self::json($issueCounts), '']);
        $numbers = [];

        foreach ($catalogue['items'] as $item) {
            $numbers[] = $item['inferred']['title_episode_number'];
            $lines[] = '| ' . $item['position'] . ' | ' . $item['inferred']['classification'] . ' | ' . str_replace(['|', "\n"], ['\\|', ' '], $item['normalized']['title'] ?? '') . ' | ' . implode('; ', $item['issues']) . ' |';
        }
        $numbers = array_values(array_filter($numbers, static fn($number): bool => $number !== null));
        $lines[] = '';
        $lines[] = 'Missing title numbers within expected 1–51: ' . (implode(', ', array_diff(range(1, 51), $numbers)) ?: 'none');
        $lines[] = 'Duplicate title numbers: ' . self::json(array_filter(array_count_values($numbers), static fn(int $count): bool => $count > 1));
        $lines[] = 'Count reconciliation: ' . (($counts['ylnt_episode'] ?? 0) === 51 && ($counts['california_king_announcement'] ?? 0) === 1 && count($catalogue['items']) === 52 ? 'matches 51 + 1' : 'DISCREPANCY; review ambiguous items and source evidence');

        return implode("\n", $lines) . "\n";
    }
}
