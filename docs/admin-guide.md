# Using WordPress Importer

This guide is for owners moving a site from WordPress and for the developer or agency who runs the move. The import runs from the command line; there is no button for it in the admin area. Its result is in the admin area afterwards. WordPress Importer needs Migration Assistant, so install that first.

## Using WordPress Importer (editor how-to)

### How to export from WordPress

1. In WordPress, open Tools, then Export, and choose all content.
2. Give the file to the developer or agency who looks after the site.

### How to look before anything is written

1. Run `php artisan wordpress-importer:import <path to the file>`. It writes nothing and counts what would be created or skipped. Add `--site-id=<number of the website>` and posts that are already on that website count as skipped.
2. Add `--json` for the title, address, status, date, categories, tags, author and pictures of each post and page.

The preview names damaged posts and pages separately from those that are here already. It lists up to `wordpress-importer.spool.max_stored_item_errors` of them and counts them all. Mend them in WordPress, export again and repeat the preview.

### How to import posts and pictures

1. Run the same command with `--execute`, `--site-id`, `--layout-id`, `--type-id` and `--actor-id`. The [overview](overview.md#where-to-find-it) explains each.
2. The last lines say where the pages are and name the files that did not come over.

### How to verify the import

1. In Migration Assistant, open **Import history** and then the newest import. It holds the full record of what was imported.
2. Confirm posts and pages came across, and spot-check a few on the site.
3. Check that images appear. A file that is not a picture, such as a PDF or a video, does not come over: the result names it, and you upload it here and change the link. For incomplete downloads in a retained session, give an authorised administrator the import reference and errors. They should repair reachability, the response at the stored media URL or the configured limits, then retry that same session. Retry uses stored URLs and checkpoints; it does not reload a changed export. A wrong source URL or corrected export needs a separate preview and recovery assessment.

![An operator reviews the completed Migration Assistant import session and result summary created for a WordPress import.](screenshots/wordpress-import-session.png)

## Rolling out WordPress Importer (for owners)

### Turn on first

- Migration Assistant, then a test import. Install Migration Assistant, back up, and import a few posts before bringing everything across.

### Add when needed

| Need                          | Enable                                                    |
| ----------------------------- | --------------------------------------------------------- |
| Move an entire WordPress site | A full import once a test batch looks right               |
| Keep your old structure       | Review preserved category and tag metadata before running |

### Don't enable yet

- Don't run the full import until a small test batch and its media verify correctly.

### Who does what

| Role       | First useful screen                       |
| ---------- | ----------------------------------------- |
| Developer  | The command line: preview, then import    |
| Site owner | **Import history**: confirm all came over |

## Troubleshooting for editors

| What you see                         | What it means                                      | What to do                                                       |
| ------------------------------------ | -------------------------------------------------- | ---------------------------------------------------------------- |
| No button for WordPress in the admin | The import runs from the command line              | Give the export file to your developer or agency                 |
| Categories need follow-up            | Category hierarchy is not imported; terms are flat | Arrange the imported terms in Capell                             |
| Images are missing                   | Media wasn't included or mapped                    | Confirm media is part of the export and re-import                |
| Some posts didn't import             | They were skipped due to errors                    | Read the import's entry in the history and import the file again |

## Preserved metadata and recovery

Categories and tags become terms in a Categories and a Tags taxonomy on the target site, reusing any taxonomy or term that already exists. Each author is matched to an existing Capell user by the email in the export and recorded as the page's creator; an author with no matching user is listed in the import result and no account is ever created. Block-editor content is converted to plain HTML: block markers and layout wrappers go, embeds become a link to the original, and any block the importer cannot express is kept as its exported HTML and named in the page's WordPress details. The importer does not convert blocks into Layout Builder blocks. A re-import skips posts that already exist unless you ask for updates with `--update-fields=title,content,excerpt`. A requested field is updated only when the export changed it since the last import and nobody has edited it on the page since; a field an editor changed, and any page imported before the importer recorded what it stored, is left alone and listed in the result. The address and the publish state are never changed by a re-import. On a site with Publishing Studio and its workspaces on, the update changes a draft of the page in a new workspace, and visitors read the old words until somebody publishes it; a page that already waits in another workspace is left to that one and listed. A post that is no longer public on the old site never changes a page that visitors can see. Each update is an ordinary page save, so the page's revision history holds the previous value.

An ordinary editor can pass on the import reference and visible errors. A global administrator with `import-session.view` retrieves the session and its reports. With `import-session.rollback` as well, they can undo the import on that screen, or from the command line. Follow [Migration Assistant recovery](../../migration-assistant/docs/overview.md#roll-back-created-records) for report inspection, a dry run and unchanged-record/manual-recovery limits.
