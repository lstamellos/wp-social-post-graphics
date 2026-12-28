# WP Social Post Graphics

A WordPress plugin for generating branded social media graphics from each post's featured image.

## Features

- Generates common social media image dimensions: Open Graph/Facebook/LinkedIn landscape, X/Twitter landscape, square, portrait feed, stories, and Pinterest pin graphics.
- Builds each graphic from the post's featured image with configurable fit-width cropped or centered-contained blurred-background placement and a configurable dark-to-transparent overlay so the title remains readable.
- Overlays the post title, first category, optional per-post publication date, plugin-selected website logo, and configurable site URL text.
- Draws a configurable graphics frame with thickness, padding, radius, optional outline width/color, solid/dashed/dotted line types, and optional drop shadows for the frame, badge, and title lettering.
- Automatically generates graphics when posts are first published.
- A graphics studio in the block editor: previews of all formats side by side, per-post badge, layout and author choices, carousel slides, and the finished graphics with download buttons, without leaving the post.
- Opens a filtered WordPress Media Library view containing the generated graphics.
- Provides settings for enabled dimensions, carousel slides with Markdown-capable text and attached-image backgrounds, the website logo, colors, custom font paths and sizes, image placement, optional date display, custom URL text, frame styling and outline, drop shadows, overlay opacity, badge background and outline, and URL/logo background.

## Requirements

- WordPress 6.0 or newer.
- PHP 7.4 or newer.
- PHP GD extension enabled for image composition.

## Installation

1. Copy this repository to `wp-content/plugins/wp-social-post-graphics`.
2. Activate **WP Social Post Graphics** in the WordPress admin.
3. Configure dimensions and design options under **Settings → Social Post Graphics**.
4. Publish a post with a featured image, or open an older post and use **Generate social graphics**.

## Development

Run PHP syntax checks before packaging changes:

```bash
find . -path './.git' -prune -o -name '*.php' -print -exec php -l {} \;
```

When a WordPress test site is available, run the integration smoke test as well. The harness creates a fixture image, generates a square graphic plus a carousel slide in WordPress, and verifies output dimensions, attachment metadata, carousel generation, and sanitizer behavior:

```bash
WP_LOAD_PATH=/path/to/wordpress php tests/smoke-test.php
```

The WordPress.org-facing plugin metadata lives in `readme.txt`, while runtime plugin metadata lives in `wp-social-post-graphics.php`.
