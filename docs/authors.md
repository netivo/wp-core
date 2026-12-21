# Author protection

Every post must belong to a user who counts as an **author**, never to an administrator or another privileged account. A post's author is public: SEO plugins put it in the schema, and it shows in author archives, feeds, oEmbed and the REST API. An administrator listed there gives away their login. wp-core takes care of this for every theme, unless the theme turns it off.

## Who counts as an author

A user whose roles are all author roles. The author roles are `author`, plus any a theme adds in `main.config.php`:

```php
<?php
// config/main.config.php
return [
    'author_roles' => [ 'blog_author' ], // added to 'author'
];
```

A user with an author role plus any other (e.g. `administrator` + `author`) does not count.

## The default author

wp-core creates one user on every site: display name **Autor <site name>**, login `autor-<site-slug>` (e.g. `autor-swiat-druku`), role `author`, a random password and no e-mail. Nobody logs in as it; it's only the byline. It's created when the theme is activated, or on the first admin page load after wp-core is updated, even if the site already has other authors.

- If `autor-<site-slug>` already belongs to a user who counts as an author, that user becomes the default author.
- If it belongs to anyone else, `autor-<site-slug>-1`, `-2`, … are tried the same way.
- Its ID is kept in the `nt_default_author` option. If that user is deleted or stops counting as an author, a new default author is created the same way.

## What happens

- **Saving a post** with a non-author as its author, in any way (the editor, REST, WP-CLI, imports, Novamira, scripts), gives it the default author. Auto-drafts are left to the editor. The original author's ID is kept in the hidden `_nt_original_author` post meta. Revisions keep the real editor, since WordPress never copies the author into them.
- **In the editor** (block editor on WordPress 6.6+, classic editor, WooCommerce products), saving a post whose author isn't an author first opens a dialog, "Wybierz autora", with the authors to choose from (the default one preselected). Cancel stops the save. Autosaves don't ask: an abandoned new post that WordPress autosaves becomes a draft with the default author. Users who can't edit others' posts aren't asked; the server assigns the default author.
- **Author dropdowns** (block editor, classic editor, quick edit, bulk edit) list only authors.
- **The sweep** moves posts of non-authors to the default author, keeping `_nt_original_author`, without touching the posts' modified dates or revisions. It runs once on each site after the update, then daily (WP-Cron), and for a user's posts as soon as they stop counting as an author. Auto-drafts are included once they're 12 hours old. Run it by hand, e.g. after a data migration: `wp netivo authors sweep --dry-run`, then without `--dry-run`.
- **Author archives** of non-authors (`/author/<slug>/`, `?author=<ID>` and their feeds) redirect to the home page with a 301, before WordPress would send `?author=1` to `/author/<login>/`. The `.htaccess` rule for `?author=` can stay as a first line.
- **The users sitemap** (`wp-sitemap-users-1.xml`) lists only authors.
- **"Modified by"**: on the front end, `the_modified_author()` / `get_the_modified_author()` show the post's author when its last editor isn't an author. The admin still shows the real editor.

The posts protected are those of every public post type (posts, pages, products, custom post types, media). To protect only some:

```php
return [
    'author_protection' => [ 'post_types' => [ 'post', 'product' ] ],
];
```

## Turning it off

```php
return [
    'author_protection' => false,
];
```

The theme's instance is `Main::get_instance()->get_author_protection()` (`null` when it's off).

## Notes

- The editor script is `assets/author-protection.js` inside wp-core (served from the theme's `vendor/netivo/wp-core/assets/`). Keep that path reachable if `vendor/` is locked down on the web server.
- A contributor (or any non-author who can't edit others' posts) who saves a post loses it to the default author, so they can no longer edit it. Give such users an author role.
