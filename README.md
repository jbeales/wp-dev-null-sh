# WP dev-null.sh

A WordPress plugin that syndicates your posts to [dev-null.sh](https://dev-null.sh), the text-based social network for developers.

When a post of a type you've chosen is published, the plugin posts it to your dev-null.sh account.

## Requirements

- WordPress 6.0 or later
- PHP 7.4 or later
- A dev-null.sh account that has already posted at least once from the dev-null.sh website (see [Good to know](#good-to-know))

## Installation

1. Download or clone this repository into `wp-content/plugins/wp-dev-null-sh`.
2. Activate **WP dev-null.sh** on the Plugins screen.
3. Go to **Settings → dev-null.sh** to connect your account.

## Connecting your account

dev-null.sh has no passwords or API tokens for apps. Instead, each app signs its requests with an SSH key that you approve once. The plugin generates its own key and walks you through the approval:

1. On **Settings → dev-null.sh**, click **Approve on dev-null.sh**. It opens in a new tab.
2. Approve the request. Your browser is then sent to an address starting with `http://127.0.0.1` and shows an error page. This is expected: dev-null.sh only redirects to its own apps or to your own computer, so there is nothing there to load.
3. Copy that whole address from the browser's address bar, paste it into the field on the settings page, and click **Connect**. The code in the address expires after five minutes.

To disconnect, click **Disconnect** on the settings page. This revokes the key on dev-null.sh and deletes it from your site.

## Choosing what to syndicate

Under **Syndication** on the settings page, tick each post type you want sent to dev-null.sh. Every public post type on the site is listed, and you can pick as many as you like. Only **Posts** is selected by default.

## How posts are formatted

dev-null.sh accepts up to 4,000 characters per post, counting each link as at most 23. The plugin decides what to send the same way the [ATmosphere](https://wordpress.org/plugins/atmosphere/) plugin does for Bluesky, using that limit:

- **Short-form posts** are sent as their body text alone. A post is short-form when it has no title, its post type doesn't support titles, or it has a post format such as aside or status, and its whole body fits within the limit (or it has images, see below).
- **All other posts** are sent as the title, an excerpt, and a link back to the post. The excerpt is the post's own if it has one, otherwise the first 30 words of the body. If the three together are too long, the title and excerpt are cut at a word boundary and end with `...`; the link is always kept.

HTML is converted to plain text, with paragraphs kept apart.

### Images

Up to three images are attached to the dev-null.sh post, which is the most it allows: the featured image first, then the images in the post's body in the order they appear. Each image's alt text is sent as its description.

- Only JPEG, PNG and WebP images from the media library are sent, and only when the file is stored on your server. Images hosted elsewhere, or offloaded to cloud storage, are skipped.
- An original larger than 5 MB or 6,000 pixels on a side is replaced by one of the smaller sizes WordPress generated for it.
- An untitled post that is too long to fit but has images is still sent as its own text, cut to fit, with the images beside it.
- If dev-null.sh rejects the images, the post is sent without them.

## Good to know

- **Your first dev-null.sh post has to come from the website.** dev-null.sh asks new accounts to read its rules before their first post, and refuses posts from apps until then.
- **Posts are sent once, when first published.** dev-null.sh posts can't be edited, so later changes in WordPress are not sent. Posts published before you connected are not sent either.
- **Trashing a post deletes it from dev-null.sh.** So does deleting it permanently. If you restore the post from the Trash and publish it again, it is sent as a new dev-null.sh post. Switching a published post back to draft leaves it on dev-null.sh.
- **Posts may be held for review** by dev-null.sh before others can see them.
- **Password-protected posts are never sent.**
- **Sending happens in the background** using WP-Cron, so publishing is never slowed down. The same goes for deletions. If dev-null.sh can't be reached, the plugin tries twice more, 5 and 30 minutes later. The most recent failure is shown on the settings page.
- **The site's key is stored encrypted** using your WordPress security salts. If you change the salts, connect again.

## Filters

| Filter | Purpose |
| --- | --- |
| `wp_dev_null_sh_should_syndicate` | Whether a given post is sent. Receives a boolean and the `WP_Post`. |
| `wp_dev_null_sh_is_short_form` | Whether a post is sent as its body alone rather than as title, excerpt and link. Receives a boolean and the `WP_Post`. |
| `wp_dev_null_sh_commit_text` | The final text sent to dev-null.sh. Receives the text and the `WP_Post`. |
| `wp_dev_null_sh_image_ids` | The attachment IDs considered for a post's images, in order. Receives the IDs and the `WP_Post`. Return an empty array to send no images. |

For example, to skip posts in a "Private notes" category:

```php
add_filter( 'wp_dev_null_sh_should_syndicate', function ( $should, $post ) {
	return $should && ! has_category( 'private-notes', $post );
}, 10, 2 );
```

## Post meta

After a post is sent, the plugin stores the dev-null.sh post ID in `_wp_dev_null_sh_commit_id` and its address in `_wp_dev_null_sh_url`. If sending failed, the reason is in `_wp_dev_null_sh_error`.

## Uninstalling

Deleting the plugin from the Plugins screen removes its settings, the site's key, and the post meta above. Click **Disconnect** first so the key is also revoked on dev-null.sh.

## License

GPL-2.0-or-later
