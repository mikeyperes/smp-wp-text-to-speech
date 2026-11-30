<?php
/** Exercises RSS identity, namespaced fields and document validation without network access. */

namespace Hexa\PluginCore\Tests;

require dirname( __DIR__ ) . '/src/Library/Import/SourceAdapter.php';
require dirname( __DIR__ ) . '/src/Library/Import/SourceItem.php';
require dirname( __DIR__ ) . '/src/Library/Import/RssSourceAdapter.php';

use Hexa\PluginCore\Library\Import\RssSourceAdapter;

/** Stands in for WordPress's error value in this isolated parser check. */
final class ParserError {
    /** Retains the code and message so malformed responses can be asserted. */
    public function __construct( public readonly string $code, public readonly string $message ) {}
}

if ( ! class_exists( 'WP_Error' ) ) {
    class_alias( ParserError::class, 'WP_Error' );
}

$xml = <<<'XML'
<rss version="2.0" xmlns:custom="urn:fixture">
  <channel>
    <item><guid isPermaLink="false">A-1</guid><title>Original</title><custom:runTime>120</custom:runTime><enclosure type="audio/mpeg" url="https://example.org/a.mp3" /></item>
    <item><title>Unidentified</title></item>
  </channel>
</rss>
XML;

$items = RssSourceAdapter::parse( $xml );
if ( ! is_array( $items ) || 2 !== count( $items ) || 'A-1' !== $items[0]->id
    || '120' !== ( $items[0]->data['extensions']['urn:fixture']['runTime'][0] ?? null )
    || 'https://example.org/a.mp3' !== ( $items[0]->data['enclosures'][0]['url'] ?? null )
    || '' !== $items[1]->id ) {
    throw new \RuntimeException( 'RSS record data did not round-trip.' );
}
$changed = RssSourceAdapter::parse( str_replace( 'Original', 'Updated', $xml ) );
if ( 'Updated' !== $changed[0]->data['title'] || $items[0]->id !== $changed[0]->id ) {
    throw new \RuntimeException( 'An item edit changed its permanent identity.' );
}
if ( RssSourceAdapter::parse( '<?xml version="1.0"?><html/>' ) instanceof \WP_Error
    && RssSourceAdapter::parse( '<!DOCTYPE rss><rss/>' ) instanceof \WP_Error ) {
    echo "RSS checks passed.\n";
    return;
}
throw new \RuntimeException( 'A non-feed or prohibited document was accepted.' );
