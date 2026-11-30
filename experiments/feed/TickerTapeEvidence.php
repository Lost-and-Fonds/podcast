<?php

declare(strict_types=1);

namespace Podcast\Experiment;

use DateTimeImmutable;
use TickerTape\Category;
use TickerTape\Enclosure;
use TickerTape\Feed;
use TickerTape\Issue;
use TickerTape\ObservedValue;
use TickerTape\SourceElement;
use TickerTape\SourcePart;

/**
 * Record Ticker Tape observations for offline comparison with the retained source.
 * This is evidence for the experiment, not a Discovery record or a feed format.
 *
 * @phpstan-type Diagnostic array{code: string, severity: string, message: string, path: ?string, line: ?int, column: ?int}
 */
final class TickerTapeEvidence
{
    /**
     * Export feed and item observations without choosing identities or media.
     * The XML tree remains separately available so repeated values are inspectable.
     *
     * @return array<string, mixed>
     */
    public static function fromFeed(Feed $feed): array
    {
        $items = [];

        foreach ($feed->items as $item) {
            $items[] = [
                'path' => $item->source->location->path,
                'title' => self::observation($item->title),
                'description' => self::observation($item->description),
                'content' => self::observation($item->content),
                'link' => self::observation($item->link),
                'guid' => self::observation($item->guid),
                'guid_is_permalink' => self::observation($item->guidIsPermaLink),
                'published_at' => self::observation($item->publishedAt),
                'categories' => array_map(self::category(...), $item->categories),
                'enclosures' => array_map(self::enclosure(...), $item->enclosures),
                'issues' => array_map(self::diagnostic(...), $item->issues),
            ];
        }

        return [
            'channel' => [
                'path' => $feed->source->location->path,
                'title' => self::observation($feed->title),
                'description' => self::observation($feed->description),
                'link' => self::observation($feed->link),
                'language' => self::observation($feed->language),
                'published_at' => self::observation($feed->publishedAt),
                'last_built_at' => self::observation($feed->lastBuiltAt),
                'categories' => array_map(self::category(...), $feed->categories),
                'issues' => array_map(self::diagnostic(...), $feed->issues),
            ],
            'items' => $items,
            'source' => self::source($feed->root),
        ];
    }

    /**
     * Keep diagnostic codes, severity and source coordinates for comparison.
     *
     * @return Diagnostic
     */
    public static function diagnostic(Issue $issue): array
    {
        return [
            'code' => $issue->code,
            'severity' => $issue->severity->name,
            'message' => $issue->message,
            'path' => $issue->location->path,
            'line' => $issue->location->line,
            'column' => $issue->location->column,
        ];
    }

    /**
     * Keep the original text, interpreted value and validity as separate facts.
     *
     * @template T of string|bool|int|DateTimeImmutable
     * @param ObservedValue<T> $observation
     * @return array{raw: ?string, value: string|bool|int|null, validity: string, issues: list<Diagnostic>}
     */
    private static function observation(ObservedValue $observation): array
    {
        $value = $observation->value;

        return [
            'raw' => $observation->raw,
            'value' => $value instanceof DateTimeImmutable ? $value->format(DATE_ATOM) : $value,
            'validity' => $observation->validity->name,
            'issues' => array_map(self::diagnostic(...), $observation->issues),
        ];
    }

    /**
     * Keep the declared category and its optional domain together.
     *
     * @return array<string, mixed>
     */
    private static function category(Category $category): array
    {
        return [
            'name' => self::observation($category->name),
            'domain' => self::observation($category->domain),
        ];
    }

    /**
     * Record the publisher's claims for one enclosure without checking the media.
     *
     * @return array<string, mixed>
     */
    private static function enclosure(Enclosure $enclosure): array
    {
        return [
            'url' => self::observation($enclosure->url),
            'length' => self::observation($enclosure->length),
            'type' => self::observation($enclosure->type),
        ];
    }

    /**
     * Record the parsed tree, including unknown names and repeated nodes in order.
     * The capture remains the only byte-for-byte representation.
     *
     * @return array<string, mixed>
     */
    private static function source(SourceElement $element): array
    {
        $attributes = array_map(static fn($attribute): array => [
            'namespace' => $attribute->namespaceUri,
            'prefix' => $attribute->prefix,
            'name' => $attribute->localName,
            'value' => $attribute->value,
        ], $element->attributes());
        // XML attribute order is not significant or guaranteed by the source API.
        sort($attributes);

        return [
            'namespace' => $element->namespaceUri,
            'prefix' => $element->prefix,
            'name' => $element->localName,
            'attributes' => $attributes,
            'children' => array_map(static fn(SourceElement|SourcePart $child): array => $child instanceof SourceElement
                ? self::source($child)
                : ['kind' => $child->kind->name, 'value' => $child->value, 'target' => $child->target], $element->children()),
        ];
    }
}
