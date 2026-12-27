# Media Management Guidelines (Spatie Medialibrary v11 + Filament v5)

Media architecture is implemented app-wide in code — read the sources instead of this file for details: `config/media-library.php`, upload policy in `app/Providers/AppServiceProvider.php` (static boot guards — keep for Octane), `app/Platform/Media/MediaFileNamer.php`, `app/Platform/Media/MediaPathGenerator.php`, and each model's `registerMediaCollections()`.

## Event Aspect Ratio Contract
- `cover` = primary website/app visual, always 16:9 (submit/contribution/admin forms, APIs, MCP images). `poster` = shareable flyer, always 3:4 portrait (same surfaces). MCP: separate cover/poster tools, fixed ratios — no generic ratio selector.

## Card Image Fallback (`Event::getCardImageUrlAttribute`)
Event cover (`card`/`preview`/`thumb`) → poster (same) → institution logo `thumb` → global placeholder. Use for cards, previews, and social images.

## Rules
- Conversion URLs in UI (grids/cards/galleries/previews) — never full originals in lists.
- `SpatieMediaLibraryFileUpload` with explicit `collection()`/conversion; singular assets as `singleFile()`; strict per-collection MIME; eager-load `media` on list/detail queries.

## AI Checklist for New Media Features
1. Collection + conversions in model. 2. `SpatieMediaLibraryFileUpload` w/ explicit collection/conversion. 3. Conversion-specific columns/entries. 4. Conversion URLs on frontend + eager-load `media`. 5. Tests for MIME/conversions/fallbacks. 6. Never ad-hoc filenames, never originals in lists, never drop MIME rules or Octane boot guards.
