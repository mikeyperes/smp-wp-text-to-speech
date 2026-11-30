# Content import

Use the import library to synchronize a registered WordPress content type
with an external source. The host owns source configuration, schedules,
permissions, field mapping and publication policy. Native WordPress editing
requires no adapter or import.

## Public interface

- SourceAdapter::source_namespace() returns the permanent source ID assigned
  by the host. Keep this ID when a feed address changes. Assign a fresh ID
  for a distinct source.
- SourceAdapter::items() returns SourceItem objects or a WP_Error. Each
  SourceItem carries an exact permanent ID and source-specific data.
- RssSourceAdapter accepts the saved source ID and the public RSS 2.0 URL.
  It uses WordPress's safe HTTP client and provides title, description,
  content, published_at, link, enclosures, and extensions indexed by
  namespace URI and local element name.
- ImportDestination accepts a stable owner key, registered post type, initial
  status (publish or draft), mapping callback, and optional trusted host
  metadata for new posts. The callback returns a post array and a fields
  array keyed by registered Core field IDs. The post array accepts post_title,
  post_content, post_excerpt and a WordPress-format UTC post_date_gmt.
- ImportEngine::schedule() maintains the host's hourly hook through WpCronTask.
  ImportEngine::run() takes a source and destination and returns counters plus
  item reasons or a WP_Error. The host provides an ActivityLogConfig to store
  source and item outcomes without storing source content.
- ImportEngine::bind_existing() explicitly associates a destination post with
  a source and permanent item ID. It refuses competing bindings and preserves
  the existing WordPress GUID and permalink.

Both new and existing records use scoped WordPress post meta for binding.
New drafts and their bindings are created together under a destination lock.
If the WordPress posts or postmeta tables do not use InnoDB, the importer
returns import_requires_innodb before making changes. An interrupted field
write can resume from the journal. Later syncs keep editorial changes,
including intentional clears. Missing and trashed items are retained. An
operator can explicitly bind existing records before the
first sync, using the permanent ID from the source.
