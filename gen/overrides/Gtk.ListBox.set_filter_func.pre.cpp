/**
 * Keep only the rows `function (GtkListBoxRow $row): bool` answers true for; null shows every row again.
 * Any other answer than a bool is reported as a TypeError and hides the row.
 */
