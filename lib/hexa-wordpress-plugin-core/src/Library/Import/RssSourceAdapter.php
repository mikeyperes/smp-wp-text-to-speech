<?php
/** Reads public RSS 2.0 records through WordPress's existing safe HTTP client. */

namespace Hexa\PluginCore\Library\Import;

use SimpleXMLElement;
use WP_Error;

/** Normalizes RSS data without making assumptions about the destination. */
final class RssSourceAdapter implements SourceAdapter {
    private const MAX_BYTES = 8 * 1024 * 1024;
    private const MAX_ITEMS = 1500;
    private const CONTENT_NAMESPACE = 'http://purl.org/rss/1.0/modules/content/';

    /** Keeps the configured feed URL as the namespace across redirects and item edits. */
    public function __construct( private readonly string $url ) {}

    /** Scopes GUIDs to the configured feed because independent feeds can reuse GUIDs. */
    public function source_namespace(): string {
        return 'rss:' . hash( 'sha256', $this->url );
    }

    /** RSS records need to be fetched and written by the importer. */
    public function is_local(): bool {
        return false;
    }

    /** Fetches a complete bounded response before the importer makes any changes. */
    public function items(): iterable|WP_Error {
        $parts = wp_parse_url( $this->url );
        if ( ! is_array( $parts ) || ! in_array( $parts['scheme'] ?? '', [ 'http', 'https' ], true )
            || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
            return new WP_Error( 'invalid_feed_url', 'Enter a public HTTP or HTTPS feed URL without credentials or a fragment.' );
        }

        $response = wp_safe_remote_get(
            $this->url,
            [
                'timeout' => 20,
                'redirection' => 3,
                'limit_response_size' => self::MAX_BYTES + 1,
                'headers' => [ 'Accept' => 'application/rss+xml, application/xml, text/xml' ],
            ]
        );
        if ( is_wp_error( $response ) ) {
            return new WP_Error( 'feed_unreachable', 'The feed could not be reached.' );
        }

        $status = (int) wp_remote_retrieve_response_code( $response );
        if ( 200 !== $status ) {
            return new WP_Error( 'feed_http_status', sprintf( 'The feed returned HTTP %d.', $status ) );
        }
        return self::parse( wp_remote_retrieve_body( $response ) );
    }

    /** Parses RSS independently of transport so a malformed document fails before writes. */
    public static function parse( string $body ): array|WP_Error {
        if ( ! function_exists( 'simplexml_load_string' ) ) {
            return new WP_Error( 'feed_parser_unavailable', 'The PHP SimpleXML extension is unavailable.' );
        }
        if ( strlen( $body ) > self::MAX_BYTES || preg_match( '/<!DOCTYPE/i', $body ) ) {
            return new WP_Error( 'feed_document_rejected', 'The feed exceeds the size limit or contains a document type declaration.' );
        }

        // The parser must neither resolve external resources nor expose XML warnings to the page.
        $xml = simplexml_load_string( $body, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA | LIBXML_NOERROR | LIBXML_NOWARNING );
        if ( false === $xml || 'rss' !== $xml->getName() || '2.0' !== (string) $xml['version'] || ! isset( $xml->channel ) ) {
            return new WP_Error( 'invalid_rss_feed', 'The URL did not return a valid RSS 2.0 channel.' );
        }
        if ( $xml->channel->item->count() > self::MAX_ITEMS ) {
            return new WP_Error( 'feed_too_many_items', 'The RSS channel exceeds the item limit.' );
        }

        $items = [];
        $namespaces = $xml->getDocNamespaces( true );
        foreach ( $xml->channel->item as $item ) {
            $items[] = self::record( $item, $namespaces );
        }
        return $items;
    }

    /** Maps standard RSS values and keeps namespace-specific extensions available to consumers. */
    private static function record( SimpleXMLElement $item, array $namespaces ): SourceItem {
        $enclosures = [];
        foreach ( $item->enclosure as $enclosure ) {
            $enclosures[] = [
                'url' => (string) $enclosure['url'],
                'type' => (string) $enclosure['type'],
                'length' => (string) $enclosure['length'],
            ];
        }
        $extensions = [];
        foreach ( $namespaces as $prefix => $namespace ) {
            if ( '' === $prefix ) {
                continue;
            }
            foreach ( $item->children( $namespace ) as $name => $child ) {
                $extensions[ $namespace ][ $name ][] = (string) $child;
            }
        }

        return new SourceItem(
            trim( (string) $item->guid ),
            [
                'title' => (string) $item->title,
                'description' => (string) $item->description,
                'content' => (string) ( $extensions[ self::CONTENT_NAMESPACE ]['encoded'][0] ?? $item->description ),
                'published_at' => (string) $item->pubDate,
                'link' => (string) $item->link,
                'enclosures' => $enclosures,
                'extensions' => $extensions,
            ]
        );
    }
}
