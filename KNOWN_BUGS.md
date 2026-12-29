# Known bugs

## LH-009 Automatic polling can miss same-size replacements

Overwriting a log or rotating it and replacing it with a file of the same byte length can leave the old contents visible. The browser test checks both direct and folder watches and waits through multiple polls with periodic full refresh disabled. It verifies that a manual refresh reads the replacement contents.

## LH-010 Some standalone settings saves leave the verification popup open

On the standalone Settings page, saving One Log, Multi-Log, or Watchlist options can leave the verification popup open. After persisting the settings, the save callback tries to access a dashboard-only control and throws a JavaScript error. The browser test checks that the saved file changed and reports this specific error before dismissing the popup to check navigation.
