<?php

namespace App\Support;

use App\Support\InApp\InApp;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Where a generation was asked for, as its text item records it
 * (text_items.source_type): the studio on the website, the studio inside
 * the Android app or the iPhone app, the browser extension, the developer
 * API, or an AI app through the MCP server. A demo voice keeps the same
 * answer in its own record (demo_voice_generations.metadata.made_in). The admin's
 * generations list, its monthly usage and the error log read it.
 */
final class GenerationSource
{
    /** The studio saves its texts as 'message'. */
    public const STUDIO = 'message';

    /**
     * The same studio, opened inside the Android app (App\Support\InApp\InApp). Until
     * 2 December 2026 the iPhone app's voices were saved under this name too.
     */
    public const APP = 'app';

    /** The same studio, opened inside the iPhone app. */
    public const APP_IOS = 'app_ios';

    public const EXTENSION = 'extension';

    public const API = 'api';

    public const MCP = 'mcp';

    /** @return array<string, string> */
    public static function labels(): array
    {
        return [
            self::STUDIO => 'Studio',
            self::APP => 'Android app',
            self::APP_IOS => 'iPhone app',
            self::EXTENSION => 'Browser extension',
            self::API => 'Developer API',
            self::MCP => 'AI app (MCP)',
        ];
    }

    public static function label(?string $source): string
    {
        return self::labels()[(string) $source] ?? (filled($source) ? Str::headline((string) $source) : 'Not recorded');
    }

    /** The badge colour in the admin. */
    public static function color(?string $source): string
    {
        return match ($source) {
            self::EXTENSION => 'info',
            self::API => 'warning',
            self::MCP => 'success',
            self::APP, self::APP_IOS => 'primary',
            default => 'gray',
        };
    }

    /** The studio's own source for a request: an app's when it comes from inside that app. */
    public static function studio(?Request $request = null): string
    {
        if (! InApp::fromApp($request)) {
            return self::STUDIO;
        }

        return InApp::onIphone($request) ? self::APP_IOS : self::APP;
    }

    /** Made in the studio, on the website or in an app. */
    public static function isStudio(?string $source): bool
    {
        return in_array($source, [self::STUDIO, self::APP, self::APP_IOS], true);
    }

    /** Where a demo voice was made, as the admin shows it (null: before this was kept). */
    public static function demoLabel(?string $source): string
    {
        return match ($source) {
            self::APP => 'Android app',
            self::APP_IOS => 'iPhone app',
            self::STUDIO => 'Website',
            default => 'Not recorded',
        };
    }
}
