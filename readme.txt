=== WP Social Post Graphics ===
Contributors: wp-social-post-graphics
Tags: social media, images, open graph, posts, sharing
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 2.0.1
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Generate branded social media graphics from each post's featured image.

== Description ==

WP Social Post Graphics generates share-ready images for common social media dimensions using each post's featured image, title, category, optional date, plugin-selected website logo, and site address.

The generated artwork includes configurable featured-image placement, a configurable dark-to-transparent overlay for title readability, a configurable inset frame, a top-left category/date meta box with optional per-post date display, the plugin-selected website logo on the bottom-left frame, and the site address on the bottom-right frame.

The first release includes:

* Automatic generation when new posts are published.
* Manual editor buttons for older published posts.
* A filtered Media Library view containing all generated graphics for the post.
* Common social dimensions: Open Graph/Facebook/LinkedIn, X/Twitter landscape, square, portrait, stories, and Pinterest pin.
* Settings for dimensions, carousel slides with Markdown-capable text and per-slide Media Library background images, the website logo, colors, custom font paths and sizes, image placement, optional date display, custom URL text, frame styling, drop shadows, overlay opacity, badge background and outline, and URL/logo background.
* Uninstall cleanup for plugin-owned post metadata.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`.
2. Activate **WP Social Post Graphics** from the WordPress Plugins screen.
3. Configure the plugin under **Settings → Social Post Graphics**.
4. Publish a post with a featured image, or regenerate graphics from an older post editor screen.

== Frequently Asked Questions ==

= Does this generate images automatically? =

Yes. Graphics are generated when a supported post type is first published. Editors can also regenerate graphics manually from the post editor.

= What image dimensions can be generated? =

The plugin can generate Open Graph/Facebook/LinkedIn landscape, X/Twitter landscape, square, portrait, story, and Pinterest pin dimensions. Site owners can disable dimensions they do not need.

= Which font is used? =

The generator uses a configured custom font path when provided, otherwise it attempts to locate a font in the active theme before falling back to a server font.

== Changelog ==

= 2.0.1 =
* Fixed "&" in post titles showing as "&amp;" in the previews, and typographic quotes and dashes showing as codes on generated graphics.
* "Download all" now downloads one ZIP file instead of one file per graphic.

= 2.0.0 =
* Redesigned editor interface: a full-window graphics studio with previews of all formats side by side, a separate carousel tab, and the finished graphics with download buttons. Graphics are generated without leaving the post. The studio opens only when the post has no unsaved changes.

= 1.8.0 =
* New layout "Whole image + white card", following the new site design: the article image is always shown whole over a blurred copy of itself, and all text sits on a white card. Choose it under Settings, Default layout, or per post.

= 1.7.0 =
* New: optionally show the author on the graphics (small round picture and display name), chosen per post in the editor. Works with Molongui Authorship and Co-Authors Plus.

= 1.6.3 =
* Fix: carousel slide text is no longer silently dropped when it does not fit; the font shrinks until all of it is visible.
* Fix: very long words in titles, badges and the site address shrink instead of being cut.
* New: a notice warns when text had to be made very small.

= 1.6.2 =
* Fix: long titles are no longer cut off with an ellipsis when they could fit at a smaller font size (seen on the square graphic).

= 1.6.1 =
* Fix: badge text is now shown exactly as typed. Latin letters (e.g. "OmniaTV") were being forced to capitals while Greek text stayed lowercase.

= 1.6.0 =
* New layout "Image + title panel": the whole article image in one part of the frame and a solid-colour title panel in the other, side by side or stacked (automatic by default).
* New layout "Typographic": solid colour background with the article image only as a faint blurred texture and a small round thumbnail.
* Choose the layout (and panel direction) per post in the editor; posts without a choice use the default from the settings. The existing cover and blurred layouts are unchanged.
* Settings page reorganised into tabs with a live preview that stays beside the settings; options that only apply to some layouts show only for those layouts.
* Editor panel reorganised into sections, with dimensions grouped by orientation and a Preview link per dimension that shows the graphic for that post (its image, title, badge text and layout).
* Greek translations for the new options.

= 1.5.4 =
* Fix: category and tag names with ampersands or quotes no longer show as "&amp;" in the badge text.
* Fix: when no readable font is configured, the automatic theme font search no longer picks icon fonts that draw no letters (graphics came out without title or badge text). Fonts must render Latin and Greek letters, otherwise the next candidate or the system font is used.

= 1.5.3 =
* Performance: stop registering six large social image sizes site-wide (they made every upload on the site create six extra files); generated graphics now only get thumbnail and medium previews.
* Performance: the block editor scripts are no longer loaded in the classic editor.
* Fix: automatic (background) and manual generation no longer run at the same time for the same post.
* Security: update packages are checked to be real zip archives; generated graphics folder gets an index file to prevent directory listings.
* Interface: Settings link on the Plugins screen, generated graphics previews in the classic editor box, a notice with a way back when the Media Library is filtered to one post, and a character counter on the badge field.

= 1.5.2 =
* Fix: the badge field no longer blocks saving posts in the classic editor; an empty badge falls back to the post category.
* Show an error notice when no graphics were generated.
* Add color pickers, invalid color and font file warnings on the settings screen.
* Add text domain loading, a .pot file and a Greek translation (partial); localize the block editor panel.
* Remove unused code.

= 1.5.1 =
* Detect video posts more broadly (video links, iframes, video tags, shortcodes, video categories or post types) for the play icon.

= 1.5.0 =
* Add automatic updates from GitHub releases through the WordPress update mechanism. For a private repository, define `WPSPG_GITHUB_TOKEN` in wp-config.php.

= 1.4.0 =
* Add "Contained inside frame with blurred fill" article image display option.
* Add a play icon above the site URL on video posts.
* Skip source images above a pixel limit to avoid memory exhaustion.
* Uninstall now also removes plugin settings and carousel/dimension post meta.

= 1.4.0 =
* Add a live design preview on the settings screen.

= 1.3.0a =
* Re-release version 1.3.0 after reverting later changes.

= 1.3.0 =
* Add per-slide carousel background image selection and uploads through the WordPress Media Library.


= 1.0.1 =
* Clean up the settings screen with clearer option grouping and more accessible dimension checkboxes.

= 1.0.0 =
* Add opt-in per-post date display, smoother drop shadows, badge outline controls, and 1.0.0 metadata.

= 0.9.5 =
* Add global date display, custom URL text, font-size controls, and drop-shadow settings.
* Move per-post editor controls into the sidebar and show a View social post graphics button when graphics already exist.

= 0.9.3 =
* Decode HTML entities in generated title and badge text.
* Add per-post generated badge date hiding and configurable frame outline options.

= 0.9.2 =
* Initial WordPress plugin scaffold with social graphic generation.
