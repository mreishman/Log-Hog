# Known bugs

## LH-006 A watch entry's grep filter can return HTTP 500

Polling a dummy log with the per-watch grep filter set to `WARN` returns HTTP 500 on PHP 8.6. The handler passes an array to `explode()` during line counting. The regression test tolerates only the HTTP 500 paired with that type error.

## LH-007 Log tabs disappear when Filters is disabled

After reloading with Filters disabled, the dashboard can initialize without displaying any log tabs even though the server returns log data. The renderer tries to call `showFileFromFilter()` after the Filters script has been omitted. The Chrome check records this only when it observes the missing-function error.

## LH-008 Externally removed logs can leave a stale tab

When a log is deleted outside Log-Hog, polling can drop it from the file list while its tab stays visible. The browser test reproduces this for both individual files and files discovered through a folder. It also checks that recreating the file displays the new contents.

## LH-009 Automatic polling can miss same-size replacements

Overwriting a log or rotating it and replacing it with a file of the same byte length can leave the old contents visible. The browser test checks both direct and folder watches and waits through multiple polls with periodic full refresh disabled. It verifies that a manual refresh reads the replacement contents.

## LH-010 Some standalone settings saves leave the verification popup open

On the standalone Settings page, saving One Log, Multi-Log, or Watchlist options can leave the verification popup open. After persisting the settings, the save callback tries to access a dashboard-only control and throws a JavaScript error. The browser test checks that the saved file changed and reports this specific error before dismissing the popup to check navigation.
