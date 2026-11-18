<?php

declare(strict_types=1);

namespace Podcast\Experiment;

use DateTime;
use DOMDocument;
use DOMElement;
use FeedIo\Adapter\ClientInterface;
use FeedIo\Adapter\Http\Response;
use FeedIo\Adapter\ResponseInterface;
use FeedIo\Feed;
use FeedIo\Feed\ElementsAwareInterface;
use FeedIo\Feed\Node\ElementInterface;
use FeedIo\FeedIo;
use Nyholm\Psr7\Response as PsrResponse;
use RuntimeException;
use SimplePie\SimplePie;
use Throwable;

/** Native library observations, deliberately separate from the Laminas source adapter. */
final class Comparison
{
    /** @return array<string, mixed> */
    public static function observe(string $library, string $xml): array
    {
        $warnings = [];
        set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$warnings): bool {
            $warnings[] = ['severity' => $severity, 'message' => $message, 'file' => str_replace(__DIR__ . '/', '', $file), 'line' => $line];

            return true;
        });

        try {
            // Do not allow an external-entity fixture to access local files or the network.
            if (self::hasExternalDeclaration($xml)) {
                return ['status' => 'blocked_by_harness', 'reason' => 'External DTD/entity policy; not a native parser result.'];
            }
            $data = match ($library) {
                'dom' => DomReader::read($xml),
                'laminas' => self::laminas($xml),
                'simplepie' => self::simplepie($xml),
                'feedio' => self::feedio($xml),
                'poddle' => AdditionalLibraries::poddle($xml),
                'poddle-lenient' => AdditionalLibraries::poddle($xml, true),
                'ceus' => AdditionalLibraries::ceus($xml),
                default => throw new RuntimeException('Unknown comparison library.'),
            };

            return ['status' => 'accepted', ...$data, 'warnings' => $warnings];
        } catch (Throwable $error) {
            return ['status' => 'rejected', 'error' => $error::class . ': ' . $error->getMessage(), 'warnings' => $warnings];
        } finally {
            restore_error_handler();
        }
    }

    private static function hasExternalDeclaration(string $xml): bool
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml) && preg_match('/\bSYSTEM\b|\bPUBLIC\b/i', $xml)) {
            return true;
        }
        $previous = libxml_use_internal_errors(true);

        try {
            $document = new DOMDocument();
            $document->loadXML($xml, LIBXML_NONET);
            $doctype = $document->doctype;

            // DOM inspection also catches declarations in UTF-16/32 source bytes.
            return $doctype !== null && ($doctype->systemId !== '' || $doctype->publicId !== '' || preg_match('/\bSYSTEM\b|\bPUBLIC\b/i', $doctype->internalSubset ?? '') === 1);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** Native getters only; the existing Experiment::parse is the separate source-aware adapter.
     * @return array<string, mixed>
     */
    private static function laminas(string $xml): array
    {
        $feed = \Laminas\Feed\Reader\Reader::importString($xml);
        $items = [];

        foreach ($feed as $entry) {
            $issues = [];
            $date = null;

            try {
                $date = $entry->getDateCreated()?->format(DATE_ATOM);
            } catch (Throwable $error) {
                $issues[] = 'date_getter_error: ' . $error->getMessage();
            }
            $media = $entry->getEnclosure();
            $items[] = ['id' => $entry->getId(), 'title' => $entry->getTitle(), 'url' => $entry->getLink(), 'description' => $entry->getDescription(), 'content' => $entry->getContent(), 'published_at' => $date, 'enclosures' => $media === null ? [] : [['url' => $media->url ?? $media->href ?? null, 'type' => $media->type ?? null, 'length' => $media->length ?? null]], 'issues' => $issues];
        }

        return ['feed' => ['title' => $feed->getTitle(), 'description' => $feed->getDescription()], 'items' => $items, 'order_policy' => 'Native Reader getters, source order; no source-aware corrections.'];
    }

    /** @return array<string, mixed> */
    private static function simplepie(string $xml): array
    {
        $feed = new SimplePie();
        $feed->enable_cache(false);
        $feed->set_raw_data($xml);

        if (! $feed->init()) {
            throw new RuntimeException((string) $feed->error());
        }
        $defaultOrder = array_map(static fn($item) => $item->get_id(), $feed->get_items());
        $feed->enable_order_by_date(false);
        $items = [];

        foreach ($feed->get_items() as $item) {
            $enclosures = [];

            foreach ($item->get_enclosures() ?? [] as $enclosure) {
                $enclosures[] = ['url' => $enclosure->get_link(), 'type' => $enclosure->get_type(), 'length' => $enclosure->get_length(), 'duration' => $enclosure->get_duration(), 'thumbnails' => $enclosure->get_thumbnails()];
            }
            $items[] = [
                'id' => $item->get_id(),
                'id_without_fallback' => $item->get_id(false, false),
                'title' => $item->get_title(),
                'url' => $item->get_permalink(),
                'description' => $item->get_description(),
                'content' => $item->get_content(),
                'published_at' => $item->get_date(DATE_ATOM),
                'date_timestamp' => $item->get_date('U'),
                'authors' => array_map(static fn($author) => ['name' => $author->get_name(), 'email' => $author->get_email()], $item->get_authors() ?? []),
                'enclosures' => $enclosures,
                'tags' => self::simplepieTags($item),
            ];
        }

        return ['feed' => ['title' => $feed->get_title(), 'description' => $feed->get_description()], 'items' => $items, 'default_order_ids' => $defaultOrder, 'order_policy' => 'Date ordering disabled after recording the default order; native sanitisation and other defaults retained.'];
    }

    /** @return array<string, mixed> */
    private static function simplepieTags(\SimplePie\Item $item): array
    {
        $tags = [];

        foreach ([
            '' => ['guid', 'pubDate', 'description', 'enclosure', 'author'],
            Experiment::ITUNES => ['episode', 'season', 'episodeType', 'duration', 'author', 'image', 'summary', 'subtitle', 'explicit', 'title', 'keywords'],
            'https://podcastindex.org/namespace/1.0' => ['person', 'chapters'],
            'http://purl.org/rss/1.0/modules/content/' => ['encoded'],
            'urn:unexpected' => ['rating'],
        ] as $namespace => $names) {
            foreach ($names as $name) {
                $values = $item->get_item_tags($namespace, $name);

                if ($values !== null) {
                    $tags[$namespace . '#' . $name] = $values;
                }
            }
        }

        return $tags;
    }

    /** Only the external HTTP boundary is replaced; Reader, default fixers and models are real.
     * @param array<string, string> $headers
     */
    public static function feedioModel(string $xml, array $headers = []): Feed
    {
        $client = new class ($xml, $headers) implements ClientInterface {
            /** @param array<string, string> $headers */
            public function __construct(private string $xml, private array $headers) {}

            public function getResponse(string $url, ?DateTime $modifiedSince = null): ResponseInterface
            {
                return new Response(new PsrResponse(200, $this->headers, $this->xml), 0.0);
            }
        };

        $feed = new Feed();
        (new FeedIo($client))->read('https://example.invalid/preserved-feed.rss', $feed);

        return $feed;
    }

    /** @return array<string, mixed> */
    private static function feedio(string $xml): array
    {
        $feed = self::feedioModel($xml);
        $items = [];

        foreach ($feed as $item) {
            if (! $item instanceof \FeedIo\Feed\Item) {
                throw new RuntimeException('Unexpected FeedIO item implementation.');
            }
            $enclosures = [];

            foreach ($item->getMedias() as $media) {
                $enclosures[] = ['url' => $media->getUrl(), 'type' => $media->getType(), 'length' => $media->getLength()];
            }
            $items[] = [
                'id' => $item->getPublicId(),
                'guid_is_permalink' => $item->getPublicIdIsPermaLink(),
                'title' => $item->getTitle(),
                'url' => $item->getLink(),
                'description' => $item->getSummary(),
                'content' => $item->getContent(),
                'published_at' => $item->getLastModified()?->format(DATE_ATOM),
                'enclosures' => $enclosures,
                'native_array' => $item->toArray(),
                'elements' => self::elements($item),
            ];
        }

        return ['feed' => ['title' => $feed->getTitle(), 'description' => $feed->getDescription(), 'elements' => self::elements($feed), 'namespaces' => iterator_to_array($feed->getNS())], 'items' => $items, 'order_policy' => 'Default Reader and fixers, no filtering or sorting by the harness.'];
    }

    /** @return list<array<string, mixed>> */
    private static function elements(ElementsAwareInterface $node): array
    {
        $values = [];

        foreach ($node->getAllElements() as $element) {
            $attributes = [];

            foreach ($element->getAttributes() as $name => $value) {
                $attributes[$name] = $value;
            }
            $values[] = ['name' => $element->getName(), 'value' => $element->getValue(), 'attributes' => $attributes, 'children' => $element instanceof ElementsAwareInterface ? self::elements($element) : []];
        }

        return $values;
    }

    /** Build from the same normalised catalogue, not from FeedIO's possibly lossy reader output.
     * @param array<string, mixed> $catalogue
     */
    public static function publishFeedio(array $catalogue, bool $escapeOptionalValues = false): string
    {
        $feed = new Feed();
        $feed->setTitle($catalogue['feed']['title']);
        $feed->setLink($catalogue['feed']['url']);
        $feed->setDescription($catalogue['feed']['description']);
        $feed->setLanguage($catalogue['feed']['language']);
        $feed->addNS('content', 'http://purl.org/rss/1.0/modules/content/');
        self::addFields($feed, $feed, $catalogue['feed']['metadata_fields'], $escapeOptionalValues);

        foreach ($catalogue['items'] as $source) {
            $data = $source['normalized'];
            $item = new \FeedIo\Feed\Item();
            $item->setTitle($data['title']);
            $item->setLink($data['url']);
            $item->setPublicId($data['guid'], $data['guid_is_permalink'] !== 'false');
            $item->setLastModified($data['published_at'] === null ? null : new DateTime($data['published_at']));
            $item->setSummary($data['description']);
            // RSS Content maps to description; keep the separate full content as an optional element.
            $item->setContent($data['description']);
            $item->set('content:encoded', $escapeOptionalValues ? htmlspecialchars($data['content'], ENT_XML1 | ENT_QUOTES, 'UTF-8') : $data['content']);

            foreach ($data['enclosures'] as $enclosure) {
                $media = $item->newMedia();
                $media->setUrl($enclosure['url']);
                $media->setType($enclosure['type']);
                $media->setLength($enclosure['length']);
                $item->addMedia($media);
            }
            self::addFields($feed, $item, [...$data['rss_fields'], ...$data['extensions']], $escapeOptionalValues);
            $feed->add($item);
        }

        return (new FeedIo())->toRss($feed);
    }

    /** @param array<string, mixed> $catalogue
     * @return array<string, mixed>
     */
    public static function auditPublication(array $catalogue, string $xml): array
    {
        $previous = libxml_use_internal_errors(true);

        try {
            $document = new DOMDocument();
            $loaded = $document->loadXML($xml, LIBXML_NONET);
            $errors = array_map(static fn($error): string => trim($error->message), libxml_get_errors());

            if (! $loaded || $errors !== []) {
                return ['status' => 'invalid_xml', 'errors' => array_values(array_unique($errors))];
            }
            $xpath = new \DOMXPath($document);
            $rssIssues = [];
            $podcastIssues = [];
            $ids = [];

            foreach (['title', 'link', 'description'] as $required) {
                if (trim($xpath->evaluate('string(/rss/channel/' . $required . ')')) === '') {
                    $rssIssues[] = 'missing_channel_' . $required;
                }
            }

            foreach ($xpath->query('/rss/channel/item') as $index => $item) {
                $media = $xpath->query('./enclosure', $item);

                if ($media->length > 1) {
                    $podcastIssues[] = 'item.' . ($index + 1) . '.multiple_enclosures';
                } elseif ($media->length === 0) {
                    $podcastIssues[] = 'item.' . ($index + 1) . '.missing_enclosure';
                }

                foreach ($media as $enclosure) {
                    if (! $enclosure instanceof DOMElement) {
                        continue;
                    }

                    foreach (['url', 'type', 'length'] as $required) {
                        if (! $enclosure->hasAttribute($required) || $enclosure->getAttribute($required) === '') {
                            $rssIssues[] = 'item.' . ($index + 1) . '.missing_enclosure_' . $required;
                        }
                    }
                }
                $id = $xpath->evaluate('string(./guid)', $item);

                if ($id === '' || isset($ids[$id])) {
                    $podcastIssues[] = 'item.' . ($index + 1) . '.missing_or_duplicate_guid';
                }
                $ids[$id] = true;
            }
            $after = Experiment::parse($xml);
            $raw = Experiment::compare($catalogue, $after);

            // Owner/category containers have indentation-only text; compare those without formatting.
            foreach (['catalogue', 'after'] as $name) {
                $data = $name === 'catalogue' ? $catalogue : $after;

                foreach ($data['feed']['metadata_fields'] as &$field) {
                    $fragment = new DOMDocument();
                    $fragment->preserveWhiteSpace = false;
                    $fragment->loadXML($field['xml'], LIBXML_NONET);
                    $field['xml'] = $fragment->saveXML($fragment->documentElement);
                }
                unset($field);

                if ($name === 'catalogue') {
                    $catalogue = $data;
                } else {
                    $after = $data;
                }
            }
            $comparison = Experiment::compare($catalogue, $after);

            return ['status' => 'valid_xml', 'rss_structure_issues' => $rssIssues, 'podcast_issues' => $podcastIssues, ...$comparison, 'formatting_only_differences' => array_values(array_diff($raw['semantic_differences'], $comparison['semantic_differences']))];
        } catch (Throwable $error) {
            return ['status' => 'audit_failed', 'error' => $error->getMessage()];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @param array<string, mixed> $catalogue
     * @param array<string, mixed> $observation
     * @return array<string, mixed>
     */
    public static function auditIngestion(array $catalogue, array $observation): array
    {
        if ($observation['status'] !== 'accepted') {
            return ['status' => $observation['status']];
        }
        $differences = [];
        $trimmedDifferences = [];
        $sourceIds = array_column(array_column($catalogue['items'], 'normalized'), 'guid');
        $ids = array_column($observation['items'], 'id');

        foreach ($catalogue['items'] as $index => $source) {
            $expected = $source['normalized'];
            $actual = $observation['items'][$index] ?? [];

            foreach (['guid' => 'id', 'title' => 'title', 'url' => 'url', 'description' => 'description', 'content' => 'content', 'published_at' => 'published_at'] as $key => $nativeKey) {
                $value = $actual[$nativeKey] ?? null;
                $equal = $key === 'published_at' && $value !== null && $expected[$key] !== null ? strtotime($expected[$key]) === strtotime($value) : $expected[$key] === $value;

                if (! $equal) {
                    $differences[$key] = ($differences[$key] ?? 0) + 1;
                }

                if (in_array($key, ['description', 'content'], true) && trim($expected[$key] ?? '') !== trim($value ?? '')) {
                    $trimmedDifferences[$key] = ($trimmedDifferences[$key] ?? 0) + 1;
                }
            }
            $media = array_map(static fn(array $item): array => ['url' => $item['url'], 'type' => $item['type'], 'length' => $item['length'] === null ? null : (string) $item['length']], $actual['enclosures'] ?? []);

            if ($expected['enclosures'] !== $media) {
                $differences['enclosures'] = ($differences['enclosures'] ?? 0) + 1;
            }
        }

        return ['item_count' => count($ids), 'source_count' => count($sourceIds), 'same_source_id_order' => $sourceIds === $ids, 'field_difference_counts' => $differences, 'html_difference_counts_ignoring_outer_whitespace' => $trimmedDifferences, 'note' => 'Differences compare native getters with the source-aware catalogue; differences are not necessarily lost source data. Available raw-tag, native-model and XML evidence is recorded separately; convenience-field differences are not automatically evidence loss.'];
    }

    /** Use FeedIO's generic optional-element API; no DOM patching of generated RSS.
     * @param list<array<string, mixed>> $fields
     */
    private static function addFields(Feed $feed, ElementsAwareInterface $target, array $fields, bool $escapeOptionalValues): void
    {
        foreach ($fields as $field) {
            if (in_array($field['namespace'], ['http://www.w3.org/2005/Atom', 'https://fireside.fm/modules/rss/fireside'], true)) {
                continue;
            }
            $document = new DOMDocument();
            $document->loadXML($field['xml'], LIBXML_NONET);
            $target->addElement(self::element($feed, $document->documentElement, $escapeOptionalValues));
        }
    }

    private static function element(Feed $feed, DOMElement $node, bool $escapeOptionalValues): ElementInterface
    {
        if ($node->prefix !== '') {
            $feed->addNS($node->prefix, $node->namespaceURI);
        }
        $element = $feed->newElement()->setName($node->nodeName);

        foreach ($node->attributes as $attribute) {
            $element->setAttribute($attribute->nodeName, $attribute->nodeValue);
        }
        $children = [];

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $children[] = $child;
            }
        }

        if ($children === []) {
            $element->setValue($escapeOptionalValues ? htmlspecialchars($node->textContent, ENT_XML1 | ENT_QUOTES, 'UTF-8') : $node->textContent);
        } elseif ($element instanceof ElementsAwareInterface) {
            // shortcut: mixed text and child elements need a dedicated mapping if a real feed requires them.
            foreach ($children as $child) {
                $element->addElement(self::element($feed, $child, $escapeOptionalValues));
            }
        }

        return $element;
    }
}
