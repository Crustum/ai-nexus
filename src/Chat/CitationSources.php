<?php
declare(strict_types=1);

namespace Crustum\AiNexus\Chat;

use Crustum\Ai\Responses\Data\Meta;
use Crustum\Ai\Responses\Data\UrlCitation;
use Crustum\AiNexus\Model\Entity\AiNexusMessage;
use League\Uri\Contracts\UriException;
use League\Uri\Uri;

/**
 * Safe citation projection for stored and streamed turns.
 *
 * Merges SDK citations and plain metadata arrays into deduplicated
 * display sources, dropping anything that is not a safe absolute
 * HTTP(S) URL. Private replay payloads never surface: only the
 * url/title pair projects.
 */
class CitationSources
{
    /**
     * Merge citation groups into first-seen display sources.
     *
     * @param iterable<mixed> ...$groups Citation groups (SDK objects or plain arrays).
     * @return list<array{url: string, title: ?string}>
     */
    public static function merge(iterable ...$groups): array
    {
        $sources = [];

        foreach ($groups as $group) {
            foreach ($group as $citation) {
                $source = self::source($citation);

                if ($source === null) {
                    continue;
                }

                $url = $source['url'];

                if (!isset($sources[$url])) {
                    $sources[$url] = $source;
                } elseif ($sources[$url]['title'] === null) {
                    $sources[$url]['title'] = $source['title'];
                }
            }
        }

        return array_values($sources);
    }

    /**
     * Project one citation to its display source.
     *
     * @param mixed $citation SDK citation or plain metadata array.
     * @return ?array{url: string, title: ?string}
     */
    public static function source(mixed $citation): ?array
    {
        $data = $citation instanceof UrlCitation ? $citation->toArray() : $citation;

        if (!is_array($data) || !is_string($data['url'] ?? null)) {
            return null;
        }

        $url = $data['url'];
        $parts = parse_url($url);

        if (
            !preg_match('~\Ahttps?://~i', $url) || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || $parts === false || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
        ) {
            return null;
        }

        try {
            // Validate the ASCII URI while preserving the SDK's exact URL for display and deduplication.
            if (filter_var(Uri::new($url)->toAsciiString(), FILTER_VALIDATE_URL) === false) {
                return null;
            }
        } catch (UriException) {
            return null;
        }

        $title = is_string($data['title'] ?? null) ? trim($data['title']) : '';

        return ['url' => $url, 'title' => $title === '' ? null : $title];
    }

    /**
     * Display sources for one stored message.
     *
     * @param \Crustum\AiNexus\Model\Entity\AiNexusMessage $message Assistant message row.
     * @return list<array{url: string, title: ?string}>
     */
    public static function forMessage(AiNexusMessage $message): array
    {
        $meta = $message->get('meta');
        $meta = $meta instanceof Meta ? $meta->toArray() : $meta;
        $meta = is_array($meta) ? $meta : [];

        $citations = $meta['citations'] ?? [];
        $sources = self::merge(is_array($citations) ? $citations : []);
        $steps = $message->get('steps');
        $steps = is_array($steps) ? $steps : [];

        foreach ($steps as $step) {
            if (!is_array($step)) {
                continue;
            }

            $stepMeta = $step['meta'] ?? null;
            $stepMeta = $stepMeta instanceof Meta ? $stepMeta->toArray() : $stepMeta;
            $citations = is_array($stepMeta) ? ($stepMeta['citations'] ?? []) : [];
            $sources = self::merge($sources, is_array($citations) ? $citations : []);
        }

        return $sources;
    }
}
