<?php

declare(strict_types=1);

namespace Podcast\Experiment;

use DateTimeImmutable;
use DateTimeZone;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use RuntimeException;

/** Standalone RSS 2.0 experiment: PHP DOM/XPath only, no feed-library calls. */
final class DomReader
{
    private const ITUNES = 'http://www.itunes.com/dtds/podcast-1.0.dtd';

    /** @return array<string, mixed> */
    public static function read(string $xml): array
    {
        if ($xml === '' || strlen($xml) > 8 * 1024 * 1024) {
            throw new RuntimeException('XML must be nonempty and at most 8 MiB.');
        }
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $document = new DOMDocument();
            $loaded = $document->loadXML($xml, LIBXML_NONET);
            $errors = array_filter(libxml_get_errors(), static fn($error): bool => $error->level >= LIBXML_ERR_ERROR);

            if (! $loaded || $errors !== []) {
                throw new RuntimeException('Invalid XML: ' . implode('; ', array_map(static fn($error): string => trim($error->message) . ' (line ' . $error->line . ')', $errors)));
            }

            // Never load a DTD, expand entities, recover XML or enable XInclude.
            if ($document->doctype !== null) {
                throw new RuntimeException('DTDs and entity declarations are unsupported.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new DOMXPath($document, false);
        $xpath->registerNamespace('itunes', self::ITUNES);
        $xpath->registerNamespace('content', 'http://purl.org/rss/1.0/modules/content/');
        $channels = $xpath->query('/rss[@version="2.0"]/channel');

        if ($channels->length !== 1) {
            throw new RuntimeException('Expected one unnamespaced RSS 2.0 channel.');
        }
        $channel = $channels->item(0);
        $nodes = $xpath->query('/rss/channel/item');

        if ($xpath->evaluate('count(//item)') !== (float) $nodes->length) {
            throw new RuntimeException('Unsupported item placement; refusing to omit nested RSS items.');
        }
        $items = [];
        $seen = [];
        $previousDate = null;

        foreach ($nodes as $index => $node) {
            $issues = [];
            $guid = self::text($xpath, './guid', $node);
            $guidNode = $xpath->query('./guid', $node)->item(0);
            $flag = $guidNode instanceof DOMElement && $guidNode->hasAttribute('isPermaLink') ? $guidNode->getAttribute('isPermaLink') : null;
            $permalink = $guidNode === null ? null : match ($flag) {
                null, 'true' => true,
                'false' => false,
                default => null,
            };

            if ($guid === null || trim($guid) === '') {
                $issues[] = 'missing_guid';
            } elseif (isset($seen[$guid])) {
                $issues[] = 'duplicate_guid: first item ' . $seen[$guid];
            } else {
                $seen[$guid] = $index + 1;
            }

            if ($guidNode !== null && $permalink === null) {
                $issues[] = 'invalid_guid_permalink_flag';
            }

            foreach (['title', 'link', 'guid', 'pubDate', 'description', 'content:encoded', 'itunes:episode', 'itunes:season'] as $single) {
                if ($xpath->query('./' . $single, $node)->length > 1) {
                    $issues[] = 'multiple_single_value_fields: ' . $single;
                }
            }
            $rawDate = self::text($xpath, './pubDate', $node);
            [$date, $dateIssue] = self::date($rawDate);

            if ($dateIssue !== null) {
                $issues[] = $dateIssue;
            }

            if ($date !== null && $previousDate !== null && strcmp($date, $previousDate) > 0) {
                $issues[] = 'not_newest_first';
            }
            $previousDate = $date ?? $previousDate;
            $enclosures = [];

            foreach ($xpath->query('./enclosure', $node) as $enclosure) {
                if (! $enclosure instanceof DOMElement) {
                    continue;
                }
                $media = [];

                foreach (['url', 'type', 'length'] as $attribute) {
                    $media[$attribute] = $enclosure->hasAttribute($attribute) ? $enclosure->getAttribute($attribute) : null;
                }
                $enclosures[] = $media;

                if (! filter_var($media['url'], FILTER_VALIDATE_URL) || ! in_array(parse_url($media['url'] ?? '', PHP_URL_SCHEME), ['http', 'https'], true)) {
                    $issues[] = 'missing_or_invalid_enclosure_url';
                }

                if (! preg_match('~^(audio|video)/[a-z0-9.+-]+$~i', $media['type'] ?? '')) {
                    $issues[] = 'missing_or_unexpected_enclosure_mime';
                }

                if (! preg_match('/^[0-9]+$/D', $media['length'] ?? '') || trim($media['length'] ?? '', '0') === '') {
                    $issues[] = 'missing_or_suspicious_enclosure_length';
                }
            }

            if (count($enclosures) !== 1) {
                $issues[] = $enclosures === [] ? 'missing_enclosure' : 'multiple_enclosures';
            }
            $itunes = [];

            foreach (['author', 'episode', 'season', 'episodeType', 'duration', 'explicit', 'summary', 'subtitle'] as $field) {
                $itunes[$field] = self::text($xpath, './itunes:' . $field, $node);
            }

            if ($itunes['episode'] === null) {
                $issues[] = 'missing_explicit_episode_number';
            }
            $items[] = [
                'position' => $index + 1,
                'source' => ['guid' => $guid, 'guid_is_permalink' => $flag, 'pubDate' => $rawDate, 'fields' => self::fields($node)],
                'id' => $guid,
                'guid_is_permalink' => $permalink,
                'title' => self::text($xpath, './title', $node),
                'url' => self::text($xpath, './link', $node),
                'description' => self::text($xpath, './description', $node),
                'content' => self::text($xpath, './content:encoded', $node),
                'published_at' => $date,
                'author' => self::text($xpath, './author', $node),
                'artwork' => self::text($xpath, './itunes:image/@href', $node),
                'itunes' => $itunes,
                'enclosures' => $enclosures,
                'issues' => array_values(array_unique($issues)),
            ];
        }
        $issues = [];

        foreach (['title', 'link', 'description'] as $required) {
            if (trim(self::text($xpath, './' . $required, $channel) ?? '') === '') {
                $issues[] = 'missing_channel_' . $required;
            }
        }

        return ['source_sha256' => hash('sha256', $xml), 'feed' => ['title' => self::text($xpath, './title', $channel), 'url' => self::text($xpath, './link', $channel), 'description' => self::text($xpath, './description', $channel), 'language' => self::text($xpath, './language', $channel), 'artwork' => self::text($xpath, './itunes:image/@href', $channel), 'source_fields' => self::fields($channel), 'issues' => $issues], 'items' => $items, 'order_policy' => 'Direct RSS items in source order; no identity, description/content or date fallback.'];
    }

    private static function text(DOMXPath $xpath, string $query, DOMNode $node): ?string
    {
        return $xpath->query($query, $node)->item(0)?->textContent;
    }

    /** @return array{?string, ?string} */
    private static function date(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [null, 'missing_date'];
        }
        $input = trim($raw);
        $weekday = null;

        if (preg_match('/^([A-Za-z]{3}),\s*(.*)$/D', $input, $match)) {
            [, $weekday, $input] = $match;
        }

        foreach (['!d M y H:i:s O', '!d M Y H:i:s O', '!d M y H:i:s T', '!d M Y H:i:s T', '!Y-m-d\TH:i:sP', '!Y-m-d\TH:i:s.uP'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $input);
            $errors = DateTimeImmutable::getLastErrors();

            if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                continue;
            }

            if ($weekday !== null && strcasecmp($weekday, $date->format('D')) !== 0) {
                return [null, 'weekday_mismatch'];
            }

            return [$date->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM), str_contains($format, 'Y-m-d') ? 'non_rss_date_format' : null];
        }

        return [null, 'invalid_date'];
    }

    /** DOM fragments are derived evidence, not replacements for the original bytes.
     * @return list<array<string, mixed>>
     */
    private static function fields(DOMNode $node): array
    {
        $fields = [];

        foreach ($node->childNodes as $child) {
            if (! $child instanceof DOMElement || ($child->namespaceURI === null && $child->localName === 'item')) {
                continue;
            }
            $fragment = new DOMDocument('1.0', 'UTF-8');
            $fragment->appendChild($fragment->importNode($child, true));
            $attributes = [];

            foreach ($child->attributes as $attribute) {
                $attributes[$attribute->nodeName] = $attribute->nodeValue;
            }
            $fields[] = ['name' => $child->localName, 'namespace' => $child->namespaceURI ?? '', 'value' => $child->textContent, 'attributes' => $attributes, 'xml' => $fragment->saveXML($fragment->documentElement)];
        }

        return $fields;
    }
}
