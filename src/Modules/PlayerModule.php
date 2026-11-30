<?php

namespace smp_text_to_speech\Modules;

use Hexa\PluginCore\ShortcodeRegistry\ElementorShortcodeVisibility;
use smp_text_to_speech\Plugin;

if ( ! defined( "ABSPATH" ) ) {
    exit;
}

/**
 * "Listen to this article" player. The shortcodes stay registered while the
 * feature is off so a template's shortcode prints nothing instead of its
 * raw text; automatic placement and assets are added only while it is on.
 */
final class PlayerModule {
    /** Lists the player tags that share the renderer and empty-widget policy. */
    private const SHORTCODES = [ "hexa_tts_player", "smp_tts_player" ];

    /** Registers the player shortcodes and the placement hooks for the selected audio state. */
    public function register(): void {
        foreach ( self::SHORTCODES as $shortcode ) {
            add_shortcode( $shortcode, [ Plugin::class, "render_player_shortcode" ] );
        }
        ElementorShortcodeVisibility::omit_empty_widgets_for( self::SHORTCODES );
        if ( ! Plugin::article_audio_enabled() ) {
            return;
        }
        add_action( "wp_enqueue_scripts", [ Plugin::class, "enqueue_frontend_assets" ] );
        add_filter( "the_content", [ Plugin::class, "maybe_insert_player" ], 12 );
        add_filter( "post_thumbnail_html", [ Plugin::class, "maybe_insert_player_around_featured_image" ], 20, 5 );
    }
}
