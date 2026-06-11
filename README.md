# WP Social Post Graphics

A WordPress plugin for generating branded social media graphics from each post's featured image.

## Features

- Generates common social media image dimensions: Open Graph/Facebook/LinkedIn landscape, X/Twitter landscape, square, portrait feed, stories, and Pinterest pin graphics.
- Builds each graphic from the post's featured image with configurable fit-width cropped or centered-contained blurred-background placement and a configurable dark-to-transparent overlay so the title remains readable.
- Overlays the post title, first category, optional publication date, plugin-selected website logo, and site address.
- Draws a configurable graphics frame with thickness, padding, radius, optional outline width/color, and solid, dashed, or dotted line types.
- Automatically generates graphics when posts are first published.
- Adds editor buttons for generating or regenerating graphics for older published posts.
- Opens a filtered WordPress Media Library view containing the generated graphics.
- Provides settings for enabled dimensions, the website logo, colors, custom font path, image placement, frame styling and outline, overlay opacity, badge background, and URL/logo background.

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

The WordPress.org-facing plugin metadata lives in `readme.txt`, while runtime plugin metadata lives in `wp-social-post-graphics.php`.
