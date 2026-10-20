# Log reader with Symfony TUI

A small log reader built with Symfony TUI.

Requires PHP 8.5 or later with `mbstring` support and Composer.

## Run

```sh
composer install
php bin/console app:generate-logs
php bin/console app:read-log
```

To read another file, pass its path to `app:read-log`.

`app:generate-logs` appends 600 records by default so you can try navigating across pages. Use `--count=12` for a shorter run.

## Browse and search

- The reader opens at the newest entry. Up and Down move one entry at a time. Left scrolls one screen toward older entries and Right scrolls toward newer ones. The reader loads the next page when you move beyond the current one. Press End to return to the newest page.
- Press `/` to enter a query, then Enter to search the whole file for a case-insensitive substring. The reader loads one page of matches at a time. Press Escape to cancel a search in progress. Submit an empty query to return to the unfiltered log.
- Press Enter on an entry to open its detail view. Use the arrow keys or Page Up and Page Down to scroll. Press Escape to return to the list.
- With the newest unfiltered entry selected, the reader checks for new log lines once per second. Move away from that entry to browse without moving the selection. Press End to resume following.

Pages are capped at 500 entries and 256 KiB of source text. The reader scans in blocks. It shows malformed lines as plain text and keeps a preview for lines over 64 KiB. Search still checks those lines beyond the preview.

## Checks

```sh
make cs
```
