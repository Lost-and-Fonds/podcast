<?php

declare(strict_types=1);

namespace Podcast\Experiment;

use CeusMedia\RSS\Extension\Content\ItemData as ContentData;
use CeusMedia\RSS\Extension\Extensions;
use CeusMedia\RSS\Extension\ITunes\ChannelData;
use CeusMedia\RSS\Extension\ITunes\ItemData;
use CeusMedia\RSS\Model\Channel;
use CeusMedia\RSS\Model\Enclosure;
use CeusMedia\RSS\Model\Guid;
use CeusMedia\RSS\Model\Item;
use CeusMedia\RSS\Model\Person;
use CeusMedia\RSS\Parser;
use CeusMedia\RSS\Renderer;
use DateTimeImmutable;
use DOMDocument;
use PhanAn\Poddle\Poddle;
use RuntimeException;

/** Additional native readers and CeusMedia's built-in publishing extensions. */
final class AdditionalLibraries
{
    /** @return array<string, mixed> */
    public static function poddle(string $xml, bool $ignoreInvalids = false): array
    {
        $feed = Poddle::fromXml($xml);
        $channel = $feed->getChannel();
        $items = [];

        foreach ($feed->getEpisodes($ignoreInvalids) as $episode) {
            $items[] = [
                'id' => $episode->guid->value,
                'guid_is_permalink' => $episode->guid->isPermaLink,
                'title' => $episode->title,
                'url' => $episode->metadata->link,
                'description' => $episode->metadata->description,
                'content' => null,
                'published_at' => $episode->metadata->pubDate?->format(DATE_ATOM),
                'enclosures' => [$episode->enclosure->toArray()],
                'native_array' => $episode->toArray(),
            ];
        }

        return ['feed' => $channel->toArray(), 'items' => $items, 'preserved_xml_sha256' => hash('sha256', $feed->xml), 'order_policy' => $ignoreInvalids ? 'Native getEpisodes(true): invalid episodes silently skipped.' : 'Native strict lazy episode iteration fully consumed, no filtering.'];
    }

    /** @return array<string, mixed> */
    public static function ceus(string $xml): array
    {
        $channel = Parser::parse($xml);
        $items = [];

        foreach ($channel->getItems() as $item) {
            $itunes = $item->getExtension(ItemData::class);
            $content = $item->getExtension(ContentData::class);
            $enclosure = $item->getEnclosure();
            $items[] = [
                'id' => $item->getGuid()?->value,
                'guid_is_permalink' => $item->getGuid()?->isPermaLink,
                'title' => $item->getTitle(),
                'url' => $item->getLink(),
                'description' => $item->getDescription(),
                'content' => $content instanceof ContentData ? $content->encoded : null,
                'published_at' => $item->getPubDate()?->format(DATE_ATOM),
                'authors' => $item->getAuthor() === null ? [] : [(string) $item->getAuthor()],
                'enclosures' => $enclosure === null ? [] : [['url' => $enclosure->url, 'type' => $enclosure->type, 'length' => $enclosure->length]],
                'itunes' => $itunes instanceof ItemData ? ['episode' => $itunes->getEpisode(), 'season' => $itunes->getSeason(), 'type' => $itunes->getEpisodeType(), 'duration' => $itunes->getDuration(), 'image' => $itunes->getImage(), 'explicit' => $itunes->getExplicit()] : null,
                'extension_classes' => array_keys($item->getExtensions()),
            ];
        }
        $itunes = $channel->getExtension(ChannelData::class);

        return ['feed' => ['title' => $channel->getTitle(), 'description' => $channel->getDescription(), 'explicit' => $itunes instanceof ChannelData ? $itunes->getExplicit() : null, 'extension_classes' => array_keys($channel->getExtensions())], 'items' => $items, 'order_policy' => 'Native Parser with default extension registry, source order.'];
    }

    /** Construct the native publishing model from the shared catalogue, independently of Ceus ingestion.
     * @param array<string, mixed> $catalogue
     */
    public static function publishCeus(array $catalogue): string
    {
        $channel = new Channel($catalogue['feed']['title'], $catalogue['feed']['url'], $catalogue['feed']['description']);
        $channel->setLanguage($catalogue['feed']['language']);
        self::extensions($channel, $catalogue['feed']['metadata_fields']);

        foreach ($catalogue['feed']['metadata_fields'] as $field) {
            if ($field['namespace'] === '' && $field['name'] === 'copyright') {
                $channel->setCopyright($field['value']);
            }
        }

        foreach ($catalogue['items'] as $source) {
            $data = $source['normalized'];
            $item = new Item($data['title'], $data['url'], $data['description']);
            $item->setGuid($data['guid'] === null ? null : new Guid($data['guid'], $data['guid_is_permalink'] !== 'false'));
            $item->setPubDate($data['published_at'] === null ? null : new DateTimeImmutable($data['published_at']));
            $item->setExtension(new ContentData($data['content']));

            if (count($data['enclosures']) > 1) {
                throw new RuntimeException('CeusMedia model supports one enclosure; no silent selection policy.');
            }

            foreach ($data['enclosures'] as $media) {
                if ($media['length'] === null || ! ctype_digit($media['length']) || $media['type'] === null) {
                    throw new RuntimeException('Incomplete enclosure cannot be mapped without inventing metadata.');
                }
                $item->setEnclosure(new Enclosure($media['url'], (int) $media['length'], $media['type']));
            }

            foreach ($data['rss_fields'] as $field) {
                if ($field['name'] === 'author') {
                    $item->setAuthor(Person::fromString($field['value']));
                } elseif ($field['name'] === 'category') {
                    $item->addCategory($field['value']);
                }
            }
            self::extensions($item, $data['extensions']);
            $channel->addItem($item);
        }

        return Renderer::render($channel);
    }

    /** Map catalogue metadata through the library's own built-in extensions; unsupported fields stay unsupported.
     * @param list<array<string, mixed>> $fields
     */
    private static function extensions(Channel|Item $target, array $fields): void
    {
        $registry = Extensions::default();

        foreach ($fields as $field) {
            if (in_array($field['namespace'], ['http://www.w3.org/2005/Atom', 'https://fireside.fm/modules/rss/fireside'], true)) {
                continue;
            }
            $extension = $registry->get($field['namespace']);

            if ($extension === null) {
                continue;
            }
            $document = new DOMDocument();
            $document->loadXML($field['xml'], LIBXML_NONET);

            if ($target instanceof Channel) {
                $extension->parseChannelElement($document->documentElement, $target);
            } else {
                $extension->parseItemElement($document->documentElement, $target);
            }
        }
    }
}
