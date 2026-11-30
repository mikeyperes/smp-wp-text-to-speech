<?php

namespace smp_text_to_speech\Modules;

use smp_text_to_speech\Plugin;
use smp_text_to_speech\PluginMetadata;

if ( ! defined( "ABSPATH" ) ) {
    exit;
}

/**
 * "Listen to this article" player. The shortcodes stay registered while the
 * feature is off so a template's shortcode prints nothing instead of its
 * raw text; automatic placement and assets are added only while it is on.
 */
final class PlayerModule {
    private const SHORTCODES = [ "hexa_tts_player", "smp_tts_player" ];

    /** Registers the player shortcodes and the placement hooks for the selected audio state. */
    public function register(): void {
        foreach ( self::SHORTCODES as $shortcode ) {
            add_shortcode( $shortcode, [ Plugin::class, "render_player_shortcode" ] );
        }
        if ( ! Plugin::article_audio_enabled() ) {
            add_filter( "elementor/frontend/widget/should_render", [ $this, "should_render_player" ], 10, 2 );
            return;
        }
        add_action( "wp_enqueue_scripts", [ Plugin::class, "enqueue_frontend_assets" ] );
        add_filter( "the_content", [ Plugin::class, "maybe_insert_player" ], 12 );
        add_filter( "post_thumbnail_html", [ Plugin::class, "maybe_insert_player_around_featured_image" ], 20, 5 );
    }

    /** Suppresses a disabled, standalone player widget before Elementor prints its wrapper. */
    public function should_render_player( bool $should_render, \Elementor\Widget_Base $widget ): bool {
        if ( ! $should_render || 'shortcode' !== $widget->get_name() || is_admin() ) {
            return $should_render;
        }

        $elementor = \Elementor\Plugin::$instance;
        if ( $elementor->editor->is_edit_mode() || $elementor->preview->is_preview_mode() ) {
            return true;
        }

        // Summary: Apply the audio switch to Elementor widgets containing only the player.
        // Issue: The disabled shortcode is empty, but Elementor wraps it in an empty widget.
        // Solution: Use Elementor's render filter for a single unescaped player shortcode so mixed content remains.
        $shortcode = trim( (string) $widget->get_settings_for_display( 'shortcode' ) );
        $pattern = get_shortcode_regex( self::SHORTCODES );
        return ! preg_match( '/\A' . $pattern . '\z/s', $shortcode, $matches ) || '' !== $matches[1] || '' !== $matches[6];
    }
}
