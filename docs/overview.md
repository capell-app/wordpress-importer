# WordPress Importer

<!-- prettier-ignore-start -->

Hand over a client's WordPress export file and the posts and pages in it arrive with their images as ordinary pages on the new site, built with Capell. An agency or developer runs the import from the command line.

The preview writes nothing and counts what would be created, skipped or rejected. Posts already imported anywhere on the site are skipped, so a repeat run of the same export won't create copies. If Redirects is installed too, each post's old address leads to its new page, and any post that can't get one is listed with the reason.

Only posts WordPress had published keep their date. Everything else arrives unpublished, with its WordPress status noted. Comments and users stay behind, as do revisions and custom post types. Shortcodes are taken out. Text between a shortcode's opening and closing tags stays as plain text, and stand-alone ones such as galleries or forms disappear. Bracketed words such as [sic] or [note] standing alone go too. The original content stays in the page's details.

Images come from public addresses only, and files over 50 MB are refused. If a download fails, retrying the import picks up where it stopped without duplicating anything. Each image that arrives is stored on the new site, and the page's text is updated to point at that copy.

## What it does for you

WordPress Importer reads a WordPress WXR export through Migration Assistant and turns its content into Capell pages. First inspect the import preview; then execute a tracked import session that retains the WordPress details needed to review pages, media, and legacy URLs afterwards.

## Your screens

- **WordPress import**: the Migration Assistant source where you provide a WXR export and inspect the proposed create, skip, and error counts.
- **WordPress metadata preview**: where categories, tags, author, permalink, media, Gutenberg-block, and shortcode details are retained for review.
- **Results**: the import session summary, including created or skipped pages, media checkpoints, redirects, and anything that needs attention.

## What you can do

- Preview a WordPress WXR export before writing anything to Capell.
- Map categories and tags to taxonomy terms and authors to existing users by email, and preserve old permalinks and media references as WordPress metadata.
- Import the preview into an authorised target site and layout.
- Resume the same import session after an incomplete media download.
- Verify imported pages, media, and legacy URL redirects.

## Where to find it

It appears as a source inside **Migration Assistant**. Install Migration Assistant first, then start a WordPress import from there.

For a headless audit, an integrator can run `wordpress-importer:import <path>` and add `--json` for structured preview output. `--execute` writes content and therefore also requires `--site-id`, `--layout-id`, `--type-id`, and `--actor-id`; `--language-id` otherwise defaults to the target site's language. The named actor must be authorised for the target site and is checked again when a failed session is retried. With Publishing Studio and its workspaces on, the pages go into a new workspace of this person, who therefore needs the right to create one; without it the command refuses and imports nothing. Name whoever runs the import: they count as the author of that workspace, so a colleague approves it where one may.

## Review publication and converted content

The reader imports WordPress `page` and `post` items. Attachments support media lookup, but custom post types, menus, your own fields, the titles and descriptions written for search engines, comments, users, and revisions are not created as Capell content records. The preview names the other content types, menus, own fields, SEO texts and comments it finds, with counts, before anything is written.

WordPress `post_status` is retained as metadata. Only posts WordPress had published keep their date as the page's **Visible from** value. Drafts, scheduled (`future`), private and pending posts arrive unpublished, so publish them yourself once you have reviewed them.

Block-editor content is converted to plain HTML (see below). Most WordPress shortcodes are taken out, and any text one wraps is kept as plain text, while the original raw content and detected shortcode names remain in WordPress metadata for review.

## Media and recovery

Only absolute HTTP or HTTPS media URLs are considered. Downloads reject private or reserved network addresses, do not follow redirects, and accept detected JPEG, PNG, GIF, WebP, or AVIF image bytes only. The defaults are a 20-second request timeout and a 50 MB limit per image; integrators can change them with `CAPELL_WORDPRESS_IMPORTER_MEDIA_TIMEOUT` and `CAPELL_WORDPRESS_IMPORTER_MEDIA_MAX_BYTES`.

Execution is checkpointed in chunks and media is checkpointed per page and source URL. A file that cannot come over, because it is not a picture, is too large or is gone from the old site, is named in the result, and the import completes without it. An address that does not answer leaves already-created pages and successful downloads in place, marks the session failed, and lists pending downloads; after a second failed try that file is left out and named too. The import command makes both tries itself and finishes, naming the file, so one picture the old site does not give does not end it. A retry writes to the workspace of the import only while that is open; otherwise it stops and says what to do. Retry the same session after fixing reachability or limits: previously completed chunks and media are skipped. Retry requires the stored spool manifest and chunks to remain on the configured Migration Assistant disk.

## Good to know

- Start with a valid WordPress **WXR** export. The preview reports how many rows will be created or skipped and lists parse errors; resolve those errors before executing the import.
- The importer records a WordPress source identity and the export's site key for each imported page. Duplicate detection pairs both within the authorised target site, so two exports with the same post IDs both import and a rerun of one export stays idempotent.
- Categories and tags become terms in a Categories and a Tags taxonomy on the target site, reusing any taxonomy or term that already exists. Each author is matched to an existing Capell user by the email in the export and recorded as the page's creator; an author with no matching user is listed in the import result and no account is ever created. Block-editor content is converted to plain HTML: block markers and layout wrappers go, embeds become a link to the original, and any block the importer cannot express is kept as its exported HTML and named in the page's WordPress details.
- A re-import skips posts that already exist unless you ask for updates with `--update-fields=title,content,excerpt`. A requested field is updated only when the export changed it since the last import and nobody has edited it on the page since; a field an editor changed, and any page imported before the importer recorded what it stored, is left alone and listed in the result. The address and the publish state are never changed by a re-import. On a site with Publishing Studio and its workspaces on, the update changes a draft of the page in a new workspace, and visitors read the old words until somebody publishes it; a page that already waits in another workspace is left to that one and listed. A post that is no longer public on the old site never changes a page that visitors can see. Each update is an ordinary page save, so the page's revision history holds the previous value.
- Imported media is downloaded into the WordPress import collection and matching source URLs are replaced in imported content. A referenced document, video, redirected URL, non-image response, oversized image, or unreachable host is not attached: the result names it, and the page keeps its link to the old site.
- If Redirects is installed, the completed import also creates redirects from supported old WordPress permalinks to the imported pages that are public. When the pages wait in a workspace, that happens as soon as it is published. Review the redirect report in the session results, including any skipped URLs.
- Newly created permalink redirects enter the signed Migration Assistant rollback report and stay on a rollback, which lists them; the same import uses them again. Existing redirects are preserved, and one that leads elsewhere is reported for review. Edited records still require manual recovery; old reports that never captured a redirect do not gain provenance retroactively.
- The execution spool contains the source rows, including page content and author logins, on the configured storage disk. Restrict access and retain it only as long as session review and retry policy require.

---

For how to use WordPress Importer, see the [admin guide](admin-guide.md).
For developers: see the [README](../README.md).

<!-- prettier-ignore-end -->
