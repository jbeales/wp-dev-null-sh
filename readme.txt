=== WP dev-null.sh ===
Contributors: johnnyb
Tags: dev-null.sh, syndication, posse, social, comments
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Syndicates your posts to dev-null.sh and shows the replies, quotes and stars they get there on your site.

== Description ==

[dev-null.sh](https://dev-null.sh) is a text-based social network for developers. This plugin connects your site to your dev-null.sh account.

* **Posts go out.** When a post of a type you've chosen is published, it is posted to your dev-null.sh account, with up to three of its images.
* **Reactions come back.** Replies and quotes become comments on the post. Stars are shown under it as a count and a row of avatars.
* **Deleting follows.** Moving a post to the Trash deletes it from dev-null.sh.

= How posts are formatted =

dev-null.sh accepts up to 4,000 characters per post, counting each link as at most 23.

* **Short-form posts** are sent as their body text alone. A post is short-form when it has no title, its post type doesn't support titles, or it has a post format such as aside or status, and its whole body fits within the limit (or it has images).
* **All other posts** are sent as the title, an excerpt, and a link back to the post. If the three together are too long, the title and excerpt are cut at a word boundary; the link is always kept.

Up to three images are attached: the featured image first, then the images in the post's body in the order they appear. Each image's alt text is sent as its description. Only JPEG, PNG and WebP images from the media library that are stored on your server are sent.

= Replies, quotes and stars =

Once an hour the plugin reads your dev-null.sh notifications and copies the reactions to your syndicated posts back to your site. dev-null.sh has no way to push them, so they can take up to an hour to appear.

* **Replies and quotes become comments** on the post, with the author's dev-null.sh name, avatar and a link to their profile. A reply to an imported comment is threaded under it.
* **Stars are shown under the post** as a count linking to the dev-null.sh post, followed by the avatars of the people who starred it. They are left out of the comment list and the comment count.
* **Replies and quotes follow your Discussion settings**, like comments left on your site, so they may be held for your approval. Stars are approved as they arrive.
* **Replies still held for review by dev-null.sh are not imported** until it approves them.

Only reactions you are notified about are found:

* A reply to someone else's reply in the thread is not imported.
* Removing a star on dev-null.sh does not remove it from your site.
* A reply deleted on dev-null.sh is only removed from your site if its notification is read again after the deletion.
* Reactions from before you turned this on are imported only as far back as your 100 most recent notifications.

= Good to know =

* **Your first dev-null.sh post has to come from the website.** dev-null.sh asks new accounts to read its rules before their first post, and refuses posts from apps until then.
* **Posts are sent once, when first published.** dev-null.sh posts can't be edited, so later changes in WordPress are not sent. Posts published before you connected are not sent either.
* **Posts may be held for review** by dev-null.sh before others can see them.
* **Password-protected posts are never sent.**
* **Sending happens in the background** using WP-Cron, so publishing is never slowed down. If dev-null.sh can't be reached, the plugin tries twice more, 5 and 30 minutes later.
* **The site's key is stored encrypted** using your WordPress security salts. If you change the salts, connect again.

= External service =

This plugin connects to [dev-null.sh](https://dev-null.sh) and does nothing until you connect an account.

* When a chosen post is published, its text, link and up to three images are sent to dev-null.sh. When it is trashed or deleted, a request is sent to delete it there.
* Once an hour, the plugin requests your account's notifications from dev-null.sh.
* Avatars of people who replied to or starred your posts are loaded from the addresses dev-null.sh gives for them, by your visitors' browsers.

See the dev-null.sh [terms](https://dev-null.sh/terms) and [privacy policy](https://dev-null.sh/privacy).

= Filters =

* `wp_dev_null_sh_should_syndicate`: whether a given post is sent. Receives a boolean and the `WP_Post`.
* `wp_dev_null_sh_is_short_form`: whether a post is sent as its body alone rather than as title, excerpt and link. Receives a boolean and the `WP_Post`.
* `wp_dev_null_sh_commit_text`: the final text sent to dev-null.sh. Receives the text and the `WP_Post`.
* `wp_dev_null_sh_image_ids`: the attachment IDs considered for a post's images, in order. Receives the IDs and the `WP_Post`.
* `wp_dev_null_sh_show_stars`: whether a post's stars are shown under its content. Receives a boolean and the `WP_Post`.

== Installation ==

1. Upload the plugin to `wp-content/plugins/wp-dev-null-sh`, or install it from the Plugins screen.
2. Activate **WP dev-null.sh** on the Plugins screen.
3. Go to **Settings → dev-null.sh** and click **Approve on dev-null.sh**. It opens in a new tab.
4. Approve the request. Your browser is then sent to an address starting with `http://127.0.0.1` and shows an error page. This is expected.
5. Copy that whole address from the browser's address bar, paste it into the field on the settings page, and click **Connect**. The code in the address expires after five minutes.
6. Under **Syndication**, tick the post types you want sent to dev-null.sh, and choose whether replies and stars are shown on your site.

== Frequently Asked Questions ==

= Why does my browser show an error page after I approve the request? =

dev-null.sh has no passwords or API tokens for apps. Each app signs its requests with a key that you approve once, and dev-null.sh only redirects to its own apps or to your own computer after approval. Nothing is listening at that address, so the page fails to load. The address itself holds the code the plugin needs.

= Why wasn't my post sent? =

Your account's first post has to be made on the dev-null.sh website. After that, only posts of the types you ticked are sent, and only when they are first published. The most recent failure is shown on the settings page.

= Why hasn't a reply appeared on my site? =

Replies are fetched once an hour. A reply may also be waiting for your approval on the Comments screen, depending on your Discussion settings, or still be held for review by dev-null.sh.

= I deleted an imported comment and it came back. =

Mark it as spam or move it to the Trash instead. A comment that is deleted permanently is imported again for as long as it is among your 20 most recent notifications.

= How do I stop importing replies and stars? =

Untick **Replies and stars** on the settings page. Comments already imported stay.

= What happens when I delete the plugin? =

Its settings, the site's key and its post meta are removed. Imported comments are kept. Click **Disconnect** first so the key is also revoked on dev-null.sh.

== Changelog ==

= 0.1.0 =
* Syndicates posts of chosen types to dev-null.sh, with up to three images.
* Deletes the dev-null.sh post when the WordPress post is trashed or deleted.
* Shows replies, quotes and stars from dev-null.sh on the posts they are about.
