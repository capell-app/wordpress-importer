# Changelog

All notable changes to `capell-app/wordpress-importer` will be documented in this file.

## Unreleased

- The files of a failed import are removed together with its record when the clean-up of old imports runs. They stayed on the disk for good.
- With `--site-id`, the preview counts posts that are already on the site as skipped. It counted every one as new.
- An export that was cut off, or that is damaged half way, is refused with the reason. The import brought the first part and said nothing about the rest.
- Pictures in the text come over in the size the text shows, and also when they belong to another post. The text kept loading them from the old site.
- A text from the classic editor keeps its paragraphs and line breaks. It arrived as one run of words.
- A picture with a caption stays in the text, with its caption. The import kept only the words. Bold, italic, struck-out and small text, captions and merged table cells stay too.
- Posts and pages in the bin of the old site stay behind. They came over as drafts.
- The working copy of an export is removed as soon as its import is complete. It holds drafts, private posts and the authors' email addresses, and stayed on the disk. A failed import keeps it for the retry.
- The preview names what stays behind in WordPress, with counts: other content types, menu links, a site's own fields, the titles and descriptions of an SEO plugin, and comments. It left them out without a word. `--json` has them as `left_behind`.
- The same file can be imported again after its import was undone. The pages that the undo put in the bin counted as imported already. The categories, tags and redirects that stayed are used again. A page that a person put in the bin is still left there, unless its import was undone since: then the next import makes it again.
- `wordpress-importer:import --execute` says where the imported pages are and what to do next, with a link. `--json` has it as `destination`.
- Requires Capell Core 1.0.100 or later. It accepted older versions, which lack a class it uses.
- `--update-fields` changes a draft of the page in a new workspace on a site with Publishing Studio. It wrote to the live page. A page that waits in another workspace is left to that one and listed.
- `--update-fields` never puts the words of a post that is now private, a draft or behind a password on a page that visitors can see.
- `--update-fields` no longer takes an edited field for an imported one after another field was updated, so a later import leaves the editor's words alone.
- Words that somebody writes on an imported page before a failed import is retried stay theirs. The retry recorded them as imported, so a later `--update-fields` replaced them. A page from an import that failed before this version and is retried after it has no such record, so `--update-fields` leaves it alone and lists it.
- What somebody changes in the details of a page, such as its excerpt, while the import fetches its pictures is no longer written over.
- When somebody else is changing the page tree while a picture is stored, the import stops and can be retried. It counted that as a try of the picture, and could name a picture that was fetched as one that did not come over.
- When imported pages wait in a workspace, their old addresses lead to them as soon as it is published. No redirect was made for them.
- A post whose old address is only a number, such as `/?p=12`, no longer gets a redirect from the home page. A post that is not published gets none.
- A public post whose page arrives as a draft, because the person importing may not publish, keeps its old address: the redirect works from the day the page goes live.
- An import finishes when a post has a PDF, a video or another file that cannot come over. It names those files, and the page still links to the old site for them. Such an import never completed. An address that does not answer is tried twice.
- A retry starts again at the part of the file that failed. It skipped that part and repeated the old error.
- After a workspace was discarded, the same file can be imported again.
- Pictures in an imported text come from this site. The files were imported, and the text that visitors read still pointed at the old site, so its pictures would have gone with it.
- `wordpress-importer:import --execute` works on a site with Publishing Studio. Every check now asks about the person named with `--actor-id`; it asked about the signed-in user, and a command has none. A person without the right is refused in one sentence, without a stack trace.
- Mapped WordPress categories and tags to taxonomy terms, matched authors to existing users by email without creating accounts, converted Gutenberg blocks to plain HTML while naming unsupported blocks, and added `--update-fields` to re-import title, content or excerpt onto pages an editor has not changed.
- Normalized imported WordPress content by stripping Gutenberg block comments, replacing shortcodes with safe placeholders, and preserving raw WordPress content in `meta.wordpress.raw_content`.

### 2026-06-07

- Added post-execution WordPress media import for completed Migration Assistant page imports, including media attachment to created Pages, `meta.wordpress.imported_media`, and exact content URL rewrites from WordPress asset URLs to local media URLs.
- Added an XMLReader streaming WXR read path for exports larger than Migration Assistant's DOM safety cap while preserving item-level isolation.

### 2026-06-04

#### Fixed

- Restricted WXR selection to readable path probes so the prepended reader no longer claims generic XML inputs.
- Corrected remaining Migration Assistant naming copy.

### 2026-06-03

#### Changed

- Rewrote the marketplace summary, package description, and `composer.json` description to lead with the guided WordPress migration value proposition.
- Promoted the existing desktop and mobile marketplace hero images alongside the extension card.
- Corrected stale non-Migration Assistant copy to reference Migration Assistant.
- Added static WXR preview columns for source identity, old permalinks, media references, Gutenberg markers, and shortcode names.
- Added `wordpress-importer:import` for headless Migration Assistant preview generation.
- Expanded package keywords, docs, and marketplace screenshots to match the supported WordPress WXR workflow.

#### Fixed

- Replaced the stubbed `WordpressImporterHealthCheck` with real diagnostics for SimpleXML availability, WXR reader registration, and Migration Assistant reader contract compatibility.
- Kept non-WordPress XML imports on Migration Assistant's generic XML reader instead of falling back inside the WXR parser.

### Earlier

- Prepared package metadata and documentation for ongoing Capell 0.0.x package work.
